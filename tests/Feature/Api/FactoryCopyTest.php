<?php

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** @return array{0: User, 1: FactoryInstance, 2: string} a member, their factory, and the source repository its snapshot came from */
function copyApiFactory(): array
{
    $user = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user, 'member'), 'project')->create();
    $source = sourceRepo('copy-api');
    Workspace::for($factory->project)->sync($source);

    return [$user, $factory, $source];
}

test('a member sees what agents changed in the factory copy, and its patch applies to their own checkout', function () {
    [$user, $factory, $source] = copyApiFactory();
    $copy = WorkingCopy::for($factory);
    $copy->write('app/Greeter.php', "<?php\n\nclass Greeter\n{\n    public function hello(): string\n    {\n        return 'hello there';\n    }\n}\n");
    $copy->write('resources/js/lib/splitDiff.ts', "export const split = 1;\n");
    file_put_contents($copy->root.'/keys/new.pem', "SECRET\n");
    Sanctum::actingAs($user, ['*']);

    $shown = $this->getJson("/api/v1/factories/{$factory->id}/copy")->assertOk()->json('data');
    expect($shown['branch'])->toBe($copy->branch)
        ->and(array_column($shown['files'], 'path'))->toEqualCanonicalizing(['app/Greeter.php', 'resources/js/lib/splitDiff.ts']);

    $patch = $this->get("/api/v1/factories/{$factory->id}/copy/patch")->assertOk()->getContent();
    expect($patch)->not->toContain('SECRET');

    // The person's checkout is the source repository: the patch applies there as it is.
    file_put_contents($file = sys_get_temp_dir().'/copy-'.uniqid().'.patch', $patch);
    expect(Process::path($source)->run(['git', 'apply', '--index', $file])->successful())->toBeTrue()
        ->and(file_get_contents($source.'/app/Greeter.php'))->toContain('hello there')
        ->and(file_get_contents($source.'/resources/js/lib/splitDiff.ts'))->toBe("export const split = 1;\n");
    @unlink($file);
});

test('reading a factory with no copy makes none, and someone outside the project is not shown it', function () {
    [$user, $factory] = copyApiFactory();
    Sanctum::actingAs($user, ['*']);

    $this->getJson("/api/v1/factories/{$factory->id}/copy")->assertOk()->assertJsonPath('data', null);
    $this->get("/api/v1/factories/{$factory->id}/copy/patch")->assertNotFound();
    expect(WorkingCopy::for($factory)->exists())->toBeFalse();

    Sanctum::actingAs(User::factory()->create(), ['*']);
    // Hidden as if it were not there, as every factory is from someone outside its project.
    $this->getJson("/api/v1/factories/{$factory->id}/copy")->assertNotFound();
    $this->get("/api/v1/factories/{$factory->id}/copy/patch")->assertNotFound()->assertDontSee('hello');
});

test('the factory page lists what agents changed in its copy, and nothing before there is a copy', function () {
    [$user, $factory] = copyApiFactory();

    $this->actingAs($user)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('copy', null));
    expect(WorkingCopy::for($factory)->exists())->toBeFalse();

    WorkingCopy::for($factory)->write('resources/js/lib/splitDiff.ts', "export const split = 1;\n");
    $this->actingAs($user)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('copy.branch', WorkingCopy::for($factory)->branch)->has('copy.files', 1)->where('copy.files.0.path', 'resources/js/lib/splitDiff.ts'));
});
