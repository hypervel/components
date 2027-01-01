<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\View\View;

class HomeController
{
    /**
     * Display the Telescope view.
     */
    public function index(CacheManager $cache): View
    {
        return view('telescope::layout', ['cache' => $cache]);
    }
}
