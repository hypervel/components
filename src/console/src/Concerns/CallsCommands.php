<?php

declare(strict_types=1);

namespace Hypervel\Console\Concerns;

use Hypervel\Console\Command;
use Hypervel\Prompts\Prompt;
use Hypervel\Support\Collection;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function array_merge;

trait CallsCommands
{
    /**
     * Resolve the console command instance for the given command.
     */
    abstract protected function resolveCommand(SymfonyCommand|string $command): SymfonyCommand;

    /**
     * Call another console command.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function call(SymfonyCommand|string $command, array $arguments = []): int
    {
        return $this->runCommand($command, $arguments, $this->output);
    }

    /**
     * Call another console command without output.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function callSilent(SymfonyCommand|string $command, array $arguments = []): int
    {
        return $this->runCommand($command, $arguments, new NullOutput);
    }

    /**
     * Call another console command without output.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function callSilently(SymfonyCommand|string $command, array $arguments = []): int
    {
        return $this->callSilent($command, $arguments);
    }

    /**
     * Run the given console command.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function runCommand(SymfonyCommand|string $command, array $arguments, OutputInterface $output): int
    {
        $arguments['command'] = $command;

        return $this->runResolvedCommand($this->resolveCommand($command), $arguments, $output);
    }

    /** @param array<array-key, mixed> $arguments */
    protected function runResolvedCommand(SymfonyCommand $command, array $arguments, OutputInterface $output): int
    {
        $input = $this->createInputFromArguments($arguments);
        $result = $command instanceof Command
            ? $command->run($input, $output)
            : Prompt::withSavedConfiguration(fn (): int => $command->run($input, $output));

        $this->restorePrompts();

        return $result;
    }

    /**
     * Create an input instance from the given arguments.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function createInputFromArguments(array $arguments): ArrayInput
    {
        return tap(new ArrayInput(array_merge($this->context(), $arguments)), function (ArrayInput $input) {
            if ($input->getParameterOption('--no-interaction')) {
                $input->setInteractive(false);
            }
        });
    }

    /**
     * Get all the context passed to the command.
     *
     * @return array{'--ansi'?: bool, '--no-ansi'?: bool, '--no-interaction'?: bool, '--quiet'?: bool, '--verbose'?: bool}
     */
    protected function context(): array
    {
        return (new Collection($this->option()))
            ->only([
                'ansi',
                'no-ansi',
                'no-interaction',
                'quiet',
                'verbose',
            ])
            ->filter()
            ->mapWithKeys(fn ($value, $key) => ["--{$key}" => $value])
            ->all();
    }
}
