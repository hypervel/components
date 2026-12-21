<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

class ParallelConsoleOutput extends ConsoleOutput
{
    /**
     * The original output instance.
     */
    protected OutputInterface $output;

    /**
     * The output that should be ignored.
     *
     * @var array<int, string>
     */
    protected array $ignore = [
        'Running phpunit in',
        'Configuration read from',
    ];

    /**
     * Create a new parallel console output instance.
     */
    public function __construct(OutputInterface $output)
    {
        parent::__construct(
            $output->getVerbosity(),
            $output->isDecorated(),
            $output->getFormatter(),
        );

        $this->output = $output;
    }

    /**
     * Write a message to the output.
     *
     * @param iterable<array-key, string>|string $messages
     */
    public function write($messages, bool $newline = false, int $options = 0): void
    {
        $messages = (new Collection($messages))
            ->filter(fn ($message) => ! Str::contains($message, $this->ignore));

        $this->output->write($messages->all(), $newline, $options);
    }
}
