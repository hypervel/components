<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use Closure;
use Hypervel\Doctor\Results\DiagnosticFixOutcome;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticReport;
use Hypervel\Support\Traits\Conditionable;
use LogicException;

use function array_push;

/**
 * @phpstan-type BeforeDiagnostic Closure(DiagnosticDefinition): void
 * @phpstan-type AfterDiagnostic Closure(DiagnosticOutcome): void
 * @phpstan-type GroupContinuation Closure(BeforeDiagnostic|null $before, AfterDiagnostic|null $after): void
 * @phpstan-type FixContinuation Closure(): DiagnosticFixOutcome
 */
final class PendingRun
{
    use Conditionable;

    /**
     * The callback used to observe each diagnostic group.
     *
     * @var null|(Closure(string, GroupContinuation): void)
     */
    private ?Closure $observer = null;

    /**
     * The callback that determines whether a failing diagnostic should be fixed.
     *
     * @var null|(Closure(DiagnosticOutcome): bool)
     */
    private ?Closure $fix = null;

    /**
     * The callback used to observe each applied fix.
     *
     * @var null|(Closure(DiagnosticOutcome, FixContinuation): void)
     */
    private ?Closure $fixObserver = null;

    /**
     * The callback invoked when applied fixes require the diagnostics to be re-run.
     *
     * @var null|(Closure(): void)
     */
    private ?Closure $beforeRerun = null;

    /**
     * Whether the run should stop after the first failing diagnostic.
     */
    private bool $bail = false;

    /**
     * Create a new pending diagnostic run.
     */
    public function __construct(
        private readonly Doctor $doctor,
        private DiagnosticSelection $selection,
    ) {
    }

    /**
     * Constrain the run to diagnostics matching the given selectors.
     *
     * Selectors may reference a diagnostic class, class basename, group, or
     * package name. Repeated calls intersect with previous constraints.
     */
    public function only(string ...$selectors): self
    {
        $this->selection = $this->selection->constrain(only: $selectors);

        return $this;
    }

    /**
     * Exclude diagnostics matching the given selectors from the run.
     */
    public function except(string ...$selectors): self
    {
        $this->selection = $this->selection->constrain(except: $selectors);

        return $this;
    }

    /**
     * Stop the run after the first failing diagnostic.
     */
    public function bail(bool $bail = true): self
    {
        $this->bail = $bail;

        return $this;
    }

    /**
     * Observe each diagnostic group through the given callback.
     *
     * The callback receives the group name and a controlled continuation that
     * runs the group. The continuation accepts an optional "before" callback
     * invoked with each diagnostic's definition before it is built, and an
     * optional "after" callback invoked with each outcome.
     *
     * @param Closure(string, GroupContinuation): void $callback
     */
    public function observeUsing(Closure $callback): self
    {
        $this->observer = $callback;

        return $this;
    }

    /**
     * Apply fixes approved by the given callback.
     *
     * @param Closure(DiagnosticOutcome): bool $callback
     */
    public function fixUsing(Closure $callback): self
    {
        $this->fix = $callback;

        return $this;
    }

    /**
     * Observe each applied fix through the given callback.
     *
     * The callback receives the failing outcome and a continuation that
     * applies the fix and returns its outcome. It must invoke the continuation.
     *
     * @param Closure(DiagnosticOutcome, FixContinuation): void $callback
     */
    public function observeFixesUsing(Closure $callback): self
    {
        $this->fixObserver = $callback;

        return $this;
    }

    /**
     * Invoke the given callback when applied fixes require the diagnostics to be re-run.
     */
    public function beforeRerun(Closure $callback): self
    {
        $this->beforeRerun = $callback;

        return $this;
    }

    /**
     * Run the diagnostics.
     */
    public function run(): DiagnosticReport
    {
        $report = $this->check();

        if ($this->fix === null) {
            return $report;
        }

        $fixes = $this->fixes($report, $this->fix);

        if ($fixes === []) {
            return $report;
        }

        if ($this->beforeRerun !== null) {
            ($this->beforeRerun)();
        }

        return $this->check()->withFixes($fixes);
    }

    /**
     * Check the selected diagnostics and gather their outcomes into a report.
     */
    private function check(): DiagnosticReport
    {
        $outcomes = [];

        foreach ($this->doctor->selectedByGroup($this->selection) as $diagnostics) {
            $groupOutcomes = $this->checkGroup($diagnostics[0]->group, $diagnostics);
            array_push($outcomes, ...$groupOutcomes);

            if ($this->bail && $this->hasFailure($groupOutcomes)) {
                break;
            }
        }

        return new DiagnosticReport($outcomes);
    }

    /**
     * Check a diagnostic group while allowing its progress to be observed.
     *
     * @param list<DiagnosticDefinition> $diagnostics
     * @return list<DiagnosticOutcome>
     */
    private function checkGroup(string $group, array $diagnostics): array
    {
        if ($this->observer === null) {
            return $this->checkDiagnostics($diagnostics);
        }

        $outcomes = null;

        ($this->observer)($group, function (?Closure $before = null, ?Closure $after = null) use (&$outcomes, $diagnostics): void {
            $outcomes = $this->checkDiagnostics($diagnostics, $before, $after);
        });

        return $outcomes ?? throw new LogicException('A diagnostic group observer must invoke its continuation.');
    }

    /**
     * Check the given diagnostics.
     *
     * @param list<DiagnosticDefinition> $diagnostics
     * @param null|(Closure(DiagnosticDefinition): void) $before
     * @param null|(Closure(DiagnosticOutcome): void) $after
     * @return list<DiagnosticOutcome>
     */
    private function checkDiagnostics(array $diagnostics, ?Closure $before = null, ?Closure $after = null): array
    {
        $outcomes = [];

        foreach ($diagnostics as $diagnostic) {
            if ($before !== null) {
                $before($diagnostic);
            }

            $outcome = $this->doctor->check($diagnostic);
            $outcomes[] = $outcome;

            if ($after !== null) {
                $after($outcome);
            }

            if ($this->bail && $outcome->result->status->failed()) {
                break;
            }
        }

        return $outcomes;
    }

    /**
     * Determine whether the outcomes contain a failure.
     *
     * @param list<DiagnosticOutcome> $outcomes
     */
    private function hasFailure(array $outcomes): bool
    {
        foreach ($outcomes as $outcome) {
            if ($outcome->result->status->failed()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply a diagnostic fix while allowing it to be observed.
     */
    private function applyFix(DiagnosticOutcome $outcome): DiagnosticFixOutcome
    {
        if ($this->fixObserver === null) {
            return $this->doctor->fix($outcome);
        }

        $fix = null;

        ($this->fixObserver)($outcome, function () use (&$fix, $outcome): DiagnosticFixOutcome {
            return $fix = $this->doctor->fix($outcome);
        });

        return $fix ?? throw new LogicException('A fix observer must invoke its continuation.');
    }

    /**
     * Apply the approved fixes for the report's failing diagnostics.
     *
     * @param Closure(DiagnosticOutcome): bool $fix
     * @return list<DiagnosticFixOutcome>
     */
    private function fixes(DiagnosticReport $report, Closure $fix): array
    {
        $fixes = [];

        foreach ($report->diagnostics() as $outcome) {
            if (! $outcome->fixable()) {
                continue;
            }

            if ($fix($outcome) !== true) {
                continue;
            }

            $fixes[] = $this->applyFix($outcome);
        }

        return $fixes;
    }
}
