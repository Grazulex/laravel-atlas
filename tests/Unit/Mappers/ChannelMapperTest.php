<?php

declare(strict_types=1);

use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use LaravelAtlas\AtlasManager;
use LaravelAtlas\Exporters\AtlasExportManager;
use LaravelAtlas\Facades\Atlas;
use LaravelAtlas\Mappers\ChannelMapper;
use Tests\Fixtures\Broadcasting\Channels\ChatChannel;
use Tests\Fixtures\Broadcasting\Events\AnnouncementPublished;
use Tests\Fixtures\Broadcasting\Events\MessagePosted;
use Tests\Fixtures\Broadcasting\Events\OrderArchived;
use Tests\Fixtures\Broadcasting\Events\OrderStatusUpdated;

function broadcastingFixture(string $path = ''): string
{
    return __DIR__ . '/../../Fixtures/Broadcasting' . ($path !== '' ? '/' . $path : '');
}

function fixtureBroadcaster(): NullBroadcaster
{
    $broadcaster = new NullBroadcaster;
    $broadcaster->channel('orders.{order}', fn (object $user, int $order): bool => true);
    $broadcaster->channel('chat.{room}', ChatChannel::class, ['guards' => ['web', 'admin']]);
    $broadcaster->channel('App.Models.Admin.{id}', fn (object $user, int $id): bool => true, ['guards' => 'admin']);

    return $broadcaster;
}

/**
 * @param  array<string, mixed>  $options
 *
 * @return array<string, mixed>
 */
function scanFixtureChannels(?NullBroadcaster $broadcaster = null, array $options = [], ?string $channelsFile = null): array
{
    return (new ChannelMapper($broadcaster ?? fixtureBroadcaster(), channelsFile: $channelsFile ?? broadcastingFixture('missing.php')))
        ->scan($options + ['paths' => [broadcastingFixture('Events')]]);
}

/**
 * @param  array<string, mixed>  $result
 *
 * @return array<string, mixed>
 */
function findChannel(array $result, string $name): array
{
    foreach ($result['data'] as $channel) {
        if ($channel['name'] === $name) {
            return $channel;
        }
    }

    throw new RuntimeException("Channel [{$name}] not found");
}

describe('ChannelMapper', function (): void {
    test('it has correct type', function (): void {
        expect((new ChannelMapper)->type())->toBe('channels');
    });

    test('it is registered on the atlas manager', function (): void {
        expect((new AtlasManager)->registry()->get('channels'))->toBeInstanceOf(ChannelMapper::class);
    });

    test('it returns an empty map when no channel is registered', function (): void {
        $result = (new ChannelMapper(new NullBroadcaster, channelsFile: broadcastingFixture('missing.php')))
            ->scan(['paths' => [broadcastingFixture('missing')]]);

        expect($result)->toBe(['type' => 'channels', 'count' => 0, 'data' => [], 'unresolved' => []]);
    });

    test('it maps the registered channels', function (): void {
        $result = scanFixtureChannels();
        $orders = findChannel($result, 'orders.{order}');

        expect($orders)->toMatchArray([
            'registered' => true,
            'parameters' => ['order'],
            'handler' => 'Closure',
            'guards' => [],
            'source' => 'broadcaster',
            'file' => __FILE__,
        ])
            ->and($orders['line'])->toBeInt()
            ->and(findChannel($result, 'App.Models.Admin.{id}'))->toMatchArray([
                'parameters' => ['id'],
                'guards' => ['admin'],
                'types' => [],
                'events' => [],
            ]);
    });

    test('it describes channel classes and their guards', function (): void {
        $chat = findChannel(scanFixtureChannels(), 'chat.{room}');

        expect($chat)->toMatchArray([
            'handler' => ChatChannel::class,
            'guards' => ['web', 'admin'],
            'file' => (new ReflectionClass(ChatChannel::class))->getFileName(),
            'line' => (new ReflectionMethod(ChatChannel::class, 'join'))->getStartLine(),
        ]);
    });

    test('it links concatenated channel names to their pattern', function (): void {
        $orders = findChannel(scanFixtureChannels(), 'orders.{order}');

        expect($orders['types'])->toBe(['private'])
            ->and($orders['events'])->toBe([[
                'class' => OrderStatusUpdated::class,
                'name' => 'OrderStatusUpdated',
                'type' => 'private',
                'expression' => "'orders.' . \$this->orderId",
            ]]);
    });

    test('it links interpolated channel names to their pattern', function (): void {
        $chat = findChannel(scanFixtureChannels(), 'chat.{room}');

        expect($chat['types'])->toBe(['presence'])
            ->and($chat['events'])->toHaveCount(1)
            ->and($chat['events'][0])->toMatchArray([
                'class' => MessagePosted::class,
                'type' => 'presence',
                'expression' => '"chat.{$this->roomId}"',
            ]);
    });

    test('it reports channels events broadcast on without registration', function (): void {
        $result = scanFixtureChannels();
        $announcements = findChannel($result, 'announcements');

        expect($result['count'])->toBe(4)
            ->and($announcements)->toMatchArray([
                'registered' => false,
                'parameters' => [],
                'types' => ['public'],
                'handler' => null,
                'source' => 'event',
                'file' => null,
                'line' => null,
            ])
            ->and($announcements['events'][0]['class'])->toBe(AnnouncementPublished::class);
    });

    test('it reports channel names it cannot resolve', function (): void {
        expect(scanFixtureChannels()['unresolved'])->toBe([[
            'class' => MessagePosted::class,
            'name' => 'MessagePosted',
            'type' => 'private',
            'expression' => '$this->recipientChannel()',
        ]]);
    });

    test('it ignores events that are not broadcast', function (): void {
        $classes = [];

        foreach (scanFixtureChannels()['data'] as $channel) {
            foreach ($channel['events'] as $event) {
                $classes[] = $event['class'];
            }
        }

        expect($classes)->not->toContain(OrderArchived::class);
    });

    test('include_events drops the linked events', function (): void {
        $result = scanFixtureChannels(options: ['include_events' => false]);

        expect($result)->not->toHaveKey('unresolved')
            ->and(findChannel($result, 'orders.{order}'))->not->toHaveKey('events')
            ->and(findChannel($result, 'orders.{order}')['types'])->toBe(['private']);
    });

    test('it parses the channel routes file when the broadcaster has no channel', function (): void {
        $file = broadcastingFixture('routes/channels.php');
        $result = scanFixtureChannels(new NullBroadcaster, channelsFile: $file);

        expect(findChannel($result, 'orders.{order}'))->toMatchArray([
            'registered' => true,
            'parameters' => ['order'],
            'handler' => 'Closure',
            'source' => 'file',
            'file' => $file,
            'line' => 8,
            'types' => ['private'],
        ])
            ->and(findChannel($result, 'chat.{room}'))->toMatchArray([
                'handler' => ChatChannel::class,
                'source' => 'file',
                'line' => 10,
                'types' => ['presence'],
            ]);
    });

    test('it reads the channels registered with the Broadcast facade', function (): void {
        config()->set('broadcasting.connections.atlas', ['driver' => 'null']);
        config()->set('broadcasting.default', 'atlas');

        Broadcast::channel('orders.{order}', fn (object $user, int $order): bool => true);

        $result = Atlas::scan('channels', ['paths' => [broadcastingFixture('Events')]]);
        $orders = findChannel($result, 'orders.{order}');

        expect($result['type'])->toBe('channels')
            ->and($orders['source'])->toBe('broadcaster')
            ->and($orders['events'][0]['class'])->toBe(OrderStatusUpdated::class);
    });

    test('channels are part of the full export', function (): void {
        config()->set('broadcasting.connections.atlas', ['driver' => 'null']);
        config()->set('broadcasting.default', 'atlas');

        Broadcast::channel('orders.{order}', fn (object $user, int $order): bool => true);

        $markdown = AtlasExportManager::exportAll('markdown');

        expect($markdown)->toContain('## Channels')
            ->and($markdown)->toContain('### orders.{order}');
    });
});
