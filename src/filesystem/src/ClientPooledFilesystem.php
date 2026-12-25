<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Closure;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\ObjectPool\Factory;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Filesystem\Concerns\InteractsWithPooledFilesystem;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\ObjectPool\Lease;
use Hypervel\ObjectPool\PoolDefinition;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class ClientPooledFilesystem implements Cloud, FlysystemFilesystem, InvalidatesPool
{
    use InteractsWithPooledFilesystem;

    /**
     * The callback that creates a client.
     *
     * @var Closure(): object
     */
    protected Closure $clientFactory;

    /**
     * The callback that builds a filesystem around a client.
     */
    protected Closure $stackFactory;

    /**
     * The callback that runs when a client is released.
     */
    protected ?Closure $releaseCallback;

    /**
     * Create a client-pooled filesystem.
     *
     * @template TClient of object
     *
     * @param Closure(): TClient $clientFactory
     * @param Closure(TClient): FilesystemAdapter $stackFactory
     * @param array<string, mixed> $config
     * @param ?Closure(TClient): void $releaseCallback
     */
    public function __construct(
        protected PoolDefinition $definition,
        Closure $clientFactory,
        Closure $stackFactory,
        protected Factory $pools,
        #[SensitiveParameter]
        protected array $config,
        ?Closure $releaseCallback = null,
    ) {
        $this->clientFactory = $clientFactory;
        $this->stackFactory = $stackFactory;
        $this->releaseCallback = $releaseCallback;
    }

    /**
     * Determine if the filesystem is backed by a Flysystem driver.
     */
    public function supportsFlysystem(): bool
    {
        return true;
    }

    /**
     * Get the pooled client's definition.
     */
    public function getDefinition(): PoolDefinition
    {
        return $this->definition;
    }

    /**
     * Return the pool's fully qualified registry name.
     */
    public function getPoolName(): string
    {
        return $this->definition->identity;
    }

    /**
     * Remove and close the current client pool.
     */
    public function invalidatePool(): bool
    {
        return $this->pools->purge($this->definition->identity);
    }

    /**
     * Invoke a synchronous method against a per-operation stack.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function invoke(string $method, array $parameters): mixed
    {
        $this->releaseIdleConnectionsFor($method);

        return $this->withStack(
            fn (FilesystemAdapter $stack): mixed => $stack->{$method}(...$parameters),
        );
    }

    /**
     * Run an operation against a stack built around a borrowed client.
     *
     * @param Closure(FilesystemAdapter): mixed $operation
     */
    protected function withStack(Closure $operation): mixed
    {
        return $this->withBorrowed(
            fn (FilesystemAdapter $stack, object $client): mixed => $operation($stack),
        );
    }

    /**
     * Run an operation against a stack and its borrowed client.
     *
     * @param Closure(FilesystemAdapter, object): mixed $operation
     */
    protected function withBorrowed(Closure $operation): mixed
    {
        [$lease, $stack] = $this->leaseStack();

        try {
            $result = $operation($stack, $lease->get());
        } catch (Throwable $operationException) {
            $lease->releaseAfterFailure($operationException);
        }

        $lease->release();

        return $result;
    }

    /**
     * Borrow a client and build its per-operation adapter stack.
     *
     * @return array{Lease, FilesystemAdapter}
     */
    protected function leaseStack(): array
    {
        $pool = $this->pools->getOrCreate($this->definition, $this->clientFactory);
        $lease = new Lease($pool, $pool->borrow(), $this->releaseCallback);

        try {
            return [$lease, $this->buildStack($lease->get())];
        } catch (Throwable $exception) {
            $lease->discardAfterFailure($exception);
        }
    }

    /**
     * Build a disk stack and apply every proxy-held callback.
     */
    protected function buildStack(object $client): FilesystemAdapter
    {
        $stack = ($this->stackFactory)($client);

        if (! $stack instanceof FilesystemAdapter) {
            throw new RuntimeException(
                'Client-pooled filesystem stack factories must return an instance of ' . FilesystemAdapter::class . '.',
            );
        }

        if ($this->serveCallback !== null) {
            $stack->serveUsing($this->serveCallback);
        }

        if ($this->temporaryUrlCallback !== null) {
            $stack->buildTemporaryUrlsUsing($this->temporaryUrlCallback);
        }

        if ($this->temporaryUploadUrlCallback !== null) {
            $stack->buildTemporaryUploadUrlsUsing($this->temporaryUploadUrlCallback);
        }

        return $stack;
    }

    /**
     * Open a stream that retains its client lease while needed.
     *
     * @param Closure(FilesystemAdapter): mixed $operation
     * @return null|resource
     */
    protected function leasedStream(Closure $operation): mixed
    {
        ConnectionResolver::releaseIdleConnections();

        [$lease, $stack] = $this->leaseStack();

        try {
            $stream = $operation($stack);
        } catch (Throwable $operationException) {
            $lease->releaseAfterFailure($operationException);
        }

        return $this->releaseOrWrapStream($stream, $lease);
    }

    /**
     * Run a callback with an accessor result from a per-operation stack.
     */
    protected function withBorrowedAccessor(string $accessor, Closure $callback): mixed
    {
        ConnectionResolver::releaseIdleConnections();

        return $this->withBorrowed(
            fn (FilesystemAdapter $stack, object $client): mixed => $callback(
                $accessor === 'getClient' ? $client : $stack->{$accessor}(),
            ),
        );
    }
}
