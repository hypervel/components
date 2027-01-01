<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\Coroutine\WorkerStateHelper;
use Hypervel\PHPStan\Rules\NamedConfigEntryRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<NamedConfigEntryRule> */
final class NamedConfigEntryRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NamedConfigEntryRule(self::getContainer()->getByType(WorkerStateHelper::class));
    }

    public function testOnlyDynamicEntryNamesInConfigPathsAreReported(): void
    {
        $message = 'Read the configuration map and index it by the literal name. A dot in a name can select another entry.';

        $this->analyse([__DIR__ . '/data/named-config-entry.php'], [
            [$message, 14],
            [$message, 15],
            [$message, 16],
            [$message, 17],
            [$message, 18],
            [$message, 19],
            [$message, 20],
            [$message, 21],
            [$message, 22],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/phpstan-rules.neon'];
    }
}
