<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One execution of a tool by an agent. Kept as the permanent record of what the agent did. */
final class ToolCall extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'factory_tool_calls';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['input' => 'array', 'output' => 'array'];
    }
}
