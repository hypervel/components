<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Broadcasting;

use Hypervel\Tenancy\TenancyManager;

use function array_map;
use function count;
use function explode;
use function str_starts_with;
use function strlen;
use function substr;

class TenantChannelPrefixer
{
    protected const string MARKER = 't1.';

    protected const array TYPE_PREFIXES = [
        'private-encrypted-',
        'private-',
        'presence-',
    ];

    /**
     * Create a new tenant channel prefixer.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Format outgoing channels for the current tenant.
     *
     * @param array<int|string, mixed> $channels
     * @return array<int|string, string>
     */
    public function format(array $channels): array
    {
        $tenantKey = $this->tenancy->tenantKey();

        return array_map(
            static function (mixed $channel) use ($tenantKey): string {
                if ($channel instanceof GlobalChannel) {
                    return (string) $channel;
                }

                $channel = (string) $channel;

                if ($tenantKey === null) {
                    return $channel;
                }

                foreach (self::TYPE_PREFIXES as $prefix) {
                    if (str_starts_with($channel, $prefix)) {
                        return $prefix
                            . self::MARKER
                            . $tenantKey
                            . '.'
                            . substr($channel, strlen($prefix));
                    }
                }

                return self::MARKER . $tenantKey . '.' . $channel;
            },
            $channels,
        );
    }

    /**
     * Return the canonical registration pattern for a tenant channel.
     */
    public function pattern(string $channel): string
    {
        return self::MARKER . $channel;
    }

    /**
     * Authorize and canonicalize an incoming channel.
     */
    public function authorize(string $channel): ?string
    {
        if (! str_starts_with($channel, self::MARKER)) {
            return $channel;
        }

        $segments = explode('.', $channel, 3);
        $tenantKey = $this->tenancy->tenantKey();

        if (
            count($segments) !== 3
            || $segments[1] === ''
            || $segments[2] === ''
            || $tenantKey === null
            || $segments[1] !== $tenantKey
        ) {
            return null;
        }

        return self::MARKER . $segments[2];
    }
}
