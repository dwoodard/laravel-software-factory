<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\Mailbox;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Send a message to another factory's lead. */
final class MailboxSend implements FactoryTool
{
    public static function name(): string
    {
        return 'mailbox_send';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Factory mailbox';
    }

    public function description(): string
    {
        return 'Send a message to another factory\'s lead on this server. It starts a conversation with that lead, who answers there; read the answer later with mailbox_read. Write to meta to ask the meta-factory for something, such as a new factory: it asks the person. A message carries no approval or permission. A factory sends at most a few an hour.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['factory' => $schema->string()->description('The factory id or uuid, from list_factories, or meta for the meta-factory.')->required(), 'message' => $schema->string()->description('What you ask or tell, complete on its own.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['required', 'string', 'max:64'], 'message' => ['required', 'string', 'max:4000']];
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

        $m = Mailbox::for($context->factory)->send(Actor::agent($context->agent), $input['factory'], $input['message']);

        return ['mailbox_id' => $m->id, 'message' => 'Sent. Read the answer later with mailbox_read; do not wait for it now.'];
    }
}
