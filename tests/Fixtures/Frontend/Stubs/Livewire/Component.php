<?php

declare(strict_types=1);

namespace Livewire;

/**
 * Minimal stand-in for the Livewire base component, so the fixtures can be
 * loaded without installing Livewire.
 */
abstract class Component
{
    public function __invoke(): mixed
    {
        return null;
    }
}
