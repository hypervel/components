<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Casts;

use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Fluent;

use function is_array;
use function is_object;
use function json_last_error_msg;

class AsFluent implements Castable
{
    /**
     * Get the caster class to use when casting from / to this cast target.
     *
     * @return CastsAttributes<Fluent<array-key, mixed>, array<array-key, mixed>|object>
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class implements CastsAttributes, RequiresRetrievedAttribute {
            /**
             * Transform the attribute from the underlying model values.
             *
             * @return null|Fluent<array-key, mixed>
             */
            public function get(Model $model, string $key, mixed $value, array $attributes): ?Fluent
            {
                if (! isset($value)) {
                    return null;
                }

                $data = Json::decode($value);

                // Custom decoders may return objects, which Fluent supports alongside arrays.
                return is_array($data) || is_object($data) ? new Fluent($data) : null;
            }

            /**
             * Transform the attribute to its underlying model values.
             *
             * @return null|array<array-key, string>
             */
            public function set(Model $model, string $key, mixed $value, array $attributes): ?array
            {
                if (! isset($value)) {
                    return null;
                }

                $encoded = Json::encode($value);

                if ($encoded === false) {
                    throw JsonEncodingException::forAttribute($model, $key, json_last_error_msg());
                }

                return [$key => $encoded];
            }

            /**
             * Determine if the assigned object can be cached as the attribute value.
             */
            public function shouldCacheObject(Model $model, string $key, object $value): bool
            {
                return $value instanceof Fluent;
            }
        };
    }
}
