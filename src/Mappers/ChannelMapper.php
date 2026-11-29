<?php

declare(strict_types=1);

namespace LaravelAtlas\Mappers;

use Closure;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Broadcasting\HasBroadcastChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use LaravelAtlas\Contracts\ComponentMapper;
use LaravelAtlas\Support\ScanOptions;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use Throwable;

/**
 * Maps the broadcast channels registered with `Broadcast::channel()`
 * (usually in `routes/channels.php`) and links them to the events
 * broadcasting on them through `broadcastOn()`.
 */
class ChannelMapper implements ComponentMapper
{
    /**
     * Channel classes instantiated in `broadcastOn()` and the type they stand for.
     *
     * @var array<string, string>
     */
    protected const CHANNEL_TYPES = [
        'EncryptedPrivateChannel' => 'encrypted',
        'PresenceChannel' => 'presence',
        'PrivateChannel' => 'private',
        'Channel' => 'public',
    ];

    /**
     * Placeholder for the dynamic parts of a channel name built in `broadcastOn()`.
     */
    protected const WILDCARD = '{*}';

    /**
     * @param  Broadcaster|null  $broadcaster  Broadcaster to inspect; defaults to the application's default connection.
     * @param  EventMapper|null  $events  Mapper used to find the events; defaults to a new EventMapper.
     * @param  string|null  $channelsFile  Channel routes file parsed when the broadcaster has no channel; defaults to `routes/channels.php`.
     */
    public function __construct(
        protected ?Broadcaster $broadcaster = null,
        protected ?EventMapper $events = null,
        protected ?string $channelsFile = null,
    ) {}

    public function type(): string
    {
        return 'channels';
    }

    public function scan(array $options = []): array
    {
        $entries = $this->registeredChannels();
        $patterns = array_keys($entries);
        $unresolved = [];

        foreach ($this->eventBroadcasts($options) as $broadcast) {
            $event = [
                'class' => $broadcast['class'],
                'name' => $broadcast['name'],
                'type' => $broadcast['type'],
                'expression' => $broadcast['expression'],
            ];

            if ($broadcast['channel'] === null) {
                $unresolved[] = $event;

                continue;
            }

            $key = $this->matchChannel($broadcast['channel'], $patterns) ?? $broadcast['channel'];
            $entries[$key] ??= $this->unregisteredChannel($key);

            $entries[$key]['events'][] = $event;

            if (! in_array($broadcast['type'], $entries[$key]['types'], true)) {
                $entries[$key]['types'][] = $broadcast['type'];
            }
        }

        $data = [];

        foreach ($entries as $entry) {
            $data[] = ScanOptions::filter($entry, $options, [
                'include_events' => ['events'],
            ]);
        }

        return ScanOptions::filter([
            'type' => $this->type(),
            'count' => count($data),
            'data' => $data,
            'unresolved' => $unresolved,
        ], $options, [
            'include_events' => ['unresolved'],
        ]);
    }

    /**
     * Channels registered on the broadcaster, or declared in the channel routes
     * file when the broadcaster is not available or has none.
     *
     * @return array<string, array{name: string, registered: bool, parameters: array<int, string>, types: array<int, string>, handler: string|null, guards: array<int, string>, events: array<int, array<string, string>>, source: string, file: string|null, line: int|null}>
     */
    protected function registeredChannels(): array
    {
        $broadcaster = $this->resolveBroadcaster();
        $channels = $broadcaster instanceof Broadcaster ? $this->channelsOf($broadcaster) : [];

        return $channels !== [] ? $channels : $this->channelsFromFile();
    }

    protected function resolveBroadcaster(): ?Broadcaster
    {
        if ($this->broadcaster instanceof Broadcaster) {
            return $this->broadcaster;
        }

        try {
            if (! app()->bound(BroadcastFactory::class)) {
                return null;
            }

            $broadcaster = app(BroadcastFactory::class)->connection();
        } catch (Throwable) {
            // Broadcasting is not configured: fall back to the channel routes file.
            return null;
        }

        return $broadcaster instanceof Broadcaster ? $broadcaster : null;
    }

    /**
     * @return array<string, array{name: string, registered: bool, parameters: array<int, string>, types: array<int, string>, handler: string|null, guards: array<int, string>, events: array<int, array<string, string>>, source: string, file: string|null, line: int|null}>
     */
    protected function channelsOf(Broadcaster $broadcaster): array
    {
        if (! method_exists($broadcaster, 'getChannels')) {
            return [];
        }

        try {
            $registered = $broadcaster->getChannels();
        } catch (Throwable) {
            return [];
        }

        if (! is_iterable($registered)) {
            return [];
        }

        $options = $this->channelOptionsOf($broadcaster);
        $channels = [];

        foreach ($registered as $name => $callback) {
            if (! is_string($name) && ! is_int($name)) {
                continue;
            }

            $name = (string) $name;
            $handler = $this->describeHandler($callback);

            $channels[$name] = $this->registeredChannel(
                $name,
                $handler['handler'],
                $this->guardsFrom($options[$name] ?? []),
                'broadcaster',
                $handler['file'],
                $handler['line'],
            );
        }

        return $channels;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function channelOptionsOf(Broadcaster $broadcaster): array
    {
        try {
            $property = new ReflectionProperty($broadcaster, 'channelOptions');
            $options = $property->getValue($broadcaster);
        } catch (Throwable) {
            return [];
        }

        return is_array($options) ? $options : [];
    }

    /**
     * @return array<int, string>
     */
    protected function guardsFrom(mixed $options): array
    {
        if (! is_array($options) || ! isset($options['guards'])) {
            return [];
        }

        $guards = is_array($options['guards']) ? $options['guards'] : [$options['guards']];

        return array_values(array_filter($guards, is_string(...)));
    }

    /**
     * @return array{handler: string, file: string|null, line: int|null}
     */
    protected function describeHandler(mixed $callback): array
    {
        if ($callback instanceof Closure) {
            try {
                $reflection = new ReflectionFunction($callback);
                $file = $reflection->getFileName();
                $line = $reflection->getStartLine();

                return [
                    'handler' => 'Closure',
                    'file' => $file !== false ? $file : null,
                    'line' => $line !== false ? $line : null,
                ];
            } catch (Throwable) {
                return ['handler' => 'Closure', 'file' => null, 'line' => null];
            }
        }

        if (is_string($callback) && class_exists($callback)) {
            $reflection = new ReflectionClass($callback);
            $file = $reflection->getFileName();
            $line = $reflection->hasMethod('join')
                ? $reflection->getMethod('join')->getStartLine()
                : $reflection->getStartLine();

            return [
                'handler' => $reflection->getName(),
                'file' => $file !== false ? $file : null,
                'line' => $line !== false ? $line : null,
            ];
        }

        if (is_string($callback)) {
            return ['handler' => $callback, 'file' => null, 'line' => null];
        }

        if (is_array($callback) && isset($callback[0], $callback[1])) {
            $class = is_object($callback[0]) ? $callback[0]::class : (is_string($callback[0]) ? $callback[0] : 'Unknown');
            $method = is_string($callback[1]) ? $callback[1] : 'Unknown';

            return ['handler' => $class . '@' . $method, 'file' => null, 'line' => null];
        }

        if (is_object($callback)) {
            return ['handler' => $callback::class, 'file' => null, 'line' => null];
        }

        return ['handler' => 'Unknown', 'file' => null, 'line' => null];
    }

    /**
     * Parse the `Broadcast::channel()` calls of the channel routes file.
     *
     * @return array<string, array{name: string, registered: bool, parameters: array<int, string>, types: array<int, string>, handler: string|null, guards: array<int, string>, events: array<int, array<string, string>>, source: string, file: string|null, line: int|null}>
     */
    protected function channelsFromFile(): array
    {
        $file = $this->channelsFile ?? base_path('routes/channels.php');

        if (! is_file($file)) {
            return [];
        }

        $content = file_get_contents($file);

        if ($content === false) {
            return [];
        }

        $pattern = '/Broadcast::channel\(\s*(?:([\'"])(.+?)\1|(\\\\?[A-Za-z_][\w\\\\]*)::class)\s*,\s*(?:(\\\\?[A-Za-z_][\w\\\\]*)::class)?/';

        if (! preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $imports = $this->importsOf($content);
        $channels = [];

        foreach ($matches as $match) {
            $literal = $this->capture($match, 2);
            $class = $this->capture($match, 3);
            $handlerClass = $this->capture($match, 4);

            $name = $literal !== '' ? $literal : $this->channelRouteOf($this->resolveClass($class, $imports));

            if ($name === '') {
                continue;
            }

            $channels[$name] = $this->registeredChannel(
                $name,
                $handlerClass !== '' ? $this->resolveClass($handlerClass, $imports) : 'Closure',
                [],
                'file',
                $file,
                substr_count(substr($content, 0, $this->captureOffset($match, 0)), "\n") + 1,
            );
        }

        return $channels;
    }

    /**
     * Channel route of a model registered by class (`Broadcast::channel(Order::class, ...)`).
     */
    protected function channelRouteOf(string $class): string
    {
        if ($class === '' || ! class_exists($class) || ! is_a($class, HasBroadcastChannel::class, true)) {
            return $class;
        }

        try {
            $route = (new $class)->broadcastChannelRoute();
        } catch (Throwable) {
            return $class;
        }

        return is_string($route) && $route !== '' ? $route : $class;
    }

    /**
     * @return array<string, string> alias => fully qualified class name
     */
    protected function importsOf(string $content): array
    {
        $imports = [];

        if (preg_match_all('/^use\s+\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $class = $this->capture($match, 1);
                $alias = $this->capture($match, 2);
                $imports[$alias !== '' ? $alias : class_basename($class)] = $class;
            }
        }

        return $imports;
    }

    /**
     * @param  array<string, string>  $imports
     */
    protected function resolveClass(string $class, array $imports): string
    {
        if ($class === '' || str_starts_with($class, '\\')) {
            return ltrim($class, '\\');
        }

        $segments = explode('\\', $class, 2);

        if (isset($imports[$segments[0]])) {
            return $imports[$segments[0]] . (isset($segments[1]) ? '\\' . $segments[1] : '');
        }

        return $class;
    }

    /**
     * @param  array<int, string>  $guards
     *
     * @return array{name: string, registered: bool, parameters: array<int, string>, types: array<int, string>, handler: string|null, guards: array<int, string>, events: array<int, array<string, string>>, source: string, file: string|null, line: int|null}
     */
    protected function registeredChannel(string $name, string $handler, array $guards, string $source, ?string $file, ?int $line): array
    {
        $parameters = preg_match_all('/\{([^}]+)\}/', $name, $matches) ? $matches[1] : [];

        return [
            'name' => $name,
            'registered' => true,
            'parameters' => $parameters,
            'types' => [],
            'handler' => $handler,
            'guards' => $guards,
            'events' => [],
            'source' => $source,
            'file' => $file,
            'line' => $line,
        ];
    }

    /**
     * A channel events broadcast on without any `Broadcast::channel()` registration
     * (public channels, or private channels missing their authorization).
     *
     * @return array{name: string, registered: bool, parameters: array<int, string>, types: array<int, string>, handler: string|null, guards: array<int, string>, events: array<int, array<string, string>>, source: string, file: string|null, line: int|null}
     */
    protected function unregisteredChannel(string $name): array
    {
        return [
            'name' => $name,
            'registered' => false,
            'parameters' => [],
            'types' => [],
            'handler' => null,
            'guards' => [],
            'events' => [],
            'source' => 'event',
            'file' => null,
            'line' => null,
        ];
    }

    /**
     * Channels of the broadcastable events.
     *
     * @param  array<string, mixed>  $options
     *
     * @return array<int, array{class: string, name: string, type: string, expression: string, channel: string|null}>
     */
    protected function eventBroadcasts(array $options): array
    {
        $eventOptions = ['include_listeners' => false, 'include_properties' => false];

        if (isset($options['paths']) && is_array($options['paths'])) {
            $eventOptions['paths'] = $options['paths'];
        }

        if (isset($options['recursive'])) {
            $eventOptions['recursive'] = $options['recursive'];
        }

        try {
            $scan = ($this->events ?? new EventMapper)->scan($eventOptions);
        } catch (Throwable) {
            return [];
        }

        $events = $scan['data'] ?? [];

        if (! is_array($events)) {
            return [];
        }

        $broadcasts = [];

        foreach ($events as $event) {
            if (! is_array($event) || ! isset($event['class']) || ! is_string($event['class'])) {
                continue;
            }

            $class = $event['class'];

            if (! class_exists($class) || ! is_subclass_of($class, ShouldBroadcast::class)) {
                continue;
            }

            foreach ($this->channelsOfEvent(new ReflectionClass($class)) as $channel) {
                $broadcasts[] = [
                    'class' => $class,
                    'name' => class_basename($class),
                    'type' => $channel['type'],
                    'expression' => $channel['expression'],
                    'channel' => $channel['channel'],
                ];
            }
        }

        return $broadcasts;
    }

    /**
     * Channels instantiated in the `broadcastOn()` method of an event.
     *
     * @return array<int, array{type: string, expression: string, channel: string|null}>
     */
    protected function channelsOfEvent(ReflectionClass $reflection): array
    {
        if (! $reflection->hasMethod('broadcastOn')) {
            return [];
        }

        $method = $reflection->getMethod('broadcastOn');
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();

        if ($file === false || $start === false || $end === false || ! is_file($file)) {
            return [];
        }

        $lines = file($file);

        if ($lines === false) {
            return [];
        }

        $body = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        $pattern = '/new\s+\\\\?(?:[\w\\\\]*\\\\)?(EncryptedPrivateChannel|PresenceChannel|PrivateChannel|Channel)\s*\(/';

        if (! preg_match_all($pattern, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $channels = [];

        foreach ($matches as $match) {
            $expression = $this->argumentAt($body, $this->captureOffset($match, 0) + strlen($this->capture($match, 0)));

            if ($expression === null || $expression === '') {
                continue;
            }

            $channels[] = [
                'type' => self::CHANNEL_TYPES[$this->capture($match, 1)] ?? 'public',
                'expression' => $expression,
                'channel' => $this->channelName($expression),
            ];
        }

        return $channels;
    }

    /**
     * Text of a regex group, with or without PREG_OFFSET_CAPTURE ('' when it did not match).
     *
     * @param  array<array-key, mixed>  $match
     */
    protected function capture(array $match, int $group): string
    {
        $value = $match[$group] ?? null;

        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_string($value) ? $value : '';
    }

    /**
     * Offset of a regex group captured with PREG_OFFSET_CAPTURE (0 when unknown).
     *
     * @param  array<array-key, mixed>  $match
     */
    protected function captureOffset(array $match, int $group): int
    {
        $value = $match[$group] ?? null;
        $offset = is_array($value) ? ($value[1] ?? 0) : 0;

        return is_int($offset) ? max(0, $offset) : 0;
    }

    /**
     * Source of the first argument of a call, starting right after its opening parenthesis.
     */
    protected function argumentAt(string $source, int $offset): ?string
    {
        $depth = 0;
        $quote = null;
        $length = strlen($source);

        for ($i = $offset; $i < $length; $i++) {
            $char = $source[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif (in_array($char, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($char, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    return trim(substr($source, $offset, $i - $offset));
                }

                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                return trim(substr($source, $offset, $i - $offset));
            }
        }

        return null;
    }

    /**
     * Turn a channel name expression into a name where the dynamic parts are
     * replaced by the wildcard, e.g. `'orders.' . $this->order->id` gives
     * `orders.{*}`. Returns null when the name has no literal part.
     */
    protected function channelName(string $expression): ?string
    {
        $name = '';
        $literal = false;

        foreach ($this->splitConcatenation($expression) as $part) {
            $part = trim($part);

            if (preg_match('/^\'((?:[^\'\\\\]|\\\\.)*)\'$/s', $part, $matches)) {
                $name .= stripslashes($matches[1]);
                $literal = $literal || $matches[1] !== '';

                continue;
            }

            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/s', $part, $matches)) {
                $text = (string) preg_replace('/\{\$[^}]*\}|\$\w+(?:->\w+|\[[^\]]*\])*/', self::WILDCARD, $matches[1]);
                $name .= $text;
                $literal = $literal || str_replace(self::WILDCARD, '', $text) !== '';

                continue;
            }

            $name .= self::WILDCARD;
        }

        if (! $literal) {
            return null;
        }

        $name = (string) preg_replace('/(?:\{\*\})+/', self::WILDCARD, $name);

        return (string) preg_replace('/^(?:private-encrypted-|private-|presence-)/', '', $name);
    }

    /**
     * Split an expression on its top-level concatenation operators.
     *
     * @return array<int, string>
     */
    protected function splitConcatenation(string $expression): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $expression[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif (in_array($char, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($char, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($char === '.' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * Find the registered channel pattern a channel name belongs to.
     *
     * @param  array<int, string>  $patterns
     */
    protected function matchChannel(string $channel, array $patterns): ?string
    {
        if (in_array($channel, $patterns, true)) {
            return $channel;
        }

        $subject = str_replace(self::WILDCARD, 'atlas-wildcard', $channel);

        foreach ($patterns as $pattern) {
            $pieces = preg_split('/\{[^}]*\}/', $pattern);

            if ($pieces === false) {
                continue;
            }

            $regex = '/^' . implode('[^.]+', array_map(fn (string $piece): string => preg_quote($piece, '/'), $pieces)) . '$/';

            if (preg_match($regex, $subject) === 1) {
                return $pattern;
            }
        }

        return null;
    }
}
