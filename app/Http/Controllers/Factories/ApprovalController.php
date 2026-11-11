<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Services\Activity;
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
        return ApprovalRequest::query()->whereHas('stepRun.workflowRun.workItem', fn ($q) => $q->where('factory_id', $factory->id));
    }

    public function decide(Request $request, FactoryInstance $factory, int $approval): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['decision' => ['required', 'in:approve,deny']]);
        $status = $data['decision'] === 'approve' ? 'approved' : 'denied';

        $request = self::query($factory)->whereKey($approval)->firstOrFail();

        // Only a pending request can be decided, and only once.
        $claimed = ApprovalRequest::query()->whereKey($request->id)->where('status', 'pending')
            ->update(['status' => $status, 'decided_by_user_id' => auth()->id(), 'decided_at' => now()]);

        if ($claimed !== 1) {
            throw ValidationException::withMessages(['approval' => 'This request was already decided.']);
        }

        Activity::record($factory, 'approval.decided', "Approval {$request->id} {$status}", auth()->user());

        return back();
    }
}
