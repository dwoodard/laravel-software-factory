<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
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

        // The messages live in the SDK's own tables, which have no link back to this one, so they are removed by hand.
        self::deleting(fn (self $conversation) => self::forgetMessages([$conversation->id]));
    }

    /** @param  list<string>  $ids */
    public static function forgetMessages(array $ids): void
    {
        DB::table(config('ai.conversations.tables.messages', 'agent_conversation_messages'))->whereIn('conversation_id', $ids)->delete();
        DB::table(config('ai.conversations.tables.conversations', 'agent_conversations'))->whereIn('id', $ids)->delete();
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
