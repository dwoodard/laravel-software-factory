<?php

namespace App\Models;

use Database\Factories\ToolDefinitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class ToolDefinition extends Model
{
    /** @use HasFactory<ToolDefinitionFactory> */
    use HasFactory;

    protected $table = 'factory_tools';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'contract' => 'array',
            'approved' => 'boolean',
        ];
    }
}
