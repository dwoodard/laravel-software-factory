<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Models\SubagentRun;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Subagent runs of a factory. Members start and read them, only an owner cancels. */
class SubagentRunController extends Controller
{
    public function index(FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);

        return response()->json(['data' => FactoryOperations::for($factory)->subagentList()->map(fn (SubagentRun $run) => $run->view())->values()]);
    }

    public function store(Request $request, FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate([
            'prompt' => 'required|string|max:8000', 'tools' => 'required|array|min:1|max:30', 'tools.*' => 'string|max:100',
            'instructions' => 'sometimes|nullable|string|max:8000', 'model' => 'sometimes|nullable|string|max:255',
            'max_tool_calls' => 'sometimes|integer|min:1|max:100', 'timeout_seconds' => 'sometimes|integer|min:5|max:3600',
        ]);

        // Replacing the agent's instructions or model changes how it behaves, which only an owner may do.
        if (filled($data['instructions'] ?? null) || filled($data['model'] ?? null)) {
            Gate::authorize('update', $factory);
        }

        try {
            $run = FactoryOperations::for($factory)->subagentSpawn(Actor::human($request->user()), $data + ['user_id' => $request->user()->id]);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['subagent' => $e->getMessage()]);
        }

        return response()->json(['data' => $run->view()], 202);
    }

    public function show(SubagentRun $subagentRun): JsonResponse
    {
        Gate::authorize('view', $subagentRun);

        return response()->json(['data' => $subagentRun->view(withCalls: true, withPayloads: Gate::allows('update', $subagentRun))]);
    }

    public function cancel(Request $request, SubagentRun $subagentRun): JsonResponse
    {
        Gate::authorize('update', $subagentRun);

        try {
            $run = FactoryOperations::for($subagentRun->factoryInstance)->subagentCancel(Actor::human($request->user()), $subagentRun);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['subagent' => $e->getMessage()]);
        }

        return response()->json(['data' => $run->view()]);
    }
}
