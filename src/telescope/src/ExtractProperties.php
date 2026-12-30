<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\ClassMetadataCache;
use PropertyHookType;

use function array_key_exists;
use function is_object;
use function method_exists;

class ExtractProperties
{
    use MasksFields;

    /**
     * Extract the properties for the given object in array form.
     *
     * The given array is ready for storage.
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $target): array
    {
        $properties = [];

        // Native encoding captures reflected state instead of an object's published representation.
        // Qualify a parent's private property with its declaring class if the name is already taken.
        foreach (ClassMetadataCache::instanceProperties($target) as $property) {
            // Calling a getter can have side effects, and its backing value may be sensitive.
            if (! $property->isInitialized($target) || $property->hasHook(PropertyHookType::Get)) {
                continue;
            }

            $name = $property->getName();
            $key = array_key_exists($name, $properties) ? $property->class . '::$' . $name : $name;
            $properties[$key] = self::value($name, $property->getValue($target));
        }

        return $properties;
    }

    /** A positional argument has no name, so dotted paths start inside its value. */
    public static function value(string|int|null $name, mixed $value, ?int &$remainingBytes = null): mixed
    {
        if ($name !== null && self::isHiddenField($name)) {
            return Telescope::REDACTED_VALUE;
        }

        if ($value instanceof Model) {
            return FormatModel::given($value);
        }

        $object = is_object($value);
        $raw = $object && method_exists($value, 'formatForTelescope') ? $value->formatForTelescope() : $value;

        $masked = $name === null
            ? self::maskPayload($raw)
            : self::hideParameters([$name => JsonNormalizer::normalize($raw, $remainingBytes)])[$name];

        return $object ? ['class' => $value::class, 'properties' => $masked] : $masked;
    }
}
