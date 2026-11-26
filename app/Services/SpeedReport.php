<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\ChangeSet;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use Carbon\CarbonInterface;

/**
 * Where the time goes between a request and an accepted change: how long each accepted work item waited on a person, at
 * which gate, and how long it did not. Read from timestamps the factory already keeps. A diagnostic for deciding which
 * gate to cut first, separate from the trial report.
 *
 * Gates, each measured from when the person was asked to when they acted:
 * - spec: the spec was drafted, then approved (the last draft only; a send-back starts a new draft)
 * - question: an agent in one of the item's runs asked, then the person answered or dismissed
 * - approval: a tool in one of the item's runs asked for approval, then the person decided
 * - review: a change set was ready, then the person accepted or rejected it
 * A wait the person never closed counts up to the item's acceptance.
 */
final class SpeedReport
{
    public const GATES = ['spec', 'question', 'approval', 'review'];

    /**
     * @return array{items: list<array{id: int, title: string, total: int, waits: array<string, int>, person: int, other: int, rejections: int, send_backs: int}>, open: int}
     */
    public function measure(FactoryInstance $factory, CarbonInterface $from, CarbonInterface $to): array
    {
        $accepted = WorkItem::query()->where('factory_id', $factory->id)->where('outcome', 'accepted')->whereBetween('outcome_at', [$from, $to])
            ->with(['runs.steps:id,workflow_run_id', 'changeSets', 'specFeedback'])->orderBy('outcome_at')->orderBy('id')->get();
        $open = WorkItem::query()->where('factory_id', $factory->id)->whereBetween('created_at', [$from, $to])->whereNull('outcome')
            ->whereNotIn('status', ['dismissed'])->count();

        $items = $accepted->map(function (WorkItem $item): array {
            $done = $item->outcome_at ?? now();
            $runIds = $item->runs->pluck('id')->all();
            $stepIds = $item->runs->flatMap(fn ($run) => $run->steps->pluck('id'))->all();

            $waits = [
                'spec' => self::span($item->spec_drafted_at, $item->spec_approved_at),
                'question' => (int) Decision::query()->whereIn('workflow_run_id', $runIds)->get()
                    ->sum(fn (Decision $d) => self::span($d->created_at, $d->answered_at ?? $done)),
                'approval' => (int) ApprovalRequest::query()->whereIn('step_run_id', $stepIds)->get()
                    ->sum(fn (ApprovalRequest $a) => self::span($a->created_at, $a->decided_at ?? $done)),
                'review' => (int) $item->changeSets->sum(fn (ChangeSet $s) => self::span($s->created_at, $s->decided_at ?? $done)),
            ];
            $total = self::span($item->created_at, $done);
            $person = array_sum($waits);

            return [
                'id' => $item->id, 'title' => (string) $item->title, 'total' => $total, 'waits' => $waits, 'person' => $person,
                'other' => max(0, $total - $person),
                'rejections' => $item->changeSets->where('status', 'rejected')->count(),
                'send_backs' => $item->specFeedback->where('kind', 'send_back')->count(),
            ];
        })->all();

        return ['items' => array_values($items), 'open' => $open];
    }

    /** @param  array{items: list<array{id: int, title: string, total: int, waits: array<string, int>, person: int, other: int, rejections: int, send_backs: int}>, open: int}  $report */
    public static function markdown(array $report): string
    {
        $head = ['Item', 'Total', 'Waiting on a person', ...array_map(ucfirst(...), self::GATES), 'Not waiting', 'Rejected', 'Sent back'];
        $lines = ['| '.implode(' | ', $head).' |', '|'.str_repeat(' --- |', count($head))];
        $row = fn (string $label, array $r): string => '| '.implode(' | ', [
            $label, self::duration($r['total']), self::duration($r['person']), ...array_map(fn (string $g) => self::duration($r['waits'][$g]), self::GATES),
            self::duration($r['other']), (string) $r['rejections'], (string) $r['send_backs'],
        ]).' |';

        foreach ($report['items'] as $item) {
            $lines[] = $row("#{$item['id']} ".str_replace('|', '/', mb_strimwidth($item['title'], 0, 40, '…')), $item);
        }

        if ($report['items'] !== []) {
            $items = $report['items'];
            $median = fn (callable $pick): int => self::median(array_map($pick, $items));
            $waits = [];
            foreach (self::GATES as $gate) {
                $waits[$gate] = $median(fn (array $i): int => $i['waits'][$gate]);
            }
            $lines[] = $row('**Median**', [
                'total' => $median(fn (array $i): int => $i['total']), 'person' => $median(fn (array $i): int => $i['person']),
                'other' => $median(fn (array $i): int => $i['other']), 'waits' => $waits,
                'rejections' => $median(fn (array $i): int => $i['rejections']), 'send_backs' => $median(fn (array $i): int => $i['send_backs']),
            ]);
        } else {
            $lines[] = '';
            $lines[] = 'No work item was accepted in this period.';
        }

        $lines[] = '';
        $lines[] = "{$report['open']} other work item(s) made in this period are not accepted yet, and are not counted.";

        return implode("\n", $lines)."\n";
    }

    /** Seconds from one moment to a later one. Missing or out of order counts as no wait. */
    private static function span(?CarbonInterface $start, ?CarbonInterface $end): int
    {
        return $start && $end ? max(0, (int) $start->diffInSeconds($end, false)) : 0;
    }

    /** @param  list<int>  $values */
    private static function median(array $values): int
    {
        sort($values);
        $n = count($values);

        return $n === 0 ? 0 : (int) round($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds === 0 => '-',
            $seconds < 3600 => max(1, intdiv($seconds, 60)).'m',
            $seconds < 86400 => intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m',
            default => intdiv($seconds, 86400).'d '.intdiv($seconds % 86400, 3600).'h',
        };
    }
}
