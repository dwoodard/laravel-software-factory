<?php

namespace App\Services;

use App\Events\FactoryUpdated;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\User;
use Illuminate\Support\Str;

/** The factory's activity log. Recording an event also tells open clients to refresh. */
class Activity
{
    /** @param  array<string, mixed>  $payload */
    public static function record(FactoryInstance $factory, string $kind, string $summary, ?User $user = null, ?string $subject = null, array $payload = [], ?string $actor = null): FactoryEvent
    {
        $event = $factory->events()->create([
            'user_id' => $user?->id,
            'actor' => $actor ?? ($user ? $user->name : 'system'),
            'kind' => $kind,
            'subject' => $subject,
            // The column holds 255 characters. A long summary (a file path, a page title) is cut, not refused: MySQL would fail the action.
            'summary' => Str::limit($summary, 254, '…'),
            'payload' => $payload ?: null,
        ]);

        try {
            FactoryUpdated::dispatch($factory->uuid, $kind, $event->id);
        } catch (\Throwable) {
            // The log is authoritative. A broadcast failure must never fail the action.
        }

        return $event;
    }
}
