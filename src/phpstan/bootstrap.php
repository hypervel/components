<?php

declare(strict_types=1);

use Hypervel\PHPStan\ApplicationResolver;
use Hypervel\PHPStan\Support\BootstrapErrorHandler;
use Hypervel\PHPStan\Support\EnvironmentSnapshot;

// The result cache compares environment variables as they were before booting loads the environment file.
EnvironmentSnapshot::capture();

try {
    $app = ApplicationResolver::resolve();
} catch (Throwable $throwable) {
    $argv = $_SERVER['argv'] ?? [];
    $decorated = null;

    if (in_array('--no-ansi', $argv, true)) {
        $decorated = false;
    } elseif (in_array('--ansi', $argv, true)) {
        $decorated = true;
    }

    (new BootstrapErrorHandler(decorated: $decorated))->handle($throwable);
    exit(1);
}
