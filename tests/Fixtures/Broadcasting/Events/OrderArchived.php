<?php

declare(strict_types=1);

namespace Tests\Fixtures\Broadcasting\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Declares broadcastOn() without implementing ShouldBroadcast: never broadcast.
 */
class OrderArchived
{
    use Dispatchable;

    public function __construct(public int $orderId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('orders.' . $this->orderId);
    }
}
