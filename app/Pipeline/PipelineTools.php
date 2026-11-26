<?php

namespace App\Pipeline;

use App\Models\StepRun;
use Illuminate\Support\Facades\DB;

/**
 * Which tools an agent may use inside a run's step. A step that names a duty narrows the agent's own enabled tools to
 * that duty's list in config('factory.pipeline.tools'). bash is never among them: an unattended step runs commands only
 * as the checks a project owner set. A step of any other run may change code only for a work item with an approved spec.
 */
final class PipelineTools
{
    public static function duty(?StepRun $step): ?string
    {
        $duty = $step ? data_get($step->input, 'duty') : null;

        return is_string($duty) && $duty !== '' ? $duty : null;
    }

    /** Tools that change code or run commands. In a run they need a work item whose spec a person approved. */
    public const CODING = ['write_file', 'edit_file', 'bash', 'run_check'];

    public static function allows(string $tool, ?StepRun $step): bool
    {
        $duty = self::duty($step);
        if ($duty === null) {
            // A run with no spec a person approved (a scheduled job, a work item started without one) reads and reports,
            // and never changes code or runs commands. Conversations are not runs and keep their tools.
            return ! ($step && in_array($tool, self::CODING, true) && self::specStatus($step) !== 'ready');
        }

        return $tool !== 'bash' && in_array($tool, (array) config("factory.pipeline.tools.{$duty}", []), true);
    }

    /** Read fresh on every call: a spec approved or reopened while a run goes is what counts. */
    private static function specStatus(StepRun $step): ?string
    {
        $status = DB::table('factory_workflow_runs')->join('factory_work_items', 'factory_work_items.id', '=', 'factory_workflow_runs.work_item_id')
            ->where('factory_workflow_runs.id', $step->workflow_run_id)->value('factory_work_items.spec_status');

        return is_string($status) ? $status : null;
    }

    /**
     * @template T
     *
     * @param  array<string, T>  $tools  keyed by name
     * @return array<string, T>
     */
    public static function narrow(array $tools, ?StepRun $step): array
    {
        return self::duty($step) === null ? $tools : array_filter($tools, fn (string $name) => self::allows($name, $step), ARRAY_FILTER_USE_KEY);
    }
}
