<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use ArgumentCountError;
use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Results\DiagnosticFixOutcome;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticReport;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use LogicException;
use Throwable;

use function array_values;
use function func_num_args;
use function is_subclass_of;
use function sprintf;

/**
 * @phpstan-import-type GroupContinuation from PendingRun
 * @phpstan-import-type FixContinuation from PendingRun
 */
final class Doctor
{
    /**
     * The registered diagnostic classes.
     *
     * @var array<class-string<Diagnostic>, class-string<Diagnostic>>
     */
    private array $diagnostics = [];

    /**
     * Create a new Doctor instance.
     */
    public function __construct(
        private readonly Container $container,
        private readonly Repository $config,
        private readonly EnvironmentMode $mode,
    ) {
    }

    /**
     * Register a diagnostic.
     *
     * On the shared Doctor service, the registration affects subsequent runs.
     *
     * @param class-string $diagnostic
     */
    #[BootOnly(whenShared: true)]
    public function diagnostic(string $diagnostic): self
    {
        if (! is_subclass_of($diagnostic, Diagnostic::class)) {
            throw new InvalidArgumentException('Diagnostics must extend [' . Diagnostic::class . '].');
        }

        $this->diagnostics[$diagnostic] = $diagnostic;

        return $this;
    }

    /**
     * Register multiple diagnostics.
     *
     * On the shared Doctor service, the registration affects subsequent runs.
     *
     * @param iterable<class-string> $diagnostics
     */
    #[BootOnly(whenShared: true)]
    public function diagnostics(iterable $diagnostics): self
    {
        foreach ($diagnostics as $diagnostic) {
            $this->diagnostic($diagnostic);
        }

        return $this;
    }

    /**
     * Get the registered diagnostic classes.
     *
     * @return list<class-string<Diagnostic>>
     */
    public function registered(): array
    {
        return array_values($this->diagnostics);
    }

    /**
     * Determine whether any diagnostics are registered.
     */
    public function hasDiagnostics(): bool
    {
        return $this->diagnostics !== [];
    }

    /**
     * Run the registered diagnostics.
     */
    public function run(): DiagnosticReport
    {
        return $this->pendingRun()->run();
    }

    /**
     * Begin a run constrained to diagnostics matching the given selectors.
     *
     * Selectors may reference a diagnostic class, class basename, group, or
     * package name.
     */
    public function only(string ...$selectors): PendingRun
    {
        return $this->pendingRun()->only(...$selectors);
    }

    /**
     * Begin a run that excludes diagnostics matching the given selectors.
     */
    public function except(string ...$selectors): PendingRun
    {
        return $this->pendingRun()->except(...$selectors);
    }

    /**
     * Begin a run that stops after the first failing diagnostic.
     */
    public function bail(bool $bail = true): PendingRun
    {
        return $this->pendingRun()->bail($bail);
    }

    /**
     * Begin a run that observes each diagnostic group through the given callback.
     *
     * @param Closure(string, GroupContinuation): void $callback
     */
    public function observeUsing(Closure $callback): PendingRun
    {
        return $this->pendingRun()->observeUsing($callback);
    }

    /**
     * Begin a run that applies fixes approved by the given callback.
     *
     * @param Closure(DiagnosticOutcome): bool $callback
     */
    public function fixUsing(Closure $callback): PendingRun
    {
        return $this->pendingRun()->fixUsing($callback);
    }

    /**
     * Begin a run that observes each applied fix through the given callback.
     *
     * @param Closure(DiagnosticOutcome, FixContinuation): void $callback
     */
    public function observeFixesUsing(Closure $callback): PendingRun
    {
        return $this->pendingRun()->observeFixesUsing($callback);
    }

    /**
     * Begin a run that invokes the given callback when applied fixes require
     * the diagnostics to be re-run.
     *
     * @param Closure(): void $callback
     */
    public function beforeRerun(Closure $callback): PendingRun
    {
        return $this->pendingRun()->beforeRerun($callback);
    }

    /**
     * Begin a new pending diagnostic run.
     */
    private function pendingRun(): PendingRun
    {
        return new PendingRun($this, $this->defaultSelection());
    }

    /**
     * Get the diagnostic selection configured for the application.
     */
    private function defaultSelection(): DiagnosticSelection
    {
        return DiagnosticSelection::make(
            only: $this->config->array('doctor.only'),
            except: $this->config->array('doctor.except'),
        );
    }

    /**
     * Build a fresh instance of a diagnostic and run it.
     *
     * A diagnostic that cannot be built is reported as an error, like one whose check throws.
     */
    public function check(DiagnosticDefinition $diagnostic): DiagnosticOutcome
    {
        $instance = null;

        try {
            $instance = $this->container->makeTransient($diagnostic->class);
            $result = $instance->check();
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            $result = DiagnosticResult::error($e->getMessage())
                ->withContext('exception', $e::class);
        }

        return new DiagnosticOutcome($diagnostic, $instance, $result, $this->mode);
    }

    /**
     * Run the fix for a diagnostic outcome.
     */
    public function fix(DiagnosticOutcome $outcome): DiagnosticFixOutcome
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('Doctor::fix() accepts only the diagnostic outcome.');
        }

        $diagnostic = $outcome->diagnostic;

        // The fix runs on the instance that was checked, which a binding may have built from a fixable
        // subclass. One that could not be built has nothing to fix.
        $instance = $outcome->instance;

        if (! $instance instanceof Fixable || ! $outcome->fixable() || ! $outcome->result->fixableIn($this->mode)) {
            throw new LogicException(sprintf('Diagnostic outcome [%s] is not fixable.', $outcome->result->code ?? $diagnostic->class));
        }

        try {
            $result = $instance->fix($outcome->result);
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            $result = FixResult::error(
                sprintf('Failed to fix %s: %s', $diagnostic->name, $e->getMessage()),
            )->withContext('exception', $e::class);
        }

        return new DiagnosticFixOutcome($diagnostic, $result);
    }

    /**
     * Get the selected diagnostics grouped by diagnostic group, in registration order.
     *
     * No diagnostic is built here. Each one is built when it is checked. PHP turns a numeric
     * group name into an integer key, so read the name from a definition, not from the key.
     *
     * @return array<array-key, non-empty-list<DiagnosticDefinition>>
     */
    public function selectedByGroup(?DiagnosticSelection $selection = null): array
    {
        $groups = [];

        foreach ($this->diagnostics as $class) {
            $diagnostic = DiagnosticDefinition::for($class);

            if ($selection === null || $selection->matches($diagnostic)) {
                $groups[$diagnostic->group][] = $diagnostic;
            }
        }

        return $groups;
    }
}
