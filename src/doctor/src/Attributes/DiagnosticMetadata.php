<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Attributes;

use Attribute;
use InvalidArgumentException;
use ReflectionClass;

use function str_contains;
use function trim;

/**
 * Declares how a diagnostic is listed and selected.
 *
 * Every value is optional. Doctor derives the name and group from the class name and finds the
 * package from the class file. A subclass does not inherit its parent's attribute.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class DiagnosticMetadata
{
    /**
     * @param null|string $group the selector group, such as "storage"
     * @param null|string $name the label shown in reports
     * @param null|string $package the Composer package reports attribute the diagnostic to
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public ?string $group = null,
        public ?string $name = null,
        public ?string $package = null,
    ) {
        foreach (['group' => $group, 'name' => $name, 'package' => $package] as $argument => $value) {
            if ($value !== null && trim($value) === '') {
                throw new InvalidArgumentException("The diagnostic {$argument} must not be blank. Omit it to use the default.");
            }
        }

        // Selectors are split on commas and trimmed, so a value written either way could never be selected.
        foreach (['group' => $group, 'package' => $package] as $argument => $value) {
            if ($value !== null && ($value !== trim($value) || str_contains($value, ','))) {
                throw new InvalidArgumentException("The diagnostic {$argument} [{$value}] must not contain a comma or surrounding whitespace.");
            }
        }
    }

    /**
     * Get the metadata a diagnostic class declares, if any.
     *
     * @param class-string $class
     */
    public static function of(string $class): ?self
    {
        return ((new ReflectionClass($class))->getAttributes(self::class)[0] ?? null)?->newInstance();
    }
}
