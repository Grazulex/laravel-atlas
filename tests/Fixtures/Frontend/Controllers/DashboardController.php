<?php

declare(strict_types=1);

namespace Tests\Fixtures\Frontend\Controllers;

class DashboardController
{
    public function __invoke(): mixed
    {
        return view('dashboard');
    }
}
