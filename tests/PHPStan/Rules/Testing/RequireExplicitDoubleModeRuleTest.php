<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use Hypervel\PHPStan\Rules\Testing\RequireExplicitDoubleModeRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function array_map;
use function dirname;

/** @extends RuleTestCase<RequireExplicitDoubleModeRule> */
class RequireExplicitDoubleModeRuleTest extends RuleTestCase
{
    /**
     * Create the test-only Double rule.
     */
    protected function getRule(): Rule
    {
        return new RequireExplicitDoubleModeRule;
    }

    public function testRule(): void
    {
        $this->analyse([__DIR__ . '/data/explicit-double-mode.php'], array_map(
            static fn (int $line): array => [
                'Choose strict() or passthru() before using this double.',
                $line,
                'For an intentionally lenient double, use @phpstan-ignore hypervel.implicitDoubleMode (reason).',
            ],
            [22, 40, 44, 49, 53, 56, 59, 61, 65, 88, 91, 94],
        ));
    }

    /**
     * Load the test configuration, which must keep this rule's errors.
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 4) . '/src/phpstan/tests.neon'];
    }
}
