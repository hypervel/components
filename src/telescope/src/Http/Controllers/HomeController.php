<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\View\View;

class HomeController
{
    /**
     * Display the Telescope view.
     */
    public function index(CacheFactory $cache): View
    {
        return view('telescope::layout', ['cache' => $cache]);
    }
}
