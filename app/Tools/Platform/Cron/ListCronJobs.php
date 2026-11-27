<?php

namespace App\Tools\Platform\Cron;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists this factory's scheduled jobs. */
final class ListCronJobs implements FactoryTool
{
    public static function name(): string
    {
        return 'list_cron_jobs';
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
        return "List this factory's scheduled jobs with their schedule and whether they are enabled.";
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $jobs = $context->factory->cronJobs()->orderBy('id')->limit(50)->get(['id', 'name', 'schedule', 'enabled']);

        return ['cron_jobs' => $jobs->map(fn ($j) => ['id' => $j->id, 'name' => $j->name, 'schedule' => $j->schedule, 'enabled' => $j->enabled])->all()];
    }
}
