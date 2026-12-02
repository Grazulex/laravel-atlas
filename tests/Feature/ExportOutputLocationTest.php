<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

afterEach(function (): void {
    File::deleteDirectory(public_path('atlas'));
    File::deleteDirectory(storage_path('atlas'));
    File::deleteDirectory(storage_path('atlas-custom'));
});

it('writes the default export outside the public directory', function (string $format, string $extension): void {
    $this->artisan('atlas:export', ['--format' => $format])->assertSuccessful();

    expect(storage_path("atlas/export.{$extension}"))->toBeFile()
        ->and(public_path("atlas/export.{$extension}"))->not->toBeFile();
})->with([
    'html' => ['html', 'html'],
    'json' => ['json', 'json'],
    'markdown' => ['markdown', 'md'],
]);

it('writes the default export of a single type outside the public directory', function (): void {
    $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'json'])->assertSuccessful();

    expect(storage_path('atlas/routes.json'))->toBeFile()
        ->and(public_path('atlas/routes.json'))->not->toBeFile();
});

it('uses the configured output directory', function (): void {
    config()->set('atlas.generation.output_path', storage_path('atlas-custom'));

    $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'json'])->assertSuccessful();

    expect(storage_path('atlas-custom/routes.json'))->toBeFile();
});

it('falls back to storage/atlas when the configured directory is empty', function (): void {
    config()->set('atlas.generation.output_path', '');

    $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'json'])->assertSuccessful();

    expect(storage_path('atlas/routes.json'))->toBeFile();
});

it('keeps the blade export in resources/views by default', function (): void {
    $file = resource_path('views/atlas/routes.blade.php');

    try {
        $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'blade'])->assertSuccessful();

        expect($file)->toBeFile();
    } finally {
        File::deleteDirectory(resource_path('views/atlas'));
    }
});

it('still writes to an explicit output path inside public, with a warning', function (): void {
    $file = public_path('atlas/map.json');

    $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'json', '--output' => $file])
        ->expectsOutputToContain('inside the public directory')
        ->assertSuccessful();

    expect($file)->toBeFile();
});

it('does not warn for an export outside the public directory', function (): void {
    $this->artisan('atlas:export', ['--type' => 'routes', '--format' => 'json'])
        ->doesntExpectOutputToContain('inside the public directory')
        ->assertSuccessful();
});
