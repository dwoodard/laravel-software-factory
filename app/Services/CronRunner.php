<?php

namespace App\Services;

use App\Actions\StartWorkItemRun;
use App\Models\CronJob;
use App\Operations\OperationException;
use Cron\CronExpression;
use Illuminate\Database\UniqueConstraintViolationException;

/** Fires a scheduled prompt as a work item. A (job, minute) slot fires once, however many schedulers run. */
class CronRunner
{
    public function __construct(private StartWorkItemRun $start) {}

    public function isValid(string $expression): bool
    {
        return CronExpression::isValidExpression($expression);
    }

    /** @return int number of jobs fired */
    public function fireDue(): int
    {
        $slot = now()->format('Y-m-d H:i');
        $fired = 0;

        foreach (CronJob::query()->where('enabled', true)->get() as $job) {
            if ($this->isValid($job->schedule) && (new CronExpression($job->schedule))->isDue(now())) {
                $fired += $this->fire($job, $slot) ? 1 : 0;
            }
        }

        return $fired;
    }

    public function fire(CronJob $job, string $slot): bool
    {
        try {
            $run = $job->runs()->create(['slot' => $slot, 'status' => 'fired']);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $factory = $job->factoryInstance;
        $template = $job->work_item_template;
        $item = $factory->workItems()->create(['title' => "Scheduled: {$job->name}", 'description' => $job->prompt, 'source' => 'cron'] + ($template ? [
            'goal' => $template['goal'], 'scope' => $template['scope'] ?? null, 'spec_status' => 'ready', 'spec_approved_by_user_id' => $job->template_approved_by_user_id,
        ] : []));
        // A spec approved ahead of time comes with its criteria, and the item runs the pipeline.
        foreach ($template['criteria'] ?? [] as $i => $criterion) {
            $item->criteria()->create(['position' => $i + 1] + array_intersect_key($criterion, array_flip(['text', 'kind', 'check_name', 'check_arg', 'files'])));
        }
        // The run is told its work item before the work starts, so the work can tell which job fired it.
        $run->update(['work_item_id' => $item->id]);
        try {
            $started = $this->start->handle($item, null);
        } catch (OperationException $e) {
            $started = null;
            Activity::record($factory, 'cron.not-started', "Scheduled job \"{$job->name}\" could not start: {$e->getMessage()}", null, "work-item:{$item->id}");
        }
        $run->update(['status' => $started ? 'fired' : 'no-agent']);
        $job->update(['last_run_at' => now()]);
        Activity::record($factory, 'cron.fired', "Scheduled job \"{$job->name}\" fired", null, "work-item:{$item->id}");

        return true;
    }
}
