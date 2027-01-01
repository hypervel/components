<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use InvalidArgumentException;

use function get_debug_type;
use function is_array;
use function is_string;
use function sprintf;

enum EnvironmentMode: string
{
    case Local = 'local';
    case Production = 'production';

    /**
     * Resolve the mode for an application environment from the doctor.environments settings.
     *
     * An environment the settings do not list is judged as production.
     *
     * @param array<array-key, mixed> $environments application environment names keyed by mode
     */
    public static function forEnvironment(string $environment, array $environments): self
    {
        $configured = [];

        foreach ($environments as $mode => $names) {
            $resolved = is_string($mode) ? self::tryFrom($mode) : null;

            if ($resolved === null) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid Doctor environment mode [%s] configured.',
                    is_string($mode) ? $mode : get_debug_type($mode),
                ));
            }

            if (! is_array($names)) {
                throw new InvalidArgumentException(sprintf(
                    'Hypervel environment names for Doctor mode [%s] must be an array, [%s] given.',
                    $mode,
                    get_debug_type($names),
                ));
            }

            foreach ($names as $name) {
                if (isset($configured[$name]) && $configured[$name] !== $resolved) {
                    throw new InvalidArgumentException(sprintf(
                        'Hypervel environment [%s] is configured for multiple Doctor modes.',
                        $name,
                    ));
                }

                $configured[$name] = $resolved;
            }
        }

        return $configured[$environment] ?? self::Production;
    }

    /**
     * Determine whether this mode should use production expectations.
     */
    public function isProduction(): bool
    {
        return $this === self::Production;
    }
}
