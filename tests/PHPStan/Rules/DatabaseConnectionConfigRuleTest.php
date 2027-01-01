<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\Coroutine\WorkerStateHelper;
use Hypervel\PHPStan\Rules\DatabaseConnectionConfigRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<DatabaseConnectionConfigRule> */
final class DatabaseConnectionConfigRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DatabaseConnectionConfigRule(self::getContainer()->getByType(WorkerStateHelper::class));
    }

    public function testOnlyDynamicConnectionNamesInConfigPathsAreReported(): void
    {
        $message = 'Read database.connections and index it by the literal connection name. A dot in a name can select another endpoint.';

        $this->analyse([__DIR__ . '/data/database-connection-config.php'], [
            [$message, 14],
            [$message, 15],
            [$message, 16],
            [$message, 17],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/phpstan-rules.neon'];
    }
}
