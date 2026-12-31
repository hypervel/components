<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Cache\CacheManager;

class RecordingController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        private readonly CacheManager $cache
    ) {
    }

    /**
     * Toggle recording.
     *
     * @return array{success: true}
     */
    public function toggle(): array
    {
        $cache = $this->cache->coordinationStore();
        if ($cache->get('telescope:pause-recording')) {
            $cache->forget('telescope:pause-recording');
        } else {
            $cache->put('telescope:pause-recording', true, now()->addDays(30));
        }

        return [
            'success' => true,
        ];
    }
}
