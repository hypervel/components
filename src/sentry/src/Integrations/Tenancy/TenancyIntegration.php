<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Integrations\Tenancy;

use Hypervel\Container\Container;
use Hypervel\Sentry\SentryConfig;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\TenancyManager;
use Sentry\Event;
use Sentry\State\Scope;

class TenancyIntegration
{
    /**
     * Determine whether the process-lifetime processor is registered.
     */
    protected static bool $processorRegistered = false;

    /**
     * Register the process-lifetime Sentry event processor for tenant attribution.
     *
     * Sentry's global processor list is append-only, so this flag persists
     * for the process lifetime and must not be reset across container swaps.
     */
    #[BootOnly]
    public function boot(): void
    {
        if (static::$processorRegistered) {
            return;
        }

        Scope::addGlobalEventProcessor(static function (Event $event): Event {
            $container = Container::getInstance();

            if (
                ! $container->bound(TenancyManager::class)
                || ! $container->bound(SentryConfig::class)
                || ! $container->make(SentryConfig::class)->shouldTagTenant()
            ) {
                return $event;
            }

            $tenantKey = $container
                ->make(TenancyManager::class)
                ->tenantKey();

            if ($tenantKey !== null) {
                $event->setTag('tenant', $tenantKey);
            }

            return $event;
        });

        static::$processorRegistered = true;
    }
}
