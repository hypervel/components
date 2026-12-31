<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Mail\Mailable;

use function array_merge;
use function call_user_func;
use function get_class;

trait ExtractsMailableTags
{
    /**
     * Register a callback to extract mailable tags.
     */
    protected static function registerMailableTagExtractor(ExtractTags $tags): void
    {
        $existingCallback = Mailable::$viewDataCallback;

        Mailable::buildViewDataUsing(function ($mailable) use ($existingCallback, $tags) {
            $existingData = $existingCallback ? call_user_func($existingCallback, $mailable) : [];

            return array_merge($existingData, [
                '__telescope' => $tags->from($mailable),
                '__telescope_mailable' => get_class($mailable),
                '__telescope_queued' => $mailable instanceof ShouldQueue,
            ]);
        });
    }
}
