<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression;
use InvalidArgumentException;

use function array_replace;
use function count;
use function is_array;

class MaterializedViewDefinition implements Transient
{
    public ?string $cluster;

    public ?string $target = null;

    public ?string $engine = null;

    /** @var null|array<Expression|string> */
    public ?array $orders = null;

    /** @var null|array<Expression|string> */
    public ?array $primaryKey = null;

    public Expression|string|null $partition = null;

    public Expression|string|null $sample = null;

    public Expression|string|null $ttl = null;

    /** @var array<string, bool|float|int|string> */
    public array $settings = [];

    /** @var array<string, bool|float|int|string> */
    public array $querySettings = [];

    /** @var array<string, bool|float|int|string> */
    public array $refreshSettings = [];

    /** @var null|'after'|'every' */
    public ?string $refreshMode = null;

    public ?string $interval = null;

    public ?string $offset = null;

    public ?string $randomize = null;

    /** @var list<string> */
    public array $dependencies = [];

    public bool $append = false;

    public bool $populate = false;

    public bool $empty = false;

    public ?string $comment = null;

    public ?string $definer = null;

    public ?SqlSecurity $sqlSecurity = null;

    public ?string $query = null;

    /** @var list<mixed> */
    public array $bindings = [];

    /**
     * Capture this definition's connection and initial cluster policy.
     */
    public function __construct(protected readonly Connection $connection, public readonly string $name)
    {
        $this->cluster = $connection->getConfig('cluster');
    }

    /**
     * Store results in an existing table instead of owned storage.
     */
    public function to(string $table): static
    {
        $this->target = $table;

        return $this;
    }

    /**
     * Set the native engine expression for owned storage.
     */
    public function engine(string $engine): static
    {
        $this->engine = $engine;

        return $this;
    }

    /**
     * Set sorting columns, with an empty list explicitly choosing tuple().
     *
     * @param array<Expression|string>|Expression|string ...$columns
     */
    public function orderBy(array|Expression|string ...$columns): static
    {
        $this->orders = count($columns) === 1 && is_array($columns[0]) ? $columns[0] : $columns;

        return $this;
    }

    /**
     * Set the native primary key for owned storage.
     *
     * @param array<Expression|string>|string $columns
     */
    public function primary(array|string $columns): static
    {
        $this->primaryKey = is_array($columns) ? $columns : [$columns];

        return $this;
    }

    /**
     * Set the native partition expression for owned storage.
     */
    public function partitionBy(Expression|string $expression): static
    {
        $this->partition = $expression;

        return $this;
    }

    /**
     * Set the native sampling expression for owned storage.
     */
    public function sampleBy(Expression|string $expression): static
    {
        $this->sample = $expression;

        return $this;
    }

    /**
     * Set the native expiration expression for owned storage.
     */
    public function ttl(Expression|string $expression): static
    {
        $this->ttl = $expression;

        return $this;
    }

    /**
     * Merge owned storage-engine settings, as on a table Blueprint.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function settings(array $settings): static
    {
        $this->settings = array_replace($this->settings, $settings);

        return $this;
    }

    /**
     * Merge settings persisted with the SELECT, not the creation request.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function querySettings(array $settings): static
    {
        $this->querySettings = array_replace($this->querySettings, $settings);

        return $this;
    }

    /**
     * Merge refresh scheduler settings independently of storage and SELECT settings.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function refreshSettings(array $settings): static
    {
        $this->refreshSettings = array_replace($this->refreshSettings, $settings);

        return $this;
    }

    /**
     * Refresh on aligned native intervals with an optional offset.
     */
    public function refreshEvery(string $interval, ?string $offset = null): static
    {
        $this->refreshMode = 'every';
        $this->interval = $interval;
        $this->offset = $offset;

        return $this;
    }

    /**
     * Refresh after the previous run completes, without an aligned offset.
     */
    public function refreshAfter(string $interval): static
    {
        $this->refreshMode = 'after';
        $this->interval = $interval;
        $this->offset = null;

        return $this;
    }

    /**
     * Spread refresh times across a native interval.
     */
    public function randomizeFor(string $interval): static
    {
        $this->randomize = $interval;

        return $this;
    }

    /**
     * Wait for the listed refreshable views before refreshing this view.
     *
     * @param list<string>|string ...$views
     */
    public function dependsOn(array|string ...$views): static
    {
        $this->dependencies = count($views) === 1 && is_array($views[0]) ? $views[0] : $views;

        return $this;
    }

    /**
     * Append refreshed rows instead of replacing the previous result.
     */
    public function append(bool $enabled = true): static
    {
        $this->append = $enabled;

        return $this;
    }

    /**
     * Backfill existing source rows during incremental view creation.
     */
    public function populate(bool $enabled = true): static
    {
        $this->populate = $enabled;

        return $this;
    }

    /**
     * Skip the initial refresh of a refreshable view.
     */
    public function empty(bool $enabled = true): static
    {
        $this->empty = $enabled;

        return $this;
    }

    /**
     * Set the persisted view comment.
     */
    public function comment(string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Select a literal definer username, or leave it to the native security clause.
     */
    public function definer(?string $user): static
    {
        $this->definer = $user;

        return $this;
    }

    /**
     * Select the native execution security mode, or leave the clause unspecified.
     */
    public function sqlSecurity(?SqlSecurity $mode): static
    {
        $this->sqlSecurity = $mode;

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
     * Create the view only on the selected server.
     */
    public function withoutCluster(): static
    {
        $this->cluster = null;

        return $this;
    }

    /**
     * Capture a SELECT and its bindings without consuming the caller's builder.
     *
     * @param (Closure(QueryBuilder): mixed)|QueryBuilder $query
     */
    public function as(Closure|QueryBuilder $query): static
    {
        if ($query instanceof Closure) {
            $callback = $query;
            $query = $this->connection->query();
            $callback($query);
        }

        $query = clone $query;
        $sql = $query->toSql();

        if (! $query->getQueryOptions()->isEmpty()) {
            throw new InvalidArgumentException('Request options belong to the schema operation, not a materialized-view query. Use querySettings() for persisted SELECT settings.');
        }

        $this->query = $sql;
        $this->bindings = $query->getBindings();

        return $this;
    }
}
