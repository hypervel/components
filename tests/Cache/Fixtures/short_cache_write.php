<?php

declare(strict_types=1);

use Hypervel\Cache\FileStore;
use Hypervel\Filesystem\Filesystem;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$store = new FileStore(new Filesystem, $argv[1]);

pcntl_signal(SIGXFSZ, SIG_IGN);
foreach (['put', 'add', 'increment', 'refresh'] as $operation) {
    // Stop inside the header for refresh, just after it for a full write.
    if (! posix_setrlimit(POSIX_RLIMIT_FSIZE, $operation === 'refresh' ? 5 : 11, 11)) {
        throw new RuntimeException('Could not limit file writes.');
    }

    try {
        match ($operation) {
            'put' => $store->put($operation, 1, 60),
            'add' => $store->add($operation, 1, null),
            'increment' => $store->increment($operation),
            'refresh' => $store->refreshIfOwned($operation, 'owner', 60),
        };
    } catch (RuntimeException $failure) {
        if (str_contains($failure->getMessage(), 'Unable to write to file')) {
            continue;
        }

        throw $failure;
    }

    throw new RuntimeException("{$operation} did not report the short write.");
}
