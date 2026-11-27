<?php

namespace App\Services;

use App\Actions\StartWorkItemRun;
use App\Models\CronJob;
use App\Models\FactoryInstance;
use App\Models\WorkflowRun;
use App\Operations\OperationException;
use App\Pipeline\CodeChangeJob;
use App\Pipeline\PipelineRunner;
use App\Workspaces\Workspace;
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

    /**
     * Fill in what a prompt asks for at the moment it fires. {commits:N} becomes the project's commits of the last N
     * hours, newest first, so a nightly job can read what changed without running git itself.
     */
    public function expand(string $prompt, FactoryInstance $factory): string
    {
        if (! str_contains($prompt, '{commits:')) {
            return $prompt;
        }
        Workspace::refresh($factory->project);
        $workspace = Workspace::for($factory->project);

        return (string) preg_replace_callback('/\{commits:(\d{1,3})h?\}/', function (array $m) use ($workspace) {
            $commits = $workspace->recentCommits((int) $m[1]);

            return $commits === '' ? '(no commits in the last '.$m[1].' hours)' : $commits;
        }, $prompt);
    }

    /**
     * What a factory has spent on models today, in dollars: its conversations and its pipeline runs. A model with no
     * price counts as free; factory:doctor warns about that.
     */
    public static function spentToday(FactoryInstance $factory): float
    {
        $runs = WorkflowRun::query()->whereHas('workItem', fn ($q) => $q->where('factory_id', $factory->id))
            ->where('definition', 'like', '%'.CodeChangeJob::KEY.'%')->where('started_at', '>=', now()->startOfDay())->get();

        return Cost::today($factory)['total'] + $runs->sum(fn (WorkflowRun $r) => PipelineRunner::cost($r));
    }

    public function fire(CronJob $job, string $slot): bool
    {
        // An empty or retired factory fires nothing: its jobs wait until a person marks it live or restores it.
        if ($job->factoryInstance->runBlocker() !== null) {
            return false;
        }

        // A factory over its daily budget fires nothing more today, and says so once.
        $budget = (float) config('factory.max_daily_cost_usd');
        if ($budget > 0 && ! str_starts_with($slot, 'manual-') && self::spentToday($job->factoryInstance) >= $budget) {
            $factory = $job->factoryInstance;
            $factory->events()->where('kind', 'cron.paused')->where('created_at', '>=', now()->startOfDay())->exists()
                || Activity::record($factory, 'cron.paused', 'Scheduled jobs are paused until tomorrow: today\'s spending reached the $'.number_format($budget, 2).' daily budget');

            return false;
        }

        try {
            $run = $job->runs()->create(['slot' => $slot, 'status' => 'fired']);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $factory = $job->factoryInstance;
        $template = $job->work_item_template;
        $item = $factory->workItems()->create(['title' => "Scheduled: {$job->name}", 'description' => $this->expand($job->prompt, $factory), 'source' => 'cron'] + ($template ? [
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
