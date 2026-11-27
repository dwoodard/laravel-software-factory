<?php

namespace App\Tools\Platform\Meta;

use App\FactoryJobs\JobCatalog;
use App\Operations\Actor;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An agent runs one of its own code-only jobs now, such as graduation-check or templates-scan. */
final class RunJob implements FactoryTool
{
    public static function name(): string
    {
        return 'run_job';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Meta factory';
    }

    public function description(): string
    {
        return 'Run one of your own jobs that is code only, such as graduation-check or templates-scan. It writes its report page and returns what it found. A job that takes inputs runs through its own tool instead (spin_up_factory, request_capability, propose_backport).';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['job' => $schema->string()->description('The job key, such as graduation-check.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['job' => ['required', 'string', 'max:64']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot do this. Report what you need in your result.');
        }

        return JobCatalog::run($context->factory, $context->agent, $input['job'], Actor::agent($context->agent));
    }
}
