<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath\Rules;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\Facades\JmesPath;
use Hypervel\JmesPath\JmesPathServiceProvider;
use Hypervel\JmesPath\Rules\JmesPathExpression;
use Hypervel\Support\Facades\Validator;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function strtoupper;

class JmesPathExpressionTest extends TestCase
{
    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [JmesPathServiceProvider::class];
    }

    public function testAcceptsValidExpressions(): void
    {
        $this->assertTrue($this->validator('orders[?total > `100`].id', new JmesPathExpression)->passes());
        $this->assertTrue($this->validator('{"0": id}', new JmesPathExpression)->passes());
    }

    public function testAcceptsRegisteredFunctions(): void
    {
        JmesPath::extend('shout', ['string'], static fn (string $value): string => strtoupper($value));

        $this->assertTrue($this->validator('shout(name)', new JmesPathExpression)->passes());
    }

    /**
     * @param list<string> $messages
     */
    #[DataProvider('invalidExpressionProvider')]
    public function testRejectsInvalidExpressions(mixed $value, JmesPathExpression $rule, array $messages): void
    {
        $this->assertSame($messages, $this->validator($value, $rule)->errors()->get('filter'));
    }

    /**
     * Return invalid values with the rule that rejects them and its messages.
     *
     * @return iterable<string, array{mixed, JmesPathExpression, list<string>}>
     */
    public static function invalidExpressionProvider(): iterable
    {
        yield 'not a string' => [['a'], new JmesPathExpression, ['The filter field must be a string.']];
        yield 'invalid syntax' => ['a ||', new JmesPathExpression, ['The filter field must contain valid JMESPath syntax.']];
        yield 'several problems' => ['missing(a[::0])', new JmesPathExpression, [
            'The filter expression function [missing] is not supported.',
            'The filter expression slice step may not be zero.',
        ]];
        yield 'given limits' => ['a.b.c', new JmesPathExpression(new ExpressionLimits(bytes: 4)), [
            'The filter expression may not be greater than [4] bytes.',
        ]];
        yield 'associative mode' => ['{"0": id}', new JmesPathExpression(associative: true), [
            'The filter expression multi-select key [0] cannot be used in associative mode.',
        ]];
    }

    /**
     * Create a validator for one filter value.
     */
    protected function validator(mixed $value, JmesPathExpression $rule): ValidatorContract
    {
        return Validator::make(['filter' => $value], ['filter' => [$rule]]);
    }
}
