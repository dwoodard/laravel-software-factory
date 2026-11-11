<?php

namespace App\Tools\Platform\Pages;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ListPages implements FactoryTool
{
    public static function name(): string
    {
        return 'list_pages';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Pages';
    }

    public function description(): string
    {
        return "List the pages and folders in this factory's workspace.";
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
        return ['pages' => $context->factory->pages()->orderBy('title')->get(['id', 'parent_id', 'kind', 'title'])->map(fn ($p) => $p->only(['id', 'parent_id', 'kind', 'title']))->all()];
    }
}
