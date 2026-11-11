<?php

namespace App\Tools\Platform\WorkItems;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

final class ListWorkItems implements FactoryTool
{
    private const STATUSES = ['pending', 'running', 'completed', 'failed'];

    public static function name(): string
    {
        return 'list_work_items';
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
        return "List this factory's work items with their status, newest first.";
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['status' => $schema->string()->enum(self::STATUSES)->description('Only items with this status. Leave out to list every item.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['status' => ['sometimes', 'nullable', Rule::in(self::STATUSES)]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $items = $context->factory->workItems()->when($input['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id')->limit(50)->get(['id', 'title', 'status']);

        return ['work_items' => $items->map(fn ($i) => ['id' => $i->id, 'title' => $i->title, 'status' => $i->status])->all()];
    }
}
