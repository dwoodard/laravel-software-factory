<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Tells open clients that something changed. It carries no data: clients refetch persisted state. */
class FactoryUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $factoryUuid, public string $kind, public int $eventId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("factory.{$this->factoryUuid}");
    }

    public function broadcastAs(): string
    {
        return 'factory.updated';
    }
}
