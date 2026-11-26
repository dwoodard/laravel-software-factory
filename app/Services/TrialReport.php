<?php

namespace App\Services;

use App\Models\ChangeSet;
use App\Models\FactoryInstance;
use App\Models\SpecFeedback;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Pipeline\CodeChangeJob;
use App\Pipeline\PipelineRunner;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The trial's numbers for a factory over a period, as the plan defines them (Phase 3, 3.3), each with its target.
 * Everything is read from the database: runs, steps, change sets, work items and their specs. Escaped defects are
 * counted by hand in the trial log, because whether a change was later reverted is not something the factory records.
 */
final class TrialReport
{
    /** @return list<array{metric: string, value: string, target: string, ok: ?bool, detail: string}> */
    public function metrics(FactoryInstance $factory, CarbonInterface $from, CarbonInterface $to): array
    {
        $decided = ChangeSet::query()->where('factory_id', $factory->id)->whereIn('status', ['accepted', 'rejected'])->whereBetween('decided_at', [$from, $to])->get();
        $accepted = $decided->where('status', 'accepted');
        $runs = WorkflowRun::query()->whereHas('workItem', fn ($q) => $q->where('factory_id', $factory->id))
            ->where('definition', 'like', '%'.CodeChangeJob::KEY.'%')->whereBetween('started_at', [$from, $to])->with('steps')->get();
        $approved = WorkItem::query()->where('factory_id', $factory->id)->whereBetween('spec_approved_at', [$from, $to])->get();
        $triage = WorkItem::query()->where('factory_id', $factory->id)->where('source', 'cron')->where('spec_drafted_by', 'agent')->whereBetween('spec_drafted_at', [$from, $to])->get();

        $verified = $runs->map(fn (WorkflowRun $r) => $r->steps->firstWhere('step_key', 'verify-1'))->filter();
        $firstPass = $verified->filter(fn ($s) => (bool) data_get($s->output, 'passed'))->count();
        $rounds = $runs->map(fn (WorkflowRun $r) => $r->steps->filter(fn ($s) => str_starts_with($s->step_key, 'implement-'))->count())->filter();

        $personMinutes = $accepted->map(function (ChangeSet $set) {
            $item = $set->workItem;
            $spec = $item->spec_opened_at && $item->spec_approved_at ? max(0, $item->spec_opened_at->diffInSeconds($item->spec_approved_at)) / 60 : null;
            $review = $set->review_opened_at && $set->decided_at ? max(0, $set->review_opened_at->diffInSeconds($set->decided_at)) / 60 : null;

            return $spec === null && $review === null ? null : (float) ($spec ?? 0) + (float) ($review ?? 0);
        })->filter(fn ($m) => $m !== null)->map(fn ($m): float => (float) $m)->values();
        $estimates = $accepted->pluck('manual_estimate_minutes')->filter()->map(fn ($m): float => (float) $m)->values();
        $cost = $runs->sum(fn (WorkflowRun $r) => PipelineRunner::cost($r));
        $falsePass = $decided->filter(fn (ChangeSet $s) => $s->status === 'rejected' && in_array($s->reject_category, ['broken', 'wrong-goal', 'wrong-approach'], true)
            && collect($s->criteria_summary ?? [])->every(fn (array $c) => ($c['status'] ?? null) === 'pass'))->count();

        $medianPerson = self::median($personMinutes);
        $medianEstimate = self::median($estimates);
        $ceiling = (float) config('factory.trial.cost_per_accepted_usd');
        $perAccepted = $accepted->count() ? $cost / $accepted->count() : null;

        return [
            self::row('Acceptance rate', self::ratio($accepted->count(), $decided->count()), 'at least 50%', self::share($accepted->count(), $decided->count(), fn ($r) => $r >= 0.5), "{$accepted->count()} of {$decided->count()} decided"),
            self::row('First-pass rate', self::ratio($firstPass, $verified->count()), 'reported', null, "{$firstPass} of {$verified->count()} runs passed verify-1"),
            self::row('Rounds per run', $rounds->isEmpty() ? 'n/a' : number_format((float) $rounds->avg(), 1), 'at most 2.0', $rounds->isEmpty() ? null : $rounds->avg() <= 2.0, "{$runs->count()} runs"),
            self::row('Spec edit rate', self::ratio($approved->where('spec_edited', true)->count(), $approved->count()), 'at most 40% by week 2', self::share($approved->where('spec_edited', true)->count(), $approved->count(), fn ($r) => $r <= 0.4), "{$approved->where('spec_edited', true)->count()} of {$approved->count()} approved specs edited"),
            self::row('Person minutes per accepted item', $medianPerson === null ? 'n/a' : number_format($medianPerson, 1).' min', 'under half the manual estimate', $medianPerson === null || $medianEstimate === null ? null : $medianPerson < $medianEstimate / 2, 'median spec review + change review; manual estimate median '.($medianEstimate === null ? 'n/a' : number_format($medianEstimate, 0).' min')),
            self::row('Cost per accepted item', $perAccepted === null ? 'n/a' : '$'.number_format($perAccepted, 2), 'at most $'.number_format($ceiling, 2), $perAccepted === null ? null : $perAccepted <= $ceiling, '$'.number_format($cost, 2).' over '.$runs->count().' runs (Claude CLI usage leaves out cached input)'),
            self::row('False pass', self::ratio($falsePass, $decided->count()), 'at most 10% of decided', self::share($falsePass, $decided->count(), fn ($r) => $r <= 0.1), 'every criterion passed, rejected as broken or wrong'),
            self::row('Escaped defect', 'by hand', 'count and describe every one', null, 'accepted changes reverted or fixed within 14 days: see the Trial log page'),
            self::row('Triage hit rate', self::ratio($triage->whereNotNull('spec_approved_at')->count(), $triage->count()), 'reported', null, "{$triage->whereNotNull('spec_approved_at')->count()} of {$triage->count()} night drafts approved"),
        ];
    }

    /**
     * What a person changed in the lead's specs and why, and the drafts they sent back: the evidence for the day-7 changes
     * to how the lead drafts. Empty when there was none.
     */
    public static function specFeedback(FactoryInstance $factory, CarbonInterface $from, CarbonInterface $to): string
    {
        $rows = SpecFeedback::query()->where('factory_id', $factory->id)->whereBetween('created_at', [$from, $to])->with('workItem:id,title')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return '';
        }

        $lines = ['## Spec feedback', '', "{$rows->where('kind', 'edit')->count()} edits and {$rows->where('kind', 'send_back')->count()} send-backs of the lead's drafts.", ''];
        foreach ($rows as $f) {
            $diff = $f->diff();
            $what = $f->kind === 'send_back' ? 'sent back' : implode('; ', array_filter([
                $diff['removed'] ? 'removed '.implode(', ', array_map(fn ($t) => "\"{$t}\"", $diff['removed'])) : null,
                $diff['added'] ? 'added '.implode(', ', array_map(fn ($t) => "\"{$t}\"", $diff['added'])) : null,
                $diff['changed'] ? 'changed how '.count($diff['changed']).' are proven' : null,
                $diff['goal_changed'] ? 'rewrote the goal' : null,
                $diff['scope_changed'] ? 'changed the scope' : null,
            ]));
            $lines[] = "- #{$f->work_item_id} {$f->workItem?->title}: {$what}".($f->note ? ". Why: {$f->note}" : '. No reason given');
        }

        return implode("\n", $lines)."\n";
    }

    /** @param  list<array{metric: string, value: string, target: string, ok: ?bool, detail: string}>  $rows */
    public static function markdown(array $rows, string $title): string
    {
        $lines = ["## {$title}", '', '| Metric | Value | Target | Met | Detail |', '| --- | --- | --- | --- | --- |'];
        foreach ($rows as $r) {
            $lines[] = "| {$r['metric']} | {$r['value']} | {$r['target']} | ".($r['ok'] === null ? '' : ($r['ok'] ? 'yes' : 'no'))." | {$r['detail']} |";
        }

        return implode("\n", $lines)."\n";
    }

    /** @return array{metric: string, value: string, target: string, ok: ?bool, detail: string} */
    private static function row(string $metric, string $value, string $target, ?bool $ok, string $detail): array
    {
        return compact('metric', 'value', 'target', 'ok', 'detail');
    }

    private static function ratio(int $part, int $whole): string
    {
        return $whole === 0 ? 'n/a' : round(100 * $part / $whole).'%';
    }

    /** @param  callable(float): bool  $test */
    private static function share(int $part, int $whole, callable $test): ?bool
    {
        return $whole === 0 ? null : $test($part / $whole);
    }

    /** @param  Collection<int, float>  $values */
    private static function median(Collection $values): ?float
    {
        if ($values->isEmpty()) {
            return null;
        }
        $sorted = $values->sort()->values();
        $mid = intdiv($sorted->count(), 2);

        return $sorted->count() % 2 ? (float) $sorted[$mid] : ((float) $sorted[$mid - 1] + (float) $sorted[$mid]) / 2;
    }
}
