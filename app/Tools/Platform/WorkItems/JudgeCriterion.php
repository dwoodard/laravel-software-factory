<?php

namespace App\Tools\Platform\WorkItems;

use App\Models\Criterion;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The reviewer's judgment on one review criterion. Check and evidence criteria are graded by running them, not by this. */
final class JudgeCriterion implements FactoryTool
{
    public static function name(): string
    {
        return 'judge_criterion';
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
        return 'Judge one review criterion of a work item as passed or failed, with the reason a person can check. Only review criteria are judged: check and evidence criteria are graded by running them. Read the change first, and judge only what you read.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'criterion_id' => $schema->integer()->description('The criterion, from get_work_item.')->required(),
            'pass' => $schema->boolean()->description('Whether the change meets it.')->required(),
            'reason' => $schema->string()->description('Why, naming what you read.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['criterion_id' => ['required', 'integer'], 'pass' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:2000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $criterion = Criterion::query()->whereKey((int) $input['criterion_id'])
            ->whereHas('workItem', fn ($q) => $q->where('factory_id', $context->factory->id))->first()
            ?? throw new OperationException('not_found', 'No such criterion in this factory. Call get_work_item to see the ids.');
        $criterion = FactoryOperations::for($context->factory)->criterionJudge(Actor::agent($context->agent), $criterion, (bool) $input['pass'], (string) $input['reason']);

        return ['criterion' => ['id' => $criterion->id, 'status' => $criterion->status, 'detail' => $criterion->detail]];
    }
}
