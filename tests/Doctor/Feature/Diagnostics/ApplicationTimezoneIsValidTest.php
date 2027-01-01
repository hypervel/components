<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\ApplicationTimezoneIsValid;
use Hypervel\Doctor\Results\Link;
use Hypervel\Tests\Doctor\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ApplicationTimezoneIsValidTest extends TestCase
{
    public function testReportsAMissingApplicationTimezone(): void
    {
        config(['app.timezone' => null]);

        $result = $this->app->makeTransient(ApplicationTimezoneIsValid::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('application-timezone-is-valid.missing', $result->code);
        $this->assertSame('The application does not have a timezone configured.', $result->summary);
        $this->assertEquals([Link::to('PHP timezone list', 'https://www.php.net/manual/en/timezones.php')], $result->links);
    }

    #[TestWith(['US/Eastern'], 'region alias')]
    #[TestWith(['GMT'], 'abbreviation')]
    #[TestWith(['Asia/Calcutta'], 'renamed zone')]
    #[TestWith(['GmT'], 'mixed case')]
    public function testWarnsAboutABackwardCompatibleTimezoneIdentifier(string $timezone): void
    {
        $this->skipUnlessTimezoneIsInstalled($timezone);

        config(['app.timezone' => $timezone]);

        $result = $this->app->makeTransient(ApplicationTimezoneIsValid::class)->check();

        $this->assertSame('warn', $result->status->value);
        $this->assertSame('application-timezone-is-valid.backward-compatible', $result->code);
        $this->assertSame("The application timezone [{$timezone}] only exists for backward compatibility.", $result->summary);
        $this->assertSame('Use the canonical region-based identifier instead (for example, America/New_York rather than US/Eastern, or UTC rather than GMT).', $result->remediation);
        $this->assertEquals([Link::to('PHP backward compatible timezones', 'https://www.php.net/manual/en/timezones.others.php')], $result->links);
    }

    #[TestWith(['UTC'])]
    #[TestWith(['utc'])]
    public function testPassesForUtcWhichPhpExemptsFromItsBackwardCompatibilityWarning(string $timezone): void
    {
        config(['app.timezone' => $timezone]);

        $this->assertSame('pass', $this->app->makeTransient(ApplicationTimezoneIsValid::class)->check()->status->value);
    }

    public function testReportsAnInvalidApplicationTimezone(): void
    {
        config(['app.timezone' => 'Invalid/Timezone']);

        $result = $this->app->makeTransient(ApplicationTimezoneIsValid::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('application-timezone-is-valid.invalid', $result->code);
        $this->assertSame('The application timezone [Invalid/Timezone] is not a valid PHP timezone.', $result->summary);
        $this->assertNull($result->details);
        $this->assertEquals([Link::to('PHP timezone list', 'https://www.php.net/manual/en/timezones.php')], $result->links);
    }
}
