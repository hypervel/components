<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use Hypervel\PHPStan\Rules\Coroutine\NoRawSleepCallsRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<NoRawSleepCallsRule> */
class KeepOnlyDoubleModeErrorsTest extends RuleTestCase
{
    /**
     * Create a source rule the extension installer would also load.
     */
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(NoRawSleepCallsRule::class);
    }

    public function testTheTestConfigurationDropsErrorsFromOtherRules(): void
    {
        $this->analyse([__DIR__ . '/../Coroutine/data/raw-sleep.php'], []);
    }

    /**
     * Load the extension and the test configuration together, as the installer does.
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            dirname(__DIR__) . '/phpstan-rules.neon',
            dirname(__DIR__, 4) . '/src/phpstan/tests.neon',
        ];
    }
}
