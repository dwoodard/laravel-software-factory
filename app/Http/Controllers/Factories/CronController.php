<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\CronJob;
use App\Models\FactoryInstance;
use App\Services\Activity;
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
        $job = $factory->cronJobs()->create($data);
        Activity::record($factory, 'cron.created', "Scheduled job \"{$job->name}\" created", $request->user());

        return back();
    }

    public function update(Request $request, FactoryInstance $factory, CronJob $cronJob, CronRunner $runner): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $cronJob->update($this->validated($request, $runner, partial: true));
        Activity::record($factory, 'cron.updated', "Scheduled job \"{$cronJob->name}\" updated", $request->user());

        return back();
    }

    public function destroy(Request $request, FactoryInstance $factory, CronJob $cronJob): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $cronJob->delete();
        Activity::record($factory, 'cron.deleted', "Scheduled job \"{$cronJob->name}\" deleted", $request->user());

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
