<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An agent takes back its own question or approval request that no longer applies. */
final class TeamWithdraw implements FactoryTool
{
    public static function name(): string
    {
        return 'team_withdraw';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Team';
    }

    public function description(): string
    {
        return 'Withdraw a question you asked the person (question_id, from ask_person) or an approval you asked for (approval_id) once it no longer applies: you found the answer, the work changed, or it was a mistake. Only your own, and only while the person has not decided. Say why in reason. A run waiting on the question goes on.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['question_id' => $schema->integer()->description('The question to withdraw.'), 'approval_id' => $schema->integer()->description('The approval request to withdraw.'), 'reason' => $schema->string()->description('Why it no longer applies.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['question_id' => ['nullable', 'integer'], 'approval_id' => ['nullable', 'integer'], 'reason' => ['required', 'string', 'max:500']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot do this. Report what you need in your result.');
        }

        return FactoryOperations::for($context->factory)->withdraw(Actor::agent($context->agent), isset($input['question_id']) ? (int) $input['question_id'] : null, isset($input['approval_id']) ? (int) $input['approval_id'] : null, $input['reason']);
    }
}
