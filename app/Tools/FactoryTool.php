<?php

namespace App\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * A capability an agent can be given. Tools are platform code that is registered, versioned and approved.
 * They receive a ToolContext and must only touch what it reaches.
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
