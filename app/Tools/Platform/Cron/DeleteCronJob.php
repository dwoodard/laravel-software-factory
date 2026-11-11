<?php

namespace App\Tools\Platform\Cron;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Deletes scheduled jobs, one or many at once. */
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
        return 'Delete scheduled jobs. Give id for one, or ids (up to 50) for several in one call. If any id does not exist, nothing is deleted.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('One scheduled job to delete.'),
            'ids' => $schema->array()->items($schema->integer())->description('Several scheduled jobs to delete together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => ['required_without:ids', 'nullable', 'integer'],
            'ids' => ['required_without:id', 'nullable', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer'],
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

        $ids = array_values(array_unique(array_map('intval', $input['ids'] ?? [$input['id']])));
        DB::transaction(function () use ($ops, $actor, $ids) {
            foreach ($ids as $id) {
                $ops->cronDelete($actor, $ops->cronFind($id));
            }
        });

        return ['deleted' => count($ids)];
    }
}
