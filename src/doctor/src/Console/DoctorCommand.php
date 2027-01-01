<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Console;

use Closure;
use DateTimeZone;
use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\PendingRun;
use Hypervel\Doctor\Renderers\AgentRenderer;
use Hypervel\Doctor\Renderers\CliRenderer;
use Hypervel\Doctor\Renderers\GithubRenderer;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticReport;
use Hypervel\Doctor\Results\Status;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Foundation\EnvironmentDetector;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\Support\Logger;
use InvalidArgumentException;
use Laravel\AgentDetector\AgentDetector;
use Symfony\Component\Console\Output\OutputInterface;

use function array_any;
use function date_default_timezone_get;
use function Hypervel\Prompts\confirm;
use function Hypervel\Prompts\info;
use function Hypervel\Prompts\select;
use function Hypervel\Prompts\spin;
use function Hypervel\Prompts\task;
use function Hypervel\Prompts\warning;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function sprintf;
use function strcasecmp;
use function timezone_identifiers_list;
use function ucfirst;

/**
 * @phpstan-import-type GroupContinuation from PendingRun
 * @phpstan-import-type FixContinuation from PendingRun
 */
class DoctorCommand extends Command
{
    /**
     * The select entry that declines a fix requiring a choice.
     */
    protected const string SKIP_FIX = '__skip__';

    protected ?string $signature = 'doctor
        {--only=* : Run only the specified diagnostic classes, groups, or packages}
        {--except=* : Skip the specified diagnostic classes, groups, or packages}
        {--bail : Stop after the first failing diagnostic}
        {--fix : Run available deterministic fixes without prompting}
        {--format=cli : Output format: cli, json, github, or agent}
        {--fail-on=fail : Exit code threshold: fail, warn, or never}';

    protected string $description = 'Run Hypervel Doctor diagnostics';

    /**
     * The interactive CLI renderer.
     */
    protected ?CliRenderer $renderer = null;

    /**
     * Execute the console command.
     */
    public function handle(Doctor $doctor, Repository $config, Configured $configured): int
    {
        EnvironmentDetector::ensureStartupEnvironment($this->input);

        try {
            $format = $this->format();
            $failOn = $this->failOn();

            if ($format === null || $failOn === null || ! $this->fixOptionIsValidFor($format)) {
                return self::FAILURE;
            }

            try {
                $runner = $this->runner($doctor, $format);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $report = $runner->run();

            if ($report->diagnostics() === []) {
                // A selector that matches nothing is a mistake in the command, so it fails whatever --fail-on allows.
                if ($this->option('only') !== []) {
                    $this->error('No diagnostics matched the --only option.');

                    return self::FAILURE;
                }

                if ($format === 'cli') {
                    if ($doctor->hasDiagnostics()) {
                        warning('No diagnostics matched the selected filters.');
                    } else {
                        info('No diagnostics registered.');
                    }

                    return self::SUCCESS;
                }
            }

            match ($format) {
                'cli' => $this->renderer()->render($report),
                'json' => $this->output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW),
                'github' => $this->output->writeln((new GithubRenderer)->annotations($report), OutputInterface::OUTPUT_RAW),
                'agent' => $this->output->writeln((new AgentRenderer)->render($report), OutputInterface::OUTPUT_RAW),
            };

            return $this->exitCode($report, $failOn);
        } finally {
            $this->ensureValidTimezoneForTermination($config, $configured);
        }
    }

    /**
     * Prevent an invalid application timezone from crashing Hypervel's command termination.
     */
    protected function ensureValidTimezoneForTermination(Repository $config, Configured $configured): void
    {
        // Configuration is shared by the whole process, so leave it alone when another command or a worker runs Doctor.
        // Compare the name as typed, because Artisan also accepts abbreviations such as "doct".
        if (! $this->hypervel->runningConsoleCommand($this->input->getFirstArgument() ?? 'doctor')) {
            return;
        }

        $timezone = $configured->string('app.timezone');

        if ($timezone !== null && array_any(
            timezone_identifiers_list(DateTimeZone::ALL_WITH_BC),
            static fn (string $identifier): bool => strcasecmp($identifier, $timezone) === 0,
        )) {
            return;
        }

        $config->set('app.timezone', date_default_timezone_get());
    }

    /**
     * Get the requested output format.
     *
     * @return null|'agent'|'cli'|'github'|'json'
     */
    protected function format(): ?string
    {
        $format = $this->input()->string('format')->toString();

        if (! in_array($format, ['cli', 'json', 'github', 'agent'], true)) {
            $this->error('The --format option must be one of: cli, json, github, agent.');

            return null;
        }

        if (! $this->input->hasParameterOption('--format') && AgentDetector::detect()->isAgent) {
            return 'agent';
        }

        return $format;
    }

    /**
     * Get the configured exit-code threshold.
     *
     * @return null|'fail'|'never'|'warn'
     */
    protected function failOn(): ?string
    {
        $failOn = $this->input()->string('fail-on')->toString();

        if (! in_array($failOn, [Status::Fail->value, Status::Warn->value, 'never'], true)) {
            $this->error('The --fail-on option must be one of: fail, warn, never.');

            return null;
        }

        return $failOn;
    }

    /**
     * Determine whether the fix option is valid for the format.
     *
     * @param 'agent'|'cli'|'github'|'json' $format
     */
    protected function fixOptionIsValidFor(string $format): bool
    {
        if ($format === 'cli' || $format === 'agent' || ! $this->input()->boolean('fix')) {
            return true;
        }

        $this->error('The --fix option may only be used with the cli or agent output formats.');

        return false;
    }

    /**
     * Begin a run configured from the command options for the output format.
     *
     * @param 'agent'|'cli'|'github'|'json' $format
     *
     * @throws InvalidArgumentException
     */
    protected function runner(Doctor $doctor, string $format): PendingRun
    {
        $runner = $doctor->only(...$this->selectors('only'))
            ->except(...$this->selectors('except'))
            ->bail($this->input()->boolean('bail'));

        if ($format === 'cli') {
            return $runner
                ->when($this->shouldUseTasks(), fn (PendingRun $runner) => $runner
                    ->observeUsing($this->taskObserver())
                    ->observeFixesUsing($this->fixObserver()))
                ->fixUsing(fn (DiagnosticOutcome $outcome): bool|string => $this->fixDecision($outcome))
                ->beforeRerun(function (): void {
                    $this->restorePrompts();

                    info('Re-running diagnostics after applying fixes...');
                });
        }

        if ($format === 'agent' && $this->input()->boolean('fix')) {
            return $runner->fixUsing(static fn (DiagnosticOutcome $outcome): bool => ! $outcome->fixRequiresOption());
        }

        return $runner;
    }

    /**
     * Get the selectors passed to an option.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    protected function selectors(string $option): array
    {
        $given = $this->option($option);
        $selectors = [];

        // Only an omitted option is an empty list. A bare flag such as "--only --fix" parses as
        // [null], and a programmatic call can pass null or one string.
        foreach (is_array($given) ? $given : [$given] as $selector) {
            if (! is_string($selector)) {
                throw new InvalidArgumentException("The --{$option} option requires a value.");
            }

            $selectors[] = $selector;
        }

        return $selectors;
    }

    /**
     * Determine whether Hypervel Prompts tasks should be used.
     */
    protected function shouldUseTasks(): bool
    {
        return $this->output->isDecorated()
            && $this->input->isInteractive();
    }

    /**
     * Get the callback that observes each diagnostic group as a console task.
     *
     * @return Closure(string, GroupContinuation): void
     */
    protected function taskObserver(): Closure
    {
        return function (string $group, Closure $next): void {
            task(
                label: sprintf('%s diagnostics', ucfirst($group)),
                limit: 0,
                keepSummary: true,
                callback: fn (Logger $logger) => $this->observeGroupTask($next, $logger),
            );
        };
    }

    /**
     * Get the callback that shows a spinner while each fix is applied.
     *
     * @return Closure(DiagnosticOutcome, FixContinuation): void
     */
    protected function fixObserver(): Closure
    {
        return function (DiagnosticOutcome $outcome, Closure $apply): void {
            spin(
                callback: function () use ($apply): void {
                    try {
                        $apply();
                    } finally {
                        // Restore before the spinner erases itself, so it erases from Doctor's output.
                        $this->restorePrompts();
                    }
                },
                message: sprintf('Fixing "%s"...', $outcome->diagnostic->name),
            );
        };
    }

    /**
     * Observe a diagnostic group within a console task.
     *
     * @param GroupContinuation $next
     */
    protected function observeGroupTask(Closure $next, Logger $logger): void
    {
        $next(
            before: function (Diagnostic $diagnostic) use ($logger): void {
                $logger->subLabel($diagnostic->name);
            },
            after: function (DiagnosticOutcome $outcome) use ($logger): void {
                $this->logOutcome($logger, $outcome);
            },
        );

        $logger->subLabel('');
    }

    /**
     * Write a diagnostic outcome to the task logger.
     */
    protected function logOutcome(Logger $logger, DiagnosticOutcome $outcome): void
    {
        $name = $outcome->diagnostic->name;

        match ($outcome->result->status) {
            Status::Pass => $logger->success($name),
            Status::Notice, Status::Skip => $logger->line($name . ': ' . $outcome->result->summary),
            Status::Warn => $logger->warning($name . ': ' . $outcome->result->summary),
            Status::Fail, Status::Error => $logger->error($name . ': ' . $outcome->result->summary),
        };
    }

    /**
     * Decide whether a fix should be applied and with which option.
     */
    protected function fixDecision(DiagnosticOutcome $outcome): bool|string
    {
        if ($this->input()->boolean('fix')) {
            return ! $outcome->fixRequiresOption();
        }

        if ($outcome->fixRequiresOption()) {
            return $this->chooseFix($outcome);
        }

        $this->restorePrompts();

        if (! $this->input->isInteractive() || ! Prompt::isInteractive()) {
            return false;
        }

        $this->renderer()->renderFixConfirmation($outcome);

        return confirm($this->confirmationPrompt($outcome), default: true);
    }

    /**
     * Let the user choose between the fix options or decline the fix.
     *
     * Fixes that require a choice are never applied under --fix or without
     * an interactive terminal; the failure renders with its remediation.
     */
    protected function chooseFix(DiagnosticOutcome $outcome): bool|string
    {
        $this->restorePrompts();

        if (! $this->input->isInteractive() || ! Prompt::isInteractive()) {
            return false;
        }

        $this->renderer()->renderFixConfirmation($outcome);

        $choice = select(
            label: $this->confirmationPrompt($outcome),
            options: $outcome->result->fixOptions + [
                self::SKIP_FIX => $outcome->result->fixDeclineLabel ?? 'Skip — leave unfixed',
            ],
        );

        // PHP coerces numeric-string array keys to integers, so restore the
        // declared string option value before it flows back to the runner.
        return $choice === self::SKIP_FIX ? false : (string) $choice;
    }

    /**
     * Restore the prompts configuration.
     *
     * Diagnostic fixes can change the prompt output or fallbacks directly.
     * Restore Doctor's settings before its next message or confirmation.
     */
    protected function restorePrompts(): void
    {
        $this->configurePrompts($this->input);
    }

    /**
     * Get the confirmation prompt for a diagnostic fix.
     */
    protected function confirmationPrompt(DiagnosticOutcome $outcome): string
    {
        return $outcome->result->confirmation
            ?? ($outcome->fixRequiresOption()
                ? sprintf('How should "%s" be fixed?', $outcome->diagnostic->name)
                : sprintf('Fix "%s"?', $outcome->diagnostic->name));
    }

    /**
     * Get the interactive CLI renderer.
     */
    protected function renderer(): CliRenderer
    {
        return $this->renderer ??= new CliRenderer($this->output);
    }

    /**
     * Determine the command exit code for the report.
     *
     * @param 'fail'|'never'|'warn' $failOn
     */
    protected function exitCode(DiagnosticReport $report, string $failOn): int
    {
        if ($failOn === 'never') {
            return self::SUCCESS;
        }

        if ($failOn === Status::Warn->value) {
            return $report->hasFailures() || $report->hasWarnings() ? self::FAILURE : self::SUCCESS;
        }

        return $report->hasFailures() ? self::FAILURE : self::SUCCESS;
    }
}
