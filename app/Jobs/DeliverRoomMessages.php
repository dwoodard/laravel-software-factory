<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Models\Room;
use App\Operations\TeamRooms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Gives one member the messages of a team conversation it has not read, which starts its turn. The sender never waits
 * for this. When the member is still answering something else, it tries again later, and by then it takes every
 * message that has arrived in the meantime in one go.
 */
class DeliverRoomMessages implements ShouldQueue
{
    use Queueable;

    public int $tries = 40;

    public int $timeout = 60;

    public function __construct(public int $roomId, public int $agentId) {}

    public function handle(): void
    {
        $room = Room::query()->find($this->roomId);
        $agent = Agent::query()->find($this->agentId);
        if (! $room || ! $agent) {
            return;
        }

        if (TeamRooms::for($room->factoryInstance)->deliver($room, $agent) === 'busy') {
            $this->release(15);
        }
    }
}
