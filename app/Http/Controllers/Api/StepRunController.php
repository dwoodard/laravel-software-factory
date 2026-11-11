<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunStatus;
use App\Enums\StepType;
use App\Http\Controllers\Controller;
use App\Http\Resources\StepRunResource;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StepRunController extends Controller
{
    public function index(WorkflowRun $workflow_run): JsonResource
    {
        return StepRunResource::collection($workflow_run->steps()->paginate());
    }

    public function store(Request $request, WorkflowRun $workflow_run): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new StepRunResource($workflow_run->steps()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(StepRun $stepRun): JsonResource
    {
        return new StepRunResource($stepRun);
    }

    public function update(Request $request, StepRun $stepRun): JsonResource
    {
        $data = $request->validate($this->rules($stepRun));
        $stepRun->update($data);

        return new StepRunResource($stepRun);
    }

    public function destroy(StepRun $stepRun): JsonResponse
    {
        $stepRun->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?StepRun $current = null): array
    {
        $rules = [
            'step_key' => 'required|string|max:255',
            'type' => 'required|in:'.implode(',', array_column(StepType::cases(), 'value')).'',
            'status' => 'sometimes|in:'.implode(',', array_column(RunStatus::cases(), 'value')).'',
            'input' => 'nullable|array',
            'output' => 'nullable|array',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
