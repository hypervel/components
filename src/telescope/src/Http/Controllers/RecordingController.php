<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Cache\CacheManager;
use Hypervel\Http\Request;
use Hypervel\Telescope\Telescope;

final class RecordingController
{
    /** @return array{success: true} */
    public function update(Request $request, CacheManager $cache): array
    {
        $input = $request->validate(['recording' => ['required', 'boolean:strict']]);
        Telescope::setRecordingPaused($cache, ! $input['recording']);

        return [
            'success' => true,
        ];
    }
}
