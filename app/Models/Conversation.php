<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A factory conversation. The messages live in the Laravel AI SDK tables under the same id.
 */
final class Conversation extends Model implements ProjectScoped
{
    public $incrementing = false;

    protected $table = 'factory_conversations';

    protected $keyType = 'string';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (self $conversation): void {
            $conversation->id ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** The lead's conversation this one was opened from, when it is a handoff to a member. */
    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_conversation_id');
    }

    /** @return HasMany<WorkItem, $this> */
    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class, 'conversation_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
