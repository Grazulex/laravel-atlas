<?php

declare(strict_types=1);

namespace Tests\Fixtures\Frontend\Livewire\Support;

/**
 * Helper living next to the components: not a Livewire component.
 */
class Formatter
{
    public function money(int $cents): string
    {
        return number_format($cents / 100, 2);
    }
}
