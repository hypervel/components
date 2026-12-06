#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\DomainParser\Actions\UpdateDomainResources;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Client\Factory;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$results = (new UpdateDomainResources(
    new Factory,
    new Filesystem,
))->handle(dirname(__DIR__) . '/resources');

$failed = false;

foreach ($results as $result) {
    if ($result->exception !== null) {
        fwrite(
            STDERR,
            $result->resource->displayName()
            . ': ' . $result->exception->getMessage() . PHP_EOL,
        );
        $failed = true;

        continue;
    }

    $message = $result->changed ? 'updated' : 'already current';

    fwrite(
        STDOUT,
        $result->resource->displayName() . ": {$message}." . PHP_EOL,
    );
}

exit($failed ? 1 : 0);
