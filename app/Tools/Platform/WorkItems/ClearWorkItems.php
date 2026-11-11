<?php

namespace App\Tools\Platform\WorkItems;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Sets aside all pending work items at once. They stay in the record as dismissed. */
final class ClearWorkItems implements FactoryTool
{
    public static function name(): string
    {
        return 'clear_work_items';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Work items';
    }

    public function description(): string
    {
        return 'Dismiss every pending work item in this factory. Items that are running or completed are left alone. Clearing more than one needs a person to approve first.';
    }

    public function readOnly(): bool
    {
        return false;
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
        return ['dismissed' => FactoryOperations::for($context->factory)->workItemsClear(Actor::agent($context->agent))];
    }
}
