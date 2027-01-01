<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Support;

use ArgumentCountError;
use Closure;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\DiagnosticDefinition;
use Hypervel\Doctor\Diagnostics\ApplicationKeyIsSet;
use Hypervel\Doctor\DiagnosticSource;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticFixOutcome;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticReport;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\DatabaseDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\DefaultMetadataDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\FixableDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\FixesSharedStateDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\LocalOnlyFixableDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\NoticeDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\PackagedDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\PassingDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\SharedStateWasFixedDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\ThrowingDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\ThrowingFixableDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\ThrowingFixDiagnostic;
use Hypervel\Tests\Doctor\Fixtures\Diagnostics\WarningDiagnostic;
use Hypervel\Tests\Doctor\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Command\Command;
use Throwable;

use function array_keys;
use function array_map;

class DoctorTest extends TestCase
{
    public function testRegistersDiagnostics(): void
    {
        $doctor = $this->app->build(Doctor::class);

        $doctor->diagnostic(PassingDiagnostic::class);

        $this->assertSame([PassingDiagnostic::class], $doctor->registered());
        $this->assertTrue($doctor->hasDiagnostics());
    }

    public function testRejectsClassesThatAreNotDiagnostics(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->app->build(Doctor::class)->diagnostic(stdClass::class);
    }

    public function testResolvesDiagnosticSourcesFromTheClassFile(): void
    {
        $this->assertSame('hypervel/components', DiagnosticSource::resolve(PassingDiagnostic::class)->package);
        $this->assertSame('symfony/console', DiagnosticSource::resolve(Command::class)->package);
        $this->assertSame('tests/Doctor/Fixtures/Diagnostics/PassingDiagnostic.php', DiagnosticSource::resolve(PassingDiagnostic::class)->relativeFile);
        $this->assertTrue(DiagnosticSource::resolve(PassingDiagnostic::class)->application);
        $this->assertFalse(DiagnosticSource::resolve(ApplicationKeyIsSet::class)->application);
        $this->assertFalse(DiagnosticSource::resolve(Command::class)->application);
        $this->assertSame('hypervel/components', DiagnosticDefinition::for(PassingDiagnostic::class)->source()->label());
    }

    public function testADeclaredPackageReplacesTheOneFoundFromTheClassFile(): void
    {
        $source = DiagnosticSource::resolve(PackagedDiagnostic::class);

        $this->assertSame('vendor/package', $source->label());
        $this->assertFalse($source->application);
        $this->assertSame('tests/Doctor/Fixtures/Diagnostics/PackagedDiagnostic.php', $source->relativeFile);
    }

    public function testRunsRegisteredDiagnostics(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            WarningDiagnostic::class,
        ]);

        $report = $doctor->only('testing')->run();

        $this->assertCount(2, $report->diagnostics());
        $this->assertTrue($report->hasWarnings());
        $this->assertFalse($report->hasFailures());
        $this->assertSame('Re-run this diagnostic after addressing the warning.', $report->diagnostics()[1]->result->remediation);
    }

    public function testRunsDiagnosticsInFirstSeenGroupOrder(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
            WarningDiagnostic::class,
        ]);

        $groups = $doctor->selectedByGroup();
        $expected = [
            PassingDiagnostic::class,
            WarningDiagnostic::class,
            DatabaseDiagnostic::class,
        ];

        $this->assertSame(['testing', 'database'], array_keys($groups));
        $this->assertSame($expected, array_map(
            static fn (DiagnosticDefinition $diagnostic): string => $diagnostic->class,
            [...$groups['testing'], ...$groups['database']],
        ));
        $this->assertSame($expected, array_map(
            static fn (DiagnosticOutcome $outcome): string => $outcome->diagnostic->class,
            $doctor->run()->diagnostics(),
        ));
    }

    public function testDoesNotTreatNoticesAsWarnings(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostic(NoticeDiagnostic::class);

        $report = $doctor->run();

        $this->assertSame('notice', $report->diagnostics()[0]->result->status->value);
        $this->assertFalse($report->hasWarnings());
        $this->assertFalse($report->hasFailures());
    }

    public function testDefaultsDiagnosticMetadataFromTheClassName(): void
    {
        $diagnostic = DiagnosticDefinition::for(DefaultMetadataDiagnostic::class);

        $this->assertSame('Default metadata diagnostic', $diagnostic->name);
        $this->assertSame('default-metadata-diagnostic', $diagnostic->group);
        // A subclass does not inherit the metadata its parent declares.
        $this->assertSame('memoizing-doctor-diagnostic', DiagnosticDefinition::for(MemoizingDoctorDiagnostic::class)->group);
    }

    #[TestWith(['group'])]
    #[TestWith(['name'])]
    #[TestWith(['package'])]
    public function testRejectsBlankDeclaredMetadata(string $argument): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The diagnostic {$argument} must not be blank.");

        new DiagnosticMetadata(...[$argument => ' ']);
    }

    #[TestWith(['group', 'storage,cache'])]
    #[TestWith(['group', ' storage'])]
    #[TestWith(['package', 'acme/audit '])]
    public function testRejectsDeclaredSelectorsThatCouldNeverBeSelected(string $argument, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("The diagnostic {$argument} [{$value}] must not contain a comma or surrounding whitespace.");

        new DiagnosticMetadata(...[$argument => $value]);
    }

    public function testBuildsOnlyTheDiagnosticsItRuns(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            UnbuildableDoctorDiagnostic::class,
            PassingDiagnostic::class,
        ]);

        $this->assertSame(['unbuildable-doctor-diagnostic', 'testing'], array_keys($doctor->selectedByGroup()));

        $report = $doctor->only('PassingDiagnostic')->run();

        $this->assertCount(1, $report->diagnostics());
        $this->assertFalse($report->hasFailures());
    }

    public function testReportsADiagnosticThatCannotBeBuiltAndOffersNoFix(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostic(UnbuildableDoctorDiagnostic::class);
        $offered = false;

        $report = $doctor
            ->fixUsing(function () use (&$offered): bool {
                $offered = true;

                return true;
            })
            ->run();
        $outcome = $report->diagnostics()[0];

        $this->assertSame('error', $outcome->result->status->value);
        $this->assertSame('The diagnostic could not be built.', $outcome->result->summary);
        $this->assertNull($outcome->instance);
        $this->assertFalse($outcome->fixable());
        $this->assertFalse($offered);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('is not fixable');

        $this->app->build(Doctor::class)->fix($outcome);
    }

    public function testFixesADiagnosticWhoseBindingBuildsAFixableSubclass(): void
    {
        $this->app->bind(ReplaceableDoctorDiagnostic::class, FixableReplacementDoctorDiagnostic::class);
        $doctor = $this->app->build(Doctor::class)->diagnostic(ReplaceableDoctorDiagnostic::class);

        $report = $doctor->fixUsing(fn (): bool => true)->run();

        $this->assertCount(1, $report->fixes());
        $this->assertSame('The replacement was repaired.', $report->fixes()[0]->result->summary);
    }

    public function testRunsDiagnosticsInRegistrationOrder(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            PackagedDiagnostic::class,
        ]);

        $report = $doctor->run();

        $this->assertCount(2, $report->diagnostics());
        $this->assertSame(PassingDiagnostic::class, $report->diagnostics()[0]->diagnostic->class);
        $this->assertSame(PackagedDiagnostic::class, $report->diagnostics()[1]->diagnostic->class);
    }

    public function testConvertsDiagnosticExceptionsIntoErrorResults(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostic(ThrowingDiagnostic::class);

        $report = $doctor->run();
        $outcome = $report->diagnostics()[0];

        $this->assertSame(ThrowingDiagnostic::class, $outcome->diagnostic->class);
        $this->assertSame('error', $outcome->result->status->value);
        $this->assertSame('The diagnostic exploded.', $outcome->result->summary);
        $this->assertTrue($report->hasFailures());
    }

    public function testRunsAFixSuppliedByTheDiagnostic(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostic(FixableDiagnostic::class);

        $outcome = $doctor->run()->diagnostics()[0];

        $this->assertInstanceOf(Fixable::class, $outcome->instance);
        $this->assertTrue($outcome->fixable());
        $this->assertSame('Fix the testing diagnostic?', $outcome->result->confirmation);
        $this->assertSame('Apply the testing diagnostic fix.', $outcome->result->remediation);

        $fix = $doctor->fix($outcome);

        $this->assertSame('pass', $fix->result->status->value);
        $this->assertSame('The diagnostic was fixed.', $fix->result->summary);
    }

    public function testDeterminesWhetherAResultIsFixableInAnEnvironmentMode(): void
    {
        $this->assertFalse(DiagnosticResult::fail('Unmarked')->fixableIn(EnvironmentMode::Local));
        $this->assertTrue(DiagnosticResult::fail('Unscoped')->fixable()->fixableIn(EnvironmentMode::Local));
        $this->assertTrue(DiagnosticResult::fail('Unscoped')->fixable()->fixableIn(EnvironmentMode::Production));
        $this->assertTrue(DiagnosticResult::fail('Local')->fixable(EnvironmentMode::Local)->fixableIn(EnvironmentMode::Local));
        $this->assertFalse(DiagnosticResult::fail('Local')->fixable(EnvironmentMode::Local)->fixableIn(EnvironmentMode::Production));
    }

    #[TestWith(['local', true])]
    #[TestWith(['production', false])]
    #[TestWith(['preview', false])]
    public function testResolvesLocalOnlyFixabilityFromTheApplicationEnvironment(string $environment, bool $fixable): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $outcome = $this->app->build(Doctor::class)->check(DiagnosticDefinition::for(LocalOnlyFixableDiagnostic::class));

        $this->assertSame($fixable, $outcome->fixable());
    }

    public function testKeepsItsSelectionAndModeAfterAnotherApplicationBoots(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        config(['doctor.only' => [LocalOnlyFixableDiagnostic::class]]);

        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            LocalOnlyFixableDiagnostic::class,
        ]);
        $outcome = $doctor->check(DiagnosticDefinition::for(LocalOnlyFixableDiagnostic::class));

        $this->refreshApplication();
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['doctor.only' => [PassingDiagnostic::class]]);

        $report = $doctor->fixUsing(fn (DiagnosticOutcome $outcome): bool => true)->run();

        $this->assertTrue($outcome->fixable());
        $this->assertSame([LocalOnlyFixableDiagnostic::class], array_map(
            static fn (DiagnosticOutcome $outcome): string => $outcome->diagnostic->class,
            $report->diagnostics(),
        ));
        $this->assertCount(1, $report->fixes());
    }

    public function testSkipsLocalOnlyFixesOutsideLocalMode(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $offered = false;
        $report = $this->app->build(Doctor::class)
            ->diagnostic(LocalOnlyFixableDiagnostic::class)
            ->fixUsing(function (DiagnosticOutcome $outcome) use (&$offered): bool {
                $offered = true;

                return true;
            })
            ->run();

        $this->assertSame([], $report->fixes());
        $this->assertTrue($report->hasFailures());
        $this->assertFalse($offered);
    }

    public function testAppliesLocalOnlyFixesInLocalMode(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');

        $report = $this->app->build(Doctor::class)
            ->diagnostic(LocalOnlyFixableDiagnostic::class)
            ->fixUsing(fn (DiagnosticOutcome $outcome): bool => true)
            ->run();

        $this->assertCount(1, $report->fixes());
        $this->assertSame('The local diagnostic was fixed.', $report->fixes()[0]->result->summary);
    }

    public function testRejectsDirectFixesForOutcomesBlockedInItsOwnEnvironment(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('is not fixable');
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new LocalOnlyFixableDiagnostic,
            (new LocalOnlyFixableDiagnostic)->check(),
            EnvironmentMode::Local,
        ));
    }

    public function testKeepsUnscopedOutcomesFixableInProductionMode(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $outcome = $this->app->build(Doctor::class)
            ->diagnostic(FixableDiagnostic::class)
            ->run()
            ->diagnostics()[0];

        $this->assertTrue($outcome->fixable());
    }

    public function testRejectsFixOptions(): void
    {
        $this->expectException(ArgumentCountError::class);
        $this->expectExceptionMessageIsOrContains('accepts only the diagnostic outcome');
        // @phpstan-ignore hypervel.extraArguments (verify runtime rejection of the removed option)
        $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new FixableDiagnostic,
            (new FixableDiagnostic)->check(),
            EnvironmentMode::Production,
        ), 'a');
    }

    public function testTurnsFixExceptionsIntoHelpfulErrorResults(): void
    {
        $fix = $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new ThrowingFixDiagnostic,
            DiagnosticResult::fail('The diagnostic failed.')->fixable(),
            EnvironmentMode::Production,
        ));

        $this->assertSame('error', $fix->result->status->value);
        $this->assertSame('Failed to fix Testing diagnostic fix throws: permission denied', $fix->result->summary);
    }

    public function testRejectsFixesForDiagnosticsThatAreNotFixable(): void
    {
        $this->expectException(LogicException::class);
        $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new PassingDiagnostic,
            DiagnosticResult::fail('The diagnostic failed.'),
            EnvironmentMode::Production,
        ));
    }

    public function testRejectsFixesForOutcomesThatAreNotExplicitlyFixable(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('is not fixable');
        $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new FixableDiagnostic,
            DiagnosticResult::fail('The diagnostic failed.'),
            EnvironmentMode::Production,
        ));
    }

    public function testRejectsFixesForErrorOutcomesEvenWhenMarkedFixable(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('is not fixable');
        $this->app->build(Doctor::class)->fix($this->outcomeOf(
            new FixableDiagnostic,
            DiagnosticResult::error('The diagnostic errored.')->fixable(),
            EnvironmentMode::Production,
        ));
    }

    public function testDoesNotOfferAnAutomaticFixAfterAFixableDiagnosticThrows(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostic(ThrowingFixableDiagnostic::class);
        $offered = false;

        $report = $doctor
            ->fixUsing(function (DiagnosticOutcome $outcome) use (&$offered): bool {
                $offered = true;

                return true;
            })
            ->run();

        $this->assertSame('error', $report->diagnostics()[0]->result->status->value);
        $this->assertFalse($report->diagnostics()[0]->fixable());
        $this->assertSame([], $report->fixes());
        $this->assertFalse($offered);
    }

    public function testAppliesConfiguredSelectorsToProgrammaticRuns(): void
    {
        config(['doctor.only' => ['database']]);

        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
        ]);

        $report = $doctor->run();

        $this->assertCount(1, $report->diagnostics());
        $this->assertSame(DatabaseDiagnostic::class, $report->diagnostics()[0]->diagnostic->class);
    }

    public function testConstrainsRunsWithFluentOnlyAndExceptSelectors(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
            PackagedDiagnostic::class,
        ]);

        $report = $doctor
            ->only('testing')
            ->except('vendor/package')
            ->run();

        $this->assertCount(1, $report->diagnostics());
        $this->assertSame(PassingDiagnostic::class, $report->diagnostics()[0]->diagnostic->class);
    }

    public function testIntersectsRepeatedFluentOnlyConstraints(): void
    {
        config(['doctor.only' => ['testing']]);

        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
            PackagedDiagnostic::class,
        ]);

        $report = $doctor
            ->only(PassingDiagnostic::class, DatabaseDiagnostic::class)
            ->run();

        $this->assertCount(1, $report->diagnostics());
        $this->assertSame(PassingDiagnostic::class, $report->diagnostics()[0]->diagnostic->class);
    }

    public function testBailsAfterTheFirstFailingDiagnostic(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            WarningDiagnostic::class,
            FixableDiagnostic::class,
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
        ]);

        $report = $doctor->bail()->run();

        $this->assertSame([
            WarningDiagnostic::class,
            FixableDiagnostic::class,
        ], array_map(
            static fn (DiagnosticOutcome $outcome): string => $outcome->diagnostic->class,
            $report->diagnostics(),
        ));
    }

    public function testTreatsDiagnosticErrorsAsFailuresWhenBailing(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            ThrowingDiagnostic::class,
            PassingDiagnostic::class,
        ]);

        $report = $doctor->bail()->run();

        $this->assertCount(1, $report->diagnostics());
        $this->assertSame(ThrowingDiagnostic::class, $report->diagnostics()[0]->diagnostic->class);
        $this->assertSame('error', $report->diagnostics()[0]->result->status->value);
    }

    public function testAppliesApprovedFixesAndRerunsTheDiagnostics(): void
    {
        config(['doctor-testing.shared-state-fixed' => false]);

        $doctor = $this->app->build(Doctor::class)->diagnostics([
            FixesSharedStateDiagnostic::class,
            SharedStateWasFixedDiagnostic::class,
        ]);

        $rerunning = false;

        $report = $doctor
            ->fixUsing(fn (DiagnosticOutcome $outcome): bool => true)
            ->beforeRerun(function () use (&$rerunning): void {
                $rerunning = true;
            })
            ->run();

        $this->assertCount(1, $report->fixes());
        $this->assertSame('The shared state fix ran.', $report->fixes()[0]->result->summary);
        $this->assertFalse($report->hasFailures());
        $this->assertTrue($rerunning);
    }

    public function testDoesNotRerunDiagnosticsWhenFixesAreDeclined(): void
    {
        config(['doctor-testing.shared-state-fixed' => false]);

        $doctor = $this->app->build(Doctor::class)->diagnostic(FixesSharedStateDiagnostic::class);

        $rerunning = false;

        $report = $doctor
            ->fixUsing(fn (DiagnosticOutcome $outcome): bool => false)
            ->beforeRerun(function () use (&$rerunning): void {
                $rerunning = true;
            })
            ->run();

        $this->assertSame([], $report->fixes());
        $this->assertTrue($report->hasFailures());
        $this->assertFalse($rerunning);
    }

    public function testOwnsDiagnosticExecutionWhileAllowingProgressToBeObserved(): void
    {
        $doctor = $this->app->build(Doctor::class)->diagnostics([
            PassingDiagnostic::class,
            DatabaseDiagnostic::class,
            ThrowingDiagnostic::class,
        ]);

        $observed = [];

        $report = $doctor
            ->observeUsing(function (string $group, Closure $next) use (&$observed): void {
                $observed[] = 'group:' . $group;

                $next(
                    before: function (DiagnosticDefinition $diagnostic) use (&$observed): void {
                        $observed[] = 'checking:' . class_basename($diagnostic->class);
                    },
                    after: function (DiagnosticOutcome $outcome) use (&$observed): void {
                        $observed[] = 'result:' . $outcome->result->status->value;
                    },
                );
            })
            ->run();

        $this->assertCount(3, $report->diagnostics());
        $this->assertSame('error', $report->diagnostics()[1]->result->status->value);
        $this->assertSame([
            'group:testing',
            'checking:PassingDiagnostic',
            'result:pass',
            'checking:ThrowingDiagnostic',
            'result:error',
            'group:database',
            'checking:DatabaseDiagnostic',
            'result:pass',
        ], $observed);
    }

    public function testANumericGroupNameReachesTheObserverAsTheDeclaredString(): void
    {
        $observed = [];

        $report = $this->app->build(Doctor::class)
            ->diagnostic(NumericGroupDoctorDiagnostic::class)
            ->observeUsing(function (string $group, Closure $next) use (&$observed): void {
                $observed[] = $group;

                $next();
            })
            ->run();

        $this->assertSame(['2026'], $observed);
        $this->assertCount(1, $report->diagnostics());
    }

    public function testRequiresProgressObserversToContinueRunnerOwnedExecution(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('must invoke its continuation');
        $this->app->build(Doctor::class)
            ->diagnostic(PassingDiagnostic::class)
            ->observeUsing(function (string $group, Closure $next): void {
                // Intentionally do not continue the runner-owned execution.
            })
            ->run();
    }

    public function testAllowsAppliedFixesToBeObserved(): void
    {
        $observed = [];

        $report = $this->app->build(Doctor::class)
            ->diagnostic(FixableDiagnostic::class)
            ->fixUsing(fn (DiagnosticOutcome $outcome): bool => true)
            ->observeFixesUsing(function (DiagnosticOutcome $outcome, Closure $apply) use (&$observed): void {
                $observed[] = 'fixing:' . class_basename($outcome->diagnostic->class);

                $observed[] = 'fixed:' . $apply()->result->status->value;
            })
            ->run();

        $this->assertCount(1, $report->fixes());
        $this->assertSame([
            'fixing:FixableDiagnostic',
            'fixed:pass',
        ], $observed);
    }

    public function testRequiresFixObserversToApplyTheFix(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('must invoke its continuation');
        $this->app->build(Doctor::class)
            ->diagnostic(FixableDiagnostic::class)
            ->fixUsing(fn (DiagnosticOutcome $outcome): bool => true)
            ->observeFixesUsing(function (DiagnosticOutcome $outcome, Closure $apply): void {
                // Intentionally do not apply the fix.
            })
            ->run();
    }

    public function testAppendsFixesToAnExistingDiagnosticReport(): void
    {
        $diagnostic = DiagnosticDefinition::for(PassingDiagnostic::class);
        $first = new DiagnosticFixOutcome($diagnostic, FixResult::pass('The first fix passed.'));
        $second = new DiagnosticFixOutcome($diagnostic, FixResult::pass('The second fix passed.'));

        $report = (new DiagnosticReport)->withFixes([$first])->withFixes([$second]);

        $this->assertSame([$first, $second], $report->fixes());
    }

    public function testDiagnosticInstanceStateIsFreshForPostFixAndLaterRuns(): void
    {
        config(['doctor-testing.shared-state-fixed' => false]);
        $doctor = $this->app->build(Doctor::class)->diagnostic(MemoizingDoctorDiagnostic::class);

        $fixed = null;
        $report = $doctor->fixUsing(function (DiagnosticOutcome $outcome) use (&$fixed): bool {
            $fixed = $outcome->instance;

            return true;
        })->run();

        $this->assertFalse($report->hasFailures());
        $this->assertInstanceOf(MemoizingDoctorDiagnostic::class, $fixed);
        $this->assertNotSame($fixed, $report->diagnostics()[0]->instance);

        config(['doctor-testing.shared-state-fixed' => false]);

        $this->assertTrue($doctor->run()->hasFailures());
    }

    #[DataProvider('canceledOperations')]
    public function testCancellationPropagatesUnchanged(string $operation, bool $carried): void
    {
        $cancellation = $carried
            ? new RuntimeException('Doctor cleanup failed', previous: new CanceledException('Doctor operation canceled'))
            : new CanceledException('Doctor operation canceled');
        $diagnostic = new class($cancellation) extends Diagnostic implements Fixable {
            /**
             * Capture the cancellation raised by diagnostic work.
             */
            public function __construct(private Throwable $cancellation)
            {
            }

            /**
             * Simulate a canceled check.
             */
            public function check(): DiagnosticResult
            {
                throw $this->cancellation;
            }

            /**
             * Simulate a canceled repair.
             */
            public function fix(DiagnosticResult $result): FixResult
            {
                throw $this->cancellation;
            }
        };
        $this->app->bind($diagnostic::class, static fn (): Diagnostic => $diagnostic);
        $doctor = $this->app->build(Doctor::class);

        try {
            match ($operation) {
                'check' => $doctor->check(DiagnosticDefinition::for($diagnostic::class)),
                'fix' => $doctor->fix($this->outcomeOf($diagnostic, DiagnosticResult::fail('Repair required')->fixable(), EnvironmentMode::Production)),
            };
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);

            return;
        }

        $this->fail('The operation must propagate cancellation.');
    }

    /**
     * Provide the runner's diagnostic entry points, with direct and carried cancellation.
     */
    public static function canceledOperations(): array
    {
        return [
            'check' => ['check', false],
            'carried check' => ['check', true],
            'fix' => ['fix', false],
            'carried fix' => ['fix', true],
        ];
    }
}

class ReplaceableDoctorDiagnostic extends Diagnostic
{
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }
}

class FixableReplacementDoctorDiagnostic extends ReplaceableDoctorDiagnostic implements Fixable
{
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::fail('The replacement needs repair.')->fixable();
    }

    public function fix(DiagnosticResult $result): FixResult
    {
        return FixResult::pass('The replacement was repaired.');
    }
}

class UnbuildableDoctorDiagnostic extends Diagnostic implements Fixable
{
    public function __construct()
    {
        throw new RuntimeException('The diagnostic could not be built.');
    }

    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }

    public function fix(DiagnosticResult $result): FixResult
    {
        return FixResult::pass('Fixed.');
    }
}

#[DiagnosticMetadata(group: '2026')]
class NumericGroupDoctorDiagnostic extends Diagnostic
{
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }
}

class MemoizingDoctorDiagnostic extends FixesSharedStateDiagnostic
{
    private ?DiagnosticResult $result = null;

    /**
     * Retain a result for this diagnostic invocation.
     */
    public function check(): DiagnosticResult
    {
        return $this->result ??= parent::check();
    }
}
