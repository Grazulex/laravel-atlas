<?php

declare(strict_types=1);

namespace Inertia;

/**
 * Minimal stand-in for the controller behind `Route::inertia()`, so routes can
 * be registered without installing Inertia.
 */
class Controller
{
    public function __invoke(): mixed
    {
        return null;
    }
}
