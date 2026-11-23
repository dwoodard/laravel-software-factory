<?php

use App\Contracts\ModelLoader;
use App\Jobs\LoadModel;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use App\Services\ModelCatalog;
use App\Services\ModelLoading\LmStudioLoader;
use App\Services\ModelLoading\LoadProgress;
use App\Services\ModelLoading\LoadState;
use App\Services\ModelLoading\ModelLoaders;
use App\Services\ModelLoading\OllamaLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** A loader that follows the contract and records what it was asked to do. */
function fakeLoader(?bool $loaded = false, array $steps = [10, 60, 100], ?Throwable $fails = null): ModelLoader
{
    return new class($loaded, $steps, $fails) implements ModelLoader
    {
        public ?bool $loaded;

        public array $loads = [];

        public array $seen = [];

        public function __construct(?bool $loaded, private array $steps, private ?Throwable $fails)
        {
            $this->loaded = $loaded;
        }

        public function handles(string $provider): bool
        {
            return $provider === 'fake';
        }

        public function isLoaded(string $provider, string $model): ?bool
        {
            return $this->loaded;
        }

        public function load(string $provider, string $model, int $contextWindow, callable $report): void
        {
            $this->loads[] = [$provider, $model, $contextWindow];
            foreach ($this->steps as $percent) {
                $report(new LoadProgress($percent));
                $this->seen[] = app(LoadState::class)->get($provider, $model);
            }
            if ($this->fails) {
                throw $this->fails;
            }
            $this->loaded = true;
        }
    };
}

function loadersFor(ModelLoader $loader, bool $listed = true): ModelLoaders
{
    $catalog = Mockery::mock(ModelCatalog::class);
    $catalog->shouldReceive('has')->andReturn($listed);

    return new ModelLoaders([$loader], new LoadState, $catalog);
}

beforeEach(function () {
    Cache::flush();
    config(['factory.model_loading.enabled' => true, 'factory.default_context_window' => 32768]);
});

test('a model that is not loaded is loaded first, with progress visible while it happens', function () {
    $loader = fakeLoader(false);
    $loaders = loadersFor($loader);

    expect($loaders->ensureLoaded('fake', 'big-model'))->toBeTrue();

    expect($loader->loads)->toBe([['fake', 'big-model', 32768]]);
    expect(array_column($loader->seen, 'percent'))->toBe([10, 60, 100]);
    expect(array_unique(array_column($loader->seen, 'status')))->toBe(['loading']);

    // It ends as loaded, and the time it took is kept to estimate the next load.
    $state = app(LoadState::class);
    expect($state->get('fake', 'big-model')['status'])->toBe('loaded')->and($state->typicalSeconds('fake', 'big-model'))->toBeInt();
});

test('nothing is loaded when the model is already loaded, when that cannot be told, or when there is nothing to do', function () {
    foreach ([true, null] as $loaded) {
        $loader = fakeLoader($loaded);
        expect(loadersFor($loader)->ensureLoaded('fake', 'm'))->toBeTrue()->and($loader->loads)->toBe([]);
    }

    $loader = fakeLoader(false);
    expect(loadersFor($loader)->ensureLoaded('hosted-provider', 'm'))->toBeTrue()   // no loader for it
        ->and(loadersFor($loader, listed: false)->ensureLoaded('fake', 'not-in-the-list'))->toBeTrue()   // the provider does not list it
        ->and(loadersFor($loader)->ensureLoaded('fake', null))->toBeTrue()
        ->and($loader->loads)->toBe([]);

    config(['factory.model_loading.enabled' => false]);
    expect(loadersFor($loader)->ensureLoaded('fake', 'm'))->toBeTrue()->and($loader->loads)->toBe([]);
});

test('a model name that could be an option or a path is never handed to a loader', function () {
    $loader = fakeLoader(false);
    $loaders = loadersFor($loader);

    foreach (['--help', '-c', '; rm -rf /', 'a b', '$(whoami)', "x\nload", '../../etc/passwd', str_repeat('a', 300), ''] as $bad) {
        expect($loaders->ensureLoaded('fake', $bad))->toBeTrue();
    }
    expect($loader->loads)->toBe([]);

    foreach (['openai/gpt-oss-20b', 'qwen/qwen3.8-27b', 'gemma3:4b', 'llama3.2-3b:latest', 'org/model@v1+q4'] as $good) {
        expect(ModelLoaders::safe($good))->toBeTrue($good);
    }
});

test('a load that fails is reported, does not throw, and leaves the first message to the provider', function () {
    $loader = fakeLoader(false, [30], new RuntimeException('not enough memory'));

    expect(loadersFor($loader)->ensureLoaded('fake', 'huge'))->toBeFalse();

    $state = app(LoadState::class)->get('fake', 'huge');
    expect($state['status'])->toBe('failed')->and($state['message'])->toContain('not enough memory');
});

test('a second request for the same model does not load it twice', function () {
    $loader = fakeLoader(false);
    $loaders = loadersFor($loader);

    $loaders->ensureLoaded('fake', 'm');
    $loaders->ensureLoaded('fake', 'm');

    expect($loader->loads)->toHaveCount(1);
});

test('LM Studio reports a real percent, read from what its command prints under a terminal', function () {
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio']]);
    // The command is never run here (the runner is a stand-in), but it has to be found. Any program this machine has will do.
    config(['factory.model_loading.lms' => PHP_BINARY]);
    $frames = ["\e[?25lLoading m 0% ⠋", "\e[?25lLoading m 3% ⠙\e[?25lLoading m 3% ⠹", 'Loading m 47% ⠸', 'Loading m 47% ⠼', "Loading m 100% ⠏\e[K\e[?25hModel loaded successfully in 9.68s."];
    $run = null;
    $loader = new LmStudioLoader(function (array $command, callable $onOutput) use ($frames, &$run) {
        $run = $command;
        foreach ($frames as $frame) {
            $onOutput($frame);
        }

        return 0;
    });
    $seen = [];

    expect($loader->handles('lmstudio'))->toBeTrue()->and($loader->handles('ollama'))->toBeFalse();
    $loader->load('lmstudio', 'qwen/qwen3.8-27b', 32768, function (LoadProgress $p) use (&$seen) {
        $seen[] = $p->percent;
    });

    // Only increases are reported, and the command is fixed: load, the model, the context length, yes.
    expect($seen)->toBe([0, 3, 47, 100])->and(array_slice($run, 1))->toBe(['load', 'qwen/qwen3.8-27b', '-c', '32768', '-y']);

    expect(LmStudioLoader::percentIn('no number here'))->toBeNull()->and(LmStudioLoader::percentIn('at 250% of it'))->toBe(100);

    $failing = new LmStudioLoader(fn () => 1);
    expect(fn () => $failing->load('lmstudio', 'm', 32768, fn () => null))->toThrow(RuntimeException::class, 'could not load');
});

test('LM Studio and Ollama can say whether a model is loaded', function () {
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio'], 'ai.providers.ollama.url' => 'http://ol.test:11434']);
    Http::fake([
        'lm.test:1234/api/v0/models' => Http::response(['data' => [['id' => 'on', 'state' => 'loaded'], ['id' => 'off', 'state' => 'not-loaded']]]),
        'ol.test:11434/api/ps' => Http::response(['models' => [['name' => 'gemma3:4b', 'model' => 'gemma3:4b']]]),
    ]);

    $lm = new LmStudioLoader;
    expect($lm->isLoaded('lmstudio', 'on'))->toBeTrue()->and($lm->isLoaded('lmstudio', 'off'))->toBeFalse()->and($lm->isLoaded('lmstudio', 'unknown'))->toBeNull();

    $ollama = new OllamaLoader;
    expect($ollama->handles('ollama'))->toBeTrue()->and($ollama->handles('lmstudio'))->toBeFalse()
        ->and($ollama->isLoaded('ollama', 'gemma3:4b'))->toBeTrue()->and($ollama->isLoaded('ollama', 'llama3.2:3b'))->toBeFalse();

    config(['ai.providers.ollama.url' => 'http://down.test:11434']);
    Http::fake(['down.test:11434/api/ps' => Http::response('down', 500)]);
    expect((new OllamaLoader)->isLoaded('ollama', 'gemma3:4b'))->toBeNull();
});

test('Ollama loads a model with one call and no prompt, keeps it for a while, and has no percent to report', function () {
    config(['ai.providers.ollama.url' => 'http://ol.test:11434', 'factory.model_loading.keep_alive' => '30m']);
    Http::fake(['ol.test:11434/api/generate' => Http::response(['model' => 'gemma3:4b', 'response' => '', 'done' => true, 'done_reason' => 'load'])]);
    $seen = [];

    (new OllamaLoader)->load('ollama', 'gemma3:4b', 32768, function (LoadProgress $p) use (&$seen) {
        $seen[] = $p->percent;
    });

    expect($seen)->toBe([null, 100]);
    Http::assertSent(fn ($r) => $r->url() === 'http://ol.test:11434/api/generate' && $r['model'] === 'gemma3:4b' && $r['keep_alive'] === '30m' && $r['stream'] === false && ! isset($r['prompt']));

    config(['ai.providers.ollama.url' => 'http://missing.test:11434']);
    Http::fake(['missing.test:11434/api/generate' => Http::response(['error' => 'model not found'], 404)]);
    expect(fn () => (new OllamaLoader)->load('ollama', 'nope', 1, fn () => null))->toThrow(RuntimeException::class, 'model not found');
});

test('the load state is readable by people who can see the factory, and only owners can start a load of a listed model', function () {
    Queue::fake();
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'key' => 'k', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio']]);
    Http::fake(['lm.test:1234/api/v0/models' => Http::response(['data' => [['id' => 'qwen/qwen3.8-27b', 'type' => 'vlm', 'capabilities' => [], 'max_context_length' => 1, 'state' => 'not-loaded']]]), '*' => Http::response(['data' => [], 'models' => []])]);
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    grant($project, $member, 'member');
    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    Agent::factory()->for($factory, 'factoryInstance')->create(['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b']);
    $url = "/factories/{$factory->uuid}/model-load";

    // Reading: the agent's own model by default, and null when nothing is loading.
    $this->actingAs($member)->getJson($url)->assertOk()->assertJsonPath('load', null)->assertJsonStructure(['now']);
    app(LoadState::class)->loading('lmstudio', 'qwen/qwen3.8-27b', 42, time());
    $this->actingAs($member)->getJson($url)->assertOk()->assertJsonPath('load.percent', 42)->assertJsonPath('load.status', 'loading')->assertJsonPath('load.model', 'qwen/qwen3.8-27b');
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();

    // Starting: owners only, and only a model the provider lists, on a provider that has a loader.
    $this->actingAs($member)->postJson($url, ['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b'])->assertForbidden();
    $this->actingAs($owner)->postJson($url, ['provider' => 'lmstudio', 'model' => 'not-listed'])->assertStatus(422);
    $this->actingAs($owner)->postJson($url, ['provider' => 'lmstudio', 'model' => '--help'])->assertStatus(422);
    $this->actingAs($owner)->postJson($url, ['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b'])->assertStatus(422);
    Queue::assertNothingPushed();
    $this->actingAs($owner)->postJson($url, ['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b'])->assertStatus(202);
    Queue::assertPushed(LoadModel::class, fn ($job) => $job->provider === 'lmstudio' && $job->model === 'qwen/qwen3.8-27b');
});

test('the runtime makes sure the model is loaded before it asks it anything', function () {
    config(['ai.providers.fake' => ['driver' => 'ollama', 'url' => 'http://fake.test:11434']]);
    Http::fake(['*' => Http::response(['error' => 'stop here'], 500)]);
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['provider' => 'fake', 'model' => 'tiny-model']);
    $loader = fakeLoader(false);
    app()->instance(ModelLoaders::class, loadersFor($loader));

    try {
        app(LaravelAiRuntime::class)->run($agent, 'hello');
    } catch (Throwable) {
        // The model call itself fails fast. It is not the point.
    }

    expect($loader->loads)->toBe([['fake', 'tiny-model', 32768]]);
});

test('the coordinator works with no wiring at all, and loading can never stop a message', function () {
    // As in a worker that started before the binding existed: no loaders are passed in.
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio'], 'ai.providers.ollama.url' => 'http://ol.test:11434']);
    $bare = new ModelLoaders(null, new LoadState, Mockery::mock(ModelCatalog::class));
    expect($bare->for('lmstudio'))->toBeInstanceOf(LmStudioLoader::class)->and($bare->for('ollama'))->toBeInstanceOf(OllamaLoader::class)->and($bare->for('groq'))->toBeNull();
    expect(app(ModelLoaders::class))->toBeInstanceOf(ModelLoaders::class);

    // Even when the coordinator cannot be built at all, the runtime carries on to the model call.
    config(['ai.providers.fake' => ['driver' => 'ollama', 'url' => 'http://fake.test:11434']]);
    Http::fake(['*' => Http::response(['error' => 'stop here'], 500)]);
    app()->bind(ModelLoaders::class, fn () => throw new RuntimeException('cannot build the coordinator'));
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['provider' => 'fake', 'model' => 'tiny-model']);

    $message = null;
    try {
        app(LaravelAiRuntime::class)->run($agent, 'hello');
    } catch (Throwable $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBeNull()->and($message)->not->toContain('cannot build the coordinator');
});
