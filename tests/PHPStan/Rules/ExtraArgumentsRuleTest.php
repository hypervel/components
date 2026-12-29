<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Hypervel\PHPStan\Rules\ExtraArgumentsRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<ExtraArgumentsRule> */
class ExtraArgumentsRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ExtraArgumentsRule::class);
    }

    public function testRule(): void
    {
        $error = static fn (string $method, int $given, int $taken, int $line): array => [
            "{$method}() is called with {$given} arguments but takes at most {$taken}. It cannot read the others, so they are dropped or the call throws.",
            $line,
        ];

        $this->analyse([__DIR__ . '/data/extra-arguments.php'], [
            $error('Hypervel\Queue\Middleware\WithoutOverlapping::__construct', 3, 2, 19),
            $error('Hypervel\Queue\Middleware\WithoutOverlapping::__construct', 3, 2, 20),
            $error('Hypervel\Database\Query\Builder::orWhere', 4, 3, 21),
            $error('Hypervel\Database\Eloquent\Builder::whereDate', 5, 4, 22),
            $error('ExtraArguments\CountsArguments::given', 2, 1, 23),
            $error('Hypervel\Config\Repository::nullableString', 3, 2, 24),
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../phpstan-tests.neon'];
    }
}
