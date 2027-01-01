<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Foundation\EnvironmentDetector;
use Hypervel\Support\Facades\Process as ProcessFacade;
use Symfony\Component\Process\Process;

use function array_merge;
use function Hypervel\Support\artisan_binary;
use function Hypervel\Support\php_binary;
use function is_string;

trait InteractsWithComposerPackages
{
    /**
     * Install the given Composer packages into the application.
     *
     * @param array<int, string> $packages
     */
    protected function requireComposerPackages(string $composer, array $packages, bool $pretend = false): void
    {
        if ($composer !== 'global') {
            $command = [$this->phpBinary(), $composer, 'require'];
        }

        $command = array_merge(
            $command ?? ['composer', 'require'],
            ['--with-all-dependencies'],
            $packages,
        );

        if ($pretend) {
            $command[] = '--dry-run';
        }

        (new Process($command, $this->hypervel->projectPath(), ['COMPOSER_MEMORY_LIMIT' => '-1']))
            ->setTimeout(null)
            ->mustRun(function (string $type, string $output): void {
                $this->output->write($output);
            });
    }

    /**
     * Run a newly installed Artisan command in a fresh application process.
     *
     * @param array<int, string> $arguments
     */
    protected function runInstallationCommand(array $arguments): void
    {
        $process = ProcessFacade::forever()
            ->path($this->hypervel->projectPath())
            ->env(EnvironmentDetector::freshCommandEnvironment($this->hypervel));
        $interactive = $this->input->isInteractive() && $process->supportsTty();
        $env = $this->hasOption('env') ? $this->option('env') : null;

        $process->tty($interactive)->run([
            php_binary(),
            artisan_binary(),
            ...$arguments,
            ...(is_string($env) && $env !== '' ? ['--env=' . $env] : []),
            ...($interactive ? [] : ['--no-interaction']),
        ], function (string $type, string $output): void {
            $this->output->write($output);
        })->throw();
    }

    /**
     * Get the path to the appropriate PHP binary.
     */
    protected function phpBinary(): string
    {
        return php_binary();
    }
}
