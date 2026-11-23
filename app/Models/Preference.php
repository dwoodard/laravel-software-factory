<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A short note on how the people of a factory like things done. Every agent of the factory is told it. */
final class Preference extends Model
{
    protected $table = 'factory_preferences';

    protected $guarded = ['id'];

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }
}
