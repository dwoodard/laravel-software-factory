<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\CronJob;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\CronRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CronController extends Controller
{
    public function store(Request $request, FactoryInstance $factory, CronRunner $runner): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $this->validated($request, $runner);
        FactoryOperations::for($factory)->cronCreate(Actor::human($request->user()), $data);

        return back();
    }

    public function update(Request $request, FactoryInstance $factory, CronJob $cronJob, CronRunner $runner): RedirectResponse
    {
        Gate::authorize('update', $factory);
        FactoryOperations::for($factory)->cronUpdate(Actor::human($request->user()), $cronJob, $this->validated($request, $runner, partial: true));

        return back();
    }

    /** The owner gives the job a spec approved ahead of time, or takes it away (an empty body). */
    public function template(Request $request, FactoryInstance $factory, CronJob $cronJob): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $request->validate(['goal' => 'nullable|string|max:1000', 'scope' => 'nullable|array', 'criteria' => 'nullable|array|max:10']);

        try {
            FactoryOperations::for($factory)->cronTemplateSet(Actor::human($request->user()), $cronJob, $request->filled('goal') ? $request->only(['goal', 'scope', 'criteria']) : null);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }

        return back();
    }

    public function destroy(Request $request, FactoryInstance $factory, CronJob $cronJob): RedirectResponse
    {
        Gate::authorize('update', $factory);
        FactoryOperations::for($factory)->cronDelete(Actor::human($request->user()), $cronJob);

        return back();
    }

    public function run(Request $request, FactoryInstance $factory, CronJob $cronJob, CronRunner $runner): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $runner->fire($cronJob, 'manual-'.now()->format('Y-m-d H:i:s.u'));

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, CronRunner $runner, bool $partial = false): array
    {
        $rule = $partial ? 'sometimes|' : '';
        $data = $request->validate([
            'name' => $rule.'required|string|max:255', 'schedule' => $rule.'required|string|max:100',
            'prompt' => $rule.'required|string|max:8000', 'enabled' => 'sometimes|boolean',
        ]);

        if (isset($data['schedule']) && ! $runner->isValid($data['schedule'])) {
            throw ValidationException::withMessages(['schedule' => 'Use a cron expression such as "*/15 * * * *".']);
        }

        return $data;
    }
}
