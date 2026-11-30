<?php

declare(strict_types=1);

namespace Tests\Fixtures\Frontend\Controllers;

use Inertia\Inertia;
use Tests\Fixtures\Frontend\Models\Customer;
use Tests\Fixtures\Frontend\Models\Order;

class OrderController
{
    public function index(): mixed
    {
        return Inertia::render('Orders/Index', [
            'orders' => Order::query()->latest()->get(),
            'filters' => request()->only('search'),
        ]);
    }

    public function edit(Order $order, Customer $customer): mixed
    {
        return inertia('Orders/Edit', ['order' => $order, 'customer' => $customer]);
    }

    public function show(Order $order): mixed
    {
        return view('orders.show', ['order' => $order]);
    }

    public function preview(string $page): mixed
    {
        return Inertia::render($page);
    }
}
