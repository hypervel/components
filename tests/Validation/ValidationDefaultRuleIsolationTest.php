<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Closure;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Engine\Channel;
use Hypervel\Tests\TestCase;
use Hypervel\Validation\Rules\Email;
use Hypervel\Validation\Rules\File;
use Hypervel\Validation\Rules\Password;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

use function Hypervel\Coroutine\parallel;

class ValidationDefaultRuleIsolationTest extends TestCase
{
    public function testConfiguredDefaultsAreClonedBeforeMutation(): void
    {
        $prototype = Password::min(12)->mixedCase();
        Password::defaults($prototype);

        $required = Password::required();
        $default = Password::default();

        $this->assertNotSame($prototype, $required);
        $this->assertNotSame($prototype, $default);
        $this->assertNotSame($required, $default);
        $this->assertSame(['required', 'string', 'min:12'], [...$required]);
        $this->assertSame(['string', 'min:12'], [...$default]);
        $this->assertSame(['string', 'min:12'], [...$prototype]);
    }

    public function testCallableResultsAreClonedBeforeMutation(): void
    {
        $prototype = Password::min(12);
        Password::defaults(static fn (): Password => $prototype);

        $this->assertNotSame($prototype, Password::default());
        $this->assertSame(['string', 'min:12'], [...$prototype]);
    }

    public function testNestedExecutableRulesAreClonedWithThePrototype(): void
    {
        $legacy = new DefaultLegacyRule;
        $validation = new DefaultValidationRule;

        Password::defaults(Password::min(8)->rules([$legacy, $validation]));

        $first = Password::default()->appliedRules()['customRules'];
        $second = Password::default()->appliedRules()['customRules'];

        $this->assertNotSame($legacy, $first[0]);
        $this->assertNotSame($validation, $first[1]);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertNotSame($first[1], $second[1]);
    }

    public function testConfiguredDefaultsAreIsolatedBetweenCoroutines(): void
    {
        Password::defaults(Password::min(12));

        $ready = new Channel(1);
        $continue = new Channel(1);

        [$required, $default] = parallel([
            function () use ($ready, $continue): array {
                $rule = Password::required();
                $ready->push(true);
                $continue->pop();

                return [...$rule];
            },
            function () use ($ready, $continue): array {
                $ready->pop();
                $rule = Password::default();
                $continue->push(true);

                return [...$rule];
            },
        ]);

        $this->assertSame(['required', 'string', 'min:12'], $required);
        $this->assertSame(['string', 'min:12'], $default);
    }

    #[TestWith([Email::class])]
    #[TestWith([File::class])]
    #[TestWith([Password::class])]
    public function testNullCallbackResultUsesTheBuiltInDefault(string $rule): void
    {
        $default = $rule::default();
        $rule::defaults(static fn () => null);

        $this->assertEquals($default, $rule::default());
    }

    public function testInvalidCallableResultIsRejected(): void
    {
        Password::defaults(static fn (): Email => new Email);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The default callback must return an instance of ' . Password::class . ' or null.');

        Password::default();
    }

    public function testEmailFlushStateClearsTheConfiguredDefault(): void
    {
        Email::defaults((new Email)->preventSpoofing());

        $this->assertTrue(Email::default()->preventSpoofing);

        Email::flushState();

        $this->assertFalse(Email::default()->preventSpoofing);
    }
}

class DefaultLegacyRule implements Rule
{
    public function passes(string $attribute, mixed $value): bool
    {
        return true;
    }

    public function message(): string
    {
        return '';
    }
}

class DefaultValidationRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
    }
}
