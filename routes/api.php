<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AgentToolController;
use App\Http\Controllers\Api\ApprovalRequestController;
use App\Http\Controllers\Api\BlueprintController;
use App\Http\Controllers\Api\ConversationController as ConversationApiController;
use App\Http\Controllers\Api\FactoryCopyController;
use App\Http\Controllers\Api\FactoryInstanceController;
use App\Http\Controllers\Api\FactoryOpenLinkController;
use App\Http\Controllers\Api\FactoryRunController;
use App\Http\Controllers\Api\LifecycleController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectRegistrationController;
use App\Http\Controllers\Api\ProjectWorkspaceController;
use App\Http\Controllers\Api\StepRunController;
use App\Http\Controllers\Api\SubagentRunController;
use App\Http\Controllers\Api\ToolDefinitionController;
use App\Http\Controllers\Api\WorkflowRunController;
use App\Http\Controllers\Api\WorkflowRunResultController;
use App\Http\Controllers\Api\WorkItemChangeSetController;
use App\Http\Controllers\Api\WorkItemController;
use App\Http\Controllers\Api\WorkItemExecutionController;
use App\Http\Controllers\Api\WorkItemSpecController;
use App\Http\Middleware\RequireTokenAbility;
use App\Support\AgentPresets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// These ids are integers. Without this, MySQL compares a string such as "8abc" or a UUID by its leading digits and
// returns the wrong record, so anything that is not all digits is a 404 instead.
Route::middleware(['auth:sanctum', RequireTokenAbility::class])->prefix('v1')->whereNumber(['project', 'factory', 'agent', 'work_item', 'workflow_run', 'step_run', 'approval_request', 'tool', 'subagent_run'])->group(function () {
    Route::post('projects/register', ProjectRegistrationController::class);
    Route::post('projects/{project}/workspace', ProjectWorkspaceController::class);
    Route::delete('projects/{project}/workspace', [ProjectWorkspaceController::class, 'destroy']);
    Route::apiResource('projects', ProjectController::class);
    Route::apiResource('projects.factories', FactoryInstanceController::class)->shallow();
    Route::apiResource('factories.agents', AgentController::class)->shallow();
    Route::apiResource('factories.work-items', WorkItemController::class)->shallow()->parameters(['work-items' => 'work_item']);
    Route::apiResource('work-items.workflow-runs', WorkflowRunController::class)->shallow()->parameters(['work-items' => 'work_item', 'workflow-runs' => 'workflow_run']);
    Route::apiResource('workflow-runs.step-runs', StepRunController::class)->shallow()->parameters(['workflow-runs' => 'workflow_run', 'step-runs' => 'step_run']);
    Route::apiResource('step-runs.approval-requests', ApprovalRequestController::class)->shallow()->parameters(['step-runs' => 'step_run', 'approval-requests' => 'approval_request']);
    Route::get('factory-presets', fn () => response()->json(['data' => collect(AgentPresets::all())->map(fn ($p, $key) => ['key' => $key, 'name' => $p['name'], 'mission' => $p['mission'], 'lifecycle' => $p['lifecycle']])->values()]));
    Route::get('factories/{factory}/runs', FactoryRunController::class);
    Route::get('factories/{factory}/copy', [FactoryCopyController::class, 'show']);
    Route::get('factories/{factory}/copy/patch', [FactoryCopyController::class, 'patch']);
    Route::get('workflow-runs/{workflow_run}/result', WorkflowRunResultController::class);
    Route::get('factories/{factory}/subagents', [SubagentRunController::class, 'index']);
    Route::post('factories/{factory}/subagents', [SubagentRunController::class, 'store']);
    Route::get('subagents/{subagent_run}', [SubagentRunController::class, 'show']);
    Route::post('subagents/{subagent_run}/cancel', [SubagentRunController::class, 'cancel']);
    Route::post('factories/{factory}/ask', [ConversationApiController::class, 'ask']);
    Route::get('conversations/{conversation}', [ConversationApiController::class, 'show']);
    Route::post('factories/{factory}/open-link', FactoryOpenLinkController::class);
    Route::post('work-items/{work_item}/execute', WorkItemExecutionController::class);
    Route::get('work-items/{work_item}/spec', [WorkItemSpecController::class, 'show']);
    Route::put('work-items/{work_item}/spec', [WorkItemSpecController::class, 'update']);
    Route::post('work-items/{work_item}/spec/approve', [WorkItemSpecController::class, 'approve']);
    Route::post('work-items/{work_item}/spec/reopen', [WorkItemSpecController::class, 'reopen']);
    Route::post('work-items/{work_item}/spec/send-back', [WorkItemSpecController::class, 'sendBack']);
    Route::get('work-items/{work_item}/change-set', [WorkItemChangeSetController::class, 'show']);
    Route::get('work-items/{work_item}/change-set/patch', [WorkItemChangeSetController::class, 'patch']);
    Route::post('work-items/{work_item}/change-set/decide', [WorkItemChangeSetController::class, 'decide']);
    Route::post('work-items/{work_item}/change-set/retry', [WorkItemChangeSetController::class, 'retry']);
    Route::put('agents/{agent}/tools', AgentToolController::class);
    Route::get('blueprints', [BlueprintController::class, 'index']);
    Route::post('blueprints/{key}/versions/{version}/activate', [BlueprintController::class, 'activate'])->whereNumber('version');
    Route::post('blueprints/{key}/versions/{version}/retire', [BlueprintController::class, 'retire'])->whereNumber('version');
    Route::post('factories/{factory}/upgrade', [BlueprintController::class, 'upgrade']);
    Route::post('factories/{factory}/{action}', LifecycleController::class)->whereIn('action', ['go-live', 'retire', 'restore']);
    Route::post('projects/{project}/spin-up', [BlueprintController::class, 'spinUp']);
    Route::get('template-changes', [BlueprintController::class, 'changes']);
    Route::post('template-changes/{change}/abandon', [BlueprintController::class, 'abandon'])->whereNumber('change');
    Route::get('template-changes/{change}/patch', [BlueprintController::class, 'patch'])->whereNumber('change');
    Route::put('meta/builder', [BlueprintController::class, 'builder']);
    Route::apiResource('tools', ToolDefinitionController::class);
});
