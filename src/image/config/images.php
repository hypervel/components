<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Image Driver
    |--------------------------------------------------------------------------
    |
    | This option controls the default image processing driver that will be
    | used when manipulating or converting images. This driver is always
    | utilized unless another driver is explicitly specified instead.
    |
    | Bundled: "gd", "imagick"; registered custom drivers are also supported.
    |
    */

    'default' => env('IMAGE_DRIVER', 'gd'),

    /*
    |--------------------------------------------------------------------------
    | Maximum Image Pixels
    |--------------------------------------------------------------------------
    |
    | A small file can describe a very large image, and decoding it can use
    | enough memory to stop a worker. The bundled drivers refuse to decode
    | an image with more pixels than this, counting every frame of an
    | animation, or to enlarge one past it. Set this to null to disable.
    |
    */

    'max_pixels' => ($maxPixels = env('IMAGE_MAX_PIXELS', 50_000_000)) === null ? null : (int) $maxPixels,
];
