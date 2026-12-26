<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\ModelAppendsRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<ModelAppendsRule> */
class ModelAppendsRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ModelAppendsRule::class);
    }

    public function testRule(): void
    {
        $this->analyse([__DIR__ . '/data/ModelAppends.php'], [
            ["Property 'non_existent' does not exist in model.", 15],
            ["Property 'email' is not a computed property, remove from \$appends.", 16],
            // Hypervel: an appended column with a get accessor serializes through it, so line 17 is valid.
        ]);
    }

    public function testHypervelDeclarationsAndComputedProperties(): void
    {
        $this->analyse([__DIR__ . '/data/model-appends-hypervel.php'], [
            ["Property 'missing' does not exist in model.", 18],
            ["Property 'email' is not a computed property, remove from \$appends.", 19],
            ["Property 'password' is not a computed property, remove from \$appends.", 20],
            ["Property 'backed_enum' is not a computed property, remove from \$appends.", 21],
            ["Property 'name' is not a computed property, remove from \$appends.", 48],
            ["Property 'full_name' does not exist in model.", 88],
            ["Property 'shared_missing' does not exist in model.", 108],
            ["Property 'email_verified_at' is not a computed property, remove from \$appends.", 115],
            ["Property 'missing_spread' does not exist in model.", 139],
            ["Property 'missing_item' does not exist in model.", 140],
        ]);
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon'];
    }
}
