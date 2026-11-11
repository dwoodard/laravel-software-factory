<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Agent extends Model
{
    protected $table = 'tsf_agents';

    protected $guarded = ['id'];

    public function factory(): BelongsTo { return $this->belongsTo(FactoryInstance::class, 'factory_id'); }
}
