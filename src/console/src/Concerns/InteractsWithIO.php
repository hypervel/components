<?php

declare(strict_types=1);

namespace Hypervel\Console\Concerns;

use Closure;
use Hypervel\Console\CommandInput;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Contracts\Support\Arrayable;
use Stringable;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;

use function count;
use function is_callable;
use function is_countable;
use function is_int;
use function is_iterable;
use function is_null;
use function str_repeat;
use function strip_tags;

trait InteractsWithIO
{
    /**
     * The console components factory.
     */
    protected ?Factory $components = null;

    /**
     * The input interface implementation.
     */
    protected ?InputInterface $input = null;

    /**
     * The output interface implementation.
     */
    protected ?OutputStyle $output = null;

    /**
     * The default verbosity of output commands.
     */
    protected int $verbosity = OutputInterface::VERBOSITY_NORMAL;

    /**
     * The mapping between human-readable verbosity levels and Symfony's OutputInterface.
     *
     * @var array<string, int>
     */
    protected array $verbosityMap = [
        'v' => OutputInterface::VERBOSITY_VERBOSE,
        'vv' => OutputInterface::VERBOSITY_VERY_VERBOSE,
        'vvv' => OutputInterface::VERBOSITY_DEBUG,
        'quiet' => OutputInterface::VERBOSITY_QUIET,
        'normal' => OutputInterface::VERBOSITY_NORMAL,
    ];

    /**
     * Retrieve the command's input as a CommandInput instance or retrieve an input item.
     *
     * @return ($key is null ? CommandInput : mixed)
     */
    public function input(?string $key = null, mixed $default = null): mixed
    {
        $input = new CommandInput($this->arguments(), $this->options());

        return is_null($key) ? $input : data_get($input->all(), $key, $default);
    }

    /**
     * Determine whether the argument is defined in the command signature.
     */
    public function hasArgument(int|string $name): bool
    {
        return $this->input->hasArgument((string) $name);
    }

    /**
     * Get the value of a command argument.
     *
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function argument(?string $key = null): mixed
    {
        if (is_null($key)) {
            return $this->input->getArguments();
        }

        return $this->input->getArgument($key);
    }

    /**
     * Get all of the arguments passed to the command.
     *
     * @return array<string, mixed>
     */
    public function arguments(): array
    {
        return $this->argument();
    }

    /**
     * Determine whether the option is defined in the command signature.
     */
    public function hasOption(string $name): bool
    {
        return $this->input->hasOption($name);
    }

    /**
     * Get the value of a command option.
     *
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function option(?string $key = null): mixed
    {
        if (is_null($key)) {
            return $this->input->getOptions();
        }

        return $this->input->getOption($key);
    }

    /**
     * Get all of the options passed to the command.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->option();
    }

    /**
     * Confirm a question with the user.
     */
    public function confirm(string $question, bool $default = false): bool
    {
        return $this->output?->confirm($question, $default);
    }

    /**
     * Prompt the user for input.
     */
    public function ask(string $question, ?string $default = null): mixed
    {
        return $this->output?->ask($question, $default);
    }

    /**
     * Prompt the user for input with auto completion.
     *
     * @param (callable(string): list<string>)|iterable<mixed, string> $choices
     */
    public function anticipate(string $question, iterable|callable $choices, ?string $default = null): mixed
    {
        return $this->askWithCompletion($question, $choices, $default);
    }

    /**
     * Prompt the user for input with auto completion.
     *
     * @param (callable(string): list<string>)|iterable<mixed, string> $choices
     */
    public function askWithCompletion(string $question, iterable|callable $choices, ?string $default = null): mixed
    {
        $question = new Question($question, $default);

        is_callable($choices)
            ? $question->setAutocompleterCallback($choices)
            : $question->setAutocompleterValues($choices);

        return $this->output?->askQuestion($question);
    }

    /**
     * Prompt the user for input but hide the answer from the console.
     */
    public function secret(string $question, bool $fallback = true): mixed
    {
        $question = new Question($question);

        $question->setHidden(true)->setHiddenFallback($fallback);

        return $this->output?->askQuestion($question);
    }

    /**
     * Give the user a single choice from an array of answers.
     *
     * @param array<bool|float|int|string|Stringable> $choices
     * @param null|positive-int $attempts
     * @return ($multiple is true ? null|list<bool|float|int|string|Stringable> : null|bool|float|int|string|Stringable)
     */
    public function choice(string $question, array $choices, int|string|null $default = null, ?int $attempts = null, bool $multiple = false): array|bool|float|int|string|Stringable|null
    {
        $question = new ChoiceQuestion($question, $choices, $default);

        $question->setMaxAttempts($attempts)->setMultiselect($multiple);

        return $this->output?->askQuestion($question);
    }

    /**
     * Format input to textual table.
     *
     * @param array<array-key, mixed> $headers
     * @param array<array-key, array<array-key, mixed>|TableSeparator>|Arrayable $rows
     * @param array<int, string|TableStyle> $columnStyles
     */
    public function table(array $headers, array|Arrayable $rows, string|TableStyle $tableStyle = 'default', array $columnStyles = []): void
    {
        $table = new Table($this->output);

        if ($rows instanceof Arrayable) {
            $rows = $rows->toArray();
        }

        $table->setHeaders($headers)->setRows($rows)->setStyle($tableStyle);

        foreach ($columnStyles as $columnIndex => $columnStyle) {
            $table->setColumnStyle($columnIndex, $columnStyle);
        }

        $table->render();
    }

    /**
     * Execute a given callback while advancing a progress bar.
     *
     * @template TKey of array-key
     * @template TValue
     * @template TIterable of iterable<TKey, TValue>
     *
     * @param int|TIterable $totalSteps
     * @param Closure(ProgressBar): mixed|Closure(TValue, ProgressBar, TKey): mixed $callback
     * @return ($totalSteps is iterable ? TIterable : null)
     */
    public function withProgressBar(iterable|int $totalSteps, Closure $callback): mixed
    {
        $bar = $this->output?->createProgressBar(
            is_countable($totalSteps) ? count($totalSteps) : (is_iterable($totalSteps) ? 0 : $totalSteps)
        );

        $bar->start();

        if (is_iterable($totalSteps)) {
            foreach ($totalSteps as $key => $value) {
                $callback($value, $bar, $key);

                $bar->advance();
            }
        } else {
            $callback($bar);
        }

        $bar->finish();

        if (is_iterable($totalSteps)) {
            // @phpstan-ignore return.type (the iterable is returned unchanged, but the check makes PHPStan forget the template)
            return $totalSteps;
        }

        return null;
    }

    /**
     * Write a string as information output.
     */
    public function info(string $string, int|string|null $verbosity = null): void
    {
        $this->line($string, 'info', $verbosity);
    }

    /**
     * Write a string as standard output.
     */
    public function line(string $string, ?string $style = null, int|string|null $verbosity = null): void
    {
        $styled = $style ? "<{$style}>{$string}</{$style}>" : $string;

        // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
        $this->output?->writeln($styled, $this->parseVerbosity($verbosity));
    }

    /**
     * Write a string as comment output.
     */
    public function comment(string $string, int|string|null $verbosity = null): void
    {
        $this->line($string, 'comment', $verbosity);
    }

    /**
     * Write a string as question output.
     */
    public function question(string $string, int|string|null $verbosity = null): void
    {
        $this->line($string, 'question', $verbosity);
    }

    /**
     * Write a string as error output.
     */
    public function error(string $string, int|string|null $verbosity = null): void
    {
        $this->line($string, 'error', $verbosity);
    }

    /**
     * Write a string as warning output.
     */
    public function warn(string $string, int|string|null $verbosity = null): void
    {
        if (! $this->output?->getFormatter()->hasStyle('warning')) {
            $style = new OutputFormatterStyle('yellow');

            $this->output?->getFormatter()->setStyle('warning', $style);
        }

        $this->line($string, 'warning', $verbosity);
    }

    /**
     * Write a string in an alert box.
     */
    public function alert(string $string, int|string|null $verbosity = null): void
    {
        $length = Helper::width(strip_tags($string)) + 12;

        $this->comment(str_repeat('*', $length), $verbosity);
        $this->comment('*     ' . $string . '     *', $verbosity);
        $this->comment(str_repeat('*', $length), $verbosity);

        $this->comment('', $verbosity);
    }

    /**
     * Write a blank line.
     *
     * @return $this
     */
    public function newLine(int $count = 1): static
    {
        $this->output?->newLine($count);

        return $this;
    }

    /**
     * Set the input interface implementation.
     */
    public function setInput(InputInterface $input): void
    {
        $this->input = $input;
    }

    /**
     * Set the output interface implementation.
     */
    public function setOutput(OutputStyle $output): void
    {
        $this->output = $output;
    }

    /**
     * Get the output implementation.
     */
    public function getOutput(): ?OutputStyle
    {
        return $this->output;
    }

    /**
     * Get the output component factory implementation.
     */
    public function outputComponents(): ?Factory
    {
        return $this->components;
    }

    /**
     * Set the verbosity level.
     */
    protected function setVerbosity(int|string $level): void
    {
        $this->verbosity = $this->parseVerbosity($level);
    }

    /**
     * Get the verbosity level in terms of Symfony's OutputInterface level.
     */
    protected function parseVerbosity(int|string|null $level = null): int
    {
        $level ??= '';

        if (isset($this->verbosityMap[$level])) {
            $level = $this->verbosityMap[$level];
        } elseif (! is_int($level)) {
            $level = $this->verbosity;
        }

        return $level;
    }
}
