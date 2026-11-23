<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A team conversation: one thread several agents and the project's people post into. Everyone in it reads every
 * message. Who answers is decided by who a message names, and by the factory's conversation prompt.
 */
final class Room extends Model
{
    protected $table = 'factory_rooms';

    protected $guarded = ['id'];

    /** The short name people and agents use for it, such as "C-1". */
    public function ref(): string
    {
        return "C-{$this->number}";
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return HasMany<RoomMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(RoomMember::class);
    }

    /** @return HasMany<RoomMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(RoomMessage::class);
    }
}
