<?php

declare(strict_types=1);

namespace LaravelAtlas\Mappers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LaravelAtlas\Contracts\ComponentMapper;
use LaravelAtlas\Support\ControllerRenders;
use LaravelAtlas\Support\RouteActions;
use LaravelAtlas\Support\ScanOptions;
use LaravelAtlas\Support\SourceParser;

/**
 * Maps the Inertia pages of the application: the page components found in
 * `resources/js/Pages`, the controller actions rendering them
 * (`Inertia::render()`, `inertia()`), the props they receive, the models those
 * actions work with and the routes leading to them (including `Route::inertia()`).
 *
 * Inertia does not need to be installed for the scan to run: everything is
 * read from the source files and the registered routes.
 */
class InertiaMapper implements ComponentMapper
{
    /**
     * Page component extensions and the frontend framework they belong to.
     *
     * @var array<string, string|null>
     */
    protected const array EXTENSIONS = [
        'vue' => 'vue',
        'svelte' => 'svelte',
        'jsx' => 'react',
        'tsx' => 'react',
        'js' => null,
        'ts' => null,
    ];

    /**
     * Namespace and name of the controller behind `Route::inertia()`, kept
     * apart as plain strings: Inertia is optional.
     */
    protected const string ROUTE_CONTROLLER_NAMESPACE = 'Inertia';

    protected const string ROUTE_CONTROLLER_NAME = 'Controller';

    public function type(): string
    {
        return 'inertia';
    }

    public function scan(array $options = []): array
    {
        $files = $this->pageFiles($this->pagesPaths($options), (bool) ($options['recursive'] ?? true));
        $routes = RouteActions::all();

        /** @var array<string, array<int, array{controller: string, method: string|null, file: string, line: int, props: array<int, string>, models: array<int, string>}>> $rendersByPage */
        $rendersByPage = [];
        $unresolved = [];

        foreach (ControllerRenders::find(ControllerRenders::pathsFromOptions($options)) as $render) {
            if ($render['kind'] !== ControllerRenders::INERTIA) {
                continue;
            }

            $expression = $render['arguments'][0] ?? '';
            $name = SourceParser::stringLiteral($expression);
            $location = [
                'controller' => $render['class'],
                'method' => $render['method'],
                'file' => $render['file'],
                'line' => $render['line'],
            ];

            if ($name === null || $name === '') {
                $unresolved[] = $location + ['expression' => $expression];

                continue;
            }

            $rendersByPage[$name][] = $location + [
                'props' => isset($render['arguments'][1]) ? SourceParser::arrayKeys($render['arguments'][1]) : [],
                'models' => $render['models'],
            ];
        }

        $routePages = $this->routePages($routes);
        $names = array_unique(array_merge(array_keys($files), array_keys($rendersByPage), array_keys($routePages)));
        sort($names, SORT_STRING);

        $data = [];

        foreach ($names as $name) {
            $data[] = ScanOptions::filter(
                $this->page((string) $name, $files[$name] ?? null, $rendersByPage[$name] ?? [], $routes, $routePages[$name] ?? []),
                $options,
                ['include_renders' => ['renders']],
            );
        }

        return ScanOptions::filter([
            'type' => $this->type(),
            'count' => count($data),
            'data' => $data,
            'unresolved' => $unresolved,
        ], $options, [
            'include_renders' => ['unresolved'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @return array<int, string>
     */
    protected function pagesPaths(array $options): array
    {
        $configured = $options['pages_paths'] ?? null;

        if (is_array($configured)) {
            return array_values(array_filter($configured, is_string(...)));
        }

        return [resource_path('js/Pages'), resource_path('js/pages')];
    }

    /**
     * Page components keyed by page name (`Orders/Index`).
     *
     * @param  array<int, string>  $paths
     *
     * @return array<string, string>
     */
    protected function pageFiles(array $paths, bool $recursive): array
    {
        $pages = [];
        $roots = [];

        foreach ($paths as $path) {
            $root = realpath($path);

            if ($root === false || ! is_dir($root) || isset($roots[$root])) {
                continue;
            }

            $roots[$root] = true;
            $files = $recursive ? File::allFiles($root) : File::files($root);

            foreach ($files as $file) {
                $realPath = $file->getRealPath();
                $extension = $file->getExtension();

                if ($realPath === false || ! array_key_exists($extension, self::EXTENSIONS)) {
                    continue;
                }

                $relative = ltrim(Str::after($realPath, $root), DIRECTORY_SEPARATOR);
                $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($relative, 0, -strlen($extension) - 1));

                // Type declarations and tests are not pages.
                if (preg_match('/\.(?:d|test|spec)$/', $name) === 1) {
                    continue;
                }

                $pages[$name] ??= $realPath;
            }
        }

        return $pages;
    }

    /**
     * @param  array<int, array{controller: string, method: string|null, file: string, line: int, props: array<int, string>, models: array<int, string>}>  $renders
     * @param  array<int, array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}>  $routes
     * @param  array<int, array{uri: string, methods: array<int, string>, name: string|null, source: string, props: array<int, string>}>  $routePages
     *
     * @return array<string, mixed>
     */
    protected function page(string $name, ?string $file, array $renders, array $routes, array $routePages): array
    {
        $controllers = [];
        $models = [];
        $linked = [];

        foreach ($renders as $render) {
            $action = RouteActions::action($render['controller'], $render['method']);

            if (! in_array($action, $controllers, true)) {
                $controllers[] = $action;
            }

            foreach ($render['models'] as $model) {
                if (! in_array($model, $models, true)) {
                    $models[] = $model;
                }
            }

            foreach ($routes as $route) {
                if ($route['controller'] !== $action) {
                    continue;
                }

                $entry = RouteActions::describe($route) + ['source' => 'controller', 'props' => $render['props']];

                if (! in_array($entry, $linked, true)) {
                    $linked[] = $entry;
                }
            }
        }

        foreach ($routePages as $route) {
            $linked[] = $route;
        }

        $extension = $file !== null ? pathinfo($file, PATHINFO_EXTENSION) : null;

        return [
            'name' => $name,
            'file' => $file,
            'exists' => $file !== null,
            'framework' => $extension !== null ? self::EXTENSIONS[$extension] ?? null : null,
            'controllers' => $controllers,
            'models' => $models,
            'routes' => $linked,
            'renders' => $renders,
        ];
    }

    /**
     * Pages served straight from a route (`Route::inertia('/about', 'About')`).
     *
     * @param  array<int, array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}>  $routes
     *
     * @return array<string, array<int, array{uri: string, methods: array<int, string>, name: string|null, source: string, props: array<int, string>}>>
     */
    protected function routePages(array $routes): array
    {
        $pages = [];

        foreach ($routes as $route) {
            $component = $route['defaults']['component'] ?? null;

            if (! is_string($component) || $component === '' || $route['controller'] === null) {
                continue;
            }

            $routeController = $this->routeController();

            if (! str_starts_with($route['controller'], $routeController . '@') && $route['controller'] !== $routeController) {
                continue;
            }

            $props = $route['defaults']['props'] ?? [];

            $pages[$component][] = RouteActions::describe($route) + [
                'source' => 'route',
                'props' => is_array($props) ? array_values(array_filter(array_keys($props), is_string(...))) : [],
            ];
        }

        return $pages;
    }

    protected function routeController(): string
    {
        return self::ROUTE_CONTROLLER_NAMESPACE . '\\' . self::ROUTE_CONTROLLER_NAME;
    }
}
