<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\ApprovalWaiting;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Start a new factory from a blueprint. A person approves it first. */
final class SpinUpFactory implements FactoryTool
{
    public static function name(): string
    {
        return 'spin_up_factory';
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
        return 'Spin up a new empty factory from the active version of a blueprint (empty for a lead alone): it gets the blueprint\'s team at once and its own working copy, and you get a report: plan, init, install, check. The first call asks the person a Decision for you and stops; when they say yes, call it again with the same arguments. Give a mission when you know the problem it is for; otherwise it starts with the blueprint\'s.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['blueprint' => $schema->string()->description('The blueprint key.')->required(), 'name' => $schema->string()->description('The new factory\'s name. Leave out to name it after its blueprint.'), 'mission' => $schema->string()->description('What the factory is for.'), 'project_id' => $schema->integer()->description('Another project to start it in. Leave out for this one.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['blueprint' => ['required', 'string', 'max:64'], 'name' => ['nullable', 'string', 'max:255'], 'mission' => ['nullable', 'string', 'max:2000'], 'project_id' => ['nullable', 'integer']];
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

        try {
            $f = MetaFactory::for($context->factory)->spinUp(Actor::agent($context->agent), $input['blueprint'], (string) ($input['name'] ?? ''), $input['mission'] ?? null, isset($input['project_id']) ? (int) $input['project_id'] : null, $context->conversation);
        } catch (ApprovalWaiting $e) {
            return ['status' => 'waiting', 'decision_id' => $e->decisionId, 'message' => $e->getMessage().' End your turn now.'];
        }

        return ['factory' => ['id' => $f->id, 'uuid' => $f->uuid, 'name' => $f->name, 'stage' => $f->stage(), 'blueprint' => $f->blueprint(), 'url' => route('factory.show', $f->uuid)],
            'team' => $f->agents()->pluck('name')->all(), 'report' => data_get($f->settings, 'spin_up.steps', []),
            'message' => 'Spun up, empty. Open it for the person with factory_open, and tell them it waits for them to mark it live.'];
    }
}
