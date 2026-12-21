<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features;

use Hypervel\Contracts\Container\Container;
use Hypervel\Sentry\SentryConfig;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\SentrySdk;

use function array_key_exists;

abstract class Feature
{
    /**
     * In-memory cache for tracing feature flags.
     *
     * @var array<string, bool>
     */
    private array $isTracingFeatureEnabled = [];

    /**
     * In-memory cache for breadcrumb feature flags.
     *
     * @var array<string, bool>
     */
    private array $isBreadcrumbFeatureEnabled = [];

    private ?bool $canRecordSpans = null;

    private ?bool $canRecordBreadcrumbs = null;

    /**
     * Create a new feature instance.
     */
    public function __construct(
        protected readonly Container $container,
    ) {
    }

    /**
     * Indicate if the feature is applicable to the current environment.
     */
    abstract public function isApplicable(): bool;

    /**
     * Register the feature in the environment.
     */
    public function register(): void
    {
        // ...
    }

    /**
     * Set up the feature in the environment.
     */
    public function onBoot(): void
    {
        // ...
    }

    /**
     * Set up the feature in the environment in an inactive state (when no DSN was set).
     */
    public function onBootInactive(): void
    {
    }

    /**
     * Initialize the feature.
     */
    public function boot(): void
    {
        if ($this->isApplicable()) {
            $this->onBoot();
        }
    }

    /**
     * Initialize the feature in an inactive state (when no DSN was set).
     */
    public function bootInactive(): void
    {
        if ($this->isApplicable()) {
            $this->onBootInactive();
        }
    }

    /**
     * Retrieve the user configuration.
     *
     * @return array<string, mixed>
     */
    protected function getUserConfig(): array
    {
        return $this->container->make(SentryConfig::class)->all();
    }

    /**
     * Determine if default PII should be sent.
     */
    protected function shouldSendDefaultPii(): bool
    {
        $client = SentrySdk::getCurrentHub()->getClient();

        if ($client === null) {
            return false;
        }

        return $client->getOptions()->shouldSendDefaultPii();
    }

    /**
     * Determine whether AI inputs may be collected.
     */
    protected function shouldCollectGenAiInputs(): bool
    {
        return $this->shouldCollectGenAi('inputs');
    }

    /**
     * Determine whether AI outputs may be collected.
     */
    protected function shouldCollectGenAiOutputs(): bool
    {
        return $this->shouldCollectGenAi('outputs');
    }

    /**
     * Resolve the AI payload policy for the current client.
     *
     * @param 'inputs'|'outputs' $type
     */
    private function shouldCollectGenAi(string $type): bool
    {
        $dataCollection = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub())->getDataCollection();

        // The legacy options collect both inputs and outputs based on send_default_pii.
        if ($dataCollection === null) {
            return $this->shouldSendDefaultPii();
        }

        return $dataCollection->getGenAi()[$type];
    }

    /**
     * Indicate if the given feature is enabled for tracing.
     */
    protected function isTracingFeatureEnabled(string $feature, bool $default = true): bool
    {
        if (! array_key_exists($feature, $this->isTracingFeatureEnabled)) {
            $this->isTracingFeatureEnabled[$feature] = $this->canRecordSpans()
                && $this->isFeatureEnabled('tracing', $feature, $default);
        }

        return $this->isTracingFeatureEnabled[$feature];
    }

    /**
     * Indicate if the given feature is enabled for breadcrumbs.
     */
    protected function isBreadcrumbFeatureEnabled(string $feature, bool $default = true): bool
    {
        if (! array_key_exists($feature, $this->isBreadcrumbFeatureEnabled)) {
            $this->isBreadcrumbFeatureEnabled[$feature] = $this->canRecordBreadcrumbs()
                && $this->isFeatureEnabled('breadcrumbs', $feature, $default);
        }

        return $this->isBreadcrumbFeatureEnabled[$feature];
    }

    /**
     * Test if a certain feature is enabled in the user config.
     */
    private function isFeatureEnabled(string $category, string $feature, bool $default): bool
    {
        $config = $this->getUserConfig()[$category] ?? [];

        return ($config[$feature] ?? $default) === true;
    }

    /**
     * Determine if the active SDK client can record spans.
     */
    protected function canRecordSpans(): bool
    {
        if ($this->canRecordSpans !== null) {
            return $this->canRecordSpans;
        }

        return $this->canRecordSpans = $this->container
            ->make(SentryConfig::class)
            ->canRecordSpans();
    }

    /**
     * Determine if the active SDK client can record breadcrumbs.
     */
    protected function canRecordBreadcrumbs(): bool
    {
        if ($this->canRecordBreadcrumbs !== null) {
            return $this->canRecordBreadcrumbs;
        }

        return $this->canRecordBreadcrumbs = $this->container
            ->make(SentryConfig::class)
            ->canRecordBreadcrumbs();
    }
}
