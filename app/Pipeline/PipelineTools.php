<?php

namespace App\Pipeline;

use App\Models\StepRun;

/**
 * Which tools an agent may use inside a pipeline step. A step that names a duty narrows the agent's own enabled tools to
 * that duty's list in config('factory.pipeline.tools'). bash is never among them: an unattended step runs commands only
 * as the checks a project owner set. Outside a pipeline step nothing is narrowed.
 */
final class PipelineTools
{
    public static function duty(?StepRun $step): ?string
    {
        $duty = $step ? data_get($step->input, 'duty') : null;

        return is_string($duty) && $duty !== '' ? $duty : null;
    }

    public static function allows(string $tool, ?StepRun $step): bool
    {
        $duty = self::duty($step);
        if ($duty === null) {
            return true;
        }

        return $tool !== 'bash' && in_array($tool, (array) config("factory.pipeline.tools.{$duty}", []), true);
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
