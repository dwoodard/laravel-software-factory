<?php

namespace App\Tools\Platform\Settings;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/** Changes the agent's own settings. Having this tool enabled is the permission to do so. */
final class UpdateSettings implements FactoryTool
{
    public static function name(): string
    {
        return 'update_settings';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Factory control';
    }

    public function description(): string
    {
        return 'Change your own settings: name, instructions (your prompt), provider, model, reasoning, runtime (laravel-ai, codex-cli or claude-cli), context window, the compact and force thresholds and the context bar. Send only what should change. Changes apply from your next request. Changing the runtime needs a person to approve it first. Codex and Claude run read-only without your tools, so once you are on one you cannot call this tool again and only a person can switch you back.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'reasoning' => $schema->string()->enum(['low', 'medium', 'high'])->description('How much to think.'),
            'compact_at_pct' => $schema->integer()->description('Compact the context at this percent full (10 to 95).'),
            'force_at_pct' => $schema->integer()->description('Force compaction at this percent full (20 to 99). Must be above compact_at_pct.'),
            'context_bar' => $schema->string()->enum(['inline', 'full', 'hidden'])->description('Where the context bar sits.'),
            'chat_lines' => $schema->integer()->description('How many lines of each message your chat shows before "Show all" (0 to 200). 0 shows everything.'),
            'name' => $schema->string()->description('Your name.'),
            'instructions' => $schema->string()->description('Your prompt.'),
            'provider' => $schema->string()->description('The model provider.'),
            'model' => $schema->string()->description('The model.'),
            'runtime' => $schema->string()->enum(['laravel-ai', 'codex-cli', 'claude-cli'])->description('How you run. Needs a person to approve a change.'),
            'context_window' => $schema->integer()->description('The context window in tokens.'),
            'reason' => $schema->string()->description('Why, in one line a person can check. Needed when you change your prompt, provider, model, reasoning or runtime: those go in the factory\'s change log.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reasoning' => ['sometimes', 'nullable', Rule::in(['low', 'medium', 'high'])],
            'compact_at_pct' => ['sometimes', 'integer', 'min:10', 'max:95'],
            'force_at_pct' => ['sometimes', 'integer', 'min:20', 'max:99'],
            'context_bar' => ['sometimes', Rule::in(['inline', 'full', 'hidden'])],
            'chat_lines' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'name' => ['sometimes', 'string', 'max:255'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:64'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'runtime' => ['sometimes', Rule::in(['laravel-ai', 'codex-cli', 'claude-cli'])],
            'context_window' => ['sometimes', 'integer', 'min:1024', 'max:2000000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $ops->agentSettingsUpdate(Actor::agent($context->agent), $context->agent, $input);

        return ['updated' => array_keys(array_diff_key($input, ['reason' => 1])), 'settings' => $ops->agentSettings($context->agent->refresh())];
    }
}
