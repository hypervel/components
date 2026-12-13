<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher;

use Hypervel\Reverb\Application;

use function count;
use function max;

class PendingMetric
{
    /**
     * The number of subscribers for the metric.
     */
    protected ?int $subscribers = null;

    /**
     * The data for the metric.
     *
     * @var list<array<array-key, mixed>>
     */
    protected array $data = [];

    /**
     * Create a new pending metric instance.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        protected string $key,
        protected Application $application,
        protected MetricType $type,
        protected array $options = [],
    ) {
    }

    /**
     * Get the metric key.
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Get the metric type.
     */
    public function type(): MetricType
    {
        return $this->type;
    }

    /**
     * Get the application for the metric.
     */
    public function application(): Application
    {
        return $this->application;
    }

    /**
     * Get an option for the metric.
     */
    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    /**
     * Get the options for the metric.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * Set the subscriber count for the metric.
     */
    public function setSubscriberCount(int $count): void
    {
        $this->subscribers = $count;
    }

    /**
     * Append data to the metric.
     *
     * @param array<array-key, mixed> $data
     */
    public function append(array $data): void
    {
        $this->data[] = $data;
    }

    /**
     * Check if the metric is resolvable.
     */
    public function resolvable(): bool
    {
        return $this->subscribers !== null && count($this->data) === $this->subscribers;
    }

    /**
     * Get the number of responses still expected.
     */
    public function missingResponseCount(): int
    {
        return max(0, ($this->subscribers ?? 0) - count($this->data));
    }

    /**
     * Resolve the data for the metric.
     *
     * @return list<array<array-key, mixed>>
     */
    public function resolve(): array
    {
        return $this->data;
    }
}
