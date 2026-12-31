<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Prompts\Note as PromptsNote;
use Hypervel\Prompts\Prompt as BasePrompt;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Prompts\Table as PromptsTable;
use Hypervel\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_any;
use function count;
use function explode;
use function in_array;
use function json_decode;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function substr;
use function trim;

readonly class CommandResult
{
    /** @param list<string> $frames */
    public function __construct(private int $exitCode, private string $output, private array $frames)
    {
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }

    public function output(): string
    {
        return $this->output;
    }

    public function json(): mixed
    {
        return json_decode($this->output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function assertSuccessful(): static
    {
        return $this->assertExitCode(Command::SUCCESS);
    }

    public function assertFailed(): static
    {
        return $this->assertNotExitCode(Command::SUCCESS);
    }

    public function assertExitCode(int $exitCode): static
    {
        PHPUnit::assertSame($exitCode, $this->exitCode, $this->exitCode === $exitCode
            ? ''
            : $this->failureMessage("Expected status code {$exitCode} but received {$this->exitCode}."));

        return $this;
    }

    public function assertNotExitCode(int $exitCode): static
    {
        PHPUnit::assertNotSame($exitCode, $this->exitCode, $this->exitCode !== $exitCode
            ? ''
            : $this->failureMessage("Unexpected status code {$exitCode} was received."));

        return $this;
    }

    private function failureMessage(string $message): string
    {
        return $this->output === '' ? $message : "{$message}\n\nCommand output\n{$this->output}";
    }

    public function assertHasOutput(): static
    {
        PHPUnit::assertNotSame('', $this->output, 'No output was printed.');

        return $this;
    }

    public function assertNoOutput(): static
    {
        PHPUnit::assertSame('', $this->output, 'Expected no output.');

        return $this;
    }

    public function assertOutputContains(string $text): static
    {
        if ($text === '') {
            PHPUnit::fail('Provide a nonempty substring or use assertHasOutput().');
        }

        PHPUnit::assertStringContainsString($text, $this->output, 'Output does not contain "' . $text . '".');

        return $this;
    }

    public function assertOutputMissing(string $text): static
    {
        PHPUnit::assertStringNotContainsString($text, $this->output, 'Output "' . $text . '" was printed.');

        return $this;
    }

    public function assertLine(string $line): static
    {
        $found = in_array($line, self::lines($this->output), true);
        PHPUnit::assertTrue($found, $found ? '' : $this->failureMessage('Output "' . $line . '" was not printed.'));

        return $this;
    }

    public function assertMissingLine(string $line): static
    {
        $found = in_array($line, self::lines($this->output), true);
        PHPUnit::assertFalse($found, $found ? $this->failureMessage('Output "' . $line . '" was printed.') : '');

        return $this;
    }

    /**
     * Other output may appear between the expected lines.
     *
     * @param list<string> $lines
     */
    public function assertLinesInOrder(array $lines): static
    {
        if ($lines === []) {
            PHPUnit::fail('Specify at least one expected line.');
        }

        $count = count($lines);
        $position = 0;
        foreach (self::lines($this->output) as $line) {
            if ($line !== $lines[$position]) {
                continue;
            }

            if (++$position === $count) {
                break;
            }
        }

        PHPUnit::assertSame($count, $position, $position === $count
            ? ''
            : $this->failureMessage('Output "' . $lines[$position] . '" was missing or out of order.'));

        return $this;
    }

    /** @return list<string> */
    private static function lines(string $output): array
    {
        if ($output === '') {
            return [];
        }

        $output = str_replace("\r\n", "\n", $output);

        return explode("\n", str_ends_with($output, "\n") ? substr($output, 0, -1) : $output);
    }

    /**
     * Check the rendered table, including row order.
     *
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>> $rows
     * @param array<int, string|TableStyle> $columnStyles
     */
    public function assertTable(array $headers, array|Arrayable $rows, string $tableStyle = 'default', array $columnStyles = []): static
    {
        $table = (new Table($output = new BufferedOutput))
            ->setHeaders($headers)
            ->setRows($rows instanceof Arrayable ? $rows->toArray() : $rows)
            ->setStyle($tableStyle);

        foreach ($columnStyles as $columnIndex => $columnStyle) {
            $table->setColumnStyle($columnIndex, $columnStyle);
        }

        $table->render();

        $rendered = $output->fetch();
        if ($rendered === '') {
            PHPUnit::fail('Specify table headers or rows.');
        }

        return $this->assertOutputContains($rendered);
    }

    public function assertPromptsInfo(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'info'));
    }

    public function assertPromptsWarning(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'warning'));
    }

    public function assertPromptsError(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'error'));
    }

    public function assertPromptsAlert(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'alert'));
    }

    public function assertPromptsIntro(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'intro'));
    }

    public function assertPromptsOutro(string $message): static
    {
        return $this->assertPrompt(new PromptsNote($message, 'outro'));
    }

    /**
     * @param array<int, array<int, string>|string>|Collection<int, array<int, string>|string> $headers
     * @param null|array<int, array<int, string>>|Collection<int, array<int, string>> $rows
     *
     * @phpstan-param ($rows is null ? list<list<string>>|Collection<int, list<string>> : list<string|list<string>>|Collection<int, string|list<string>>) $headers
     */
    public function assertPromptsTable(array|Collection $headers, array|Collection|null $rows): static
    {
        return $this->assertPrompt(new PromptsTable($headers, $rows));
    }

    private function assertPrompt(PromptsNote|PromptsTable $prompt): static
    {
        $output = new class extends BufferedOutput {
            public string $styled = '';

            /**
             * Retain the styles that identify a rendered note on a plain terminal.
             */
            public function capturePromptFrame(string $frame): void
            {
                $this->styled .= $frame;
            }
        };

        BasePrompt::withSavedConfiguration(function () use ($output, $prompt): void {
            BasePrompt::setOutput($output);
            $prompt->display();
        });

        $expected = trim($output->styled !== '' ? $output->styled : $output->fetch());

        $found = array_any($this->frames, static fn (string $frame): bool => str_contains($frame, $expected));

        PHPUnit::assertTrue($found, $found
            ? ''
            : $this->failureMessage('Output does not contain "' . trim(Utils::stripTerminalControls($expected)) . '".'));

        return $this;
    }
}
