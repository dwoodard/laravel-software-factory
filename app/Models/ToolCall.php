<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One execution of a tool by an agent. Kept as the permanent record of what the agent did.
 *
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $output
 */
final class ToolCall extends Model
{
    /**
     * A CLI agent's own reads (Claude's Read, Grep and Glob), put on the record as they happen. They are evidence of what it
     * looked at, never factory tool calls, so no budget or limit counts them.
     */
    public const CLI_READS = ['cli_read', 'cli_grep', 'cli_glob'];

    public const UPDATED_AT = null;

    protected $table = 'factory_tool_calls';

    protected $guarded = ['id'];

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    protected function casts(): array
    {
        return ['input' => 'array', 'output' => 'array'];
    }
}
