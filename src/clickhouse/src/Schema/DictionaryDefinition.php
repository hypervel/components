<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;

use function array_key_exists;
use function array_replace;
use function is_int;

class DictionaryDefinition implements Transient
{
    /** @var list<DictionaryAttributeDefinition> */
    public array $columns = [];

    public ?string $source = null;

    public ?string $layout = null;

    /** @var null|array{min: string, max: string} */
    public ?array $range = null;

    /** @var null|array{min: int, max: ?int} */
    public ?array $lifetime = null;

    /** @var array<string, bool|float|int|string> */
    public array $settings = [];

    public ?string $comment = null;

    public ?string $cluster;

    /**
     * Capture this definition's connection and initial cluster policy.
     */
    public function __construct(protected readonly Connection $connection, public readonly string $name)
    {
        $this->cluster = $connection->getConfig('cluster');
    }

    /**
     * Declare a typed dictionary attribute in source order.
     */
    public function column(string $name, Type $type): DictionaryAttributeDefinition
    {
        $this->columns[] = $column = new DictionaryAttributeDefinition(['name' => $name, 'type' => $type]);

        return $column;
    }

    /**
     * Declare a typed lookup-key member, supporting repeated calls for complex keys.
     */
    public function primaryKey(string $name, Type $type): DictionaryAttributeDefinition
    {
        return $this->column($name, $type)->primary();
    }

    /**
     * Set the native source expression, including its explicit source credentials.
     */
    public function source(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Set the native dictionary layout expression.
     */
    public function layout(string $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Select the declared attributes delimiting range lookups.
     */
    public function range(string $min, string $max): static
    {
        $this->range = ['min' => $min, 'max' => $max];

        return $this;
    }

    /**
     * Set a fixed or randomized native refresh lifetime in seconds.
     */
    public function lifetime(int $min, ?int $max = null): static
    {
        $this->lifetime = ['min' => $min, 'max' => $max];

        return $this;
    }

    /**
     * Merge settings persisted with the dictionary, not its creation request.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function settings(array $settings): static
    {
        $this->settings = array_replace($this->settings, $settings);

        return $this;
    }

    /**
     * Set the persisted dictionary comment.
     */
    public function comment(string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Select an explicit cluster or restore the configured cluster.
     */
    public function onCluster(?string $cluster = null): static
    {
        $this->cluster = $cluster ?? $this->connection->getConfig('cluster')
            ?? throw new InvalidArgumentException('No ClickHouse cluster is configured for this connection.');

        return $this;
    }

    /**
     * Create the dictionary only on the selected server.
     */
    public function withoutCluster(): static
    {
        $this->cluster = null;

        return $this;
    }

    /**
     * Gather expression bindings without overwriting another attribute's named value.
     *
     * @return array<array-key, mixed>
     */
    public function getBindings(): array
    {
        $bindings = [];

        foreach ($this->columns as $column) {
            foreach ($column['bindings'] ?? [] as $name => $value) {
                if (is_int($name)) {
                    $bindings[] = $value;
                } elseif (array_key_exists($name, $bindings) && $bindings[$name] !== $value) {
                    throw new InvalidArgumentException("Conflicting dictionary expression values for binding [{$name}].");
                } else {
                    $bindings[$name] = $value;
                }
            }
        }

        return $bindings;
    }
}
