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
        // Unlike Laravel, a parent's private properties are extracted too. One whose name an earlier
        // property already uses is keyed by its declaring class.
        foreach (ClassMetadataCache::instanceProperties($target) as $property) {
            // Calling a getter can have side effects, and its backing value may be sensitive.
            if (! $property->isInitialized($target) || $property->hasHook(PropertyHookType::Get)) {
                continue;
            }

            $name = $property->getName();

            if (array_key_exists($name, $properties)) {
                $name = $property->class . '::$' . $name;
            }

            $value = $property->getValue($target);

            $properties[$name] = match (true) {
                $value instanceof Model => FormatModel::given($value),
                is_object($value) => [
                    'class' => $value::class,
                    'properties' => method_exists($value, 'formatForTelescope')
                        ? $value->formatForTelescope()
                        : JsonNormalizer::normalize($value),
                ],
                default => JsonNormalizer::normalize($value),
            };
        }

        return $properties;
    }
}
