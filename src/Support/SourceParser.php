<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/**
 * Light-weight helpers to read PHP source without executing it: imports,
 * call arguments, string literals, array keys and referenced models.
 */
class SourceParser
{
    /**
     * @return array<string, string> alias => fully qualified class name
     */
    public static function imports(string $content): array
    {
        $imports = [];

        if (preg_match_all('/^use\s+\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $class = $match[1];
                $alias = $match[2] ?? '';
                $imports[$alias !== '' ? $alias : class_basename($class)] = $class;
            }
        }

        return $imports;
    }

    public static function namespaceOf(string $content): string
    {
        return preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $content, $match) ? $match[1] : '';
    }

    /**
     * Resolve a class name as written in a file to its fully qualified name.
     *
     * @param  array<string, string>  $imports
     */
    public static function resolveClass(string $class, array $imports, string $namespace = ''): string
    {
        if ($class === '' || str_starts_with($class, '\\')) {
            return ltrim($class, '\\');
        }

        $segments = explode('\\', $class, 2);

        if (isset($imports[$segments[0]])) {
            return $imports[$segments[0]] . (isset($segments[1]) ? '\\' . $segments[1] : '');
        }

        return $namespace !== '' ? $namespace . '\\' . $class : $class;
    }

    /**
     * Arguments of a call, starting right after its opening parenthesis.
     * Returns null when the closing parenthesis cannot be found.
     *
     * @return array<int, string>|null
     */
    public static function arguments(string $source, int $offset): ?array
    {
        $end = self::closingParenthesis($source, $offset);

        if ($end === null) {
            return null;
        }

        return array_values(array_filter(
            array_map(trim(...), self::splitTopLevel(substr($source, $offset, $end - $offset))),
            fn (string $argument): bool => $argument !== '',
        ));
    }

    /**
     * Value of a plain string literal (no interpolation), or null.
     */
    public static function stringLiteral(string $expression): ?string
    {
        $expression = trim($expression);

        if (preg_match('/^\'((?:[^\'\\\\]|\\\\.)*)\'$/s', $expression, $matches)) {
            return stripslashes($matches[1]);
        }

        if (preg_match('/^"((?:[^"\\\\$]|\\\\.)*)"$/s', $expression, $matches)) {
            return stripslashes($matches[1]);
        }

        return null;
    }

    /**
     * Literal keys of an array expression (`['a' => ..., 'b' => ...]`), or the
     * names given to `compact()`.
     *
     * @return array<int, string>
     */
    public static function arrayKeys(string $expression): array
    {
        $expression = trim($expression);

        if (preg_match('/^compact\s*\((.*)\)$/s', $expression, $matches)) {
            $names = [];

            foreach (self::splitTopLevel($matches[1]) as $argument) {
                $name = self::stringLiteral($argument);

                if ($name !== null && $name !== '') {
                    $names[] = $name;
                }
            }

            return $names;
        }

        if (preg_match('/^\[(.*)\]$/s', $expression, $matches) !== 1
            && preg_match('/^array\s*\((.*)\)$/s', $expression, $matches) !== 1) {
            return [];
        }

        $keys = [];

        foreach (self::splitTopLevel($matches[1]) as $element) {
            $parts = self::splitTopLevel($element, '=>');

            if (count($parts) < 2) {
                continue;
            }

            $key = self::stringLiteral($parts[0]);

            if ($key !== null && $key !== '') {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public static function lineAt(string $content, int $offset): int
    {
        return substr_count(substr($content, 0, max(0, $offset)), "\n") + 1;
    }

    /**
     * Source of a method, read from its file.
     */
    public static function methodSource(ReflectionMethod $method): ?string
    {
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();

        if ($file === false || $start === false || $end === false || ! is_file($file)) {
            return null;
        }

        $lines = file($file);

        if ($lines === false) {
            return null;
        }

        return implode('', array_slice($lines, $start - 1, $end - $start + 1));
    }

    /**
     * Class names of a reflected type (union members included).
     *
     * @return array<int, string>
     */
    public static function classNamesOf(?ReflectionType $type): array
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin() ? [] : [$type->getName()];
        }

        if ($type instanceof ReflectionUnionType) {
            $names = [];

            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin()) {
                    $names[] = $member->getName();
                }
            }

            return $names;
        }

        return [];
    }

    public static function isModel(string $class): bool
    {
        try {
            return class_exists($class) && is_subclass_of($class, Model::class);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Eloquent models referenced in a piece of source: imported classes used
     * in it, fully qualified names and same-namespace static calls.
     *
     * @param  array<string, string>  $imports
     *
     * @return array<int, string>
     */
    public static function modelsIn(string $source, array $imports, string $namespace = ''): array
    {
        $source = (string) preg_replace('/^\s*use\s+[^;]+;/m', '', $source);
        $candidates = [];

        foreach ($imports as $alias => $class) {
            if (preg_match('/(?<![\w\\\\$])' . preg_quote($alias, '/') . '\b/', $source) === 1) {
                $candidates[] = $class;
            }
        }

        if (preg_match_all('/(?<![\w$\\\\])(\\\\?(?:[A-Z]\w*\\\\)+[A-Z]\w*)/', $source, $matches)) {
            foreach ($matches[1] as $class) {
                $candidates[] = self::resolveClass($class, $imports, $namespace);
                // Fully qualified names written in strings have no leading backslash.
                $candidates[] = ltrim($class, '\\');
            }
        }

        if (preg_match_all('/(?<![\w\\\\$])([A-Z]\w*)\s*::/', $source, $matches)) {
            foreach ($matches[1] as $class) {
                $candidates[] = self::resolveClass($class, $imports, $namespace);
            }
        }

        $models = [];

        foreach ($candidates as $class) {
            if (! in_array($class, $models, true) && self::isModel($class)) {
                $models[] = $class;
            }
        }

        return $models;
    }

    /**
     * Split a piece of source on a top-level separator (outside strings and brackets).
     *
     * @return array<int, string>
     */
    public static function splitTopLevel(string $source, string $separator = ','): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($source);
        $separatorLength = strlen($separator);

        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $source[++$i];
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
            } elseif ($depth === 0 && substr($source, $i, $separatorLength) === $separator) {
                $parts[] = $current;
                $current = '';
                $i += $separatorLength - 1;

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * Offset of the parenthesis closing a call opened right before $offset.
     */
    protected static function closingParenthesis(string $source, int $offset): ?int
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
                    return $char === ')' ? $i : null;
                }

                $depth--;
            }
        }

        return null;
    }
}
