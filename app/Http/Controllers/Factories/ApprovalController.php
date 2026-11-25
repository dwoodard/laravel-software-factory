<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovalController extends Controller
{
    /** @return Builder<ApprovalRequest> */
    public static function query(FactoryInstance $factory): Builder
    {
        return ApprovalRequest::query()->where(fn ($q) => $q->where('factory_id', $factory->id)
            ->orWhereHas('stepRun.workflowRun.workItem', fn ($w) => $w->where('factory_id', $factory->id)));
    }

    public function decide(Request $request, FactoryInstance $factory, int $approval): RedirectResponse
    {
        // Deciding an approval lets an agent's consequential action go ahead, so only the project's owner may (decision D1).
        Gate::authorize('update', $factory);
        $data = $request->validate(['decision' => ['required', 'in:approve,deny']]);

        $found = self::query($factory)->whereKey($approval)->firstOrFail();

        try {
            FactoryOperations::for($factory)->decideApproval(Actor::human($request->user()), $found, $data['decision'] === 'approve');
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['approval' => $e->getMessage()]);
        }

        return back();
    }
}
