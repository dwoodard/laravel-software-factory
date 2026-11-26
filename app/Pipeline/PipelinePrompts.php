<?php

namespace App\Pipeline;

use App\Models\Criterion;
use App\Models\Decision;
use App\Models\WorkflowRun;
use App\Models\WorkItem;

/**
 * Every agent step's prompt, built from the same parts: the spec, the plan when there is one, what failed in the last
 * round, and the step's own instructions from resources/prompts/pipeline. The conversation history is never passed
 * between steps, so each step starts small and sees only what it needs.
 */
final class PipelinePrompts
{
    /** @param  array{failures?: list<array{text: string, detail: ?string}>, must_fix?: list<string>}  $last */
    public static function for(string $step, WorkflowRun $run, ?string $plan = null, array $last = []): string
    {
        $parts = [self::spec($run->workItem)];
        $answers = Decision::query()->where('workflow_run_id', $run->id)->where('status', 'answered')->orderBy('id')->get();
        $answers->isNotEmpty() && $parts[] = "## Answers from the person\n\n".$answers->map(fn (Decision $d) => "- Q: {$d->question}\n  A: {$d->answer}")->implode("\n");
        $plan !== null && $step !== 'plan' && $parts[] = "## The plan\n\n".trim($plan);

        if ($failures = $last['failures'] ?? []) {
            $parts[] = "## What failed in the last round\n\nThese criteria did not pass. Fix the cause, not the check.\n\n".implode("\n\n", array_map(
                fn (array $f) => "- {$f['text']}".($f['detail'] ? "\n```\n".trim($f['detail'])."\n```" : ''), $failures));
        }
        if ($mustFix = $last['must_fix'] ?? []) {
            $parts[] = "## What the reviewer said must be fixed\n\n".implode("\n", array_map(fn (string $m) => "- {$m}", $mustFix));
        }

        $parts[] = trim((string) file_get_contents(resource_path("prompts/pipeline/{$step}.md")));

        return implode("\n\n", $parts);
    }

    public static function spec(WorkItem $item): string
    {
        $lines = ["## The work item\n\n#{$item->id} {$item->title}"];
        $item->description && $item->description !== $item->title && $lines[] = trim($item->description);
        $lines[] = "Goal: {$item->goal}";
        foreach (['in' => 'In scope', 'out' => 'Out of scope'] as $key => $label) {
            $list = (array) ($item->scope[$key] ?? []);
            $list && $lines[] = "{$label}: ".implode('; ', $list);
        }
        $lines[] = "Acceptance criteria:\n".$item->criteria()->get()->map(fn (Criterion $c) => "{$c->position}. {$c->text} [".match ($c->kind) {
            'check' => 'check: '.$c->check_name.($c->check_arg ? " {$c->check_arg}" : ''),
            'evidence' => 'evidence: '.implode(', ', (array) $c->files),
            default => 'review',
        }.']')->implode("\n");

        return implode("\n\n", $lines);
    }
}
