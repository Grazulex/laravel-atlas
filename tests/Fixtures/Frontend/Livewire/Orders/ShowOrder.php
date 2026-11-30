<?php

declare(strict_types=1);

namespace Tests\Fixtures\Frontend\Livewire\Orders;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Tests\Fixtures\Frontend\Models\Customer;
use Tests\Fixtures\Frontend\Models\Order;

#[Layout('layouts.app')]
#[Title('Order')]
class ShowOrder extends Component
{
    #[Locked]
    public Order $order;

    #[Url]
    public string $tab = 'details';

    public function mount(Order $order): void
    {
        $this->order = $order;
    }

    public function updatedTab(string $value): void
    {
        $this->tab = $value;
    }

    public function ship(): void
    {
        $this->dispatch('order-shipped', id: $this->order->getKey());
    }

    public function assign(int $customerId): void
    {
        Customer::query()->findOrFail($customerId);

        $this->dispatchTo('orders.order-list', 'order-updated');
    }

    #[On('order-refreshed')]
    public function refresh(): void
    {
        $this->order->refresh();
    }

    public function render(): View
    {
        return view('livewire.orders.show-order');
    }
}
