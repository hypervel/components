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

    public function testSuggestsReplacementsForRemovedHttpAndMailMethods(): void
    {
        $this->analyse([__DIR__ . '/data/response-assertions.php'], [
            ['assertSessionHasAll() was removed. Pass the array to assertSessionHas().', 17],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 18],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 19],
            ['collect() was removed. Read the value with json().', 20],
            ['assertHasTo() was removed. Use assertTo() for one recipient.', 26],
            ['disableCookieEncryption() was removed. Set plain values with withUnencryptedCookie() or withUnencryptedCookies().', 31],
            ['followingRedirects() was removed. Check the destination with assertRedirect() or redirectTarget(), then make the next request explicitly.', 32],
            ['hasAll() was removed. Call has() for each property.', 37],
            ['missingAll() was removed. Call missing() for each property.', 38],
            ['whereAll() was removed. Call where() for each property.', 39],
            ['whereAllType() was removed. Call whereType() for each property.', 40],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 4) . '/src/phpstan/tests.neon'];
    }
}
