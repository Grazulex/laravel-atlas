<?php

declare(strict_types=1);

namespace LaravelAtlas\Mappers;

use Illuminate\Support\Facades\File;
use LaravelAtlas\Contracts\ComponentMapper;
use LaravelAtlas\Support\MermaidErd;
use LaravelAtlas\Support\MigrationParser;
use LaravelAtlas\Support\ScanOptions;
use Throwable;

/**
 * Maps the database schema described by the migrations: tables, columns,
 * indexes and foreign keys, plus a Mermaid entity relationship diagram.
 *
 * The migrations are read, never run: no database connection is needed.
 */
class SchemaMapper implements ComponentMapper
{
    public function type(): string
    {
        return 'schema';
    }

    public function scan(array $options = []): array
    {
        $files = $this->migrationFiles($this->migrationPaths($options), (bool) ($options['recursive'] ?? false));
        $parsed = (new MigrationParser)->parse($files);

        $data = [];

        foreach ($parsed['tables'] as $table) {
            $data[] = $this->describeTable($table);
        }

        $result = [
            'type' => $this->type(),
            'count' => count($data),
            'data' => [],
            'migrations' => $parsed['migrations'],
            'unresolved' => $parsed['unresolved'],
            'mermaid' => MermaidErd::render($data),
        ];

        foreach ($data as $table) {
            $result['data'][] = ScanOptions::filter($table, $options, [
                'include_columns' => ['columns'],
                'include_indexes' => ['indexes'],
                'include_foreign_keys' => ['foreign_keys'],
                'include_migrations' => ['migrations'],
            ]);
        }

        return ScanOptions::filter($result, $options, [
            'include_migrations' => ['migrations'],
            'include_diagram' => ['mermaid'],
        ]);
    }

    /**
     * @param  array{name: string, columns: array<string, array{name: string, type: string, nullable: bool, default: string|null, unsigned: bool, auto_increment: bool, attributes: array<string, mixed>}>, indexes: array<int, array{name: string, type: string, columns: array<int, string>}>, foreign_keys: array<int, array{name: string, columns: array<int, string>, references: array<int, string>, on: string|null, on_delete: string|null, on_update: string|null}>, comment: string|null, migrations: array<int, string>}  $table
     *
     * @return array<string, mixed>
     */
    protected function describeTable(array $table): array
    {
        $primary = [];
        $unique = [];

        foreach ($table['indexes'] as $index) {
            if ($index['type'] === 'primary') {
                $primary = $index['columns'];
            } elseif ($index['type'] === 'unique' && count($index['columns']) === 1) {
                $unique[] = $index['columns'][0];
            }
        }

        $foreign = [];

        foreach ($table['foreign_keys'] as $key) {
            foreach ($key['columns'] as $position => $column) {
                $foreign[$column] = $key['on'] . '.' . ($key['references'][$position] ?? $key['references'][0] ?? 'id');
            }
        }

        $columns = [];

        foreach ($table['columns'] as $name => $column) {
            $columns[] = [
                'name' => $column['name'],
                'type' => $column['type'],
                'nullable' => $column['nullable'],
                'default' => $column['default'],
                'unsigned' => $column['unsigned'],
                'auto_increment' => $column['auto_increment'],
                'primary' => in_array($name, $primary, true),
                'unique' => in_array($name, $unique, true),
                'foreign' => $foreign[$name] ?? null,
                'attributes' => $column['attributes'],
            ];
        }

        return [
            'name' => $table['name'],
            'comment' => $table['comment'],
            'primary_key' => $primary,
            'columns' => $columns,
            'indexes' => $table['indexes'],
            'foreign_keys' => $table['foreign_keys'],
            'migrations' => $table['migrations'],
        ];
    }

    /**
     * Directories (or files) holding the migrations: the `migration_paths`
     * option, the `atlas.paths.migrations` configuration, or
     * `database/migrations` plus the paths registered on the migrator
     * (`loadMigrationsFrom()`).
     *
     * @param  array<string, mixed>  $options
     *
     * @return array<int, string>
     */
    protected function migrationPaths(array $options): array
    {
        if (isset($options['migration_paths']) && is_array($options['migration_paths'])) {
            return array_values(array_filter($options['migration_paths'], is_string(...)));
        }

        $configured = config('atlas.paths.migrations', []);

        if (is_array($configured) && $configured !== []) {
            return array_values(array_filter($configured, is_string(...)));
        }

        $paths = [database_path('migrations')];

        try {
            if (app()->bound('migrator')) {
                $migrator = app('migrator');

                if (is_object($migrator) && method_exists($migrator, 'paths')) {
                    $registered = $migrator->paths();

                    if (is_array($registered)) {
                        array_push($paths, ...array_values(array_filter($registered, is_string(...))));
                    }
                }
            }
        } catch (Throwable) {
            // The migrator is optional: keep the default directory.
        }

        return $paths;
    }

    /**
     * Migration files, sorted by file name like the migrator does.
     *
     * @param  array<int, string>  $paths
     *
     * @return array<int, string>
     */
    protected function migrationFiles(array $paths, bool $recursive): array
    {
        $files = [];

        foreach ($paths as $path) {
            if (is_file($path) && str_ends_with($path, '.php')) {
                $real = realpath($path);
                $files[basename($path)] ??= $real !== false ? $real : $path;

                continue;
            }

            if (! is_dir($path)) {
                continue;
            }

            foreach ($recursive ? File::allFiles($path) : File::files($path) as $file) {
                $real = $file->getRealPath();

                if ($real === false || $file->getExtension() !== 'php') {
                    continue;
                }

                $files[$file->getFilename()] ??= $real;
            }
        }

        ksort($files, SORT_STRING);

        return array_values($files);
    }
}
