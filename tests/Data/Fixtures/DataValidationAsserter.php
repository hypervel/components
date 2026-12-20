<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Fixtures;

use Closure;
use Hypervel\Data\Contracts\ValidateableData;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Facades\DB;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use Hypervel\Validation\ValidationException;
use Hypervel\Validation\ValidationRuleParser;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Assert;
use UnitEnum;

use function array_map;
use function is_object;

/**
 * Fluent validation assertions for one data class.
 */
class DataValidationAsserter
{
    /**
     * Create an asserter for a data class.
     *
     * @param class-string<ValidateableData> $dataClass
     */
    public function __construct(
        protected readonly string $dataClass,
    ) {
    }

    /**
     * Create an asserter for a data class or object.
     *
     * @param class-string<ValidateableData>|ValidateableData $dataClass
     */
    public static function for(string|ValidateableData $dataClass): self
    {
        return new self(is_object($dataClass) ? $dataClass::class : $dataClass);
    }

    /**
     * Assert the payload passes validation.
     */
    public function assertOk(
        array $payload,
        string|UnitEnum|null $scenario = null,
    ): self {
        $this->dataClass::factory()->withScenario($scenario)->validate($payload);

        Assert::assertTrue(true);

        return $this;
    }

    /**
     * Assert the payload fails validation, optionally with exactly the given errors.
     */
    public function assertErrors(
        array $payload,
        ?array $errors = null,
        string|UnitEnum|null $scenario = null,
    ): self {
        $exception = $this->validationException($payload, $scenario);

        if ($errors === null) {
            Assert::assertNotEmpty($exception->errors());
        } else {
            Assert::assertSame($errors, $exception->errors());
        }

        return $this;
    }

    /**
     * Assert the rules compiled for the payload, expanded against the payload like the validator does.
     */
    public function assertRules(
        array $rules,
        array $payload = [],
        string|UnitEnum|null $scenario = null,
    ): self {
        $parser = new ValidationRuleParser($payload);

        Assert::assertEquals(
            $this->normalizeDatabaseRules($rules),
            $this->normalizeDatabaseRules(
                $parser->explode($this->dataClass::factory()->withScenario($scenario)->getValidationRules($payload))->rules,
            ),
        );

        return $this;
    }

    /**
     * Assert the payload fails validation with the given redirect.
     */
    public function assertRedirect(array $payload, string $redirect): self
    {
        Assert::assertSame($redirect, $this->validationException($payload)->redirectTo);

        return $this;
    }

    /**
     * Assert the payload fails validation with the given error bag.
     */
    public function assertErrorBag(array $payload, string $errorBag): self
    {
        Assert::assertSame($errorBag, $this->validationException($payload)->errorBag);

        return $this;
    }

    /**
     * Assert the custom messages given to the validator for the payload.
     */
    public function assertMessages(array $messages, array $payload = []): self
    {
        Assert::assertEquals($messages, $this->validator($payload)->customMessages);

        return $this;
    }

    /**
     * Assert the custom attribute names given to the validator for the payload.
     */
    public function assertAttributes(array $attributes, array $payload = []): self
    {
        Assert::assertEquals($attributes, $this->validator($payload)->customAttributes);

        return $this;
    }

    /**
     * Validate the payload and return the exception it must fail with.
     */
    protected function validationException(
        array $payload,
        string|UnitEnum|null $scenario = null,
    ): ValidationException {
        try {
            $this->dataClass::factory()->withScenario($scenario)->validate($payload);
        } catch (ValidationException $exception) {
            return $exception;
        }

        Assert::fail('No validation errors');
    }

    /**
     * Get the validator configured for the payload.
     */
    protected function validator(array $payload): Validator
    {
        $validator = null;

        try {
            $this->dataClass::factory()
                ->withValidator(static function (Validator $instance) use (&$validator): void {
                    $validator = $instance;
                })
                ->validate($payload);
        } catch (ValidationException) {
            // Only the configured validator is needed; the payload may fail.
        }

        return $validator;
    }

    /**
     * Replace database-rule closures with the queries they build.
     *
     * Callbacks are closures that cannot be compared, so the query they build shows what they do.
     */
    protected function normalizeDatabaseRules(array $rules): array
    {
        return array_map(
            static fn (array $fieldRules): array => array_map(
                static function (mixed $rule): mixed {
                    if (! ($rule instanceof Exists || $rule instanceof Unique)) {
                        return $rule;
                    }

                    $conditions = array_map(static function (mixed $condition): mixed {
                        if (! $condition instanceof Closure) {
                            return $condition;
                        }

                        $query = DB::query();

                        // Match the nested where group used by DatabasePresenceVerifier.
                        $query->where(static function (Builder $query) use ($condition): void {
                            $condition($query);
                        });

                        return [$query->toSql(), $query->getBindings()];
                    }, $rule->queryConditions()->toArray());

                    return [(string) $rule, $conditions];
                },
                $fieldRules,
            ),
            $rules,
        );
    }
}
