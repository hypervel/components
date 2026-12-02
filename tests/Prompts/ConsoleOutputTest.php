<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Output\ConsoleOutput;
use Hypervel\Tests\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Output\StreamOutput;

class ConsoleOutputTest extends TestCase
{
    public function testCorrectlyCountsTrailingNewlinesWithUnixLineEndings(): void
    {
        $output = $this->createSilentOutput();
        $ref = new ReflectionProperty($output, 'newLinesWritten');

        $ref->setValue($output, 0);
        $output->writeln('Hello');
        $this->assertSame(1, $ref->getValue($output));

        $ref->setValue($output, 0);
        $output->writeln('Hello');
        $output->writeln('');
        $this->assertSame(2, $ref->getValue($output));
    }

    public function testCorrectlyCountsTrailingNewlinesWithWindowsLineEndings(): void
    {
        $output = $this->createSilentOutput();
        $ref = new ReflectionProperty($output, 'newLinesWritten');

        $output->write("Hello\r\n\r\n");
        $this->assertSame(2, $ref->getValue($output));
    }

    public function testAccumulatesNewlinesForBlankLines(): void
    {
        $output = $this->createSilentOutput();
        $ref = new ReflectionProperty($output, 'newLinesWritten');

        $ref->setValue($output, 0);
        $output->writeln('Hello');
        $output->writeln('');
        $output->writeln('');

        $this->assertSame(3, $ref->getValue($output));
    }

    public function testResetsNewlineCountForNonBlankLines(): void
    {
        $output = $this->createSilentOutput();
        $ref = new ReflectionProperty($output, 'newLinesWritten');

        $ref->setValue($output, 0);
        $output->writeln('Hello');
        $output->writeln('');
        $output->writeln('World');

        // 'World' is non-blank, so count resets to 1 (its own trailing newline)
        $this->assertSame(1, $ref->getValue($output));
    }

    public function testCountsZeroTrailingNewlinesForMessagesWithoutNewlineFlag(): void
    {
        $output = $this->createSilentOutput();
        $ref = new ReflectionProperty($output, 'newLinesWritten');

        $ref->setValue($output, 0);
        $output->write('Hello');

        $this->assertSame(0, $ref->getValue($output));
    }

    /**
     * Create a ConsoleOutput that writes to a temporary stream instead of stdout.
     */
    private function createSilentOutput(): ConsoleOutput
    {
        $output = new ConsoleOutput;
        $stream = fopen('php://memory', 'rw');

        // Replace the underlying stream so output doesn't leak to stdout
        $ref = new ReflectionProperty(StreamOutput::class, 'stream');
        $ref->setValue($output, $stream);

        return $output;
    }
}
