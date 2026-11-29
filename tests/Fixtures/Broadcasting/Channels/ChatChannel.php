<?php

declare(strict_types=1);

namespace Tests\Fixtures\Broadcasting\Channels;

class ChatChannel
{
    /**
     * @return array<string, int>|false
     */
    public function join(object $user, int $room): array|false
    {
        return ['room' => $room];
    }
}
