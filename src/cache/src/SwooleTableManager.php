<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Container\Container;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use LogicException;
use Swoole\Table;

class SwooleTableManager
{
    /**
     * The resolved Swoole table states.
     *
     * @var array<string, SwooleTableState>
     */
    protected array $states = [];

    protected bool $sealed = false;

    public function __construct(
        protected Container $app
    ) {
    }

    /**
     * Create a Swoole table state.
     */
    public function createState(int $rows, int $bytes, float $conflictProportion, int $hashSeed = 0): SwooleTableState
    {
        return new SwooleTableState(
            $this->createTable($rows, $bytes, $conflictProportion),
            $hashSeed
        );
    }

    /**
     * Create a Swoole table.
     */
    public function createTable(int $rows, int $bytes, float $conflictProportion): SwooleTable
    {
        $table = new SwooleTable($rows, $conflictProportion);

        $table->column('value', Table::TYPE_STRING, $bytes);
        $table->column('expiration', Table::TYPE_FLOAT);
        $table->column('last_used_at', Table::TYPE_FLOAT);
        $table->column('used_count', Table::TYPE_INT);

        $table->create();

        return $table;
    }

    /**
     * Get a Swoole table state by name.
     */
    public function get(string $name): SwooleTableState
    {
        if (isset($this->states[$name])) {
            return $this->states[$name];
        }

        return $this->states[$name] = $this->resolve($name);
    }

    /**
     * Check that a store may use its table without allocating it.
     */
    public function ensureAvailable(string $name): void
    {
        if (! isset($this->states[$name])) {
            $this->configurationForCreation($name);
        }
    }

    /**
     * Prevent tables from being created after the server initialization phase.
     *
     * Creating a table after the server forks would give each worker private
     * state instead of one shared cache table.
     */
    #[BootOnly(whenShared: true)]
    public function seal(): void
    {
        $this->sealed = true;
    }

    /**
     * Resolve a Swoole table state by name.
     */
    protected function resolve(string $name): SwooleTableState
    {
        $config = $this->configurationForCreation($name);

        return $this->createState(
            $config['rows'] ?? 1024,
            $config['bytes'] ?? 10240,
            $config['conflict_proportion'] ?? 0.2
        );
    }

    /**
     * Validate the table definition before an allocation.
     *
     * @return array<string, mixed>
     */
    protected function configurationForCreation(string $name): array
    {
        if ($this->sealed) {
            throw new LogicException(
                "Swoole cache table [{$name}] was not initialized before the server fork."
            );
        }

        return $this->getConfig($name) ?? throw new InvalidArgumentException("Swoole table [{$name}] is not defined.");
    }

    /**
     * Get the Swoole table configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        return $name === 'null' ? null : $this->app->make('config')->nullableArray("cache.swoole_tables.{$name}", null);
    }
}
