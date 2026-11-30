<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LaravelAtlas\AtlasManager;
use LaravelAtlas\Exporters\AtlasExportManager;
use LaravelAtlas\Facades\Atlas;
use LaravelAtlas\Mappers\LivewireMapper;
use Tests\Fixtures\Frontend\Controllers\DashboardController;
use Tests\Fixtures\Frontend\Controllers\OrderController;
use Tests\Fixtures\Frontend\Livewire\Counter;
use Tests\Fixtures\Frontend\Livewire\Orders\ShowOrder;
use Tests\Fixtures\Frontend\Livewire\Support\Formatter;
use Tests\Fixtures\Frontend\Models\Customer;
use Tests\Fixtures\Frontend\Models\Order;

require_once __DIR__ . '/../../Fixtures/Frontend/Stubs/Livewire/Component.php';

function livewireFixture(string $path = ''): string
{
    return __DIR__ . '/../../Fixtures/Frontend' . ($path !== '' ? '/' . $path : '');
}

/**
 * @param  array<string, mixed>  $options
 *
 * @return array<string, mixed>
 */
function scanFixtureLivewire(array $options = []): array
{
    return (new LivewireMapper)->scan($options + [
        'paths' => [livewireFixture('Livewire')],
        'view_paths' => [livewireFixture('views')],
        'controller_paths' => [livewireFixture('Controllers')],
    ]);
}

/**
 * @param  array<string, mixed>  $result
 *
 * @return array<string, mixed>
 */
function findLivewireComponent(array $result, string $class): array
{
    foreach ($result['data'] as $component) {
        if ($component['class'] === $class) {
            return $component;
        }
    }

    throw new RuntimeException("Livewire component [{$class}] not found");
}

describe('LivewireMapper', function (): void {
    test('it has correct type', function (): void {
        expect((new LivewireMapper)->type())->toBe('livewire');
    });

    test('it is registered on the atlas manager', function (): void {
        expect((new AtlasManager)->registry()->get('livewire'))->toBeInstanceOf(LivewireMapper::class);
    });

    test('it returns an empty map when the directories do not exist', function (): void {
        $result = (new LivewireMapper)->scan([
            'paths' => [livewireFixture('missing')],
            'view_paths' => [livewireFixture('missing')],
            'controller_paths' => [livewireFixture('missing')],
        ]);

        expect($result)->toBe(['type' => 'livewire', 'count' => 0, 'data' => []]);
    });

    test('it only maps livewire components', function (): void {
        $result = scanFixtureLivewire();
        $classes = array_column($result['data'], 'class');

        expect($result['count'])->toBe(2)
            ->and($classes)->toContain(ShowOrder::class, Counter::class)
            ->and($classes)->not->toContain(Formatter::class);
    });

    test('it describes a component', function (): void {
        $component = findLivewireComponent(scanFixtureLivewire(), ShowOrder::class);

        expect($component)->toMatchArray([
            'name' => 'ShowOrder',
            'namespace' => 'Tests\Fixtures\Frontend\Livewire\Orders',
            'alias' => 'orders.show-order',
            'file' => realpath(livewireFixture('Livewire/Orders/ShowOrder.php')),
            'view' => 'livewire.orders.show-order',
            'layout' => 'layouts.app',
            'title' => 'Order',
            'lifecycle_hooks' => ['mount', 'updatedTab'],
        ]);
    });

    test('it maps public properties and the models they hold', function (): void {
        $component = findLivewireComponent(scanFixtureLivewire(), ShowOrder::class);

        expect($component['properties'])->toBe([
            ['name' => 'order', 'type' => Order::class, 'attributes' => ['Locked'], 'model' => Order::class],
            ['name' => 'tab', 'type' => 'string', 'attributes' => ['Url'], 'model' => null],
        ]);
    });

    test('it maps actions without lifecycle hooks nor render', function (): void {
        $component = findLivewireComponent(scanFixtureLivewire(), ShowOrder::class);

        expect($component['actions'])->toBe([
            ['name' => 'ship', 'parameters' => [], 'attributes' => []],
            ['name' => 'assign', 'parameters' => ['customerId'], 'attributes' => []],
            ['name' => 'refresh', 'parameters' => [], 'attributes' => ['On']],
        ]);
    });

    test('it maps listened and dispatched events', function (): void {
        $result = scanFixtureLivewire();
        $showOrder = findLivewireComponent($result, ShowOrder::class);
        $counter = findLivewireComponent($result, Counter::class);

        expect($showOrder['listeners'])->toBe([['event' => 'order-refreshed', 'method' => 'refresh']])
            ->and($showOrder['dispatches'])->toBe(['order-shipped', 'order-updated'])
            ->and($counter['listeners'])->toBe([
                ['event' => 'reset-counter', 'method' => 'resetCount'],
                ['event' => 'refresh', 'method' => 'refresh'],
            ])
            ->and($counter['dispatches'])->toBe(['counted']);
    });

    test('it links the models the component works with', function (): void {
        $result = scanFixtureLivewire();

        expect(findLivewireComponent($result, ShowOrder::class)['models'])->toBe([Order::class, Customer::class])
            ->and(findLivewireComponent($result, Counter::class)['models'])->toBe([]);
    });

    test('it uses the conventional view when the component has no render method', function (): void {
        $counter = findLivewireComponent(scanFixtureLivewire(), Counter::class);

        expect($counter)->toMatchArray([
            'alias' => 'counter',
            'view' => 'livewire.counter',
            'layout' => null,
            'title' => null,
        ]);
    });

    test('it links the views embedding the component and the controllers rendering them', function (): void {
        $result = scanFixtureLivewire();
        $showOrder = findLivewireComponent($result, ShowOrder::class);
        $counter = findLivewireComponent($result, Counter::class);

        expect($showOrder['views'])->toBe(['orders.show'])
            ->and($showOrder['controllers'])->toBe([
                ['class' => OrderController::class, 'method' => 'show', 'view' => 'orders.show'],
            ])
            ->and($counter['views'])->toBe(['dashboard'])
            ->and($counter['controllers'])->toBe([
                ['class' => DashboardController::class, 'method' => '__invoke', 'view' => 'dashboard'],
            ]);
    });

    test('it links the routes serving the component as a full page', function (): void {
        Route::get('/orders/{order}', ShowOrder::class)->name('orders.show');

        $result = scanFixtureLivewire();

        expect(findLivewireComponent($result, ShowOrder::class)['routes'])->toBe([
            ['uri' => 'orders/{order}', 'methods' => ['GET', 'HEAD'], 'name' => 'orders.show'],
        ])
            ->and(findLivewireComponent($result, Counter::class)['routes'])->toBe([]);
    });

    test('include options drop the matching keys', function (): void {
        $component = findLivewireComponent(scanFixtureLivewire([
            'include_properties' => false,
            'include_actions' => false,
            'include_listeners' => false,
        ]), ShowOrder::class);

        expect($component)->not->toHaveKeys(['properties', 'actions', 'listeners'])
            ->and($component)->toHaveKeys(['models', 'routes', 'views', 'controllers']);
    });

    test('it can be scanned through the facade', function (): void {
        $result = Atlas::scan('livewire', [
            'paths' => [livewireFixture('Livewire')],
            'view_paths' => [livewireFixture('views')],
            'controller_paths' => [livewireFixture('Controllers')],
        ]);

        expect($result['type'])->toBe('livewire')
            ->and($result['count'])->toBe(2);
    });

    test('livewire components are part of the full export', function (): void {
        expect(AtlasExportManager::exportAll('markdown'))->toContain('## Livewire');
    });
});
