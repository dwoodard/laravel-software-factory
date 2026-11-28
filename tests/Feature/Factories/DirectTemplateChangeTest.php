<?php

use App\Models\Agent;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\TemplateChange;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Operations\TemplateChanges;
use App\Support\Blueprints;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

const NOTE_TOOL = "<?php\n\nfinal class SaveNote\n{\n    public static function name(): string\n    {\n        return 'save_note';\n    }\n}\n";

/**
 * A meta-factory on a project with a workspace and checks: lint passes, and setup would fail if it ran.
 *
 * @return array{0: User, 1: FactoryInstance, 2: Agent}
 */
function directMeta(array $commands = ['lint' => 'true', 'setup' => 'false']): array
{
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['commands' => $commands]), $owner);
    Workspace::for($project)->sync(sourceRepo('server'));
    $meta = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');

    return [$owner, $meta->refresh(), $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail()];
}

/** The keeper opens a notes change and writes its tool. */
function writeNotes(Agent $keeper): int
{
    $id = callTool('build_capability', $keeper, ['blueprint' => 'empty', 'title' => 'Notes harness', 'goal' => 'Save and list notes.', 'tools' => ['save_note'], 'agents' => ['Lead']])['template_change']['id'];
    expect(callTool('write_file', $keeper, ['path' => 'app/Tools/SaveNote.php', 'content' => NOTE_TOOL]))->not->toHaveKey('error');

    return $id;
}

test('the keeper writes a harness, the checks pass, one yes accepts it, and it lands and activates once its tools are on the server', function () {
    [$owner, $meta, $keeper] = directMeta();
    $id = writeNotes($keeper);

    $submitted = callTool('submit_capability', $keeper, ['id' => $id]);
    expect($submitted['status'])->toBe('waiting')
        ->and($submitted['template_change']['code']['checks'])->toBe([['check' => 'lint', 'passed' => true, 'exit_code' => 0]])
        ->and($submitted['template_change']['code']['files'][0]['path'])->toBe('app/Tools/SaveNote.php')
        ->and($submitted['template_change']['code']['files'][0]['diff'])->toContain("+        return 'save_note';");
    $decision = Decision::query()->findOrFail($submitted['decision_id']);
    expect($decision->question)->toContain('Approve CH-'.$id)->toContain('land and activate it in empty');

    sayYes($meta, $owner, $decision->id);
    $ops = TemplateChanges::for($meta);
    expect($ops->list()[0])->toMatchArray(['status' => 'accepted', 'waits_on_you' => true])
        ->and($ops->list()[0]['code']['pull'])->toBe("factory blueprints pull {$id}");

    // The person pulls the patch onto the server.
    Sanctum::actingAs($owner, ['*']);
    $patch = $this->get("/api/v1/template-changes/{$id}/patch")->assertOk()->getContent();
    expect($patch)->toContain('Subject: [PATCH] CH-'.$id)->toContain("return 'save_note';");

    // Until the tool is on the server it does not land, and the keeper is told why.
    expect(callTool('land_capability', $keeper, ['id' => $id])['error'])->toContain('Not on this server yet: save_note');

    // Deployed: its tool is registered. The next look lands it and activates it, with no second question.
    ToolDefinition::query()->create(['name' => 'save_note', 'version' => '1.0.0', 'approved' => true, 'contract' => []]);
    expect($ops->list()[0]['status'])->toBe('activated')
        ->and(Blueprints::active('empty')->version)->toBe(2)
        ->and(Blueprints::active('empty')->body['lead_tools'])->toContain('save_note')
        ->and(Decision::query()->where('factory_id', $meta->id)->count())->toBe(1);
});

test('a failing check stops the change before the person is asked', function () {
    [, $meta, $keeper] = directMeta(['lint' => 'true', 'test' => 'test -f passes.txt']);
    $id = writeNotes($keeper);

    $error = callTool('submit_capability', $keeper, ['id' => $id])['error'];
    expect($error)->toContain('Failed: test (exit 1)')
        ->and(TemplateChange::query()->find($id)->status)->toBe('building')
        ->and(Decision::query()->where('factory_id', $meta->id)->count())->toBe(0);

    callTool('write_file', $keeper, ['path' => 'passes.txt', 'content' => "ok\n"]);
    expect(callTool('submit_capability', $keeper, ['id' => $id])['status'])->toBe('waiting');
});

test('a submit needs code, the promised tool in it, and a project with checks', function () {
    [, $meta, $keeper] = directMeta();
    $id = callTool('build_capability', $keeper, ['blueprint' => 'empty', 'title' => 'Notes harness', 'goal' => 'Notes.', 'tools' => ['save_note']])['template_change']['id'];

    expect(callTool('submit_capability', $keeper, ['id' => $id])['error'])->toContain('Nothing has changed');
    callTool('write_file', $keeper, ['path' => 'app/Other.php', 'content' => "<?php\n"]);
    expect(callTool('submit_capability', $keeper, ['id' => $id])['error'])->toContain('does not add save_note');

    $meta->project->update(['commands' => ['setup' => 'false']]);
    $keeper = $keeper->fresh();
    callTool('write_file', $keeper, ['path' => 'app/Tools/SaveNote.php', 'content' => NOTE_TOOL]);
    expect(callTool('submit_capability', $keeper, ['id' => $id])['error'])->toContain('no checks to run');
});

test('one direct change at a time, on a copy with nothing else in it', function () {
    [, $meta, $keeper] = directMeta();
    callTool('write_file', $keeper, ['path' => 'stray.txt', 'content' => "left over\n"]);
    expect(callTool('build_capability', $keeper, ['blueprint' => 'empty', 'title' => 'A', 'goal' => 'A.', 'tools' => ['tool_a']])['error'])->toContain('changes no template change owns');

    WorkingCopy::for($meta)->resetTo(WorkingCopy::for($meta)->head());
    callTool('build_capability', $keeper, ['blueprint' => 'empty', 'title' => 'A', 'goal' => 'A.', 'tools' => ['tool_a']]);
    expect(callTool('build_capability', $keeper, ['blueprint' => 'empty', 'title' => 'B', 'goal' => 'B.', 'tools' => ['tool_b']])['error'])->toContain('is still being built');
});

test('a no sends it back to the keeper with the reason, and it is asked again after a fix', function () {
    [$owner, $meta, $keeper] = directMeta();
    $id = writeNotes($keeper);
    $first = callTool('submit_capability', $keeper, ['id' => $id])['decision_id'];

    sayYes($meta, $owner, $first, 'No, add a test');
    $ops = TemplateChanges::for($meta);
    expect($ops->list()[0]['status'])->toBe('building')
        ->and(collect($ops->list()[0]['steps'])->last()['note'])->toContain('No, add a test');
    $this->get("/api/v1/template-changes/{$id}/patch")->assertUnauthorized();

    callTool('write_file', $keeper, ['path' => 'tests/SaveNoteTest.php', 'content' => "<?php\n"]);
    $second = callTool('submit_capability', $keeper, ['id' => $id]);
    expect($second['decision_id'])->not->toBe($first)
        ->and(array_column($second['template_change']['code']['files'], 'path'))->toEqualCanonicalizing(['app/Tools/SaveNote.php', 'tests/SaveNoteTest.php']);
});

test('only a person answers, pulls or abandons; abandoning takes the code out of the copy', function () {
    [$owner, $meta, $keeper] = directMeta();
    $member = User::factory()->create();
    grant($meta->project, $member, 'member');
    $id = writeNotes($keeper);
    $decision = callTool('submit_capability', $keeper, ['id' => $id])['decision_id'];

    expect(fn () => FactoryOperations::for($meta)->decisionAnswer(Actor::agent($keeper), Decision::query()->findOrFail($decision), 'Yes'))->toThrow(OperationException::class)
        ->and(fn () => TemplateChanges::for($meta)->abandon(Actor::agent($keeper), $id))->toThrow(OperationException::class, 'Only a person');
    Sanctum::actingAs($member, ['*']);
    $this->get("/api/v1/template-changes/{$id}/patch")->assertForbidden();
    Sanctum::actingAs($owner, ['*']);
    $this->get("/api/v1/template-changes/{$id}/patch")->assertStatus(422);

    TemplateChanges::for($meta)->abandon(Actor::human($owner), $id, 'Not now.');
    expect(file_exists(WorkingCopy::for($meta)->root.'/app/Tools/SaveNote.php'))->toBeFalse()
        ->and(WorkingCopy::for($meta)->head())->toBe(TemplateChange::query()->find($id)->base_commit)
        ->and(Decision::query()->find($decision)->status)->toBe('dismissed');
});
