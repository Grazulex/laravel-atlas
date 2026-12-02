<?php

declare(strict_types=1);

namespace LaravelAtlas\Console\Commands;

use Illuminate\Console\Command;
use LaravelAtlas\Exporters\AtlasExportManager;
use Throwable;

class AtlasExportCommand extends Command
{
    protected $signature = 'atlas:export {--type= : Filter to a specific component type (models, routes, etc.) or "all" for all components} {--format=html : Export format (html, json, markdown, pdf, blade)} {--output= : Output file path (default: the atlas.generation.output_path directory, storage/atlas)}';

    protected $description = 'Export all components or filter to a specific type to a chosen format (HTML, JSON, Markdown, PDF, Blade)';

    public function handle(): int
    {
        $type = $this->option('type');
        $format = $this->option('format') ?? 'html';

        $output = $this->option('output') ?? ($format === 'blade' ? resource_path('views/atlas/export.blade.php') : $this->defaultOutputPath('export.' . $this->extensionFor($format)));

        if ($type && $type !== 'all') {
            $this->info("🔍 Exporting {$type} as {$format}...");
            $output = $this->option('output') ?? ($format === 'blade' ? resource_path("views/atlas/{$type}.blade.php") : $this->defaultOutputPath("{$type}." . $this->extensionFor($format)));
        } else {
            $this->info("🔍 Exporting all components as {$format}...");
        }

        try {
            if ($type && $type !== 'all') {
                // Export d'un type spécifique
                $content = AtlasExportManager::export($type, $format);
            } else {
                // Export de tous les composants (type=null ou type=all)
                $content = AtlasExportManager::exportAll($format);
            }
        } catch (Throwable $e) {
            $this->error('❌ Export failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->ensureDirectory(dirname($output));
        file_put_contents($output, $content);

        $this->info("✅ Exported to: {$output}");

        if ($this->isPubliclyServed($output)) {
            $this->warn('⚠️  This file is inside the public directory: anyone who can reach the application can download it.');
        }

        return self::SUCCESS;
    }

    protected function extensionFor(string $format): string
    {
        return match ($format) {
            'markdown' => 'md',
            default => $format,
        };
    }

    /**
     * Default location of an export: the configured output directory
     * (`atlas.generation.output_path`, storage/atlas by default), which
     * is not served by the web server.
     */
    protected function defaultOutputPath(string $filename): string
    {
        $directory = config('atlas.generation.output_path');

        if (! is_string($directory) || $directory === '') {
            $directory = storage_path('atlas');
        }

        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $filename;
    }

    protected function isPubliclyServed(string $path): bool
    {
        $public = realpath(public_path());
        $file = realpath($path);

        if ($public === false || $file === false) {
            return false;
        }

        return str_starts_with($file, rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    protected function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            mkdir($dir, recursive: true);
        }
    }
}
