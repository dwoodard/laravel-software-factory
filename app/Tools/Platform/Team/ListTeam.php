<?php

namespace App\Tools\Platform\Team;

use App\Models\Agent;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ListTeam implements FactoryTool
{
    public static function name(): string
    {
        return 'list_team';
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
        return "List this factory's team: the lead and each member, with the handle to address it by, its lane, its model, the tools it has, whether it is answering now, and the status it last set for itself. Set prompts to also read each one's own prompt, before you change one with update_team_member.";
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['prompts' => $schema->boolean()->description("Also return each agent's own prompt (its instructions), to read before changing one.")];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['prompts' => ['sometimes', 'boolean']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $busy = $context->factory->conversations()->where('turn_status', 'thinking')->pluck('agent_id')->all();

        return ['team' => FactoryOperations::for($context->factory)->team()->map(fn (Agent $a) => [
            'handle' => $a->handle, 'name' => $a->name, 'role' => $a->role, 'lane' => $a->lane,
            'model' => $a->model ?: config('factory.default_model'), 'status' => in_array($a->id, $busy, true) ? 'working' : 'idle',
            // What the agent last said about where it stands, in its own words. It may be older than the line above.
            'says' => $a->status(),
            'tools' => $a->tools()->wherePivot('enabled', true)->orderBy('name')->pluck('name')->all(),
            'you' => $a->id === $context->agent->id,
        ] + (($input['prompts'] ?? false) ? ['instructions' => (string) $a->instructions] : []))->all()];
    }
}
