<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Process\ProcessResult;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Composer;
use Hypervel\Doctor\Support\Details;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Composer as ComposerSupport;
use Hypervel\Support\Facades\Process;

use function is_file;

class ComposerAutoloadIsValid extends Diagnostic implements Fixable
{
    public string $name = 'Composer autoload works';

    public string $group = 'composer';

    public function __construct(private readonly Application $application)
    {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        $command = 'composer dump-autoload ' . $this->autoloadOptimizationOption();

        return [
            'composer-missing' => 'The application does not have a composer.json file.',
            'dependencies-missing' => 'Composer dependencies are not installed.',
            'valid' => 'Composer can generate optimized autoload files.',
            'invalid' => Message::make(
                summary: 'Composer cannot generate valid autoload files.',
                remediation: "Regenerate Composer autoload files with `{$command}`.",
                confirmation: "Regenerate Composer autoload files using `{$command}`?",
            ),
            'regeneration-failed' => 'Composer autoload files could not be regenerated.',
            'regenerated' => 'Composer autoload files were regenerated.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (! is_file($this->application->projectPath('composer.json'))) {
            return $this->skip('composer-missing');
        }

        if (! is_file($this->application->make(PackageManifest::class)->vendorPath . '/autoload.php')) {
            return $this->skip('dependencies-missing');
        }

        $process = Process::path($this->application->projectPath())->run([
            ...Composer::command(),
            'dump-autoload',
            '--dry-run',
            '--no-scripts',
            '--optimize',
            '--strict-psr',
            '--strict-ambiguous',
            '--no-interaction',
        ]);

        if ($process->successful()) {
            return $this->pass('valid');
        }

        return $this->fail('invalid')
            ->fixable()
            ->withDetails($this->failureDetails($process));
    }

    /**
     * Fix the diagnostic.
     */
    public function fix(DiagnosticResult $result): FixResult
    {
        $process = Process::path($this->application->projectPath())->forever()->run([
            ...Composer::command(),
            'dump-autoload',
            $this->autoloadOptimizationOption(),
            '--strict-psr',
            '--strict-ambiguous',
            '--no-interaction',
        ]);

        if (! $process->successful()) {
            return $this->fixFailed('regeneration-failed')
                ->withDetails($this->failureDetails($process));
        }

        return $this->fixed('regenerated');
    }

    /**
     * Get the failure details for a Composer process.
     */
    private function failureDetails(ProcessResult $process): string
    {
        $exitCode = $process->exitCode();

        return Details::processOutput(
            $process->output(),
            $process->errorOutput(),
            $exitCode === null
                ? 'Composer failed without output or an exit code.'
                : "Composer exited with code {$exitCode} without output.",
        );
    }

    /**
     * Get the optimization option that preserves the current autoloader mode.
     */
    private function autoloadOptimizationOption(): string
    {
        // Preserve authoritative class lookup when enabled.
        return ComposerSupport::getLoader()->isClassMapAuthoritative() ? '--classmap-authoritative' : '--optimize';
    }
}
