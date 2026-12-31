<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Loggers;

use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Support\Facades\Log;

class StandardLogger implements Logger
{
    /**
     * Log an informational message.
     */
    public function info(string $title, ?string $message = null): void
    {
        $output = $title;

        if ($message) {
            $output .= ': ' . $message;
        }

        Log::info($output);
    }

    /**
     * Log an error message.
     */
    public function error(string $message): void
    {
        Log::error($message);
    }

    /**
     * Log a message sent to the server.
     */
    public function message(string $message): void
    {
        Log::info('Reverb message', MessagePayload::decode($message));
    }

    /**
     * Append a new line to the log.
     */
    public function line(int $lines = 1): void
    {
    }
}
