<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

/**
 * Renders database tables as a Mermaid entity relationship diagram
 * (`erDiagram`): one entity per table with its columns and keys, and one
 * relationship per foreign key.
 */
class MermaidErd
{
    /**
     * @param  array<int, array<string, mixed>>  $tables  Tables as returned by the `schema` mapper.
     */
    public static function render(array $tables): string
    {
        $lines = ['erDiagram'];
        $relationships = [];

        foreach ($tables as $table) {
            $name = is_string($table['name'] ?? null) ? $table['name'] : '';

            if ($name === '') {
                continue;
            }

            $columns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
            $attributes = [];

            foreach ($columns as $column) {
                if (is_array($column)) {
                    $attributes[] = '        ' . self::attribute($column);
                }
            }

            if ($attributes !== []) {
                $lines[] = '    ' . self::identifier($name) . ' {';
                array_push($lines, ...$attributes);
                $lines[] = '    }';
            }

            $foreignKeys = is_array($table['foreign_keys'] ?? null) ? $table['foreign_keys'] : [];

            foreach ($foreignKeys as $foreign) {
                if (is_array($foreign)) {
                    $relationship = self::relationship($name, $columns, $table['indexes'] ?? [], $foreign);

                    if ($relationship !== null) {
                        $relationships[] = $relationship;
                    }
                }
            }
        }

        return implode("\n", array_merge($lines, $relationships));
    }

    /**
     * @param  array<array-key, mixed>  $column
     */
    protected static function attribute(array $column): string
    {
        $keys = [];

        if (($column['primary'] ?? false) === true) {
            $keys[] = 'PK';
        }

        if (is_string($column['foreign'] ?? null)) {
            $keys[] = 'FK';
        }

        if (($column['unique'] ?? false) === true) {
            $keys[] = 'UK';
        }

        $type = is_string($column['type'] ?? null) ? $column['type'] : 'unknown';
        $name = is_string($column['name'] ?? null) ? $column['name'] : 'unknown';
        $line = self::identifier($type) . ' ' . self::identifier($name);

        if ($keys !== []) {
            $line .= ' ' . implode(', ', $keys);
        }

        if (($column['nullable'] ?? false) === true) {
            $line .= ' "nullable"';
        }

        return $line;
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<array-key, mixed>  $foreign
     */
    protected static function relationship(string $table, array $columns, mixed $indexes, array $foreign): ?string
    {
        $parent = is_string($foreign['on'] ?? null) ? $foreign['on'] : '';
        $foreignColumns = is_array($foreign['columns'] ?? null) ? array_values(array_filter($foreign['columns'], is_string(...))) : [];

        if ($parent === '' || $foreignColumns === []) {
            return null;
        }

        $nullable = false;

        foreach ($columns as $column) {
            if (is_array($column) && in_array($column['name'] ?? null, $foreignColumns, true) && ($column['nullable'] ?? false) === true) {
                $nullable = true;
            }
        }

        $unique = false;

        foreach (is_array($indexes) ? $indexes : [] as $index) {
            if (is_array($index)
                && in_array($index['type'] ?? null, ['primary', 'unique'], true)
                && is_array($index['columns'] ?? null)
                && array_values($index['columns']) === $foreignColumns) {
                $unique = true;
            }
        }

        return sprintf(
            '    %s %s--%s %s : "%s"',
            self::identifier($parent),
            $nullable ? '|o' : '||',
            $unique ? 'o|' : 'o{',
            self::identifier($table),
            str_replace('"', "'", implode(', ', $foreignColumns)),
        );
    }

    /**
     * Entity, type or attribute name usable in a Mermaid diagram.
     */
    protected static function identifier(string $name): string
    {
        $identifier = (string) preg_replace('/[^A-Za-z0-9_]/', '_', $name);

        return preg_match('/^[A-Za-z_]/', $identifier) === 1 ? $identifier : '_' . $identifier;
    }
}
