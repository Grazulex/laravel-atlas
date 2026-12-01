<?php

declare(strict_types=1);

namespace LaravelAtlas\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rebuilds the database schema described by a set of migration files without
 * running them: the `up()` method of every migration is read in order and its
 * `Schema::create()`, `Schema::table()`, `Schema::rename()` and
 * `Schema::drop()` calls are replayed on an in-memory schema.
 *
 * Only what is written literally can be known: table names held in variables,
 * raw SQL statements and loops are not evaluated. Calls whose table name is not
 * a string literal are reported as unresolved.
 *
 * @phpstan-type Column array{name: string, type: string, nullable: bool, default: string|null, unsigned: bool, auto_increment: bool, attributes: array<string, mixed>}
 * @phpstan-type Index array{name: string, type: string, columns: array<int, string>}
 * @phpstan-type ForeignKey array{name: string, columns: array<int, string>, references: array<int, string>, on: string|null, on_delete: string|null, on_update: string|null}
 * @phpstan-type Table array{name: string, columns: array<string, Column>, indexes: array<int, Index>, foreign_keys: array<int, ForeignKey>, comment: string|null, migrations: array<int, string>}
 * @phpstan-type Unresolved array{migration: string, file: string, line: int, call: string, expression: string}
 */
class MigrationParser
{
    /**
     * Column methods of the Blueprint: method => [column type, unsigned, auto increment].
     *
     * @var array<string, array{0: string, 1: bool, 2: bool}>
     */
    protected const array COLUMN_METHODS = [
        'id' => ['bigInteger', true, true],
        'bigIncrements' => ['bigInteger', true, true],
        'increments' => ['integer', true, true],
        'integerIncrements' => ['integer', true, true],
        'mediumIncrements' => ['mediumInteger', true, true],
        'smallIncrements' => ['smallInteger', true, true],
        'tinyIncrements' => ['tinyInteger', true, true],
        'bigInteger' => ['bigInteger', false, false],
        'integer' => ['integer', false, false],
        'mediumInteger' => ['mediumInteger', false, false],
        'smallInteger' => ['smallInteger', false, false],
        'tinyInteger' => ['tinyInteger', false, false],
        'unsignedBigInteger' => ['bigInteger', true, false],
        'unsignedInteger' => ['integer', true, false],
        'unsignedMediumInteger' => ['mediumInteger', true, false],
        'unsignedSmallInteger' => ['smallInteger', true, false],
        'unsignedTinyInteger' => ['tinyInteger', true, false],
        'foreignId' => ['bigInteger', true, false],
        'foreignIdFor' => ['bigInteger', true, false],
        'foreignUuid' => ['uuid', false, false],
        'foreignUlid' => ['ulid', false, false],
        'binary' => ['binary', false, false],
        'boolean' => ['boolean', false, false],
        'char' => ['char', false, false],
        'date' => ['date', false, false],
        'dateTime' => ['dateTime', false, false],
        'dateTimeTz' => ['dateTimeTz', false, false],
        'decimal' => ['decimal', false, false],
        'double' => ['double', false, false],
        'enum' => ['enum', false, false],
        'float' => ['float', false, false],
        'geography' => ['geography', false, false],
        'geometry' => ['geometry', false, false],
        'ipAddress' => ['ipAddress', false, false],
        'json' => ['json', false, false],
        'jsonb' => ['jsonb', false, false],
        'longText' => ['longText', false, false],
        'macAddress' => ['macAddress', false, false],
        'mediumText' => ['mediumText', false, false],
        'set' => ['set', false, false],
        'string' => ['string', false, false],
        'text' => ['text', false, false],
        'time' => ['time', false, false],
        'timeTz' => ['timeTz', false, false],
        'timestamp' => ['timestamp', false, false],
        'timestampTz' => ['timestampTz', false, false],
        'tinyText' => ['tinyText', false, false],
        'ulid' => ['ulid', false, false],
        'uuid' => ['uuid', false, false],
        'vector' => ['vector', false, false],
        'year' => ['year', false, false],
    ];

    /**
     * Default column name of the column methods that have one.
     *
     * @var array<string, string>
     */
    protected const array DEFAULT_NAMES = [
        'id' => 'id',
        'ipAddress' => 'ip_address',
        'macAddress' => 'mac_address',
        'ulid' => 'ulid',
        'uuid' => 'uuid',
    ];

    /**
     * Index methods of the Blueprint and the type used in their generated name.
     *
     * @var array<string, string>
     */
    protected const array INDEX_METHODS = [
        'primary' => 'primary',
        'unique' => 'unique',
        'index' => 'index',
        'fullText' => 'fulltext',
        'spatialIndex' => 'spatialindex',
    ];

    /**
     * Index drop methods and the index type they remove.
     *
     * @var array<string, string>
     */
    protected const array DROP_INDEX_METHODS = [
        'dropPrimary' => 'primary',
        'dropUnique' => 'unique',
        'dropIndex' => 'index',
        'dropFullText' => 'fulltext',
        'dropSpatialIndex' => 'spatialindex',
    ];

    /**
     * Shortcuts setting a foreign key action: method => [action key, action].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    protected const array FOREIGN_ACTIONS = [
        'cascadeOnDelete' => ['on_delete', 'cascade'],
        'restrictOnDelete' => ['on_delete', 'restrict'],
        'nullOnDelete' => ['on_delete', 'set null'],
        'noActionOnDelete' => ['on_delete', 'no action'],
        'cascadeOnUpdate' => ['on_update', 'cascade'],
        'restrictOnUpdate' => ['on_update', 'restrict'],
        'nullOnUpdate' => ['on_update', 'set null'],
        'noActionOnUpdate' => ['on_update', 'no action'],
    ];

    /**
     * @var array<string, Table>
     */
    protected array $tables = [];

    /**
     * @var array<int, Unresolved>
     */
    protected array $unresolved = [];

    /**
     * @var array<int, array{name: string, file: string}>
     */
    protected array $migrations = [];

    /**
     * Replay migration files, in the given order.
     *
     * @param  array<int, string>  $files
     *
     * @return array{tables: array<string, Table>, unresolved: array<int, Unresolved>, migrations: array<int, array{name: string, file: string}>}
     */
    public function parse(array $files): array
    {
        $this->tables = [];
        $this->unresolved = [];
        $this->migrations = [];

        foreach ($files as $file) {
            $content = is_file($file) ? file_get_contents($file) : false;

            if ($content === false) {
                continue;
            }

            $name = pathinfo($file, PATHINFO_FILENAME);
            $this->migrations[] = ['name' => $name, 'file' => $file];

            try {
                $this->parseMigration($name, $file, $content);
            } catch (Throwable) {
                // A migration the parser cannot follow must not break the whole scan.
                continue;
            }
        }

        return [
            'tables' => $this->tables,
            'unresolved' => $this->unresolved,
            'migrations' => $this->migrations,
        ];
    }

    /**
     * Name Laravel gives to an index or foreign key created without an explicit name.
     *
     * @param  array<int, string>  $columns
     */
    public static function indexName(string $table, array $columns, string $type): string
    {
        return str_replace(['-', '.'], '_', strtolower($table . '_' . implode('_', $columns) . '_' . $type));
    }

    protected function parseMigration(string $migration, string $file, string $content): void
    {
        $source = self::stripComments($content);
        [$body, $bodyOffset] = $this->upMethod($source);
        $imports = SourceParser::imports($content);
        $namespace = SourceParser::namespaceOf($content);

        $pattern = '/\bSchema\s*::\s*(?:connection\s*\([^()]*\)\s*->\s*)?(\w+)\s*\(/';

        if (! preg_match_all($pattern, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches as $match) {
            $call = $match[1][0];
            $offset = $match[0][1] + strlen($match[0][0]);
            $arguments = SourceParser::arguments($body, $offset) ?? [];
            $line = SourceParser::lineAt($source, $bodyOffset + $match[0][1]);

            if (! in_array($call, ['create', 'table', 'drop', 'dropIfExists', 'rename', 'dropColumns'], true)) {
                continue;
            }

            $table = SourceParser::stringLiteral($arguments[0] ?? '');

            if ($table === null || $table === '') {
                $this->unresolved[] = [
                    'migration' => $migration,
                    'file' => $file,
                    'line' => $line,
                    'call' => 'Schema::' . $call,
                    'expression' => $arguments[0] ?? '',
                ];

                continue;
            }

            match ($call) {
                'create' => $this->createTable($table, $migration, $arguments[1] ?? '', $imports, $namespace),
                'table' => $this->alterTable($table, $migration, $arguments[1] ?? '', $imports, $namespace),
                'drop', 'dropIfExists' => $this->dropTable($table),
                'rename' => $this->renameTable($table, SourceParser::stringLiteral($arguments[1] ?? '')),
                default => $this->dropColumns($table, $this->stringList(array_slice($arguments, 1))),
            };
        }
    }

    /**
     * Body of the `up()` method and its offset in the source (the whole source
     * when the migration has no `up()` method).
     *
     * @return array{0: string, 1: int}
     */
    protected function upMethod(string $source): array
    {
        if (preg_match('/function\s+up\s*\([^)]*\)\s*(?::\s*\??\w+\s*)?\{/i', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [$source, 0];
        }

        $open = $match[0][1] + strlen($match[0][0]) - 1;
        $close = self::closing($source, $open);

        if ($close === null) {
            return [$source, 0];
        }

        return [substr($source, $open + 1, $close - $open - 1), $open + 1];
    }

    /**
     * @param  array<string, string>  $imports
     */
    protected function createTable(string $table, string $migration, string $closure, array $imports, string $namespace): void
    {
        unset($this->tables[$table]);

        $this->touchTable($table, $migration);
        $this->applyBlueprint($table, $closure, $imports, $namespace);
    }

    /**
     * @param  array<string, string>  $imports
     */
    protected function alterTable(string $table, string $migration, string $closure, array $imports, string $namespace): void
    {
        $this->touchTable($table, $migration);
        $this->applyBlueprint($table, $closure, $imports, $namespace);
    }

    protected function touchTable(string $table, string $migration): void
    {
        $definition = $this->table($table);

        if (! in_array($migration, $definition['migrations'], true)) {
            $definition['migrations'][] = $migration;
        }

        $this->tables[$table] = $definition;
    }

    /**
     * The current definition of a table, or an empty one.
     *
     * @return Table
     */
    protected function table(string $table): array
    {
        return $this->tables[$table] ?? [
            'name' => $table,
            'columns' => [],
            'indexes' => [],
            'foreign_keys' => [],
            'comment' => null,
            'migrations' => [],
        ];
    }

    protected function dropTable(string $table): void
    {
        unset($this->tables[$table]);
    }

    protected function renameTable(string $from, ?string $to): void
    {
        if ($to === null || $to === '' || ! isset($this->tables[$from])) {
            return;
        }

        $tables = [];

        foreach ($this->tables as $name => $definition) {
            if ($name === $from) {
                $definition['name'] = $to;
                $name = $to;
            }

            foreach ($definition['foreign_keys'] as $key => $foreign) {
                if ($foreign['on'] === $from) {
                    $foreign['on'] = $to;
                    $definition['foreign_keys'][$key] = $foreign;
                }
            }

            $tables[$name] = $definition;
        }

        $this->tables = $tables;
    }

    /**
     * Replay the calls made on the blueprint inside a `Schema::create()` or `Schema::table()` closure.
     *
     * @param  array<string, string>  $imports
     */
    protected function applyBlueprint(string $table, string $closure, array $imports, string $namespace): void
    {
        $closure = trim($closure);

        if (preg_match('/^(?:static\s+)?(function|fn)\s*\(\s*(?:[\w\\\\?|]+\s+)?&?\$(\w+)/', $closure, $match) !== 1) {
            return;
        }

        if ($match[1] === 'fn') {
            $arrow = strpos($closure, '=>');
            $body = $arrow !== false ? substr($closure, $arrow + 2) : '';
        } else {
            $open = strpos($closure, '{');
            $close = strrpos($closure, '}');
            $body = $open !== false && $close !== false && $close > $open ? substr($closure, $open + 1, $close - $open - 1) : '';
        }

        if (! preg_match_all('/\$' . preg_quote($match[2], '/') . '\b(?=\s*->)/', $body, $uses, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $end = 0;

        foreach ($uses[0] as $use) {
            if ($use[1] < $end) {
                continue;
            }

            [$calls, $end] = $this->chain($body, $use[1] + strlen($use[0]));

            if ($calls !== []) {
                $this->applyChain($table, $calls, $imports, $namespace);
            }
        }
    }

    /**
     * Method calls chained from an offset: `->string('name')->nullable()`.
     *
     * @return array{0: array<int, array{0: string, 1: array<int, string>}>, 1: int}
     */
    protected function chain(string $source, int $offset): array
    {
        $calls = [];

        while (preg_match('/\G\s*->\s*(\w+)\s*\(/', $source, $match, 0, $offset) === 1) {
            $open = $offset + strlen($match[0]) - 1;
            $close = self::closing($source, $open);

            if ($close === null) {
                break;
            }

            $arguments = array_values(array_filter(
                array_map(trim(...), SourceParser::splitTopLevel(substr($source, $open + 1, $close - $open - 1))),
                fn (string $argument): bool => $argument !== '',
            ));

            $calls[] = [$match[1], $arguments];
            $offset = $close + 1;
        }

        return [$calls, $offset];
    }

    /**
     * @param  array<int, array{0: string, 1: array<int, string>}>  $calls
     * @param  array<string, string>  $imports
     */
    protected function applyChain(string $table, array $calls, array $imports, string $namespace): void
    {
        [$method, $arguments] = array_shift($calls) ?? ['', []];

        if (isset(self::COLUMN_METHODS[$method]) || $this->isColumnHelper($method)) {
            $this->applyColumn($table, $method, $arguments, $calls, $imports, $namespace);

            return;
        }

        if (isset(self::INDEX_METHODS[$method])) {
            $columns = $this->stringList([$arguments[0] ?? '']);
            $name = SourceParser::stringLiteral($arguments[1] ?? '');
            $this->addIndex($table, self::INDEX_METHODS[$method], $columns, $name);

            return;
        }

        if ($method === 'foreign') {
            $columns = $this->stringList([$arguments[0] ?? '']);
            $name = SourceParser::stringLiteral($arguments[1] ?? '');
            $foreign = $this->newForeign($table, $columns, $name);
            $this->addForeign($table, $this->applyForeignModifiers($foreign, $calls));

            return;
        }

        $this->applyTableCommand($table, $method, $arguments);
    }

    protected function isColumnHelper(string $method): bool
    {
        return in_array($method, [
            'timestamps', 'nullableTimestamps', 'timestampsTz',
            'softDeletes', 'softDeletesTz', 'rememberToken',
            'morphs', 'nullableMorphs', 'uuidMorphs', 'nullableUuidMorphs', 'ulidMorphs', 'nullableUlidMorphs',
        ], true);
    }

    /**
     * Add the column(s) created by a column method, then apply the chained modifiers.
     *
     * @param  array<int, string>  $arguments
     * @param  array<int, array{0: string, 1: array<int, string>}>  $modifiers
     * @param  array<string, string>  $imports
     */
    protected function applyColumn(string $table, string $method, array $arguments, array $modifiers, array $imports, string $namespace): void
    {
        $created = $this->columnsFor($method, $arguments, $imports, $namespace);

        if ($created === []) {
            return;
        }

        $columns = $created['columns'];
        $names = array_keys($columns);
        $foreign = null;

        foreach ($modifiers as [$modifier, $args]) {
            switch ($modifier) {
                case 'nullable':
                    $nullable = $this->boolValue($args[0] ?? null, true);

                    foreach ($columns as $name => $column) {
                        $column['nullable'] = $nullable;
                        $columns[$name] = $column;
                    }

                    break;
                case 'default':
                    $default = $this->expressionValue($args[0] ?? 'null');

                    foreach ($columns as $name => $column) {
                        $column['default'] = $default;
                        $columns[$name] = $column;
                    }

                    break;
                case 'useCurrent':
                    foreach ($columns as $name => $column) {
                        $column['default'] = 'CURRENT_TIMESTAMP';
                        $columns[$name] = $column;
                    }

                    break;
                case 'useCurrentOnUpdate':
                    foreach ($columns as $name => $column) {
                        $column['attributes']['on_update'] = 'CURRENT_TIMESTAMP';
                        $columns[$name] = $column;
                    }

                    break;
                case 'unsigned':
                    foreach ($columns as $name => $column) {
                        $column['unsigned'] = true;
                        $columns[$name] = $column;
                    }

                    break;
                case 'autoIncrement':
                    foreach ($columns as $name => $column) {
                        $column['auto_increment'] = true;
                        $columns[$name] = $column;
                    }

                    break;
                case 'comment':
                    $comment = $this->expressionValue($args[0] ?? '');

                    foreach ($columns as $name => $column) {
                        $column['attributes']['comment'] = $comment;
                        $columns[$name] = $column;
                    }

                    break;
                case 'storedAs':
                case 'virtualAs':
                    $generated = $this->expressionValue($args[0] ?? '');

                    foreach ($columns as $name => $column) {
                        $column['attributes']['generated'] = $generated;
                        $columns[$name] = $column;
                    }

                    break;
                case 'primary':
                case 'unique':
                case 'index':
                case 'fullText':
                case 'spatialIndex':
                    if ($this->boolValue($args[0] ?? null, true)) {
                        $name = SourceParser::stringLiteral($args[0] ?? '');
                        $created['indexes'][] = [self::INDEX_METHODS[$modifier], $names, $name];
                    }

                    break;
                case 'constrained':
                    $foreign ??= $this->newForeign($table, $names, SourceParser::stringLiteral($args[2] ?? ''));
                    $column = SourceParser::stringLiteral($args[1] ?? '') ?? 'id';
                    $foreign['references'] = [$column];
                    $foreign['on'] = SourceParser::stringLiteral($args[0] ?? '')
                        ?? $created['references']
                        ?? Str::plural(Str::beforeLast($names[0], '_' . $column));

                    break;
                case 'references':
                    $foreign ??= $this->newForeign($table, $names, null);
                    $foreign['references'] = $this->stringList([$args[0] ?? '']);

                    break;
                case 'on':
                    $foreign ??= $this->newForeign($table, $names, null);
                    $foreign['on'] = SourceParser::stringLiteral($args[0] ?? '');

                    break;
                default:
                    if ($foreign !== null) {
                        $foreign = $this->applyForeignModifiers($foreign, [[$modifier, $args]]);
                    }
            }
        }

        $definition = $this->table($table);

        foreach ($columns as $name => $column) {
            $definition['columns'][$name] = $column;
        }

        $this->tables[$table] = $definition;

        foreach ($created['indexes'] as [$type, $indexColumns, $name]) {
            $this->addIndex($table, $type, $indexColumns, $name);
        }

        if ($foreign !== null) {
            $foreign['references'] = $foreign['references'] !== [] ? $foreign['references'] : ['id'];
            $this->addForeign($table, $foreign);
        }
    }

    /**
     * Columns, indexes and referenced table created by a column method.
     *
     * @param  array<int, string>  $arguments
     * @param  array<string, string>  $imports
     *
     * @return array{columns: array<string, Column>, indexes: array<int, array{0: string, 1: array<int, string>, 2: string|null}>, references: string|null}|array{}
     */
    protected function columnsFor(string $method, array $arguments, array $imports, string $namespace): array
    {
        switch ($method) {
            case 'timestamps':
            case 'nullableTimestamps':
            case 'timestampsTz':
                $type = $method === 'timestampsTz' ? 'timestampTz' : 'timestamp';

                return $this->created([
                    $this->column('created_at', $type, nullable: true),
                    $this->column('updated_at', $type, nullable: true),
                ]);
            case 'softDeletes':
            case 'softDeletesTz':
                $name = SourceParser::stringLiteral($arguments[0] ?? '') ?? 'deleted_at';

                return $this->created([$this->column($name, $method === 'softDeletesTz' ? 'timestampTz' : 'timestamp', nullable: true)]);
            case 'rememberToken':
                return $this->created([$this->column('remember_token', 'string', nullable: true, attributes: ['length' => 100])]);
            case 'morphs':
            case 'nullableMorphs':
            case 'uuidMorphs':
            case 'nullableUuidMorphs':
            case 'ulidMorphs':
            case 'nullableUlidMorphs':
                $name = SourceParser::stringLiteral($arguments[0] ?? '');

                if ($name === null || $name === '') {
                    return [];
                }

                $nullable = str_starts_with($method, 'nullable');
                $idType = match (true) {
                    str_contains($method, 'Uuid') || str_starts_with($method, 'uuid') => 'uuid',
                    str_contains($method, 'Ulid') || str_starts_with($method, 'ulid') => 'ulid',
                    default => 'bigInteger',
                };
                $indexName = SourceParser::stringLiteral($arguments[1] ?? '');

                return $this->created(
                    [
                        $this->column($name . '_type', 'string', nullable: $nullable),
                        $this->column($name . '_id', $idType, nullable: $nullable, unsigned: $idType === 'bigInteger'),
                    ],
                    [['index', [$name . '_type', $name . '_id'], $indexName]],
                );
            case 'foreignIdFor':
                return $this->foreignIdFor($arguments, $imports, $namespace);
        }

        $definition = self::COLUMN_METHODS[$method] ?? null;

        if ($definition === null) {
            return [];
        }

        [$type, $unsigned, $autoIncrement] = $definition;
        $name = SourceParser::stringLiteral($arguments[0] ?? '') ?? self::DEFAULT_NAMES[$method] ?? null;

        if ($name === null || $name === '') {
            return [];
        }

        $attributes = [];

        switch ($method) {
            case 'string':
            case 'char':
                $length = $this->intValue($arguments[1] ?? null);

                if ($length !== null) {
                    $attributes['length'] = $length;
                }

                break;
            case 'decimal':
                $attributes['precision'] = $this->intValue($arguments[1] ?? null) ?? 8;
                $attributes['scale'] = $this->intValue($arguments[2] ?? null) ?? 2;

                break;
            case 'float':
                $precision = $this->intValue($arguments[1] ?? null);

                if ($precision !== null) {
                    $attributes['precision'] = $precision;
                }

                break;
            case 'enum':
            case 'set':
                $attributes['allowed'] = $this->stringList([$arguments[1] ?? '']);

                break;
            case 'vector':
                $dimensions = $this->intValue($arguments[1] ?? null);

                if ($dimensions !== null) {
                    $attributes['dimensions'] = $dimensions;
                }

                break;
            case 'bigInteger':
            case 'integer':
            case 'mediumInteger':
            case 'smallInteger':
            case 'tinyInteger':
            case 'unsignedBigInteger':
            case 'unsignedInteger':
            case 'unsignedMediumInteger':
            case 'unsignedSmallInteger':
            case 'unsignedTinyInteger':
                $autoIncrement = $this->boolValue($arguments[1] ?? null, false);
                $unsigned = $unsigned || $this->boolValue($arguments[2] ?? null, false);

                break;
        }

        return $this->created(
            [$this->column($name, $type, unsigned: $unsigned, autoIncrement: $autoIncrement, attributes: $attributes)],
            $autoIncrement ? [['primary', [$name], null]] : [],
        );
    }

    /**
     * `foreignIdFor(Model::class, 'column')`: the column and table come from the
     * model when it can be loaded, from its class name otherwise.
     *
     * @param  array<int, string>  $arguments
     * @param  array<string, string>  $imports
     *
     * @return array{columns: array<string, Column>, indexes: array<int, array{0: string, 1: array<int, string>, 2: string|null}>, references: string|null}|array{}
     */
    protected function foreignIdFor(array $arguments, array $imports, string $namespace): array
    {
        $expression = trim($arguments[0] ?? '');
        $class = preg_match('/^(\\\\?[A-Za-z_][\w\\\\]*)::class$/', $expression, $match) === 1
            ? SourceParser::resolveClass($match[1], $imports, $namespace)
            : (SourceParser::stringLiteral($expression) ?? '');

        if ($class === '') {
            return [];
        }

        $basename = class_basename($class);
        $column = Str::snake($basename) . '_id';
        $table = Str::snake(Str::pluralStudly($basename));

        try {
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                $model = new $class;
                $column = $model->getForeignKey();
                $table = $model->getTable();
            }
        } catch (Throwable) {
            // Keep the names guessed from the class name.
        }

        $column = SourceParser::stringLiteral($arguments[1] ?? '') ?? $column;

        return $this->created([$this->column($column, 'bigInteger', unsigned: true)], references: $table);
    }

    /**
     * @param  array<int, Column>  $columns
     * @param  array<int, array{0: string, 1: array<int, string>, 2: string|null}>  $indexes
     *
     * @return array{columns: array<string, Column>, indexes: array<int, array{0: string, 1: array<int, string>, 2: string|null}>, references: string|null}
     */
    protected function created(array $columns, array $indexes = [], ?string $references = null): array
    {
        $keyed = [];

        foreach ($columns as $column) {
            $keyed[$column['name']] = $column;
        }

        return ['columns' => $keyed, 'indexes' => $indexes, 'references' => $references];
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @return Column
     */
    protected function column(string $name, string $type, bool $nullable = false, bool $unsigned = false, bool $autoIncrement = false, array $attributes = []): array
    {
        return [
            'name' => $name,
            'type' => $type,
            'nullable' => $nullable,
            'default' => null,
            'unsigned' => $unsigned,
            'auto_increment' => $autoIncrement,
            'attributes' => $attributes,
        ];
    }

    /**
     * @param  array<int, string>  $columns
     *
     * @return ForeignKey
     */
    protected function newForeign(string $table, array $columns, ?string $name): array
    {
        return [
            'name' => $name ?? self::indexName($table, $columns, 'foreign'),
            'columns' => $columns,
            'references' => [],
            'on' => null,
            'on_delete' => null,
            'on_update' => null,
        ];
    }

    /**
     * @param  ForeignKey  $foreign
     * @param  array<int, array{0: string, 1: array<int, string>}>  $calls
     *
     * @return ForeignKey
     */
    protected function applyForeignModifiers(array $foreign, array $calls): array
    {
        foreach ($calls as [$method, $arguments]) {
            if (isset(self::FOREIGN_ACTIONS[$method])) {
                [$key, $action] = self::FOREIGN_ACTIONS[$method];
                $foreign[$key] = $action;

                continue;
            }

            if ($method === 'references') {
                $foreign['references'] = $this->stringList([$arguments[0] ?? '']);
            } elseif ($method === 'on') {
                $foreign['on'] = SourceParser::stringLiteral($arguments[0] ?? '');
            } elseif ($method === 'onDelete') {
                $foreign['on_delete'] = $this->action($arguments[0] ?? '');
            } elseif ($method === 'onUpdate') {
                $foreign['on_update'] = $this->action($arguments[0] ?? '');
            }
        }

        return $foreign;
    }

    protected function action(string $expression): ?string
    {
        $action = SourceParser::stringLiteral($expression);

        return $action !== null && $action !== '' ? strtolower($action) : null;
    }

    /**
     * @param  ForeignKey  $foreign
     */
    protected function addForeign(string $table, array $foreign): void
    {
        if ($foreign['columns'] === [] || $foreign['on'] === null || $foreign['on'] === '') {
            return;
        }

        $definition = $this->table($table);
        $definition['foreign_keys'] = array_values(array_filter(
            $definition['foreign_keys'],
            fn (array $existing): bool => $existing['name'] !== $foreign['name'],
        ));
        $definition['foreign_keys'][] = $foreign;

        $this->tables[$table] = $definition;
    }

    /**
     * @param  array<int, string>  $columns
     */
    protected function addIndex(string $table, string $type, array $columns, ?string $name): void
    {
        if ($columns === []) {
            return;
        }

        $name ??= self::indexName($table, $columns, $type);

        $definition = $this->table($table);
        $definition['indexes'] = array_values(array_filter(
            $definition['indexes'],
            fn (array $existing): bool => $existing['name'] !== $name && ($type !== 'primary' || $existing['type'] !== 'primary'),
        ));
        $definition['indexes'][] = ['name' => $name, 'type' => $type, 'columns' => $columns];

        $this->tables[$table] = $definition;
    }

    /**
     * Blueprint calls that are neither a column nor an index: drops, renames, comments.
     *
     * @param  array<int, string>  $arguments
     */
    protected function applyTableCommand(string $table, string $method, array $arguments): void
    {
        if (isset(self::DROP_INDEX_METHODS[$method])) {
            $this->dropIndex($table, self::DROP_INDEX_METHODS[$method], $arguments[0] ?? null);

            return;
        }

        switch ($method) {
            case 'dropColumn':
                $this->dropColumns($table, $this->stringList($arguments));

                break;
            case 'renameColumn':
                $this->renameColumn($table, SourceParser::stringLiteral($arguments[0] ?? ''), SourceParser::stringLiteral($arguments[1] ?? ''));

                break;
            case 'dropForeign':
                $this->dropForeign($table, $arguments[0] ?? null);

                break;
            case 'dropConstrainedForeignId':
                $column = SourceParser::stringLiteral($arguments[0] ?? '');

                if ($column !== null) {
                    $this->dropForeign($table, "['" . $column . "']");
                    $this->dropColumns($table, [$column]);
                }

                break;
            case 'renameIndex':
                $from = SourceParser::stringLiteral($arguments[0] ?? '');
                $to = SourceParser::stringLiteral($arguments[1] ?? '');

                if ($to === null || $to === '' || ! isset($this->tables[$table])) {
                    break;
                }

                $definition = $this->tables[$table];

                foreach ($definition['indexes'] as $key => $index) {
                    if ($index['name'] === $from) {
                        $index['name'] = $to;
                        $definition['indexes'][$key] = $index;
                    }
                }

                $this->tables[$table] = $definition;

                break;
            case 'dropTimestamps':
            case 'dropTimestampsTz':
                $this->dropColumns($table, ['created_at', 'updated_at']);

                break;
            case 'dropSoftDeletes':
            case 'dropSoftDeletesTz':
                $this->dropColumns($table, [SourceParser::stringLiteral($arguments[0] ?? '') ?? 'deleted_at']);

                break;
            case 'dropRememberToken':
                $this->dropColumns($table, ['remember_token']);

                break;
            case 'dropMorphs':
                $name = SourceParser::stringLiteral($arguments[0] ?? '');

                if ($name !== null && $name !== '') {
                    $this->dropColumns($table, [$name . '_type', $name . '_id']);
                }

                break;
            case 'comment':
                $definition = $this->table($table);
                $definition['comment'] = SourceParser::stringLiteral($arguments[0] ?? '');
                $this->tables[$table] = $definition;

                break;
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    protected function dropColumns(string $table, array $columns): void
    {
        if (! isset($this->tables[$table]) || $columns === []) {
            return;
        }

        $definition = $this->tables[$table];

        foreach ($columns as $column) {
            unset($definition['columns'][$column]);
        }

        $definition['indexes'] = array_values(array_filter(
            $definition['indexes'],
            fn (array $index): bool => array_intersect($index['columns'], $columns) === [],
        ));
        $definition['foreign_keys'] = array_values(array_filter(
            $definition['foreign_keys'],
            fn (array $foreign): bool => array_intersect($foreign['columns'], $columns) === [],
        ));

        $this->tables[$table] = $definition;
    }

    protected function renameColumn(string $table, ?string $from, ?string $to): void
    {
        if ($from === null || $to === null || $to === '' || ! isset($this->tables[$table]['columns'][$from])) {
            return;
        }

        $definition = $this->tables[$table];
        $columns = [];

        foreach ($definition['columns'] as $name => $column) {
            if ($name === $from) {
                $column['name'] = $to;
                $name = $to;
            }

            $columns[$name] = $column;
        }

        $definition['columns'] = $columns;
        $rename = fn (string $column): string => $column === $from ? $to : $column;

        foreach ($definition['indexes'] as $key => $index) {
            $index['columns'] = array_map($rename, $index['columns']);
            $definition['indexes'][$key] = $index;
        }

        foreach ($definition['foreign_keys'] as $key => $foreign) {
            $foreign['columns'] = array_map($rename, $foreign['columns']);
            $definition['foreign_keys'][$key] = $foreign;
        }

        $this->tables[$table] = $definition;

        $tables = [];

        foreach ($this->tables as $name => $other) {
            foreach ($other['foreign_keys'] as $key => $foreign) {
                if ($foreign['on'] === $table) {
                    $foreign['references'] = array_map($rename, $foreign['references']);
                    $other['foreign_keys'][$key] = $foreign;
                }
            }

            $tables[$name] = $other;
        }

        $this->tables = $tables;
    }

    /**
     * Drop an index by name, or by the columns it was created on (array argument).
     */
    protected function dropIndex(string $table, string $type, ?string $argument): void
    {
        $name = $this->droppedName($table, $type, $argument);

        if (! isset($this->tables[$table])) {
            return;
        }

        $definition = $this->tables[$table];
        $definition['indexes'] = array_values(array_filter(
            $definition['indexes'],
            fn (array $index): bool => $type === 'primary'
                ? $index['type'] !== 'primary'
                : $index['name'] !== $name,
        ));

        $this->tables[$table] = $definition;
    }

    protected function dropForeign(string $table, ?string $argument): void
    {
        $name = $this->droppedName($table, 'foreign', $argument);

        if (! isset($this->tables[$table])) {
            return;
        }

        $definition = $this->tables[$table];
        $definition['foreign_keys'] = array_values(array_filter(
            $definition['foreign_keys'],
            fn (array $foreign): bool => $foreign['name'] !== $name,
        ));

        $this->tables[$table] = $definition;
    }

    protected function droppedName(string $table, string $type, ?string $argument): ?string
    {
        if ($argument === null) {
            return null;
        }

        $argument = trim($argument);

        if (str_starts_with($argument, '[') || str_starts_with($argument, 'array')) {
            return self::indexName($table, $this->stringList([$argument]), $type);
        }

        return SourceParser::stringLiteral($argument);
    }

    /**
     * String literals of a list of arguments, array literals being flattened.
     *
     * @param  array<int, string>  $arguments
     *
     * @return array<int, string>
     */
    protected function stringList(array $arguments): array
    {
        $values = [];

        foreach ($arguments as $argument) {
            $argument = trim($argument);

            if (preg_match('/^(?:\[(.*)\]|array\s*\((.*)\))$/s', $argument, $match) === 1) {
                $inner = ($match[2] ?? '') !== '' ? $match[2] : $match[1];

                foreach (SourceParser::splitTopLevel($inner) as $element) {
                    $value = SourceParser::stringLiteral($element);

                    if ($value !== null && $value !== '') {
                        $values[] = $value;
                    }
                }

                continue;
            }

            $value = SourceParser::stringLiteral($argument);

            if ($value !== null && $value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Value of a literal argument as text: the content of a string literal, the
     * expression as written otherwise (`0`, `false`, `DB::raw('now()')`).
     */
    protected function expressionValue(string $expression): ?string
    {
        $expression = trim($expression);

        if (strtolower($expression) === 'null') {
            return null;
        }

        return SourceParser::stringLiteral($expression) ?? $expression;
    }

    protected function boolValue(?string $expression, bool $default): bool
    {
        return match (strtolower(trim((string) $expression))) {
            'true' => true,
            'false' => false,
            default => $default,
        };
    }

    protected function intValue(?string $expression): ?int
    {
        $expression = trim((string) $expression);

        return preg_match('/^\d+$/', $expression) === 1 ? (int) $expression : null;
    }

    /**
     * Offset of the bracket closing the one at $open, strings being skipped.
     */
    public static function closing(string $source, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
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
                $depth--;

                if ($depth === 0) {
                    return $i;
                }

                if ($depth < 0) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Blank out the comments of a PHP source, keeping offsets and line numbers.
     */
    public static function stripComments(string $source): string
    {
        $length = strlen($source);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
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

                continue;
            }

            $next = $i + 1 < $length ? $source[$i + 1] : '';
            $end = null;

            if ($char === '/' && $next === '*') {
                $close = strpos($source, '*/', $i + 2);
                $end = $close === false ? $length : $close + 2;
            } elseif (($char === '/' && $next === '/') || ($char === '#' && $next !== '[')) {
                $newline = strpos($source, "\n", $i);
                $end = $newline === false ? $length : $newline;
            }

            if ($end === null) {
                continue;
            }

            for ($j = $i; $j < $end; $j++) {
                if ($source[$j] !== "\n") {
                    $source[$j] = ' ';
                }
            }

            $i = $end - 1;
        }

        return $source;
    }
}
