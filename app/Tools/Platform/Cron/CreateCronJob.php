<?php

namespace App\Tools\Platform\Cron;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Schedules prompts, one or many at once. Rate limited per agent. */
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
        return 'Factory control';
    }

    public function description(): string
    {
        return 'Schedule prompts to run on a cron expression. Give name, schedule and prompt for one, or jobs (up to 5) for several in one call. All are created or none. You may create only a few scheduled jobs per hour. When you are refused, the error says the time the next one can be created: tell the person that time and do not call this again before it.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short name for the job.'),
            'schedule' => $schema->string()->description('A cron expression such as "*/15 * * * *".'),
            'prompt' => $schema->string()->description('What to do each time the job runs.'),
            'jobs' => $schema->array()->items($schema->object([
                'name' => $schema->string()->description('A short name for the job.')->required(),
                'schedule' => $schema->string()->description('A cron expression such as "*/15 * * * *".')->required(),
                'prompt' => $schema->string()->description('What to do each time the job runs.')->required(),
            ]))->description('Several jobs to create together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required_without:jobs', 'nullable', 'string', 'max:255'],
            'schedule' => ['required_without:jobs', 'nullable', 'string', 'max:100'],
            'prompt' => ['required_without:jobs', 'nullable', 'string', 'max:8000'],
            'jobs' => ['required_without:name', 'nullable', 'array', 'min:1', 'max:5'],
            'jobs.*.name' => ['required', 'string', 'max:255'],
            'jobs.*.schedule' => ['required', 'string', 'max:100'],
            'jobs.*.prompt' => ['required', 'string', 'max:8000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $actor = Actor::agent($context->agent);

        $jobs = $input['jobs'] ?? [['name' => $input['name'], 'schedule' => $input['schedule'], 'prompt' => $input['prompt']]];
        $created = DB::transaction(fn () => array_map(fn (array $job) => $ops->cronCreate($actor, $job), $jobs));
        $shown = fn ($job) => ['id' => $job->id, 'name' => $job->name, 'schedule' => $job->schedule];

        return isset($input['jobs']) ? ['jobs' => array_map($shown, $created)] : $shown($created[0]);
    }
}
