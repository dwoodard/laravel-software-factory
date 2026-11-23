<?php

namespace App\Tools\Platform\Coding;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Replaces exact text in one file of the factory's working copy. */
final class EditFile implements FactoryTool
{
    public static function name(): string
    {
        return 'edit_file';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Coding tools';
    }

    public function description(): string
    {
        return 'Change part of a file in this factory\'s working copy by replacing exact text. Read the file first and copy old_text exactly, with its spaces and line breaks. The text must be in the file once, unless replace_all is set.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file, relative to the project.')->required(),
            'old_text' => $schema->string()->description('The exact text to replace.')->required(),
            'new_text' => $schema->string()->description('The text to put in its place. Empty to remove it.')->required(),
            'replace_all' => $schema->boolean()->description('True to replace every place the text appears.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['path' => ['required', 'string', 'max:500'], 'old_text' => ['required', 'string', 'max:20000'], 'new_text' => ['present', 'string', 'max:20000'], 'replace_all' => ['sometimes', 'nullable', 'boolean']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::for($context->factory)->codeEdit(Actor::agent($context->agent), (string) $input['path'], (string) $input['old_text'], (string) ($input['new_text'] ?? ''), (bool) ($input['replace_all'] ?? false));
    }
}
