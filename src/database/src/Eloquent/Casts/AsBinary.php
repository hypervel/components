<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Casts;

use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\BinaryCodec;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

use function implode;
use function in_array;
use function is_resource;
use function rewind;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;

class AsBinary implements Castable
{
    /**
     * Get the caster class to use when casting from / to this cast target.
     *
     * @param array{string} $arguments
     * @return CastsAttributes<string, string|Ulid|Uuid>
     *
     * @throws InvalidArgumentException
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class($arguments) implements CastsAttributes, RequiresRetrievedAttribute {
            // Eloquent otherwise caches an assigned UUID or ULID object and returns it instead of a string.
            public bool $withoutObjectCaching = true;

            protected string $format;

            /**
             * Create a new binary cast instance.
             *
             * @param array{string} $arguments
             */
            public function __construct(protected array $arguments)
            {
                $this->format = $this->arguments[0]
                    ?? throw new InvalidArgumentException('The binary codec format is required.');

                if (! in_array($this->format, BinaryCodec::formats(), true)) {
                    throw new InvalidArgumentException(sprintf(
                        'Unsupported binary codec format [%s]. Allowed formats are: %s.',
                        $this->format,
                        implode(', ', BinaryCodec::formats()),
                    ));
                }
            }

            /**
             * Transform the attribute from the underlying model values.
             */
            public function get(Model $model, string $key, mixed $value, array $attributes): ?string
            {
                $attribute = $attributes[$key] ?? null;

                if (is_resource($attribute)) {
                    $attributeStream = $attribute;
                    $attribute = stream_get_contents($attributeStream, offset: 0);

                    // Keep the PDO stream reusable when raw attributes are copied and rebound.
                    rewind($attributeStream);
                }

                return BinaryCodec::decode($attribute, $this->format);
            }

            /**
             * Transform the attribute to its underlying model values.
             *
             * @return array<array-key, null|string>
             */
            public function set(Model $model, string $key, mixed $value, array $attributes): array
            {
                return [$key => BinaryCodec::encode($value, $this->format)];
            }
        };
    }

    /**
     * Determine whether a model's cast declaration selects this cast.
     *
     * @internal
     */
    public static function isDeclaredBy(?string $cast): bool
    {
        return $cast === self::class
            || ($cast !== null && str_starts_with($cast, self::class . ':'));
    }

    /**
     * Encode / decode values as binary UUIDs.
     */
    public static function uuid(): string
    {
        return self::class . ':uuid';
    }

    /**
     * Encode / decode values as binary ULIDs.
     */
    public static function ulid(): string
    {
        return self::class . ':ulid';
    }

    /**
     * Encode / decode values using the given format.
     */
    public static function of(string $format): string
    {
        return self::class . ':' . $format;
    }
}
