<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Inertia\Controller as InertiaController;
use LaravelAtlas\AtlasManager;
use LaravelAtlas\Exporters\AtlasExportManager;
use LaravelAtlas\Facades\Atlas;
use LaravelAtlas\Mappers\InertiaMapper;
use Tests\Fixtures\Frontend\Controllers\OrderController;
use Tests\Fixtures\Frontend\Models\Customer;
use Tests\Fixtures\Frontend\Models\Order;

require_once __DIR__ . '/../../Fixtures/Frontend/Stubs/Inertia/Controller.php';

function inertiaFixture(string $path = ''): string
{
    return __DIR__ . '/../../Fixtures/Frontend' . ($path !== '' ? '/' . $path : '');
}

/**
 * @param  array<string, mixed>  $options
 *
 * @return array<string, mixed>
 */
function scanFixtureInertia(array $options = []): array
{
    return (new InertiaMapper)->scan($options + [
        'pages_paths' => [inertiaFixture('js/Pages')],
        'controller_paths' => [inertiaFixture('Controllers')],
    ]);
}

/**
 * @param  array<string, mixed>  $result
 *
 * @return array<string, mixed>
 */
function findInertiaPage(array $result, string $name): array
{
    foreach ($result['data'] as $page) {
        if ($page['name'] === $name) {
            return $page;
        }
    }

    throw new RuntimeException("Inertia page [{$name}] not found");
}

describe('InertiaMapper', function (): void {
    test('it has correct type', function (): void {
        expect((new InertiaMapper)->type())->toBe('inertia');
    });

    test('it is registered on the atlas manager', function (): void {
        expect((new AtlasManager)->registry()->get('inertia'))->toBeInstanceOf(InertiaMapper::class);
    });

    test('it returns an empty map when the directories do not exist', function (): void {
        $result = (new InertiaMapper)->scan([
            'pages_paths' => [inertiaFixture('missing')],
            'controller_paths' => [inertiaFixture('missing')],
        ]);

        expect($result)->toBe(['type' => 'inertia', 'count' => 0, 'data' => [], 'unresolved' => []]);
    });

    test('it maps the page components sorted by name', function (): void {
        $result = scanFixtureInertia();

        expect($result['count'])->toBe(4)
            ->and(array_column($result['data'], 'name'))->toBe(['About', 'Dashboard', 'Orders/Edit', 'Orders/Index']);
    });

    test('it describes the page files and their framework', function (): void {
        $result = scanFixtureInertia();

        expect(findInertiaPage($result, 'Orders/Index'))->toMatchArray([
            'file' => realpath(inertiaFixture('js/Pages/Orders/Index.vue')),
            'exists' => true,
            'framework' => 'vue',
        ])
            ->and(findInertiaPage($result, 'Dashboard')['framework'])->toBe('react')
            ->and(findInertiaPage($result, 'About')['framework'])->toBe('svelte');
    });

    test('it links pages to the controllers rendering them and their models', function (): void {
        $result = scanFixtureInertia();
        $index = findInertiaPage($result, 'Orders/Index');

        expect($index['controllers'])->toBe([OrderController::class . '@index'])
            ->and($index['models'])->toBe([Order::class])
            ->and($index['renders'])->toHaveCount(1)
            ->and($index['renders'][0])->toMatchArray([
                'controller' => OrderController::class,
                'method' => 'index',
                'file' => realpath(inertiaFixture('Controllers/OrderController.php')),
                'props' => ['orders', 'filters'],
                'models' => [Order::class],
            ])
            ->and($index['renders'][0]['line'])->toBeInt();
    });

    test('it reports rendered pages without a component file', function (): void {
        $edit = findInertiaPage(scanFixtureInertia(), 'Orders/Edit');

        expect($edit)->toMatchArray([
            'file' => null,
            'exists' => false,
            'framework' => null,
            'controllers' => [OrderController::class . '@edit'],
            'models' => [Order::class, Customer::class],
        ])
            ->and($edit['renders'][0]['props'])->toBe(['order', 'customer']);
    });

    test('it keeps pages nothing renders', function (): void {
        expect(findInertiaPage(scanFixtureInertia(), 'Dashboard'))->toMatchArray([
            'controllers' => [],
            'models' => [],
            'routes' => [],
            'renders' => [],
        ]);
    });

    test('it ignores type declaration files', function (): void {
        expect(array_column(scanFixtureInertia()['data'], 'name'))->not->toContain('types.d');
    });

    test('it reports renders with a dynamic page name', function (): void {
        $unresolved = scanFixtureInertia()['unresolved'];

        expect($unresolved)->toHaveCount(1)
            ->and($unresolved[0])->toMatchArray([
                'controller' => OrderController::class,
                'method' => 'preview',
                'expression' => '$page',
            ]);
    });

    test('it links the routes of the controller actions', function (): void {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');

        expect(findInertiaPage(scanFixtureInertia(), 'Orders/Index')['routes'])->toBe([[
            'uri' => 'orders',
            'methods' => ['GET', 'HEAD'],
            'name' => 'orders.index',
            'source' => 'controller',
            'props' => ['orders', 'filters'],
        ]]);
    });

    test('it links pages served by Route::inertia()', function (): void {
        Route::match(['GET', 'HEAD'], '/about', '\\' . InertiaController::class)
            ->defaults('component', 'About')
            ->defaults('props', ['team' => []])
            ->name('about');

        Route::match(['GET', 'HEAD'], '/terms', '\\' . InertiaController::class)
            ->defaults('component', 'Legal/Terms');

        $result = scanFixtureInertia();

        expect(findInertiaPage($result, 'About')['routes'])->toBe([[
            'uri' => 'about',
            'methods' => ['GET', 'HEAD'],
            'name' => 'about',
            'source' => 'route',
            'props' => ['team'],
        ]])
            ->and(findInertiaPage($result, 'Legal/Terms'))->toMatchArray([
                'exists' => false,
                'controllers' => [],
            ])
            ->and(findInertiaPage($result, 'Legal/Terms')['routes'][0]['uri'])->toBe('terms');
    });

    test('include_renders drops the render details', function (): void {
        $result = scanFixtureInertia(['include_renders' => false]);
        $index = findInertiaPage($result, 'Orders/Index');

        expect($result)->not->toHaveKey('unresolved')
            ->and($index)->not->toHaveKey('renders')
            ->and($index['controllers'])->toBe([OrderController::class . '@index']);
    });

    test('it can be scanned through the facade', function (): void {
        $result = Atlas::scan('inertia', [
            'pages_paths' => [inertiaFixture('js/Pages')],
            'controller_paths' => [inertiaFixture('Controllers')],
        ]);

        expect($result['type'])->toBe('inertia')
            ->and($result['count'])->toBe(4);
    });

    test('inertia pages are part of the full export', function (): void {
        expect(AtlasExportManager::exportAll('markdown'))->toContain('## Inertia');
    });
});
