<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\ConfigTypeRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<ConfigTypeRule> */
class ConfigTypeRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ConfigTypeRule::class);
    }

    public function testRule(): void
    {
        $this->analyse([__DIR__ . '/data/config-type-rule.php'], [
            ["Config key 'test.foo' is not an integer, so integer() throws. Correct the config value or use the getter that matches its type.", 15],
            ["Config key 'test.foo' is not an array, so array() throws. Correct the config value or use the getter that matches its type.", 17],
            ["Config key 'auth.defaults.guard' is not a float, so float() throws. Correct the config value or use the getter that matches its type.", 18],
            ["Config key 'test.missing' is not defined, so boolean() throws. Check the key and its configuration.", 32],
            ["Config key 'test.foo' is not an integer, so integer() throws. Correct the config value or use the getter that matches its type.", 41],
            ["Config key 'test.missing' is not defined, so nullableInteger() throws. Check the key and its configuration.", 58],
            ["Config key 'test.foo' is not an integer or null, so nullableInteger() throws. Correct the config value or use the getter that matches its type.", 59],
            ["Config key 'test.missing' is not defined, so enum() throws. Check the key and its configuration.", 60],
            ["Config key 'test.foo' is not Hypervel\\Redis\\RedisSerializer or null, so nullableEnum() throws. Correct the config value or use the getter that matches its type.", 61],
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
