<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Broadcasting;

use Hypervel\Broadcasting\Broadcasters\AuthorizedChannel;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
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
     * Authorize and canonicalize an incoming channel.
     */
    public function authorize(string $channel): ?AuthorizedChannel
    {
        if (! str_starts_with($channel, self::MARKER)) {
            return new AuthorizedChannel($channel, global: true);
        }

        $segments = explode('.', $channel, 3);
        $tenant = $this->tenancy->tenant();

        if (
            count($segments) !== 3
            || $segments[1] === ''
            || $segments[2] === ''
            || $tenant === null
            || $segments[1] !== $tenant->getTenantKey()
        ) {
            return null;
        }

        return new AuthorizedChannel(
            $segments[2],
            global: false,
            authorizeUser: static fn (mixed $user): bool => $user instanceof HasTenantAccess
                && $user->belongsToTenant($tenant),
        );
    }
}
