<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor;

use DateTimeZone;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\DiagnosticDefinition;
use Hypervel\Doctor\DoctorServiceProvider;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Testbench\TestCase as Testbench;
use Laravel\AgentDetector\AgentDetector;

use function array_any;
use function array_keys;
use function getenv;
use function putenv;
use function strcasecmp;
use function timezone_identifiers_list;

abstract class TestCase extends Testbench
{
    /**
     * @var array<string, false|string>
     */
    private array $agentEnvironment = [];

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->forgetAgentEnvironment();
    }

    /**
     * Restore process environment values after the test.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach ($this->agentEnvironment as $variable => $value) {
                $value === false ? putenv($variable) : putenv("{$variable}={$value}");
            }
        }
    }

    /**
     * Get the package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DoctorServiceProvider::class,
        ];
    }

    /**
     * Build the outcome Doctor reports for a diagnostic instance the test constructed itself.
     */
    protected function outcomeOf(Diagnostic $diagnostic, DiagnosticResult $result, EnvironmentMode $mode): DiagnosticOutcome
    {
        return new DiagnosticOutcome(DiagnosticDefinition::for($diagnostic::class), $diagnostic, $result, $mode);
    }

    /**
     * Clear agent environment variables so output format detection stays
     * deterministic when the suite itself runs inside an AI agent.
     */
    protected function forgetAgentEnvironment(): void
    {
        foreach (['AI_AGENT', ...array_keys(AgentDetector::AGENT_ENV_VARS)] as $variable) {
            $this->agentEnvironment[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    /**
     * Skip the test when the system's timezone data does not include the given timezone.
     *
     * Debian and Ubuntu ship most backward compatible timezones in the optional
     * tzdata-legacy package, and PHP rejects them without it.
     */
    protected function skipUnlessTimezoneIsInstalled(string $timezone): void
    {
        $installed = array_any(
            timezone_identifiers_list(DateTimeZone::ALL_WITH_BC),
            static fn (string $identifier): bool => strcasecmp($identifier, $timezone) === 0,
        );

        if (! $installed) {
            $this->markTestSkipped("The timezone [{$timezone}] is not installed on this system.");
        }
    }
}
