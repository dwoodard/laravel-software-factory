<?php

namespace App\Tools\Platform;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Deletes a scheduled job. A person must approve it. */
final class DeleteCronJob implements FactoryTool
{
    public static function name(): string
    {
        return 'delete_cron_job';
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
        return 'Delete a scheduled job. A person must approve each deletion.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The scheduled job to delete.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $ops->cronDelete(Actor::agent($context->agent), $ops->cronFind((int) $input['id']));

        return ['deleted' => true];
    }
}
