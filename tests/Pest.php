<?php

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature/Api');

/** Give a user (default: the signed-in one) a role on a project. */
function grant(Project $project, ?User $user = null, string $role = 'owner'): Project
{
    $project->members()->syncWithoutDetaching([($user ?? auth()->user())->id => ['role' => $role]]);

    return $project;
}

// Helpers more than one test file uses live here: a helper defined in one test file is missing when a parallel run
// puts another file that needs it in a different process.

/** A factory whose owner is $user, with the lead a new factory gets. */
function teamFactory(User $user): FactoryInstance
{
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user), 'project')->create();
    $factory->createDefaultAgent()->update(['name' => 'Lead', 'provider' => 'ollama', 'model' => 'test']);

    return $factory;
}

/** A person answers a question an agent asked: Yes unless told otherwise. */
function sayYes(FactoryInstance $factory, User $person, int $decisionId, string $answer = 'Yes'): void
{
    FactoryOperations::for($factory)->decisionAnswer(Actor::human($person), Decision::query()->findOrFail($decisionId), $answer);
}

function callTool(string $tool, Agent $agent, array $input, ?Conversation $conversation = null, ?User $user = null): array
{
    return app(ToolExecutor::class)->execute(ToolRegistry::find($tool, $agent->factoryInstance), new ToolContext($agent->factoryInstance, $agent, $conversation, $user), $input);
}

/** A throwaway git repository with ordinary files, secrets, a binary file and a symlink that points outside. */
function sourceRepo(string $name, array $files = []): string
{
    $dir = sys_get_temp_dir().'/factory-test-'.uniqid().'-'.$name;
    File::ensureDirectoryExists($dir);
    $files += [
        'README.md' => "# {$name}\n", 'app/Greeter.php' => "<?php\n\nclass Greeter\n{\n    public function hello(): string\n    {\n        return 'hello';\n    }\n}\n",
        'docs/guide/intro.md' => "Intro\n", '.env' => "SECRET=hunter2\n", '.env.example' => "SECRET=\n", 'keys/server.pem' => "PRIVATE\n", 'bin/blob.dat' => "ab\0cd",
    ];
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
        file_put_contents("{$dir}/{$path}", $content);
    }
    file_put_contents(dirname($dir).'/outside-'.basename($dir).'.txt', 'OUTSIDE');
    symlink(dirname($dir).'/outside-'.basename($dir).'.txt', "{$dir}/escape.txt");

    foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'one']] as $args) {
        expect(Process::path($dir)->run(['git', ...$args])->successful())->toBeTrue();
    }

    return $dir;
}
