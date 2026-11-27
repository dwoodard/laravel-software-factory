<?php

namespace App\Tools\Platform\Meta;

use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The template-change jobs, with the step each is on and what comes next. */
final class ListTemplateChanges implements FactoryTool
{
    public static function name(): string
    {
        return 'list_template_changes';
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
        return 'List template changes, newest first: each with its blueprint, tools, the step it is on (draft, build, review, land, activate), its work item in the builder and what has to happen next.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['blueprint' => $schema->string()->description('Only this blueprint. Leave out for all.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['blueprint' => ['nullable', 'string', 'max:64']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return ['template_changes' => TemplateChanges::for($context->factory)->list($input['blueprint'] ?? null)];
    }
}
