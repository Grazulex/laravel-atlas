<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Throwable;

/**
 * The registered routes, reduced to what is needed to link them to the
 * classes handling them.
 */
class RouteActions
{
    /**
     * @return array<int, array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}>
     */
    public static function all(): array
    {
        try {
            $router = app('router');
        } catch (Throwable) {
            return [];
        }

        if (! $router instanceof Router) {
            return [];
        }

        $routes = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (! $route instanceof Route) {
                continue;
            }

            $controller = $route->getAction('controller');

            if (is_string($controller)) {
                // Invokable classes are registered without a method.
                $controller = str_contains($controller, '@') ? ltrim($controller, '\\') : self::action($controller);
            }

            $routes[] = [
                'uri' => $route->uri(),
                'methods' => array_values(array_filter($route->methods(), is_string(...))),
                'name' => $route->getName(),
                'controller' => is_string($controller) ? $controller : null,
                'defaults' => $route->defaults,
            ];
        }

        return $routes;
    }

    /**
     * Normalized `Class@method` of a route action (`__invoke` for invokable classes).
     */
    public static function action(string $class, ?string $method = null): string
    {
        return ltrim($class, '\\') . '@' . ($method ?? '__invoke');
    }

    /**
     * @param  array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}  $route
     *
     * @return array{uri: string, methods: array<int, string>, name: string|null}
     */
    public static function describe(array $route): array
    {
        return [
            'uri' => $route['uri'],
            'methods' => $route['methods'],
            'name' => $route['name'],
        ];
    }
}
