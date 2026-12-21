<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Connection;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;

/**
 * @mixin Builder
 */
class SchemaProxy
{
    /**
     * @var null|(Closure(Connection, string, null|Closure): Blueprint)
     */
    protected ?Closure $resolver = null;

    /**
     * Create a new schema proxy.
     */
    public function __construct(protected Container $app)
    {
    }

    /**
     * Forward a schema operation to the current connection's builder.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->connection()
            ->{$name}(...$arguments);
    }

    /**
     * Get schema builder with specific connection.
     *
     * Routes through DatabaseManager to respect usingConnection() overrides.
     */
    public function connection(?string $name = null): Builder
    {
        $builder = $this->app
            ->make('db')
            ->connection($name)
            ->getSchemaBuilder();

        // Retain configuration without retaining a coroutine's pooled connection.
        if ($this->resolver !== null) {
            $builder->blueprintResolver($this->resolver);
        }

        return $builder;
    }

    /**
     * Set the default string length for migrations.
     *
     * @param non-negative-int $length
     */
    #[BootOnly]
    public function defaultStringLength(int $length): void
    {
        Builder::defaultStringLength($length);
    }

    /**
     * Set the default time precision for migrations.
     */
    #[BootOnly]
    public function defaultTimePrecision(?int $precision): void
    {
        Builder::defaultTimePrecision($precision);
    }

    /**
     * Set the default morph key type for migrations.
     */
    #[BootOnly]
    public function defaultMorphKeyType(string $type): void
    {
        Builder::defaultMorphKeyType($type);
    }

    /**
     * Set the default morph key type for migrations to UUIDs.
     */
    #[BootOnly]
    public function morphUsingUuids(): void
    {
        Builder::morphUsingUuids();
    }

    /**
     * Set the default morph key type for migrations to ULIDs.
     */
    #[BootOnly]
    public function morphUsingUlids(): void
    {
        Builder::morphUsingUlids();
    }

    /**
     * Register a custom macro on the schema builder.
     */
    #[BootOnly]
    public function macro(string $name, callable $macro): void
    {
        Builder::macro($name, $macro);
    }

    /**
     * Mix another object into the schema builder.
     */
    #[BootOnly]
    public function mixin(object $mixin, bool $replace = true): void
    {
        Builder::mixin($mixin, $replace);
    }

    /**
     * Check whether a macro is registered on the schema builder.
     */
    public function hasMacro(string $name): bool
    {
        return Builder::hasMacro($name);
    }

    /**
     * Flush the registered schema builder macros.
     *
     * Clearing worker-wide macros can remove methods from concurrent requests.
     */
    #[BootOrTestsOnly]
    public function flushMacros(): void
    {
        Builder::flushMacros();
    }

    /**
     * Set the default Schema Blueprint resolver callback.
     *
     * The callback persists on the shared proxy for the worker lifetime
     * and applies to every subsequent schema builder it creates.
     *
     * @param Closure(Connection, string, null|Closure): Blueprint $resolver
     */
    #[BootOnly(whenShared: true)]
    public function blueprintResolver(Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public function flushState(): void
    {
        Builder::flushState();
    }
}
