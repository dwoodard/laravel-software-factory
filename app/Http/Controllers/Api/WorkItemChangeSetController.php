<?php

namespace App\Http\Controllers\Api;

use App\Actions\StartWorkItemRun;
use App\Http\Controllers\Controller;
use App\Models\ChangeSet;
use App\Models\Decision;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Pipeline\PipelineRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** A work item's latest change set, for the CLI. Members read it; only the project's owner decides it (D1). */
class WorkItemChangeSetController extends Controller
{
    public function show(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('view', $workItem);
        $set = $this->latest($workItem);
        // The owner reading it is the start of their review.
        Gate::allows('update', $workItem) && FactoryOperations::for($workItem->factoryInstance)->changeSetOpened(Actor::human($request->user()), $set);

        return response()->json(['data' => self::present($set->refresh())]);
    }

    public function patch(WorkItem $workItem): Response
    {
        Gate::authorize('view', $workItem);
        $set = $this->latest($workItem);
        abort_if($set->patch_path === null || ! Storage::disk('local')->exists($set->patch_path), 404, 'This change set has no patch.');

        return response((string) Storage::disk('local')->get($set->patch_path), 200, ['Content-Type' => 'text/x-patch; charset=utf-8']);
    }

    public function decide(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('update', $workItem);
        $data = $request->validate(['decision' => 'required|in:accept,reject', 'reason' => 'nullable|string|max:2000', 'category' => 'nullable|string', 'minutes' => 'nullable|integer']);

        try {
            $set = FactoryOperations::for($workItem->factoryInstance)->changeSetDecide(Actor::human($request->user()), $this->latest($workItem), $data['decision'] === 'accept', $data['reason'] ?? null, $data['category'] ?? null, isset($data['minutes']) ? (int) $data['minutes'] : null);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['decision' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => self::present($set)]);
    }

    public function retry(Request $request, WorkItem $workItem, StartWorkItemRun $start): JsonResponse
    {
        Gate::authorize('update', $workItem);
        $data = $request->validate(['note' => 'required|string|max:2000']);

        try {
            FactoryOperations::for($workItem->factoryInstance)->changeSetRetry(Actor::human($request->user()), $this->latest($workItem), $data['note']);
            $run = $start->handle($workItem->refresh(), $request->user());
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['note' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => ['run_id' => $run?->id]], 202);
    }

    private function latest(WorkItem $workItem): ChangeSet
    {
        return $workItem->changeSets()->latest('id')->first() ?? abort(404, 'This work item has no change set yet.');
    }

    /** @return array<string, mixed> */
    public static function present(ChangeSet $set): array
    {
        $run = $set->workflowRun;

        return [
            'id' => $set->id, 'work_item_id' => $set->work_item_id, 'run_id' => $set->workflow_run_id, 'status' => $set->status,
            'run_status' => $run->status, 'seconds' => $run->started_at && $run->finished_at ? (int) abs($run->finished_at->diffInSeconds($run->started_at)) : null,
            // Dollars the run's agent steps cost, from factory.prices. A model with no price adds nothing.
            'cost' => round(PipelineRunner::cost($run), 4),
            'base_commit' => $set->base_commit, 'branch' => $set->branch, 'commit' => $set->commit,
            'files_changed' => $set->files_changed, 'insertions' => $set->insertions, 'deletions' => $set->deletions, 'too_large' => $set->too_large,
            'files' => $set->files ?? [], 'criteria' => $set->criteria_summary ?? [], 'review_findings' => $set->review_findings,
            'plan' => data_get($run->steps()->where('step_key', 'plan')->first()?->output, 'text'),
            // What the run went ahead with without the person. Accepting the change accepts what is still unanswered.
            'assumptions' => $set->factoryInstance->decisions()->where('workflow_run_id', $run->id)->whereNotNull('assumed')->orderBy('id')->get()
                ->map(fn (Decision $d) => ['id' => $d->id, 'question' => $d->question, 'assumed' => $d->assumed, 'status' => $d->status, 'answer' => $d->answer,
                    'differs' => $d->status === 'answered' && $d->answer !== $d->assumed])->values()->all(),
            'decided_by' => $set->decidedBy?->name, 'decided_at' => $set->decided_at?->toIso8601String(), 'decision_reason' => $set->decision_reason,
            'reject_category' => $set->reject_category, 'manual_estimate_minutes' => $set->manual_estimate_minutes, 'review_opened_at' => $set->review_opened_at?->toIso8601String(),
        ];
    }
}
