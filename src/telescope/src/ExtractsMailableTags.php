<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Mail\Mailable;

use function array_merge;
use function call_user_func;
use function class_implements;
use function get_class;
use function in_array;

trait ExtractsMailableTags
{
    /**
     * Register a callback to extract mailable tags.
     */
    protected static function registerMailableTagExtractor(): void
    {
        $existingCallback = Mailable::$viewDataCallback;

        Mailable::buildViewDataUsing(function ($mailable) use ($existingCallback) {
            $existingData = $existingCallback ? call_user_func($existingCallback, $mailable) : [];

            return array_merge($existingData, [
                '__telescope' => ExtractTags::from($mailable),
                '__telescope_mailable' => get_class($mailable),
                '__telescope_queued' => in_array(ShouldQueue::class, class_implements($mailable), true),
            ]);
        });
    }
}
