<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead hires an owner agent for a running factory. A person approves it. */
final class HireFactoryOwner implements FactoryTool
{
    public static function name(): string
    {
        return 'hire_factory_owner';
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
        return 'Hire an owner for a running factory: a new member of this team whose one job is that factory\'s configuration and change log. A person approves every hire. A factory has one owner. Only the lead hires.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['factory' => $schema->string()->description('The factory id or uuid, from list_factories.')->required(), 'reason' => $schema->string()->description('Why it needs an owner now.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['required', 'string', 'max:64'], 'reason' => ['nullable', 'string', 'max:500']];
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
        $owner = $meta->ownerHire(Actor::agent($context->agent), $meta->factoryFind($input['factory']), $input['reason'] ?? null);

        return ['owner' => $owner->handle, 'name' => $owner->name, 'message' => "Hired. Tell {$owner->handle} with team_send what to look at first."];
    }
}
