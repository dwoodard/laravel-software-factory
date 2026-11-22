<?php

namespace App\Tools\Platform\Pages;

use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Support\Evidence;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;

/** Reads the HTML of one page or several. */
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
        return 'Read the HTML of a page. Give id for one, or ids (up to 10) for several in one call. In a list each page is cut to 6000 characters, so read a long page on its own to get all of it.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('One page id from list_pages.'),
            'ids' => $schema->array()->items($schema->integer())->description('Several page ids from list_pages.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => ['required_without:ids', 'nullable', 'integer'],
            'ids' => ['required_without:id', 'nullable', 'array', 'min:1', 'max:10'],
            'ids.*' => ['integer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);

        if (! isset($input['ids'])) {
            $page = $ops->pageFind((int) $input['id'], 'page');

            return ['id' => $page->id, 'title' => $page->title, 'written_by' => $page->updated_by, 'basis' => Evidence::summary($page->evidence), 'html' => (string) $page->html];
        }

        // Several at once: what exists is returned, and what does not is listed, so one bad id does not lose the rest.
        $pages = [];
        $missing = [];
        foreach ($input['ids'] as $id) {
            try {
                $page = $ops->pageFind((int) $id, 'page');
                $html = (string) $page->html;
                $pages[] = ['id' => $page->id, 'title' => $page->title, 'basis' => Evidence::summary($page->evidence), 'html' => Str::limit($html, 6000, ''), 'truncated' => mb_strlen($html) > 6000];
            } catch (OperationException) {
                $missing[] = (int) $id;
            }
        }

        return ['pages' => $pages, 'not_found' => $missing];
    }
}
