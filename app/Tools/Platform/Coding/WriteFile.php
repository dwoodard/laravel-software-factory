<?php

namespace App\Tools\Platform\Coding;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Writes a whole file in the factory's working copy. */
final class WriteFile implements FactoryTool
{
    public static function name(): string
    {
        return 'write_file';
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
        return 'Create a file, or replace all of an existing one, in this factory\'s working copy of the project. The working copy is this factory\'s own: the project itself is not changed until a person takes the work. Give the path and the complete content. To change part of a file use edit_file. After writing, read_file, list_files and search_files show the working copy.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file, relative to the project, such as "app/Models/Order.php".')->required(),
            'content' => $schema->string()->description('The complete content of the file.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['path' => ['required', 'string', 'max:500'], 'content' => ['present', 'string', 'max:200000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::for($context->factory)->codeWrite(Actor::agent($context->agent), (string) $input['path'], (string) ($input['content'] ?? ''));
    }
}
