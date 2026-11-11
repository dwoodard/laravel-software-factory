<?php

namespace App\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * A capability an agent can be given. Tools are platform code that is registered, versioned and approved.
 * They receive a ToolContext and must only touch what it reaches.
 *
 * Tools that act on things take a list as well as one: `id` or `ids`, `title` or `items`, `path` or `paths`. A tool
 * that changes things does all of a batch or none of it, and asks for approvals before it starts. A tool that only
 * reads returns what it can and reports each failure on its own. A batch is capped (see each tool's rules), and a
 * read batch shares one size budget so it cannot flood a small context window.
 */
interface FactoryTool
{
    /** Stable name the model calls and the registry stores. */
    public static function name(): string;

    public function version(): string;

    /** The heading the Settings Tools tab lists this tool under. */
    public function group(): string;

    public function description(): string;

    /** True when the tool never changes anything. */
    public function readOnly(): bool;

    /**
     * Arguments the model may pass, in the SDK's schema format.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array;

    /**
     * Laravel validation rules for the arguments.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $input  already validated
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array;
}
