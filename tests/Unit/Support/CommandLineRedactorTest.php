<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use LaravelAtlas\Mappers\ScheduleMapper;
use LaravelAtlas\Support\CommandLineRedactor;

describe('CommandLineRedactor', function (): void {
    test('it masks credentials', function (string $command, string $expected): void {
        expect(CommandLineRedactor::redact($command))->toBe($expected);
    })->with([
        'option with equals' => ['backup:run --password=S3cret', 'backup:run --password=********'],
        'quoted option' => ["backup:push --token='tok_live_123'", 'backup:push --token=********'],
        'double quoted option' => ['sync --api-key="abc def"', 'sync --api-key=********'],
        'option with space' => ['deploy --secret abc123 --force', 'deploy --secret ******** --force'],
        'environment assignment' => ['PGPASSWORD=hunter2 pg_dump app', 'PGPASSWORD=******** pg_dump app'],
        'url credentials' => ['curl https://user:p4ss@example.com/hook', 'curl https://user:********@example.com/hook'],
        'mysql short password' => ['mysqldump -u root -pS3cret app > /tmp/app.sql', 'mysqldump -u root -p******** app > /tmp/app.sql'],
        'mysql quoted short password' => ["mysql -u root -p'S3 cret' app", 'mysql -u root -p******** app'],
    ]);

    test('it keeps command lines without credentials', function (string $command): void {
        expect(CommandLineRedactor::redact($command))->toBe($command);
    })->with([
        'artisan command' => ["'/usr/bin/php' 'artisan' reports:send --force"],
        'port option' => ['mysqldump -u root -P 3306 app'],
        'flag without value' => ['cache:clear --token-check'],
        'short p outside mysql' => ['mkdir -p /tmp/dir'],
        'value containing a sensitive word' => ['tool -x my-passphrase-file app'],
        'url without password' => ['curl https://example.com/hook'],
    ]);
});

describe('ScheduleMapper redaction', function (): void {
    test('it masks credentials in exec and artisan targets', function (): void {
        $schedule = new Schedule;
        $schedule->exec('mysqldump -u root -pS3cr3t-DB-pass app > /backups/app.sql')->daily();
        $schedule->command('backup:push', ['--token' => 'tok_live_ABCDEF123456', '--force'])->hourly();

        $tasks = (new ScheduleMapper($schedule))->scan()['data'];
        $exported = json_encode($tasks, JSON_THROW_ON_ERROR);

        expect($exported)->not->toContain('S3cr3t-DB-pass')
            ->not->toContain('tok_live_ABCDEF123456')
            ->and($tasks[0]['type'])->toBe('exec')
            ->and($tasks[0]['target'])->toBe('mysqldump -u root -p******** app > /backups/app.sql')
            ->and($tasks[0]['name'])->toBe('mysqldump -u root -p******** app > /backups/app.sql')
            ->and($tasks[1]['type'])->toBe('command')
            ->and($tasks[1]['target'])->toBe('backup:push --token=******** --force');
    });
});
