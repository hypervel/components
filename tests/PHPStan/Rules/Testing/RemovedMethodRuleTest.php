<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use Hypervel\PHPStan\Rules\RemovedMethodRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<RemovedMethodRule> */
class RemovedMethodRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new RemovedMethodRule(self::getContainer()->getByType(ReflectionProvider::class));
    }

    public function testSuggestsReplacementsOnlyForRemovedConsoleCalls(): void
    {
        $replacement = 'Use $this->artisan() on the test case. It runs immediately and returns a CommandResult.';

        $this->analyse([__DIR__ . '/data/console-results.php'], [
            ['Hypervel\Testbench\artisan() was removed. ' . $replacement, 14],
            ['withoutMockingConsoleOutput() was removed. ' . $replacement, 15],
            ['mockArtisan() was removed. ' . $replacement, 16],
            ['expectsOutput() was removed. Use assertLine(), assertLinesInOrder() or assertHasOutput().', 17],
            ['assertOk() was removed. Use assertSuccessful().', 18],
            ['expectspromptsinfo() was removed. Use assertPromptsInfo().', 22],
        ]);
    }

    public function testCacheReplacementsDoNotAffectStoreMethods(): void
    {
        $this->analyse([__DIR__ . '/data/cache-calls.php'], [
            ['cache() was removed. Inject the cache repository or use store() on the cache factory.', 14],
            ['driver() was removed. Use store().', 15],
            ['driver() was removed. Use store().', 16],
            ['forever() was removed. Use put() with ttl: null.', 17],
            ['setDefaultCacheTime() was removed. Use an explicit lifetime on each write.', 18],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 4) . '/src/phpstan/tests.neon'];
    }
}
