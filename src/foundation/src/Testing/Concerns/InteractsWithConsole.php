<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Console\OutputStyle;
use Hypervel\Console\PromptValidationException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Testing\CommandResult;
use Hypervel\Testing\Console\FakeOutputStyle;
use Hypervel\Testing\ConsoleInput;
use NoDiscard;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

trait InteractsWithConsole
{
    /** @param array<array-key, mixed> $parameters */
    #[NoDiscard]
    public function artisan(string $command, array $parameters = [], ?ConsoleInput $input = null): CommandResult
    {
        $buffer = new BufferedOutput;
        $output = new FakeOutputStyle(new ArrayInput($parameters), $buffer, $input);
        $previous = CoroutineContext::get(OutputStyle::QUESTION_ANSWERER_CONTEXT_KEY);
        CoroutineContext::set(OutputStyle::QUESTION_ANSWERER_CONTEXT_KEY, $output);

        try {
            $exitCode = $this->app->make(Kernel::class)->call($command, $parameters, $output);
        } catch (PromptValidationException) {
            $exitCode = Command::FAILURE;
        } finally {
            if ($previous === null) {
                CoroutineContext::forget(OutputStyle::QUESTION_ANSWERER_CONTEXT_KEY);
            } else {
                CoroutineContext::set(OutputStyle::QUESTION_ANSWERER_CONTEXT_KEY, $previous);
            }
        }

        $output->verifyInput();

        return new CommandResult($exitCode, $buffer->fetch(), $output->frames);
    }

    /** @param array<array-key, mixed> $parameters */
    protected function runSetupCommand(string $command, array $parameters = []): void
    {
        $result = $this->artisan($command, $parameters);

        if ($result->exitCode() !== Command::SUCCESS) {
            throw new RuntimeException("Setup command [{$command}] exited with code {$result->exitCode()}.\n{$result->output()}");
        }
    }
}
