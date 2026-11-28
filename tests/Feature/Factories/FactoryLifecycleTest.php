<?php

use App\Actions\StartWorkItemRun;
use App\FactoryJobs\JobCatalog;
use App\Models\Decision;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Services\CronRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A meta-factory for $owner, and a factory its keeper spun up (empty), approved by $owner. */
function spunUp(User $owner): array
{
    $project = grant(Project::factory()->create(), $owner);
    $meta = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');
    $factory = MetaFactory::for($meta->refresh())->spinUp(Actor::human($owner), 'dev-team', 'Notes factory', 'Keep notes.');

    return [$meta, $factory, $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail()];
}

test('a spun-up factory starts empty and runs no work, and its scheduled jobs do not fire, until a person marks it live', function () {
    $owner = User::factory()->create();
    [$meta, $factory] = spunUp($owner);
    $item = $factory->workItems()->create(['title' => 'Try it']);
    $job = FactoryOperations::for($factory)->cronCreate(Actor::human($owner), ['name' => 'Nightly', 'schedule' => '0 2 * * *', 'prompt' => 'Look around.', 'enabled' => true]);

    expect($factory->stage())->toBe('empty')
        ->and(fn () => app(StartWorkItemRun::class)->handle($item, $owner))->toThrow(OperationException::class, 'still empty')
        ->and(app(CronRunner::class)->fire($job, 'slot-1'))->toBeFalse()
        ->and($factory->workItems()->count())->toBe(1);

    // A factory a person made is running, as before.
    $mine = FactoryInstance::factory()->for($factory->project, 'project')->create();
    expect($mine->stage())->toBe('running')->and($mine->runBlocker())->toBeNull();

    expect(fn () => FactoryOperations::for($factory)->goLive(Actor::agent($factory->lead())))->toThrow(OperationException::class, 'Only a person');
    FactoryOperations::for($factory)->goLive(Actor::human($owner), 'Owner set it up.');

    expect($factory->refresh()->stage())->toBe('running')
        ->and(FactoryChange::query()->where('factory_id', $factory->id)->where('kind', 'stage')->value('after'))->toBe(['stage' => 'running'])
        ->and(fn () => FactoryOperations::for($factory)->goLive(Actor::human($owner)))->toThrow(OperationException::class, 'running already');
});

test('a person retires a factory and restores it with the scheduled jobs it had on', function () {
    $owner = User::factory()->create();
    [$meta, $factory] = spunUp($owner);
    $ops = FactoryOperations::for($factory);
    $ops->goLive(Actor::human($owner));
    $on = $ops->cronCreate(Actor::human($owner), ['name' => 'On', 'schedule' => '0 2 * * *', 'prompt' => 'x', 'enabled' => true]);
    $off = $ops->cronCreate(Actor::human($owner), ['name' => 'Off', 'schedule' => '0 3 * * *', 'prompt' => 'x', 'enabled' => false]);

    expect(fn () => $ops->retire(Actor::agent($factory->lead())))->toThrow(OperationException::class, 'Only a person');
    $ops->retire(Actor::human($owner), 'Done with notes.');
    $factory->refresh();
    expect($factory->isRetired())->toBeTrue()
        ->and($factory->runBlocker())->toContain('retired')
        ->and($on->refresh()->enabled)->toBeFalse()
        ->and(fn () => app(StartWorkItemRun::class)->handle($factory->workItems()->create(['title' => 'x']), $owner))->toThrow(OperationException::class, 'retired');

    $ops->restore(Actor::human($owner));
    expect($factory->refresh()->status)->toBe('active')
        ->and($on->refresh()->enabled)->toBeTrue()
        ->and($off->refresh()->enabled)->toBeFalse()
        ->and(data_get($factory->settings, 'retired_cron'))->toBeNull()
        ->and(fn () => $ops->restore(Actor::human($owner)))->toThrow(OperationException::class, 'not retired')
        ->and(fn () => FactoryOperations::for($meta)->retire(Actor::human($owner)))->toThrow(OperationException::class, 'meta-factory is not retired');
});

test('the keeper retires a factory only after a person says yes, in that person name', function () {
    $owner = User::factory()->create();
    [$meta, $factory, $keeper] = spunUp($owner);

    $asked = callTool('retire_factory', $keeper, ['factory' => $factory->uuid, 'reason' => 'Its problem is solved.']);
    expect($asked['status'])->toBe('waiting')
        ->and(Decision::query()->find($asked['decision_id'])->question)->toBe('Approve retiring the factory "Notes factory"? Its problem is solved.')
        ->and($factory->refresh()->isRetired())->toBeFalse();

    // A no refuses it, and the keeper asks again.
    sayYes($meta, $owner, $asked['decision_id'], 'No');
    expect(callTool('retire_factory', $keeper, ['factory' => $factory->uuid, 'reason' => 'Its problem is solved.'])['error'])->toContain('did not approve');
    $again = callTool('retire_factory', $keeper, ['factory' => $factory->uuid, 'reason' => 'Its problem is solved.']);
    sayYes($meta, $owner, $again['decision_id']);
    expect(callTool('retire_factory', $keeper, ['factory' => $factory->uuid, 'reason' => 'Its problem is solved.'])['retired'])->toBe('Notes factory')
        ->and($factory->refresh()->isRetired())->toBeTrue()
        ->and(FactoryChange::query()->where('factory_id', $factory->id)->where('kind', 'stage')->latest('id')->value('user_id'))->toBe($owner->id)
        ->and(MetaFactory::for($meta)->factoryList()[0]['stage'])->toBe('retired');
});

test('each meta agent has its own jobs, and a code-only job runs now and writes its report', function () {
    $owner = User::factory()->create();
    [$meta, $factory, $keeper] = spunUp($owner);

    expect(JobCatalog::keysFor($keeper))->toBe(['factory-spin-up', 'graduation-check', 'template-change', 'templates-scan'])
        ->and(JobCatalog::keysFor($meta->lead()))->toBe([]);

    // The new factory is empty and lacks an owner and a test check, so it is not ready.
    $r = callTool('run_job', $keeper, ['job' => 'graduation-check']);
    expect($r['summary'])->toBe('1 empty, 0 ready to go live')
        ->and($r['result']['factories'][0]['missing'])->toContain('an owner', 'a test check');
    $page = $meta->pages()->findOrFail($r['page_id']);
    expect($page->title)->toBe('Graduation report')->and($page->agent_id)->toBe($keeper->id)->and($page->html)->toContain('Notes factory');

    // Ready once it has an owner and checks. The same page is rewritten.
    MetaFactory::for($meta)->ownerHire(Actor::human($owner), $factory);
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => 'php artisan test']);
    $again = JobCatalog::run($meta, $keeper, 'graduation-check', Actor::human($owner));
    expect($again['summary'])->toBe('1 empty, 1 ready to go live')->and($again['page_id'])->toBe($page->id)
        ->and(JobCatalog::for($keeper)[1]['last']['summary'])->toContain('1 ready');

    // A job that takes inputs runs through its tool, and an agent runs only its own jobs.
    expect(callTool('run_job', $keeper, ['job' => 'factory-spin-up'])['error'])->toContain('spin_up_factory')
        ->and(callTool('run_job', $keeper, ['job' => 'template-backport'])['error'])->toContain('has no job');
});

test('templates-scan lists changes a factory made that its blueprint lacks, not the ones the blueprint made', function () {
    $owner = User::factory()->create();
    [$meta, $factory, $keeper] = spunUp($owner);
    FactoryOperations::for($factory)->agentSettingsUpdate(Actor::human($owner), $factory->agents()->where('name', 'Developer')->firstOrFail(), ['instructions' => 'Run the tests first.', 'reason' => 'Fewer rounds.']);

    $r = JobCatalog::run($meta, $keeper, 'templates-scan', Actor::agent($keeper));
    expect($r['summary'])->toBe('1 changes in 1 factories that their blueprints lack')
        ->and($r['result']['factories'][0]['changes'][0])->toMatchArray(['kind' => 'prompt', 'subject' => 'Developer', 'reason' => 'Fewer rounds.']);
});

test('the page shows the stage and the running job, and only the owner changes the stage or runs a job', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    [$meta, $factory, $keeper] = spunUp($owner);
    grant($factory->project, $member, 'member');

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('factory.stage', 'empty')->where('factory.blocked', fn ($v) => str_contains($v, 'still empty')));
    $this->actingAs($member)->post("/factories/{$factory->uuid}/go-live")->assertForbidden();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/go-live")->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/retire")->assertSessionHasNoErrors();
    expect($factory->refresh()->isRetired())->toBeTrue();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/restore")->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/restore")->assertSessionHasErrors('factory');

    $this->actingAs($member)->post("/factories/{$meta->uuid}/jobs/templates-scan/run", ['agent' => $keeper->handle])->assertForbidden();
    $this->actingAs($owner)->post("/factories/{$meta->uuid}/jobs/templates-scan/run", ['agent' => $keeper->handle])->assertSessionHasNoErrors();
    $this->actingAs($owner)->getJson("/factories/{$meta->uuid}/settings?m={$keeper->handle}")->assertOk()->assertJsonPath('agent_jobs.3.key', 'templates-scan')->assertJsonPath('agent_jobs.3.last.by', $owner->name);

    Sanctum::actingAs($owner, ['*']);
    $this->postJson("/api/v1/factories/{$factory->id}/retire", ['reason' => 'Done.'])->assertOk()->assertJsonPath('data.stage', 'retired');
    $this->postJson("/api/v1/factories/{$factory->id}/retire")->assertStatus(422);
    $this->postJson("/api/v1/factories/{$factory->id}/restore")->assertOk()->assertJsonPath('data.stage', 'running');
});
