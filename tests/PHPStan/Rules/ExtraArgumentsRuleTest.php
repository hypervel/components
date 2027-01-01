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
            "Too many positional arguments for {$method}(). Got {$given}, maximum {$taken}. Extra arguments may be silently ignored.",
            $line,
        ];

        $this->analyse([__DIR__ . '/data/extra-arguments.php'], [
            $error('Hypervel\Queue\Middleware\WithoutOverlapping::__construct', 3, 2, 19),
            $error('Hypervel\Queue\Middleware\WithoutOverlapping::__construct', 3, 2, 20),
            $error('Hypervel\Database\Query\Builder::orWhere', 4, 3, 21),
            $error('Hypervel\Database\Eloquent\Builder::whereDate', 5, 4, 22),
            $error('ExtraArguments\CountsArguments::given', 2, 1, 23),
            $error('Hypervel\Config\Repository::nullableString', 3, 2, 24),
            $error('Hypervel\Database\Query\Builder::orWhere', 4, 3, 34),
            $error('Hypervel\Http\RedirectResponse::withInput', 1, 0, 71),
            $error('Hypervel\Http\RedirectResponse::onlyInput', 2, 1, 72),
            $error('Hypervel\Http\RedirectResponse::exceptInput', 2, 1, 73),
            $error('Hypervel\Http\Request::flashOnly', 2, 1, 74),
            $error('Hypervel\Http\Request::flashExcept', 2, 1, 75),
            $error('Hypervel\Http\Request::flashOnly', 2, 1, 76),
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../phpstan-tests.neon'];
    }
}
