<?php

declare(strict_types=1);

namespace Hypervel\Data\Concerns;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Data\Contracts\BaseData as BaseDataContract;
use Hypervel\Data\Contracts\ValidateableData as ValidateableDataContract;
use Hypervel\Data\Support\Validation\ValidationContext;
use Hypervel\Validation\Validator;

/**
 * @phpstan-require-implements BaseDataContract
 * @phpstan-require-implements ValidateableDataContract
 *
 * @method static array<array-key, array<int, mixed>|object|string> rules(?ValidationContext $context = null)
 * @method static array<array-key, array<string, array<string, string>|string>|string> messages(...$args)
 * @method static array<array-key, string> attributes(...$args)
 * @method static bool stopOnFirstFailure()
 * @method static string redirect()
 * @method static string redirectRoute()
 * @method static string errorBag()
 */
trait ValidateableData
{
    /**
     * Validate a payload without casting or construction.
     */
    public static function validate(Arrayable|array $payload): array
    {
        return static::factory()->validate($payload);
    }

    /**
     * Validate a payload and create the data object.
     */
    public static function validateAndCreate(Arrayable|array $payload): static
    {
        return static::factory()->alwaysValidate()->from($payload);
    }

    /**
     * Configure the Validator used for the data object.
     */
    public static function withValidator(Validator $validator): void
    {
    }

    /**
     * Get validation rules for a payload.
     */
    public static function getValidationRules(array $payload): array
    {
        return static::factory()->getValidationRules($payload);
    }
}
