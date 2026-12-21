<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Logs;

use Hypervel\Log\LogManager;
use Monolog\Level;
use Monolog\Logger;

class LogChannel extends LogManager
{
    /**
     * Create the Sentry logs channel.
     *
     * @param array<string, mixed> $config
     */
    public function __invoke(array $config = []): Logger
    {
        $handler = new LogsHandler(
            $config['level'] ?? Level::Debug,
            $config['bubble'] ?? true
        );

        return new Logger(
            $this->parseChannel($config),
            [
                $this->prepareHandler($handler, $config),
            ]
        );
    }
}
