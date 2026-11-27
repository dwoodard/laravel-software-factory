<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Mailbox;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A mailbox message and the answer to it. */
final class MailboxRead implements FactoryTool
{
    public static function name(): string
    {
        return 'mailbox_read';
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
        return "Read one mailbox message and the receiving lead's answer so far (answered, answering or unanswered).";
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The mailbox id, from mailbox_send or mailbox_list.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return Mailbox::for($context->factory)->read((int) $input['id']);
    }
}
