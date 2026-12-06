<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Sentry;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\TenancyManager;
use Sentry\Event;
use Sentry\State\Scope;

class SentryIntegration
{
    /**
     * Determine whether the process-lifetime processor is registered.
     */
    protected static bool $processorRegistered = false;

    /**
     * Create the Sentry integration.
     */
    public function __construct(protected Application $app)
    {
    }

    /**
     * Initialize tenant attribution for Sentry events.
     *
     * The registration flag and SDK processor persist for the process
     * lifetime, including across application-container replacement.
     */
    #[BootOnly]
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(SentryServiceProvider::class)) {
            return;
        }

        static::registerEventProcessor();
    }

    /**
     * Register the process-lifetime Sentry event processor.
     *
     * Sentry's global processor list is append-only, so this flag must not
     * be reset while the process remains alive.
     */
    #[BootOnly]
    protected static function registerEventProcessor(): void
    {
        if (static::$processorRegistered) {
            return;
        }

        Scope::addGlobalEventProcessor(static function (Event $event): Event {
            $container = Container::getInstance();

            if (! $container->bound('config')) {
                return $event;
            }

            /** @var Repository $config */
            $config = $container->make('config');

            if (! $config->boolean(
                'tenancy.integrations.sentry',
                false,
            )) {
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
