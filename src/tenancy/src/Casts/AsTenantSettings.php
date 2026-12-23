<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Casts;

use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Database\Eloquent\Model;
use InvalidArgumentException;
use stdClass;

use function array_is_list;
use function is_array;
use function json_decode;
use function json_encode;

/**
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
class AsTenantSettings implements CastsAttributes, RequiresRetrievedAttribute
{
    /**
     * Cast the stored JSON object to a keyed array.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<string, mixed>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $settings = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new InvalidArgumentException('Tenant settings must be stored as a JSON object.');
        }

        return $settings;
    }

    /**
     * Encode a keyed settings array as a JSON object.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Tenant settings must be assigned as a keyed array.');
        }

        if ($value !== [] && array_is_list($value)) {
            throw new InvalidArgumentException('Tenant settings cannot be a list.');
        }

        return json_encode($value === [] ? new stdClass : $value, JSON_THROW_ON_ERROR);
    }
}
