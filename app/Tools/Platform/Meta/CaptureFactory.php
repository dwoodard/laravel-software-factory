<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Start a new blueprint from a running factory's team as it is now, as a draft. */
final class CaptureFactory implements FactoryTool
{
    public static function name(): string
    {
        return 'capture_factory';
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
        return "Start a new blueprint from a running factory's team as it is now, as draft version 1 under a new key: its mission, its lead's prompt, duty and tools, and each member's name, lane, prompt, tools, duty, runtime and model. "
            .'Use it instead of retyping a team from read_factory. Change the draft afterwards with change_blueprint, such as to make its prompts fit other projects. A person activates it before any factory can start from it.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'factory' => $schema->string()->description('The running factory, by name or id, as list_factories shows it.')->required(),
            'key' => $schema->string()->description('The new key, a short slug such as ruckus-team.')->required(),
            'name' => $schema->string()->description('A name people read.')->required(),
            'description' => $schema->string()->description('One or two sentences on what the team is for.'),
            'reason' => $schema->string()->description('Why, in one line a person can check.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['required', 'string', 'max:255'], 'key' => ['required', 'string', 'max:64'], 'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:1000'], 'reason' => ['required', 'string', 'max:500']];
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
        $ref = (string) $input['factory'];
        $b = $meta->blueprintCapture(Actor::agent($context->agent), $meta->factoryFind(ctype_digit($ref) ? (int) $ref : $ref), $input['key'], $input['name'], $input['description'] ?? null, $input['reason']);

        return ['blueprint' => $b->ref(), 'status' => $b->status, 'members' => array_column($b->body['members'], 'name'), 'message' => 'Drafted. A person activates it in Settings, Blueprints before any factory starts from it.'];
    }
}
