<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\ApprovalWaiting;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper retires a factory that is no longer needed. A person approves it, and only a person restores it. */
final class RetireFactory implements FactoryTool
{
    public static function name(): string
    {
        return 'retire_factory';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Meta factory';
    }

    public function description(): string
    {
        return 'Retire a factory this meta-factory reaches when its problem is done or it is no longer used: it starts no more work and its scheduled jobs are switched off. Nothing is deleted, and a person can restore it. The first call asks the person a Decision for you and stops; when they say yes, call it again. Say why in reason.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'factory' => $schema->string()->description('The factory id or uuid, from list_factories.')->required(),
            'reason' => $schema->string()->description('Why it is no longer needed, in one line a person can check.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['required', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:500']];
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
        $meta = MetaFactory::for($context->factory);
        $factory = $meta->factoryFind($input['factory']);
        try {
            $meta->retireFactory(Actor::agent($context->agent), $factory, $input['reason'], $context->conversation);
        } catch (ApprovalWaiting $e) {
            return ['status' => 'waiting', 'decision_id' => $e->decisionId, 'message' => $e->getMessage().' End your turn now.'];
        }

        return ['retired' => $factory->name, 'message' => 'Retired. A person restores it from its page if it is needed again.'];
    }
}
