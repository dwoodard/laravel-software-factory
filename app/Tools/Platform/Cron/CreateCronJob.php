<?php

namespace App\Tools\Platform\Cron;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Schedules a prompt to run on a cron expression. Rate limited per agent. */
final class CreateCronJob implements FactoryTool
{
    public static function name(): string
    {
        return 'create_cron_job';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Scheduled jobs';
    }

    public function description(): string
    {
        return 'Schedule a prompt to run on a cron expression. You may create only a few scheduled jobs per hour.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short name for the job.')->required(),
            'schedule' => $schema->string()->description('A cron expression such as "*/15 * * * *".')->required(),
            'prompt' => $schema->string()->description('What to do each time the job runs.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'schedule' => ['required', 'string', 'max:100'], 'prompt' => ['required', 'string', 'max:8000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $job = FactoryOperations::for($context->factory)->cronCreate(Actor::agent($context->agent), $input);

        return ['id' => $job->id, 'name' => $job->name, 'schedule' => $job->schedule];
    }
}
