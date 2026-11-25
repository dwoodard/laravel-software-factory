<?php

namespace App\Tools\Platform\WorkItems;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Writes a work item's spec: goal, scope and acceptance criteria. It lands as a draft that a person approves. */
final class DraftSpec implements FactoryTool
{
    public static function name(): string
    {
        return 'draft_spec';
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
        return 'Write the spec of a work item: the goal in one or two sentences, the scope (what it may and may not touch), and 1 to 10 acceptance criteria. It replaces any earlier spec and is a draft until a person approves it; only an approved spec can run. Prefer check criteria, which name a check from list_checks; when the project has checks at least one criterion must be a check. Use evidence for files the work must read or change, and review only for what a check cannot decide.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'work_item_id' => $schema->integer()->description('The work item, from list_work_items.')->required(),
            'goal' => $schema->string()->description('The outcome in one or two sentences, in the requester\'s words.')->required(),
            'scope' => $schema->object([
                'in' => $schema->array()->items($schema->string())->description('Files or areas the change may touch.'),
                'out' => $schema->array()->items($schema->string())->description('What it must not touch, such as migrations or auth.'),
            ])->description('What the change may and may not touch.'),
            'criteria' => $schema->array()->items($schema->object([
                'text' => $schema->string()->description('The criterion in plain words, testable by reading it.')->required(),
                'kind' => $schema->string()->enum(['check', 'review', 'evidence'])->description('check: a named project check must pass. evidence: the run must read or change the named files. review: a person or the reviewer judges it.')->required(),
                'check_name' => $schema->string()->description('For kind check: a check from list_checks, such as "test".'),
                'check_arg' => $schema->string()->description('For a check whose command has {arg}: one word, such as a test name.'),
                'files' => $schema->array()->items($schema->string())->description('For kind evidence: paths inside the project.'),
            ]))->description('The acceptance criteria, in order.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'work_item_id' => ['required', 'integer'],
            'goal' => ['required', 'string', 'max:1000'],
            'scope' => ['sometimes', 'nullable', 'array'],
            'scope.in' => ['sometimes', 'array', 'max:30'],
            'scope.in.*' => ['string', 'max:300'],
            'scope.out' => ['sometimes', 'array', 'max:30'],
            'scope.out.*' => ['string', 'max:300'],
            'criteria' => ['required', 'array', 'min:1', 'max:10'],
            'criteria.*.text' => ['required', 'string', 'max:500'],
            'criteria.*.kind' => ['required', 'string', 'in:check,review,evidence'],
            'criteria.*.check_name' => ['sometimes', 'nullable', 'string', 'max:32'],
            'criteria.*.check_arg' => ['sometimes', 'nullable', 'string', 'max:120'],
            'criteria.*.files' => ['sometimes', 'nullable', 'array', 'max:20'],
            'criteria.*.files.*' => ['string', 'max:300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $item = $ops->specDraft(Actor::agent($context->agent), $ops->workItemFind((int) $input['work_item_id']), $input);

        return ['work_item' => GetWorkItem::present($item), 'note' => 'Saved as a draft. A person approves it before the work runs.'];
    }
}
