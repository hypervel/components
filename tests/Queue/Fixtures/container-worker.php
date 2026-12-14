<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Foundation\Bootstrap\HandleExceptions;

use function dirname;
use function register_shutdown_function;
use function set_error_handler;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// In a PID namespace, a worker running as PID 1 survives its own SIGKILL.
function posix_kill(int $pid, int $signal): bool
{
    return true;
}

if ($argv[3] === 'deny-exec') {
    function pcntl_exec(string $path, array $args): false
    {
        return \pcntl_exec(__DIR__ . '/missing-php-binary', $args);
    }
}

set_error_handler([new HandleExceptions, 'handleError']);
Worker::$timedOutExitCode = 17;
register_shutdown_function(static function (): void {
    echo "shutdown callback\n";
});

require __DIR__ . '/timeout-worker.php';
