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
