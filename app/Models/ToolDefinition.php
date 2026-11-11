<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ToolDefinition extends Model
{
    protected $table = 'tsf_tools';

    protected $guarded = ['id'];

    
}
