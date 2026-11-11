<?php

namespace App\Tools\Platform\WorkItems;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Creates a work item in the agent's own factory. It does not run it. A person or a schedule starts runs. */
final class CreateWorkItem implements FactoryTool
{
    public static function name(): string
    {
        return 'create_work_item';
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
        return 'Create a work item for this factory from what has been discussed. It is not started automatically.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('A short title.')->required(),
            'description' => $schema->string()->description('What needs to be done and any context.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['title' => ['required', 'string', 'max:255'], 'description' => ['sometimes', 'nullable', 'string', 'max:20000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $item = FactoryOperations::for($context->factory)->workItemCreate(Actor::agent($context->agent), [
            'title' => $input['title'],
            'description' => $input['description'] ?? null,
            'conversation_id' => $context->conversation?->id,
        ]);

        return ['work_item' => ['id' => $item->id, 'title' => $item->title, 'status' => $item->status]];
    }
}
