<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\ConfigCollectionRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<ConfigCollectionRule> */
class ConfigCollectionRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ConfigCollectionRule::class);
    }

    public function testRule(): void
    {
        $this->analyse([__DIR__ . '/data/config-collection-rule.php'], [
            [
                "Config key 'test.foo' is not an array, so collection() throws. Correct the config value or use the getter that matches its type.",
                11,
            ],
            [
                "Config key 'test.foo' is not an array, so collection() throws. Correct the config value or use the getter that matches its type.",
                18,
            ],
            [
                "Config key 'test.foo' is not an array, so collection() throws. Correct the config value or use the getter that matches its type.",
                19,
            ],
            [
                "Config key 'test.missing' is not defined, so collection() throws. Check the key and its configuration.",
                25,
            ],
            [
                "Config key 'test.foo' is not an array, so collection() throws. Correct the config value or use the getter that matches its type.",
                35,
            ],
        ]);
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            dirname(__DIR__) . '/Type/data/config-with-config-paths.neon',
        ];
    }
}
