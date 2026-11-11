<?php

namespace App\Tools\Platform\Pages;

use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ReadPage implements FactoryTool
{
    public static function name(): string
    {
        return 'read_page';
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
        return 'Read the HTML of one page in this factory.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The page id from list_pages.')->required()];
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
        $page = FactoryOperations::for($context->factory)->pageFind((int) $input['id'], 'page');

        return ['id' => $page->id, 'title' => $page->title, 'html' => (string) $page->html];
    }
}
