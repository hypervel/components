<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use Hypervel\Contracts\Config\Repository;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;

final readonly class Configured
{
    public function __construct(private Repository $config)
    {
    }

    /**
     * Get a configured string value, treating empty or non-string values as missing.
     *
     * Unlike the config repository's string() method, this never throws on an
     * unexpected type, since diagnostics must be able to inspect misconfigured
     * applications without failing before they can report.
     *
     * @return ($default is string ? string : null|string)
     */
    public function string(string $key, ?string $default = null): ?string
    {
        // @phpstan-ignore hypervel.untypedConfigRead (Diagnostics treat values of the wrong type as missing.)
        $value = $this->config->get($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * Get a configuration record, treating malformed records as missing during diagnostics.
     *
     * @return null|array<array-key, mixed>
     */
    public function array(string $key): ?array
    {
        // @phpstan-ignore hypervel.untypedConfigRead (Diagnostics inspect malformed configuration records.)
        $value = $this->config->get($key);

        return is_array($value) ? $value : null;
    }

    /** @return null|array<array-key, mixed> */
    public function filesystemDisk(string $name): ?array
    {
        $disk = $this->array('filesystems.disks')[$name] ?? null;

        return is_array($disk) ? $disk : null;
    }

    /**
     * Get the given configuration keys that do not hold a usable value.
     *
     * Null values, blank strings, and empty arrays are treated as missing.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function missing(array $keys): array
    {
        return array_values(array_filter(
            $keys,
            // @phpstan-ignore hypervel.untypedConfigRead (Required configuration values can have several types.)
            fn (string $key): bool => blank($this->config->get($key)),
        ));
    }
}
