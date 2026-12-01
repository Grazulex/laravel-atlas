<?php

declare(strict_types=1);

use LaravelAtlas\AtlasManager;
use LaravelAtlas\Exporters\AtlasExportManager;
use LaravelAtlas\Facades\Atlas;
use LaravelAtlas\Mappers\SchemaMapper;
use LaravelAtlas\Support\MermaidErd;
use LaravelAtlas\Support\MigrationParser;

function schemaFixture(string $path = ''): string
{
    return __DIR__ . '/../../Fixtures/Migrations' . ($path !== '' ? '/' . $path : '');
}

/**
 * @param  array<string, mixed>  $options
 *
 * @return array<string, mixed>
 */
function scanFixtureSchema(array $options = []): array
{
    return (new SchemaMapper)->scan($options + ['migration_paths' => [schemaFixture()]]);
}

/**
 * @param  array<string, mixed>  $result
 *
 * @return array<string, mixed>
 */
function findSchemaTable(array $result, string $name): array
{
    foreach ($result['data'] as $table) {
        if ($table['name'] === $name) {
            return $table;
        }
    }

    throw new RuntimeException("Table [{$name}] not found");
}

/**
 * @param  array<string, mixed>  $table
 *
 * @return array<string, mixed>
 */
function findSchemaColumn(array $table, string $name): array
{
    foreach ($table['columns'] as $column) {
        if ($column['name'] === $name) {
            return $column;
        }
    }

    throw new RuntimeException("Column [{$name}] not found");
}

describe('SchemaMapper', function (): void {
    test('it has correct type', function (): void {
        expect((new SchemaMapper)->type())->toBe('schema');
    });

    test('it is registered on the atlas manager', function (): void {
        expect((new AtlasManager)->registry()->get('schema'))->toBeInstanceOf(SchemaMapper::class);
    });

    test('it returns an empty schema when the directory does not exist', function (): void {
        $result = (new SchemaMapper)->scan(['migration_paths' => [schemaFixture('missing')]]);

        expect($result)->toBe([
            'type' => 'schema',
            'count' => 0,
            'data' => [],
            'migrations' => [],
            'unresolved' => [],
            'mermaid' => 'erDiagram',
        ]);
    });

    test('it replays the migrations in file name order', function (): void {
        $result = scanFixtureSchema();

        expect(array_column($result['data'], 'name'))->toBe(['teams', 'users', 'activity_logs', 'posts', 'post_tag', 'payments'])
            ->and($result['count'])->toBe(6)
            ->and(array_column($result['migrations'], 'name'))->toBe([
                '2024_01_01_000000_create_teams_table',
                '2024_01_01_000001_create_users_table',
                '2024_01_02_000000_create_posts_table',
                '2024_01_03_000000_alter_tables',
            ]);
    });

    test('it maps columns with their type, modifiers and keys', function (): void {
        $teams = findSchemaTable(scanFixtureSchema(), 'teams');

        expect(array_column($teams['columns'], 'name'))->toBe(['id', 'name', 'slug', 'created_at', 'updated_at'])
            ->and($teams['primary_key'])->toBe(['id'])
            ->and(findSchemaColumn($teams, 'id'))->toMatchArray([
                'type' => 'bigInteger',
                'nullable' => false,
                'unsigned' => true,
                'auto_increment' => true,
                'primary' => true,
                'unique' => false,
                'foreign' => null,
            ])
            ->and(findSchemaColumn($teams, 'name')['attributes'])->toBe(['length' => 100])
            ->and(findSchemaColumn($teams, 'slug')['unique'])->toBeTrue()
            ->and(findSchemaColumn($teams, 'created_at'))->toMatchArray(['type' => 'timestamp', 'nullable' => true])
            ->and($teams['indexes'])->toContain(['name' => 'teams_slug_unique', 'type' => 'unique', 'columns' => ['slug']]);
    });

    test('it ignores commented out code and the down method', function (): void {
        $users = findSchemaTable(scanFixtureSchema(), 'users');
        $columns = array_column($users['columns'], 'name');

        expect($columns)->not->toContain('commented_out')
            ->and($columns)->not->toContain('also_commented_out')
            ->and($columns)->toBe([
                'id', 'team_id', 'full_name', 'email', 'role', 'remember_token',
                'created_at', 'updated_at', 'deleted_at', 'locale',
            ]);
    });

    test('it applies defaults, enums and helper columns', function (): void {
        $users = findSchemaTable(scanFixtureSchema(), 'users');

        expect(findSchemaColumn($users, 'role'))->toMatchArray([
            'type' => 'enum',
            'default' => 'member',
            'attributes' => ['allowed' => ['admin', 'member']],
        ])
            ->and(findSchemaColumn($users, 'remember_token'))->toMatchArray(['type' => 'string', 'nullable' => true])
            ->and(findSchemaColumn($users, 'deleted_at'))->toMatchArray(['type' => 'timestamp', 'nullable' => true])
            ->and(findSchemaColumn($users, 'locale'))->toMatchArray(['default' => 'en', 'attributes' => ['length' => 5]]);
    });

    test('it maps foreign keys from constrained columns', function (): void {
        $users = findSchemaTable(scanFixtureSchema(), 'users');

        expect($users['foreign_keys'])->toBe([[
            'name' => 'users_team_id_foreign',
            'columns' => ['team_id'],
            'references' => ['id'],
            'on' => 'teams',
            'on_delete' => 'set null',
            'on_update' => null,
        ]])
            ->and(findSchemaColumn($users, 'team_id'))->toMatchArray([
                'nullable' => true,
                'unsigned' => true,
                'foreign' => 'teams.id',
            ]);
    });

    test('it maps table level foreign keys, indexes and morph columns', function (): void {
        $posts = findSchemaTable(scanFixtureSchema(), 'posts');

        expect($posts['foreign_keys'])->toBe([[
            'name' => 'posts_author_fk',
            'columns' => ['author_id'],
            'references' => ['id'],
            'on' => 'users',
            'on_delete' => 'cascade',
            'on_update' => null,
        ]])
            ->and(array_column($posts['indexes'], 'name'))->toBe([
                'posts_id_primary',
                'posts_subject_type_subject_id_index',
                'posts_published_index',
            ])
            ->and(findSchemaColumn($posts, 'subject_type')['type'])->toBe('string')
            ->and(findSchemaColumn($posts, 'subject_id')['type'])->toBe('bigInteger')
            ->and(findSchemaColumn($posts, 'title')['attributes'])->toBe(['comment' => 'Shown in lists'])
            ->and(findSchemaColumn($posts, 'published'))->toMatchArray(['type' => 'boolean', 'default' => 'false']);
    });

    test('it reads arrow function blueprints and guesses constrained tables', function (): void {
        $pivot = findSchemaTable(scanFixtureSchema(), 'post_tag');

        expect($pivot['foreign_keys'][0])->toMatchArray([
            'columns' => ['post_id'],
            'on' => 'posts',
            'on_delete' => 'cascade',
        ]);
    });

    test('it resolves foreign ids declared for a model', function (): void {
        $payments = findSchemaTable(scanFixtureSchema(), 'payments');

        expect(array_column($payments['columns'], 'name'))->toBe(['id', 'invoice_id', 'buyer_id'])
            ->and(array_column($payments['foreign_keys'], 'on', 'name'))->toBe([
                'payments_invoice_id_foreign' => 'invoices',
                'payments_buyer_id_foreign' => 'customers',
            ]);
    });

    test('it follows renamed and dropped tables', function (): void {
        $result = scanFixtureSchema();

        expect(array_column($result['data'], 'name'))->not->toContain('legacy_logs')
            ->and(array_column($result['data'], 'name'))->not->toContain('temporary_imports')
            ->and(array_column(findSchemaTable($result, 'activity_logs')['columns'], 'name'))->toBe(['id', 'message'])
            ->and(findSchemaTable($result, 'users')['migrations'])->toBe([
                '2024_01_01_000001_create_users_table',
                '2024_01_03_000000_alter_tables',
            ]);
    });

    test('it reports schema calls with a dynamic table name', function (): void {
        $result = scanFixtureSchema();

        expect($result['unresolved'])->toHaveCount(1)
            ->and($result['unresolved'][0])->toMatchArray([
                'migration' => '2024_01_03_000000_alter_tables',
                'line' => 35,
                'call' => 'Schema::create',
                'expression' => '$this->tableName()',
            ]);
    });

    test('it renders the schema as a mermaid entity relationship diagram', function (): void {
        $mermaid = scanFixtureSchema()['mermaid'];

        expect($mermaid)->toStartWith('erDiagram')
            ->and($mermaid)->toContain('    users {')
            ->and($mermaid)->toContain('        bigInteger id PK')
            ->and($mermaid)->toContain('        bigInteger team_id FK "nullable"')
            ->and($mermaid)->toContain('        string email UK')
            ->and($mermaid)->toContain('    teams |o--o{ users : "team_id"')
            ->and($mermaid)->toContain('    users ||--o{ posts : "author_id"')
            ->and($mermaid)->toContain('    posts ||--o{ post_tag : "post_id"');
    });

    test('it drops guarded keys when the include options are turned off', function (): void {
        $result = scanFixtureSchema([
            'include_columns' => false,
            'include_indexes' => false,
            'include_foreign_keys' => false,
            'include_migrations' => false,
            'include_diagram' => false,
        ]);

        expect($result)->not->toHaveKeys(['mermaid', 'migrations'])
            ->and($result['data'][0])->not->toHaveKeys(['columns', 'indexes', 'foreign_keys', 'migrations'])
            ->and($result['data'][0])->toHaveKeys(['name', 'comment', 'primary_key']);
    });

    test('it reads the migration paths from the configuration', function (): void {
        config(['atlas.paths.migrations' => [schemaFixture()]]);

        expect((new SchemaMapper)->scan()['count'])->toBe(6);
    });

    test('it is available through the facade and the markdown export', function (): void {
        $options = ['migration_paths' => [schemaFixture()]];

        expect(Atlas::scan('schema', $options)['type'])->toBe('schema');

        $markdown = AtlasExportManager::export('schema', 'markdown', $options);

        expect($markdown)->toContain('## Schema')
            ->and($markdown)->toContain("```mermaid\nerDiagram")
            ->and($markdown)->toContain('### users');
    });
});

describe('MigrationParser', function (): void {
    test('it builds index names like Laravel', function (): void {
        expect(MigrationParser::indexName('users', ['team_id'], 'foreign'))->toBe('users_team_id_foreign')
            ->and(MigrationParser::indexName('blog.posts', ['title', 'created-at'], 'index'))->toBe('blog_posts_title_created_at_index');
    });

    test('it blanks comments without moving the code', function (): void {
        $source = "<?php\n// note: it's\n\$a = '// kept'; /* gone\n */ \$b = 1; # hash\n#[Attribute]\n";
        $stripped = MigrationParser::stripComments($source);

        expect(strlen($stripped))->toBe(strlen($source))
            ->and(substr_count($stripped, "\n"))->toBe(substr_count($source, "\n"))
            ->and($stripped)->toContain("\$a = '// kept';")
            ->and($stripped)->toContain('$b = 1;')
            ->and($stripped)->toContain('#[Attribute]')
            ->and($stripped)->not->toContain('note')
            ->and($stripped)->not->toContain('gone')
            ->and($stripped)->not->toContain('hash');
    });

    test('it skips files it cannot read', function (): void {
        expect((new MigrationParser)->parse([schemaFixture('missing.php')]))->toBe([
            'tables' => [],
            'unresolved' => [],
            'migrations' => [],
        ]);
    });
});

describe('MermaidErd', function (): void {
    test('it marks one to one relationships and sanitizes identifiers', function (): void {
        $mermaid = MermaidErd::render([
            [
                'name' => 'user-profiles',
                'columns' => [
                    ['name' => 'user_id', 'type' => 'bigInteger', 'nullable' => false, 'primary' => false, 'unique' => true, 'foreign' => 'users.id'],
                ],
                'indexes' => [['name' => 'user_profiles_user_id_unique', 'type' => 'unique', 'columns' => ['user_id']]],
                'foreign_keys' => [['name' => 'fk', 'columns' => ['user_id'], 'references' => ['id'], 'on' => 'users']],
            ],
        ]);

        expect($mermaid)->toBe(implode("\n", [
            'erDiagram',
            '    user_profiles {',
            '        bigInteger user_id FK, UK',
            '    }',
            '    users ||--o| user_profiles : "user_id"',
        ]));
    });
});
