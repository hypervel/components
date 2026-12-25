<?php

declare(strict_types=1);

namespace Hypervel\Reverb;

use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Exceptions\InvalidApplication;
use Hypervel\Support\Collection;
use SensitiveParameter;

class ConfigApplicationProvider implements ApplicationProvider
{
    /**
     * Create a new config provider instance.
     *
     * @param Collection<array-key, array<string, mixed>> $applications
     */
    public function __construct(protected Collection $applications)
    {
    }

    /**
     * Get all configured applications as Application instances.
     */
    public function all(): Collection
    {
        $applications = [];

        // A collection method would hold every application's secret in its frame when one fails to build.
        foreach ($this->applications as $key => $app) {
            $applications[$key] = $this->buildApplication($app);
        }

        return new Collection($applications);
    }

    /**
     * Find an application instance by ID.
     *
     * @throws InvalidApplication
     */
    public function findById(string $id): Application
    {
        return $this->find('app_id', $id);
    }

    /**
     * Find an application instance by key.
     *
     * @throws InvalidApplication
     */
    public function findByKey(string $key): Application
    {
        return $this->find('key', $key);
    }

    /**
     * Find an application instance.
     *
     * @throws InvalidApplication
     */
    public function find(string $key, mixed $value): Application
    {
        $app = $this->applications->firstWhere($key, $value);

        if (! $app) {
            throw new InvalidApplication;
        }

        return $this->buildApplication($app);
    }

    /**
     * Build an Application instance from a raw config array.
     *
     * @param array<string, mixed> $app
     */
    protected function buildApplication(#[SensitiveParameter] array $app): Application
    {
        $maxConnections = $app['max_connections'] ?? null;

        return new Application(
            $app['app_id'],
            $app['key'],
            $app['secret'],
            (int) $app['ping_interval'],
            (int) ($app['activity_timeout'] ?? Application::DEFAULT_ACTIVITY_TIMEOUT),
            $app['allowed_origins'],
            (int) $app['max_message_size'],
            $maxConnections === null ? null : (int) $maxConnections,
            $app['accept_client_events_from'] ?? Application::DEFAULT_ACCEPT_CLIENT_EVENTS_FROM,
            $app['rate_limiting'] ?? null,
            $app['options'] ?? [],
            (int) ($app['max_channels_per_connection'] ?? Application::DEFAULT_MAX_CHANNELS_PER_CONNECTION),
            $app['webhooks'] ?? [],
        );
    }
}
