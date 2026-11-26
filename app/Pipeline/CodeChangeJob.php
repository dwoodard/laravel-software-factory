<?php

namespace App\Pipeline;

use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use RuntimeException;

/**
 * The code-change job: the steps a ready work item runs, with no person between start and review.
 *
 *   prepare -> plan -> implement-1 -> test-1 -> verify-1 -> review-1 -> package
 *
 * A failed verify, or a must-fix finding from the reviewer, sends the run back to implement-(N+1) with what failed. After
 * the last round it packages what it has, so a person always sees the attempt. A first implement that changes nothing
 * ends the run as no_change. The planner, tester and reviewer steps are skipped when the factory has no agent with that
 * duty. Which step comes next is worked out from the steps already completed, so an interrupted run carries on where it
 * stopped.
 */
final class CodeChangeJob
{
    public const KEY = 'code-change';

    /** Agent steps and the duty that runs each. The rest are system steps the job runs in code. */
    public const AGENT_STEPS = ['plan' => 'planner', 'implement' => 'developer', 'test' => 'tester', 'review' => 'reviewer'];

    /**
     * The next step, or how the run ends.
     *
     * @return array{key: string, name: string, round: int, duty: ?string}|array{done: string}
     */
    public function next(WorkflowRun $run): array
    {
        $team = FactoryOperations::for($run->workItem->factoryInstance)->pipelineTeam();
        $max = max(1, (int) config('factory.pipeline.max_rounds'));
        $done = $run->steps()->where('status', 'completed')->orderBy('id')->get();
        $last = $done->last();
        $round = $done->filter(fn (StepRun $s) => self::name($s) === 'implement')->count();
        $step = fn (string $name, int $n = 0) => ['key' => $n ? "{$name}-{$n}" : $name, 'name' => $name, 'round' => $n ?: $round, 'duty' => self::AGENT_STEPS[$name] ?? null];

        return match ($last ? self::name($last) : null) {
            null => $step('prepare'),
            'prepare' => $team['planner'] ? $step('plan') : $step('implement', 1),
            'plan' => $step('implement', 1),
            'implement' => match (true) {
                $round === 1 && (int) data_get($last->output, 'files_changed', 0) === 0 => ['done' => 'no_change'],
                $round === 1 && $team['tester'] !== null => $step('test', 1),
                default => $step('verify', $round),
            },
            'test' => $step('verify', $round),
            'verify' => match (true) {
                (bool) data_get($last->output, 'passed') => $team['reviewer'] ? $step('review', $round) : $step('package'),
                $round < $max => $step('implement', $round + 1),
                default => $step('package'),
            },
            'review' => data_get($last->output, 'must_fix', []) !== [] && $round < $max ? $step('implement', $round + 1) : $step('package'),
            'package' => ['done' => (string) data_get($last->output, 'outcome', 'completed')],
            default => throw new RuntimeException("Unknown step {$last->step_key} in a code-change run."),
        };
    }

    /**
     * What the run passes to the next agent step: the last verify's failing criteria, and the last review's must-fix
     * findings when they are what sent it back.
     *
     * @return array{failures?: list<array{text: string, detail: ?string}>, must_fix?: list<string>}
     */
    public function lastRound(WorkflowRun $run): array
    {
        $last = $run->steps()->where('status', 'completed')->whereIn('type', ['system', 'agent'])->orderByDesc('id')->get()
            ->first(fn (StepRun $s) => in_array(self::name($s), ['verify', 'review'], true));
        if (! $last) {
            return [];
        }

        return self::name($last) === 'verify'
            ? ['failures' => array_values((array) data_get($last->output, 'failures', []))]
            : ['must_fix' => array_values((array) data_get($last->output, 'must_fix', []))];
    }

    /** The plan the planner wrote, for the steps after it. */
    public function plan(WorkflowRun $run): ?string
    {
        $plan = $run->steps()->where('step_key', 'plan')->where('status', 'completed')->first();

        return $plan ? (string) data_get($plan->output, 'text') : null;
    }

    /**
     * Run a system step and return its output.
     *
     * @return array<string, mixed>
     */
    public function system(string $name, WorkflowRun $run): array
    {
        $factory = $run->workItem->factoryInstance;
        $ops = FactoryOperations::for($factory)->inRun($run);

        return match ($name) {
            'prepare' => $this->prepare($run, $ops),
            'verify' => $this->verify($run, $ops),
            'package' => $ops->changeSetPackage($run),
            default => throw new RuntimeException("{$name} is not a system step."),
        };
    }

    /** @return array<string, mixed> */
    private function prepare(WorkflowRun $run, FactoryOperations $ops): array
    {
        $factory = $run->workItem->factoryInstance;
        Workspace::refresh($factory->project);
        $copy = WorkingCopy::forRun($run);
        $copy->prepare();
        $run->update(['base_commit' => $copy->head()]);

        if (! isset($ops->checks()['setup'])) {
            return ['base_commit' => $run->base_commit, 'setup' => 'none'];
        }
        $setup = $ops->checkRun(Actor::system(), 'setup');
        if ($setup['exit_code'] !== 0) {
            throw new RuntimeException('The setup check failed in the run\'s copy (exit '.($setup['exit_code'] ?? 'none')."):\n".implode("\n", array_slice(explode("\n", (string) $setup['output']), -30)));
        }

        return ['base_commit' => $run->base_commit, 'setup' => 'exit 0'];
    }

    /** @return array<string, mixed> */
    private function verify(WorkflowRun $run, FactoryOperations $ops): array
    {
        $summary = $ops->criteriaEvaluate($run->workItem, $run);
        $failures = $run->workItem->criteria()->where('kind', '!=', 'review')->where('status', 'fail')->get()
            ->map(fn ($c) => ['text' => $c->text, 'detail' => $c->detail])->values()->all();

        return ['passed' => $failures === [], 'failures' => $failures] + $summary;
    }

    public static function name(StepRun $step): string
    {
        return (string) preg_replace('/-\d+$/', '', $step->step_key);
    }

    /**
     * The reviewer's must-fix findings, from the `MUST-FIX:` line it ends its answer with.
     *
     * @return list<string>
     */
    public static function mustFix(string $text): array
    {
        if (! preg_match('/MUST-FIX:(.*)$/si', $text, $m)) {
            return [];
        }
        $rest = trim($m[1]);
        if ($rest === '' || preg_match('/^none\b/i', $rest)) {
            return [];
        }

        $items = [];
        foreach (preg_split('/\R/', $rest) ?: [] as $line) {
            $line = trim((string) preg_replace('/^[-*]\s*/', '', trim($line)));
            $line !== '' && $items[] = $line;
        }

        return array_slice($items, 0, 20);
    }
}
