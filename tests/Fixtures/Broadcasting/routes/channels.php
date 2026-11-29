<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Tests\Fixtures\Broadcasting\Channels\ChatChannel;

Broadcast::channel('orders.{order}', fn (object $user, int $order): bool => true);

Broadcast::channel('chat.{room}', ChatChannel::class);
