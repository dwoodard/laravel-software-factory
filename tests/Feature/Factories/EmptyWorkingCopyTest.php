<?php

use App\Models\FactoryInstance;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** A factory whose project's workspace is a Git repository with no commits yet, as a brand new project has. */
function emptyProjectCopy(): WorkingCopy
{
    $factory = FactoryInstance::factory()->create();
    $root = Workspace::for($factory->project)->root;
    File::ensureDirectoryExists($root);
    expect(Process::path($root)->run(['git', 'init', '-q'])->successful())->toBeTrue();

    $copy = WorkingCopy::for($factory);
    $copy->prepare();

    return $copy;
}

test('a copy of a project with no commits lists its new files as changes', function () {
    $copy = emptyProjectCopy();
    file_put_contents($copy->root.'/game.txt', "one\ntwo\n");
    file_put_contents($copy->root.'/.env', "SECRET=x\n");

    expect($copy->changes())->toMatchArray(['files' => [['path' => 'game.txt', 'insertions' => 2, 'deletions' => 0]], 'insertions' => 2])
        ->and($copy->changesPatch())->toContain('+one')->not->toContain('SECRET')
        ->and($copy->diff()['files'])->toBe([['path' => 'game.txt', 'insertions' => 2, 'deletions' => 0]]);
});

test('a copy of a project with no commits and no files has no changes', function () {
    $copy = emptyProjectCopy();

    expect($copy->changes())->toMatchArray(['files' => [], 'insertions' => 0, 'deletions' => 0])
        ->and($copy->changesPatch())->toBe('');
});
