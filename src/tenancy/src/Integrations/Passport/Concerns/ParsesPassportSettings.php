<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use DateInterval;
use DateMalformedIntervalStringException;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function array_is_list;
use function is_array;
use function is_string;

trait ParsesPassportSettings
{
    /**
     * Return the current tenant's Passport settings.
     *
     * @return array<string, mixed>
     */
    protected function passportSettings(): array
    {
        $tenant = $this->tenancy->tenantOrFail();
        $settings = $tenant->getAttribute('settings')['passport'] ?? [];

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw MisconfigurationException::because('Tenant passport settings must be an object.');
        }

        return $settings;
    }

    /**
     * Parse an optional ISO-8601 Passport duration.
     *
     * @param array<string, mixed> $settings
     */
    protected function passportDuration(array $settings, string $name): ?DateInterval
    {
        $value = $settings[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw MisconfigurationException::because("Tenant passport.{$name} must be an ISO-8601 duration such as PT1H.");
        }

        try {
            return new DateInterval($value);
        } catch (DateMalformedIntervalStringException $exception) {
            throw MisconfigurationException::because("Tenant passport.{$name} must be an ISO-8601 duration such as PT1H.", $exception);
        }
    }
}
