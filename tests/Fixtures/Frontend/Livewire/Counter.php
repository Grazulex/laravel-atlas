<?php

declare(strict_types=1);

namespace Tests\Fixtures\Frontend\Livewire;

use Livewire\Component;

class Counter extends Component
{
    public int $count = 0;

    /**
     * @var array<int|string, string>
     */
    protected $listeners = ['reset-counter' => 'resetCount', 'refresh'];

    public function increment(): void
    {
        $this->count++;

        $this->emit('counted');
    }

    public function resetCount(): void
    {
        $this->count = 0;
    }
}
