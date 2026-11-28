<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One message in a team conversation, from an agent or a person. */
final class RoomMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'factory_room_messages';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['to' => 'array', 'images' => 'array'];
    }

    /**
     * Handles of the members this message asks to respond. Empty when it names nobody.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        return array_values(array_map(strval(...), (array) $this->getAttribute('to')));
    }

    /**
     * Paths of the pictures attached to this message, on the private disk.
     *
     * @return list<string>
     */
    public function pictures(): array
    {
        return array_values(array_map(strval(...), (array) $this->getAttribute('images')));
    }

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
