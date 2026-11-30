<?php

declare(strict_types=1);

namespace LaravelAtlas\Mappers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LaravelAtlas\Contracts\ComponentMapper;
use LaravelAtlas\Support\ClassResolver;
use LaravelAtlas\Support\ControllerRenders;
use LaravelAtlas\Support\RouteActions;
use LaravelAtlas\Support\ScanOptions;
use LaravelAtlas\Support\SourceParser;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use Throwable;

/**
 * Maps the Livewire components of the application (v2 and v3) and links them
 * to the models they work with, the routes serving them as full pages, the
 * Blade views embedding them and the controllers rendering those views.
 *
 * Livewire does not need to be installed for the scan to run: components are
 * recognized by their `Livewire\Component` parent class.
 */
class LivewireMapper implements ComponentMapper
{
    /**
     * Namespace and name of the base class of Livewire components, kept apart
     * as plain strings: Livewire is optional.
     */
    protected const string COMPONENT_NAMESPACE = 'Livewire';

    protected const string COMPONENT_NAME = 'Component';

    /**
     * Lifecycle hooks, matched as exact names or as prefixes (`updatedFoo`).
     *
     * @var array<int, string>
     */
    protected const array LIFECYCLE_HOOKS = [
        'mount', 'boot', 'booted', 'hydrate', 'dehydrate', 'rendering', 'rendered',
        'exception', 'updating', 'updated', 'render',
    ];

    public function type(): string
    {
        return 'livewire';
    }

    public function scan(array $options = []): array
    {
        $paths = $this->stringList($options['paths'] ?? null) ?? [app_path('Livewire'), app_path('Http/Livewire')];
        $recursive = (bool) ($options['recursive'] ?? true);

        $routes = RouteActions::all();
        $views = $this->views($this->stringList($options['view_paths'] ?? null) ?? [resource_path('views')]);
        $renders = array_values(array_filter(
            ControllerRenders::find(ControllerRenders::pathsFromOptions($options)),
            fn (array $render): bool => $render['kind'] === ControllerRenders::VIEW,
        ));

        $components = [];

        foreach ($paths as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $files = $recursive ? File::allFiles($path) : File::files($path);

            foreach ($files as $file) {
                $realPath = $file->getRealPath();

                if ($realPath === false || $file->getExtension() !== 'php') {
                    continue;
                }

                $class = $this->componentClass($realPath);

                if ($class === null || isset($components[$class]) || ! class_exists($class)) {
                    continue;
                }

                $alias = $this->aliasFor($realPath, $path);

                $components[$class] = ScanOptions::filter(
                    $this->analyze(new ReflectionClass($class), $realPath, $alias, $routes, $views, $renders),
                    $options,
                    [
                        'include_properties' => ['properties'],
                        'include_actions' => ['actions'],
                        'include_listeners' => ['listeners'],
                    ],
                );
            }
        }

        $data = array_values($components);

        return [
            'type' => $this->type(),
            'count' => count($data),
            'data' => $data,
        ];
    }

    protected function componentClass(string $file): ?string
    {
        try {
            $class = ClassResolver::resolveFromFile($file);

            if ($class === null || ! class_exists($class) || ! is_subclass_of($class, self::COMPONENT_NAMESPACE . '\\' . self::COMPONENT_NAME)) {
                return null;
            }

            return (new ReflectionClass($class))->isAbstract() ? null : $class;
        } catch (Throwable) {
            // The class cannot be loaded (missing parent, syntax error...).
            return null;
        }
    }

    /**
     * Component name derived from its location: `Orders/ShowOrder.php` gives `orders.show-order`.
     */
    protected function aliasFor(string $file, string $root): string
    {
        $root = realpath($root) ?: $root;
        $relative = ltrim(Str::after($file, rtrim($root, DIRECTORY_SEPARATOR)), DIRECTORY_SEPARATOR);
        $relative = (string) preg_replace('/\.php$/', '', $relative);

        return implode('.', array_map(
            Str::kebab(...),
            preg_split('#[\\\\/]#', $relative) ?: [],
        ));
    }

    /**
     * @param  array<int, array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}>  $routes
     * @param  array<string, string>  $views  view name => content
     * @param  array<int, array{kind: string, class: string, method: string|null, file: string, line: int, arguments: array<int, string>, models: array<int, string>}>  $renders
     *
     * @return array<string, mixed>
     */
    protected function analyze(ReflectionClass $reflection, string $file, string $alias, array $routes, array $views, array $renders): array
    {
        $class = $reflection->getName();
        $content = (string) @file_get_contents($file);
        $imports = SourceParser::imports($content);
        $namespace = $reflection->getNamespaceName();
        $properties = $this->properties($reflection);
        $embeddedIn = $this->embeddingViews($alias, $class, $views);

        return [
            'class' => $class,
            'namespace' => $namespace,
            'name' => $reflection->getShortName(),
            'alias' => $alias,
            'file' => $file,
            'view' => $this->viewOf($reflection, $alias),
            'layout' => $this->attributeArgument($reflection, 'Layout') ?? $this->layoutCall($reflection),
            'title' => $this->attributeArgument($reflection, 'Title'),
            'properties' => $properties,
            'actions' => $this->actions($reflection),
            'lifecycle_hooks' => $this->lifecycleHooks($reflection),
            'listeners' => $this->listeners($reflection),
            'dispatches' => $this->dispatches($content),
            'models' => $this->models($reflection, $properties, $content, $imports, $namespace),
            'routes' => $this->routes($class, $routes),
            'views' => $embeddedIn,
            'controllers' => $this->controllers($embeddedIn, $renders),
        ];
    }

    /**
     * View returned by `render()`; Livewire's conventional view when the
     * component has no `render()` method. Null when the view is dynamic.
     */
    protected function viewOf(ReflectionClass $reflection, string $alias): ?string
    {
        if (! $reflection->hasMethod('render') || $this->isFramework($reflection->getMethod('render')->getDeclaringClass()->getName())) {
            return 'livewire.' . $alias;
        }

        $source = SourceParser::methodSource($reflection->getMethod('render')) ?? '';

        if (preg_match('/(?:view|View::make)\s*\(/', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $arguments = SourceParser::arguments($source, $match[0][1] + strlen($match[0][0])) ?? [];

        return isset($arguments[0]) ? SourceParser::stringLiteral($arguments[0]) : null;
    }

    protected function layoutCall(ReflectionClass $reflection): ?string
    {
        if (! $reflection->hasMethod('render')) {
            return null;
        }

        $source = SourceParser::methodSource($reflection->getMethod('render')) ?? '';

        if (preg_match('/->(?:layout|extends)\s*\(/', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $arguments = SourceParser::arguments($source, $match[0][1] + strlen($match[0][0])) ?? [];

        return isset($arguments[0]) ? SourceParser::stringLiteral($arguments[0]) : null;
    }

    /**
     * First argument of a Livewire attribute (`#[Layout('layouts.app')]`) on the class or its `render()` method.
     */
    protected function attributeArgument(ReflectionClass $reflection, string $attribute): ?string
    {
        $attributes = $reflection->getAttributes();

        if ($reflection->hasMethod('render')) {
            $attributes = array_merge($attributes, $reflection->getMethod('render')->getAttributes());
        }

        foreach ($attributes as $candidate) {
            if (class_basename($candidate->getName()) !== $attribute) {
                continue;
            }

            try {
                $arguments = $candidate->getArguments();
            } catch (Throwable) {
                continue;
            }

            $value = $arguments[0] ?? reset($arguments);

            if (is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{name: string, type: string|null, attributes: array<int, string>, model: string|null}>
     */
    protected function properties(ReflectionClass $reflection): array
    {
        $properties = [];

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || $this->isFramework($property->getDeclaringClass()->getName())) {
                continue;
            }

            $model = null;

            foreach (SourceParser::classNamesOf($property->getType()) as $type) {
                if (SourceParser::isModel($type)) {
                    $model = $type;

                    break;
                }
            }

            $properties[] = [
                'name' => $property->getName(),
                'type' => $property->getType()?->__toString(),
                'attributes' => $this->attributeNames($property->getAttributes()),
                'model' => $model,
            ];
        }

        return $properties;
    }

    /**
     * Public methods callable from the browser (`wire:click`, ...).
     *
     * @return array<int, array{name: string, parameters: array<int, string>, attributes: array<int, string>}>
     */
    protected function actions(ReflectionClass $reflection): array
    {
        $actions = [];

        foreach ($this->ownPublicMethods($reflection) as $method) {
            if ($this->isLifecycleHook($method->getName())) {
                continue;
            }

            $actions[] = [
                'name' => $method->getName(),
                'parameters' => array_map(
                    fn (ReflectionParameter $parameter): string => $parameter->getName(),
                    $method->getParameters(),
                ),
                'attributes' => $this->attributeNames($method->getAttributes()),
            ];
        }

        return $actions;
    }

    /**
     * @return array<int, string>
     */
    protected function lifecycleHooks(ReflectionClass $reflection): array
    {
        $hooks = [];

        foreach ($reflection->getMethods() as $method) {
            if ($this->isFramework($method->getDeclaringClass()->getName()) || $method->getName() === 'render') {
                continue;
            }

            if ($this->isLifecycleHook($method->getName())) {
                $hooks[] = $method->getName();
            }
        }

        return $hooks;
    }

    /**
     * Events the component listens to, from `#[On]` attributes and the `$listeners` property.
     *
     * @return array<int, array{event: string, method: string}>
     */
    protected function listeners(ReflectionClass $reflection): array
    {
        $listeners = [];

        foreach ($reflection->getMethods() as $method) {
            if ($this->isFramework($method->getDeclaringClass()->getName())) {
                continue;
            }

            foreach ($method->getAttributes() as $attribute) {
                if (class_basename($attribute->getName()) !== 'On') {
                    continue;
                }

                try {
                    $event = $attribute->getArguments()[0] ?? $attribute->getArguments()['event'] ?? null;
                } catch (Throwable) {
                    continue;
                }

                if (is_string($event)) {
                    $listeners[] = ['event' => $event, 'method' => $method->getName()];
                }
            }
        }

        $declared = $reflection->getDefaultProperties()['listeners'] ?? [];

        if (is_array($declared)) {
            foreach ($declared as $event => $method) {
                if (is_int($event) && is_string($method)) {
                    $listeners[] = ['event' => $method, 'method' => $method];
                } elseif (is_string($event) && is_string($method)) {
                    $listeners[] = ['event' => $event, 'method' => $method];
                }
            }
        }

        return $listeners;
    }

    /**
     * Events dispatched by the component (`$this->dispatch()`, `$this->emit()`, ...).
     *
     * @return array<int, string>
     */
    protected function dispatches(string $content): array
    {
        $events = [];

        if (preg_match_all('/\$this->(?:dispatch|dispatchSelf|emit|emitUp|emitSelf)\s*\(\s*([\'"])([^\'"]+)\1/', $content, $matches)) {
            $events = $matches[2];
        }

        if (preg_match_all('/\$this->(?:dispatchTo|emitTo)\s*\(\s*([\'"])[^\'"]+\1\s*,\s*([\'"])([^\'"]+)\2/', $content, $matches)) {
            $events = array_merge($events, $matches[3]);
        }

        return array_values(array_unique($events));
    }

    /**
     * Models held in properties, type-hinted on methods or referenced in the source.
     *
     * @param  array<int, array{name: string, type: string|null, attributes: array<int, string>, model: string|null}>  $properties
     * @param  array<string, string>  $imports
     *
     * @return array<int, string>
     */
    protected function models(ReflectionClass $reflection, array $properties, string $content, array $imports, string $namespace): array
    {
        $models = [];

        foreach ($properties as $property) {
            if ($property['model'] !== null) {
                $models[] = $property['model'];
            }
        }

        foreach ($this->ownPublicMethods($reflection, includeRender: true) as $method) {
            foreach ($method->getParameters() as $parameter) {
                foreach (SourceParser::classNamesOf($parameter->getType()) as $class) {
                    if (SourceParser::isModel($class)) {
                        $models[] = $class;
                    }
                }
            }
        }

        foreach (SourceParser::modelsIn($content, $imports, $namespace) as $class) {
            $models[] = $class;
        }

        return array_values(array_unique($models));
    }

    /**
     * Routes serving the component as a full page (`Route::get('/x', Component::class)`).
     *
     * @param  array<int, array{uri: string, methods: array<int, string>, name: string|null, controller: string|null, defaults: array<array-key, mixed>}>  $routes
     *
     * @return array<int, array{uri: string, methods: array<int, string>, name: string|null}>
     */
    protected function routes(string $class, array $routes): array
    {
        $linked = [];

        foreach ($routes as $route) {
            if ($route['controller'] === $class || $route['controller'] === RouteActions::action($class)) {
                $linked[] = RouteActions::describe($route);
            }
        }

        return $linked;
    }

    /**
     * Blade views embedding the component (`<livewire:alias />`, `@livewire('alias')`).
     *
     * @param  array<string, string>  $views
     *
     * @return array<int, string>
     */
    protected function embeddingViews(string $alias, string $class, array $views): array
    {
        $quotedAlias = preg_quote($alias, '/');
        $quotedClass = preg_quote(class_basename($class), '/');
        $patterns = [
            '/<livewire:' . $quotedAlias . '(?=[\s\/>])/',
            '/@livewire\s*\(\s*([\'"])' . $quotedAlias . '\1/',
            '/@livewire\s*\(\s*\\\\?(?:[\w\\\\]*\\\\)?' . $quotedClass . '::class/',
        ];

        $embedding = [];

        foreach ($views as $name => $content) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    $embedding[] = $name;

                    break;
                }
            }
        }

        return $embedding;
    }

    /**
     * Controller actions rendering one of the views embedding the component.
     *
     * @param  array<int, string>  $views
     * @param  array<int, array{kind: string, class: string, method: string|null, file: string, line: int, arguments: array<int, string>, models: array<int, string>}>  $renders
     *
     * @return array<int, array{class: string, method: string|null, view: string}>
     */
    protected function controllers(array $views, array $renders): array
    {
        $controllers = [];

        foreach ($renders as $render) {
            $view = SourceParser::stringLiteral($render['arguments'][0] ?? '');

            if ($view === null || ! in_array($view, $views, true)) {
                continue;
            }

            $entry = ['class' => $render['class'], 'method' => $render['method'], 'view' => $view];

            if (! in_array($entry, $controllers, true)) {
                $controllers[] = $entry;
            }
        }

        return $controllers;
    }

    /**
     * Blade views found in the given directories, keyed by view name.
     *
     * @param  array<int, string>  $paths
     *
     * @return array<string, string>
     */
    protected function views(array $paths): array
    {
        $views = [];

        foreach ($paths as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $root = rtrim(realpath($path) ?: $path, DIRECTORY_SEPARATOR);

            foreach (File::allFiles($path) as $file) {
                $realPath = $file->getRealPath();

                if ($realPath === false || ! str_ends_with($realPath, '.blade.php')) {
                    continue;
                }

                $relative = ltrim(Str::after($realPath, $root), DIRECTORY_SEPARATOR);
                $name = str_replace(DIRECTORY_SEPARATOR, '.', substr($relative, 0, -strlen('.blade.php')));
                $content = @file_get_contents($realPath);

                if ($content !== false && ! isset($views[$name])) {
                    $views[$name] = $content;
                }
            }
        }

        return $views;
    }

    /**
     * @return array<int, ReflectionMethod>
     */
    protected function ownPublicMethods(ReflectionClass $reflection, bool $includeRender = false): array
    {
        $methods = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || str_starts_with($method->getName(), '__')) {
                continue;
            }

            if ($this->isFramework($method->getDeclaringClass()->getName())) {
                continue;
            }

            if (! $includeRender && $method->getName() === 'render') {
                continue;
            }

            $methods[] = $method;
        }

        return $methods;
    }

    protected function isLifecycleHook(string $method): bool
    {
        foreach (self::LIFECYCLE_HOOKS as $hook) {
            if ($method === $hook) {
                return true;
            }

            // updatedSearch, hydrateFoo, mountWithPagination (trait hooks)...
            if (str_starts_with($method, $hook) && ctype_upper($method[strlen($hook)] ?? '')) {
                return true;
            }
        }

        return false;
    }

    protected function isFramework(string $class): bool
    {
        return str_starts_with($class, 'Livewire\\');
    }

    /**
     * @param  array<int, ReflectionAttribute<object>>  $attributes
     *
     * @return array<int, string>
     */
    protected function attributeNames(array $attributes): array
    {
        return array_map(
            fn (ReflectionAttribute $attribute): string => class_basename($attribute->getName()),
            $attributes,
        );
    }

    /**
     * @return array<int, string>|null
     */
    protected function stringList(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return array_values(array_filter($value, is_string(...)));
    }
}
