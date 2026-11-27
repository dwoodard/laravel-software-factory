<?php

namespace App\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** Presents a FactoryTool to the AI SDK. Every call goes through the ToolExecutor. */
final class AgentToolAdapter implements Tool
{
    public function __construct(private FactoryTool $tool, private ToolContext $context, private ToolExecutor $executor) {}

    public function name(): string
    {
        return ToolRegistry::nameOf($this->tool);
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    public function handle(Request $request): string
    {
        return (string) json_encode($this->executor->execute($this->tool, $this->context, $request->all()));
    }
}
