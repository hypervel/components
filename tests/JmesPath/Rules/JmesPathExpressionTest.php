<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath\Rules;

use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\JmesPath;
use Hypervel\JmesPath\Rules\JmesPathExpression;
use Hypervel\Support\Facades\Validator;
use Hypervel\Tests\JmesPath\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function strtoupper;

class JmesPathExpressionTest extends TestCase
{
    public function testAcceptsValidExpressions(): void
    {
        $this->assertTrue($this->validator('orders[?total > `100`].id')->passes());
        $this->assertTrue($this->validator('{"0": id}')->passes());
    }

    public function testAcceptsRegisteredFunctions(): void
    {
        $this->app->make(JmesPath::class)->extend('shout', ['string'], static fn (string $value): string => strtoupper($value));

        $this->assertTrue($this->validator('shout(name)')->passes());
    }

    /**
     * @param list<string> $messages
     */
    #[DataProvider('invalidExpressionProvider')]
    public function testRejectsInvalidExpressions(mixed $value, ?ExpressionLimits $limits, bool $associative, array $messages): void
    {
        $this->assertSame($messages, $this->validator($value, $limits, $associative)->errors()->get('filter'));
    }

    /**
     * Return invalid values with the rule settings that reject them and the messages.
     *
     * @return iterable<string, array{mixed, null|ExpressionLimits, bool, list<string>}>
     */
    public static function invalidExpressionProvider(): iterable
    {
        yield 'not a string' => [['a'], null, false, ['The filter field must be a string.']];
        yield 'invalid syntax' => ['a ||', null, false, ['The filter field must contain valid JMESPath syntax.']];
        yield 'several problems' => ['missing(a[::0])', null, false, [
            'The filter expression function [missing] is not supported.',
            'The filter expression slice step may not be zero.',
        ]];
        yield 'given limits' => ['a.b.c', new ExpressionLimits(bytes: 4), false, [
            'The filter expression may not be greater than [4] bytes.',
        ]];
        yield 'associative mode' => ['{"0": id}', null, true, [
            'The filter expression multi-select key [0] cannot be used in associative mode.',
        ]];
    }

    /**
     * Create a validator for one filter value.
     */
    protected function validator(mixed $value, ?ExpressionLimits $limits = null, bool $associative = false): ValidatorContract
    {
        $rule = new JmesPathExpression($this->app->make(JmesPath::class), $limits, $associative);

        return Validator::make(['filter' => $value], ['filter' => [$rule]]);
    }
}
