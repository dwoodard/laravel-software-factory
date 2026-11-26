<?php

namespace App\Tools\Platform\WorkItems;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Creates work items from a conversation, one or many at once. */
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
        return 'Create work items for this factory from what has been discussed. Give title (and description) for one, or items (up to 20) for several in one call. All are created or none. They are not started automatically. For one item you may also give its spec (goal, scope, criteria, as in draft_spec); it is saved as a draft for a person to approve.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('A short title.'),
            'description' => $schema->string()->description('What needs to be done and any context.'),
            'goal' => $schema->string()->description('For one item: its goal, as in draft_spec.'),
            'scope' => $schema->object([
                'in' => $schema->array()->items($schema->string()),
                'out' => $schema->array()->items($schema->string()),
            ])->description('For one item: what it may and may not touch, as in draft_spec.'),
            'criteria' => $schema->array()->items($schema->object([
                'text' => $schema->string()->description('The criterion in plain words, testable by reading it.')->required(),
                'kind' => $schema->string()->enum(['check', 'review', 'evidence'])->description('check: a named project check must pass. evidence: the run must read or change the named files. review: a person or the reviewer judges it.')->required(),
                'check_name' => $schema->string()->description('For kind check: a check from list_checks, such as "test".'),
                'check_arg' => $schema->string()->description('For a check whose command has {arg}: one word, such as a test name.'),
                'files' => $schema->array()->items($schema->string())->description('For kind evidence: paths inside the project.'),
            ]))->description('For one item: its acceptance criteria, as in draft_spec. Needs goal.'),
            'items' => $schema->array()->items($schema->object([
                'title' => $schema->string()->description('A short title.')->required(),
                'description' => $schema->string()->description('What needs to be done and any context.'),
            ]))->description('Several work items to create together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required_without:items', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'items' => ['required_without:title', 'nullable', 'array', 'min:1', 'max:20'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'goal' => ['required_with:criteria', 'prohibits:items', 'nullable', 'string', 'max:1000'],
            'scope' => ['sometimes', 'nullable', 'array'],
            'scope.in' => ['sometimes', 'array', 'max:30'],
            'scope.in.*' => ['string', 'max:300'],
            'scope.out' => ['sometimes', 'array', 'max:30'],
            'scope.out.*' => ['string', 'max:300'],
            'criteria' => ['required_with:goal', 'prohibits:items', 'nullable', 'array', 'min:1', 'max:10'],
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
        $actor = Actor::agent($context->agent);

        $items = $input['items'] ?? [['title' => $input['title'], 'description' => $input['description'] ?? null]];
        // A spec that does not hold refuses the item with it: nothing is created.
        $created = DB::transaction(function () use ($ops, $actor, $items, $input, $context) {
            // Items drafted while a scheduled job runs count as that job's (the nightly triage).
            $fromCron = $context->stepRun?->workflowRun?->workItem?->source === 'cron';
            $created = array_map(fn (array $item) => $ops->workItemCreate($actor, [
                'title' => $item['title'], 'description' => $item['description'] ?? null, 'conversation_id' => $context->conversation?->id, 'source' => $fromCron ? 'cron' : null,
            ]), $items);
            if (isset($input['goal'])) {
                $ops->specDraft($actor, $created[0], $input);
            }

            return $created;
        });
        $shown = fn ($item) => ['id' => $item->id, 'title' => $item->title, 'status' => $item->status] + (isset($input['goal']) ? ['spec_status' => 'draft'] : []);

        return isset($input['items']) ? ['work_items' => array_map($shown, $created)] : ['work_item' => $shown($created[0])];
    }
}
