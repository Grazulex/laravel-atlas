<?php

declare(strict_types=1);

namespace Tests\Fixtures\Broadcasting\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class MessagePosted implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(public int $roomId, public int $recipientId) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PresenceChannel("chat.{$this->roomId}"),
            new PrivateChannel($this->recipientChannel()),
        ];
    }

    protected function recipientChannel(): string
    {
        return 'App.Models.User.' . $this->recipientId;
    }
}
