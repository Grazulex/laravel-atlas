<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

use Illuminate\Support\Facades\File;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Finds what controllers render: Blade views (`view()`, `View::make()`) and
 * Inertia pages (`Inertia::render()`, `inertia()`), with the controller method
 * doing it and the models that method works with.
 */
class ControllerRenders
{
    public const string VIEW = 'view';

    public const string INERTIA = 'inertia';

    /**
     * @param  array<int, string>  $paths
     *
     * @return array<int, array{kind: string, class: string, method: string|null, file: string, line: int, arguments: array<int, string>, models: array<int, string>}>
     */
    public static function find(array $paths, bool $recursive = true): array
    {
        $renders = [];
        $seen = [];

        foreach ($paths as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $files = $recursive ? File::allFiles($path) : File::files($path);

            foreach ($files as $file) {
                $realPath = $file->getRealPath();

                if ($realPath === false || isset($seen[$realPath]) || $file->getExtension() !== 'php') {
                    continue;
                }

                $seen[$realPath] = true;

                foreach (self::inFile($realPath) as $render) {
                    $renders[] = $render;
                }
            }
        }

        return $renders;
    }

    /**
     * The controller directories given in the scan options, or the default one.
     *
     * @param  array<string, mixed>  $options
     *
     * @return array<int, string>
     */
    public static function pathsFromOptions(array $options, string $key = 'controller_paths'): array
    {
        $configured = $options[$key] ?? null;

        if (! is_array($configured)) {
            return [app_path('Http/Controllers')];
        }

        return array_values(array_filter($configured, is_string(...)));
    }

    /**
     * @return array<int, array{kind: string, class: string, method: string|null, file: string, line: int, arguments: array<int, string>, models: array<int, string>}>
     */
    protected static function inFile(string $file): array
    {
        $content = @file_get_contents($file);

        if ($content === false) {
            return [];
        }

        $calls = self::calls($content);

        if ($calls === []) {
            return [];
        }

        try {
            $class = ClassResolver::resolveFromFile($file);

            if ($class === null || ! class_exists($class)) {
                return [];
            }

            $reflection = new ReflectionClass($class);
        } catch (Throwable) {
            return [];
        }

        $imports = SourceParser::imports($content);
        $namespace = SourceParser::namespaceOf($content);
        $renders = [];

        foreach ($calls as $call) {
            $arguments = SourceParser::arguments($content, $call['end']);

            if ($arguments === null || $arguments === []) {
                continue;
            }

            $line = SourceParser::lineAt($content, $call['offset']);
            $method = self::methodAt($reflection, $file, $line);

            $renders[] = [
                'kind' => $call['kind'],
                'class' => $class,
                'method' => $method?->getName(),
                'file' => $file,
                'line' => $line,
                'arguments' => $arguments,
                'models' => $method instanceof ReflectionMethod ? self::modelsOf($method, $imports, $namespace) : [],
            ];
        }

        return $renders;
    }

    /**
     * Render calls of a file, in source order. `end` is the offset right after the opening parenthesis.
     *
     * @return array<int, array{kind: string, offset: int, end: int}>
     */
    protected static function calls(string $content): array
    {
        $patterns = [
            self::INERTIA => '/(?:Inertia::render|(?<![\w>:$\\\\])inertia)\s*\(/',
            self::VIEW => '/(?:View::make|(?<![\w>:$\\\\])view)\s*\(/',
        ];

        $calls = [];

        foreach ($patterns as $kind => $pattern) {
            if (! preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as [$text, $offset]) {
                // Skip declarations such as `function view(`.
                if (preg_match('/function\s+&?\s*$/', substr($content, max(0, $offset - 30), min(30, $offset))) === 1) {
                    continue;
                }

                $calls[] = ['kind' => $kind, 'offset' => $offset, 'end' => $offset + strlen($text)];
            }
        }

        usort($calls, fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return $calls;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    protected static function methodAt(ReflectionClass $reflection, string $file, int $line): ?ReflectionMethod
    {
        foreach ($reflection->getMethods() as $method) {
            $start = $method->getStartLine();
            $end = $method->getEndLine();
            $methodFile = $method->getFileName();

            if ($methodFile === false || $start === false || $end === false) {
                continue;
            }

            if ($methodFile !== $file && realpath($methodFile) !== $file) {
                continue;
            }

            if ($line >= $start && $line <= $end) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Models type-hinted on the method or referenced in its body.
     *
     * @param  array<string, string>  $imports
     *
     * @return array<int, string>
     */
    protected static function modelsOf(ReflectionMethod $method, array $imports, string $namespace): array
    {
        $models = [];

        foreach ($method->getParameters() as $parameter) {
            foreach (SourceParser::classNamesOf($parameter->getType()) as $class) {
                if (! in_array($class, $models, true) && SourceParser::isModel($class)) {
                    $models[] = $class;
                }
            }
        }

        $source = SourceParser::methodSource($method);

        if ($source !== null) {
            foreach (SourceParser::modelsIn($source, $imports, $namespace) as $class) {
                if (! in_array($class, $models, true)) {
                    $models[] = $class;
                }
            }
        }

        return $models;
    }
}
