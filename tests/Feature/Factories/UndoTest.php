<?php

use App\Http\Controllers\Factories\FactoryController;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Models\User;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function lastEvent(FactoryInstance $factory, string $kind): FactoryEvent
{
    return $factory->events()->where('kind', $kind)->latest('id')->firstOrFail();
}

test('a page an agent deletes is kept, and a person puts it back from the activity log', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $page = $ops->pageCreate(Actor::human($owner), ['title' => 'Release notes', 'kind' => 'page', 'html' => '<p>v1</p>']);

    callTool('delete_page', $factory->lead(), ['id' => $page->id]);

    expect($factory->pages()->count())->toBe(0)->and(Page::withTrashed()->find($page->id))->not->toBeNull();
    $deleted = lastEvent($factory, 'page.deleted');
    expect($deleted->subject)->toBe("page:{$page->id}")->and($ops->undoable([$deleted]))->toBe([$deleted->id]);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/activity/{$deleted->id}/undo")->assertSessionHasNoErrors();

    expect($page->fresh()?->html)->toBe('<p>v1</p>')
        ->and(lastEvent($factory, 'page.restored')->actor)->toBe($owner->name)
        ->and($ops->undoable([$deleted]))->toBe([]);
});

test('undoing a folder delete brings back what was deleted with it, not what was deleted before', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $person = Actor::human($owner);
    $folder = $ops->pageCreate($person, ['title' => 'Reports', 'kind' => 'folder']);
    $kept = $ops->pageCreate($person, ['title' => 'Kept', 'kind' => 'page', 'parent_id' => $folder->id]);
    $earlier = $ops->pageCreate($person, ['title' => 'Deleted earlier', 'kind' => 'page', 'parent_id' => $folder->id]);

    $ops->pageDelete($person, $earlier);
    $this->travel(1)->minutes();
    expect($ops->pageDelete($person, $folder))->toBe(2);

    $ops->undo($person, lastEvent($factory, 'page.deleted'));

    expect($factory->pages()->pluck('id')->sort()->values()->all())->toBe(collect([$folder->id, $kept->id])->sort()->values()->all())
        ->and($kept->fresh()->parent_id)->toBe($folder->id);
});

test('a page whose folder was deleted after it comes back at the top level', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $person = Actor::human($owner);
    $folder = $ops->pageCreate($person, ['title' => 'Reports', 'kind' => 'folder']);
    $page = $ops->pageCreate($person, ['title' => 'Q3', 'kind' => 'page', 'parent_id' => $folder->id]);

    $ops->pageDelete($person, $page);
    $pageDeleted = lastEvent($factory, 'page.deleted');
    $this->travel(1)->minutes();
    $ops->pageDelete($person, $folder);

    $ops->undo($person, $pageDeleted);

    expect($page->fresh()->parent_id)->toBeNull()->and($factory->pages()->find($folder->id))->toBeNull();
});

test('a dismissed work item goes back to the status it had', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'completed']);

    $ops->workItemDismiss(Actor::agent($factory->lead()), $item);
    expect($item->fresh()->status)->toBe('dismissed');

    $ops->undo(Actor::human($owner), lastEvent($factory, 'work-item.dismissed'));

    expect($item->fresh())->status->toBe('completed')->status_before_dismiss->toBeNull()
        ->and(lastEvent($factory, 'work-item.restored')->subject)->toBe("work-item:{$item->id}");
});

test('undoing a clear puts back every item it dismissed that is still dismissed', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $person = Actor::human($owner);
    [$a, $b] = WorkItem::factory()->for($factory, 'factoryInstance')->count(2)->create(['status' => 'pending']);

    expect($ops->workItemsClear($person))->toBe(2);
    $cleared = lastEvent($factory, 'work-item.cleared');
    expect(collect($cleared->payload['work_item_ids'])->sort()->values()->all())->toBe([$a->id, $b->id]);

    $ops->undo($person, $cleared);

    expect($a->fresh()->status)->toBe('pending')->and($b->fresh()->status)->toBe('pending');
});

test('only a person undoes, once, and only a delete or a dismissal', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $person = Actor::human($owner);
    $page = $ops->pageCreate($person, ['title' => 'Notes', 'kind' => 'page']);
    $ops->pageDelete($person, $page);
    $deleted = lastEvent($factory, 'page.deleted');

    expect(fn () => $ops->undo(Actor::agent($factory->lead()), $deleted))->toThrow(OperationException::class, 'Only a person');
    expect($factory->pages()->find($page->id))->toBeNull();

    $ops->undo($person, $deleted);
    expect(fn () => $ops->undo($person, $deleted))->toThrow(OperationException::class, 'not deleted any more')
        ->and(fn () => $ops->undo($person, lastEvent($factory, 'page.restored')))->toThrow(OperationException::class, 'cannot be undone');
});

test('a member who may not delete pages may not undo, and another factory\'s entry is not found', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $page = $ops->pageCreate(Actor::human($owner), ['title' => 'Notes', 'kind' => 'page']);
    $ops->pageDelete(Actor::human($owner), $page);
    $deleted = lastEvent($factory, 'page.deleted');

    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->post("/factories/{$factory->uuid}/activity/{$deleted->id}/undo")->assertForbidden();

    $other = teamFactory($owner);
    $this->actingAs($owner)->post("/factories/{$other->uuid}/activity/{$deleted->id}/undo")->assertNotFound();
    expect($factory->pages()->find($page->id))->toBeNull();
});

test('the activity log marks which entries can still be undone, and purge removes deleted pages for good', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $page = $ops->pageCreate(Actor::human($owner), ['title' => 'Notes', 'kind' => 'page']);
    $ops->pageDelete(Actor::human($owner), $page);

    $entries = collect(FactoryController::activityPayload($factory))->keyBy('kind');
    expect($entries['page.deleted']['undoable'])->toBeTrue()->and($entries['page.created']['undoable'] ?? false)->toBeFalse();

    $factory->purge();
    expect(Page::withTrashed()->find($page->id))->toBeNull();
});

test('what an agent removed on its own shows in the main view until the person undoes or keeps it, and a person\'s own deletes do not', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $person = Actor::human($owner);
    $mine = $ops->pageCreate($person, ['title' => 'Mine', 'kind' => 'page']);
    $first = $ops->pageCreate($person, ['title' => 'First', 'kind' => 'page']);
    $second = $ops->pageCreate($person, ['title' => 'Second', 'kind' => 'page']);
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'pending']);

    $ops->pageDelete($person, $mine);
    callTool('delete_page', $factory->lead(), ['id' => $first->id]);
    callTool('delete_page', $factory->lead(), ['id' => $second->id]);
    $ops->workItemDismiss(Actor::agent($factory->lead()), $item);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->has('doneWithoutYou', 3)->where('doneWithoutYou.0.kind', 'work-item.dismissed')->where('doneWithoutYou.0.actor', 'Lead')
        ->where('doneWithoutYou.2.summary', 'Deleted "First"')->where('doneWithoutYou.2.what', "page {$first->id}"));

    // Undone: it leaves the list.
    $ops->undo($person, $factory->events()->where('kind', 'page.deleted')->where('subject', "page:{$first->id}")->firstOrFail());
    expect(collect($ops->doneWithoutYou())->pluck('summary')->all())->toBe(["Work item dismissed: {$item->title}", 'Deleted "Second"']);

    // Kept: the list is empty, and the entries are still undoable from the activity log.
    $newest = $ops->doneWithoutYou()[0]['id'];
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/activity/keep", ['through' => $newest])->assertSessionHasNoErrors();
    expect(FactoryOperations::for($factory->refresh())->doneWithoutYou())->toBe([])
        ->and(collect(FactoryController::activityPayload($factory))->firstWhere('id', $newest)['undoable'])->toBeTrue();

    // Something new after keeping shows again.
    $again = $ops->pageCreate($person, ['title' => 'Again', 'kind' => 'page']);
    callTool('delete_page', $factory->lead(), ['id' => $again->id]);
    expect(collect(FactoryOperations::for($factory->refresh())->doneWithoutYou())->pluck('summary')->all())->toBe(['Deleted "Again"']);
});

test('only a person who may delete pages keeps, and only up to an entry of this factory', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $page = FactoryOperations::for($factory)->pageCreate(Actor::human($owner), ['title' => 'Notes', 'kind' => 'page']);
    callTool('delete_page', $factory->lead(), ['id' => $page->id]);
    $entry = lastEvent($factory, 'page.deleted');

    expect(fn () => FactoryOperations::for($factory)->doneWithoutYouKeep(Actor::agent($factory->lead()), $entry->id))->toThrow(OperationException::class, 'Only a person');

    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->post("/factories/{$factory->uuid}/activity/keep", ['through' => $entry->id])->assertForbidden();

    $other = teamFactory($owner);
    FactoryOperations::for($other)->pageCreate(Actor::human($owner), ['title' => 'Elsewhere', 'kind' => 'page']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/activity/keep", ['through' => $other->events()->latest('id')->value('id')])->assertSessionHasErrors('activity');

    expect(FactoryOperations::for($factory->refresh())->doneWithoutYou())->toHaveCount(1);
});
