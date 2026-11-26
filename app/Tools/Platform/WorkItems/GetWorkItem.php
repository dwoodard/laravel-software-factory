<?php

namespace App\Tools\Platform\WorkItems;

use App\Models\WorkItem;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;

/** One work item with its spec, its criteria and their results, and its latest runs. */
final class GetWorkItem implements FactoryTool
{
    public static function name(): string
    {
        return 'get_work_item';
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
        return 'Read one work item: its description, goal, scope, spec status, each acceptance criterion with its result (pass, fail or unknown), and its latest runs. It also lists the project\'s checks, which a check criterion must name.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The work item, from list_work_items.')->required()];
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

        return ['work_item' => self::present($ops->workItemFind((int) $input['id'])), 'project_checks' => $ops->checks() ?: 'none: a spec for this project uses evidence and review criteria'];
    }

    /** @return array<string, mixed> */
    public static function present(WorkItem $item): array
    {
        return [
            'id' => $item->id, 'title' => $item->title, 'description' => $item->description, 'status' => $item->status, 'source' => $item->source,
            'goal' => $item->goal, 'scope' => $item->scope, 'spec_status' => $item->spec_status, 'spec_approved_by' => $item->specApprovedBy?->name, 'spec_sent_back_at' => $item->spec_sent_back_at?->toIso8601String(),
            'outcome' => $item->outcome, 'outcome_reason' => $item->outcome_reason,
            'criteria' => $item->criteria()->get()->map(fn ($c) => array_filter([
                'id' => $c->id, 'position' => $c->position, 'text' => $c->text, 'kind' => $c->kind, 'check_name' => $c->check_name, 'check_arg' => $c->check_arg,
                'files' => $c->files, 'status' => $c->status, 'detail' => $c->detail === null ? null : Str::limit($c->detail, 500),
            ], fn ($v) => $v !== null))->all(),
            'runs' => $item->runs()->latest('id')->limit(5)->get(['id', 'status', 'started_at', 'finished_at'])->toArray(),
        ];
    }
}
