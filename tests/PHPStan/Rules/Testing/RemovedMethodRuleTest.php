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

    public function testSuggestsReplacementsOnlyForRemovedResponseMethods(): void
    {
        $this->analyse([__DIR__ . '/data/response-assertions.php'], [
            ['assertSessionHasAll() was removed. Pass the array to assertSessionHas().', 13],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 14],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 15],
            ['collect() was removed. Read the value with json().', 16],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 4) . '/src/phpstan/tests.neon'];
    }
}
