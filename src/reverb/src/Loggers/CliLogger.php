<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Loggers;

use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Reverb\Console\Components\Message;
use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;

use function json_encode;

class CliLogger implements Logger
{
    /**
     * The components factory instance.
     */
    protected Factory $components;

    /**
     * Create a new CLI logger instance.
     */
    public function __construct(protected OutputStyle $output, private readonly Redactor $redactor)
    {
        $this->components = new Factory($output);
    }

    /**
     * Log an informational message.
     */
    public function info(string $title, ?string $message = null): void
    {
        $this->components->twoColumnDetail($title, $message);
    }

    /**
     * Log an error message.
     */
    public function error(string $message): void
    {
        $this->output->error($message);
    }

    /**
     * Log a message sent to the server.
     */
    public function message(string $message): void
    {
        $frame = $this->redactor->fields(MessagePayload::decode($message));
        $message = json_encode($frame, JSON_PRETTY_PRINT) ?: Redactor::OMITTED;

        (new Message($this->output))->render(
            Str::limit($message, 200)
        );
    }

    /**
     * Append a new line to the log.
     */
    public function line(int $lines = 1): void
    {
        $this->output->newLine($lines);
    }
}
