<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Mailbox;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Messages this factory sent and received. */
final class MailboxList implements FactoryTool
{
    public static function name(): string
    {
        return 'mailbox_list';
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
        return 'List the mailbox messages this factory sent to other factories and received from them, newest first.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return ['messages' => Mailbox::for($context->factory)->list()];
    }
}
