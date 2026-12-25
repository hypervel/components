<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Closure;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\ObjectPool\Factory;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Filesystem\Concerns\InteractsWithPooledFilesystem;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\ObjectPool\PoolProxy;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function method_exists;

class FilesystemPoolProxy extends PoolProxy implements Cloud, FlysystemFilesystem
{
    use InteractsWithPooledFilesystem;

    /**
     * Create a whole-driver pooled filesystem proxy.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        PoolDefinition $definition,
        Closure $createCallback,
        Factory $pools,
        #[SensitiveParameter]
        protected array $config,
        ?Closure $releaseCallback = null,
    ) {
        parent::__construct($definition, $createCallback, $pools, $releaseCallback);
    }

    /**
     * Determine if the pooled driver is backed by a Flysystem adapter.
     */
    public function supportsFlysystem(): bool
    {
        ConnectionResolver::releaseIdleConnections();

        $lease = $this->lease();
        $supported = $lease->get() instanceof FilesystemAdapter;
        $lease->release();

        return $supported;
    }

    /**
     * Invoke an operation after returning idle database sessions when needed.
     */
    protected function invoke(string $method, array $arguments): mixed
    {
        $this->releaseIdleConnectionsFor($method);

        return parent::invoke($method, $arguments);
    }

    /**
     * Apply every proxy-held callback slot to a borrowed adapter.
     */
    protected function configureBorrowed(object $object): void
    {
        if (! $object instanceof FilesystemContract) {
            throw new RuntimeException(
                'Pooled filesystem creation callbacks must return an instance of ' . FilesystemContract::class . '.',
            );
        }

        if (! $object instanceof FilesystemAdapter) {
            if ($this->serveCallback === null
                && $this->temporaryUrlCallback === null
                && $this->temporaryUploadUrlCallback === null
            ) {
                return;
            }

            throw new RuntimeException(
                'Pooled filesystem driver [' . $object::class . '] cannot receive serve or temporary URL callbacks. '
                . 'These callbacks require a driver based on ' . FilesystemAdapter::class . '.',
            );
        }

        $object->serveUsing($this->serveCallback);
        $object->buildTemporaryUrlsUsing($this->temporaryUrlCallback);
        $object->buildTemporaryUploadUrlsUsing($this->temporaryUploadUrlCallback);
    }

    /**
     * Open a stream that retains its whole-driver lease while needed.
     *
     * @param Closure(FilesystemContract): mixed $operation
     * @return null|resource
     */
    protected function leasedStream(Closure $operation): mixed
    {
        ConnectionResolver::releaseIdleConnections();

        $lease = $this->lease();

        try {
            /** @var FilesystemContract $filesystem */
            $filesystem = $lease->get();
            $stream = $operation($filesystem);
        } catch (Throwable $operationException) {
            $lease->releaseAfterFailure($operationException);
        }

        return $this->releaseOrWrapStream($stream, $lease);
    }

    /**
     * Run a callback with an accessor result from a borrowed driver.
     */
    protected function withBorrowedAccessor(string $accessor, Closure $callback): mixed
    {
        ConnectionResolver::releaseIdleConnections();

        $lease = $this->lease();

        try {
            $filesystem = $lease->get();

            if (! method_exists($filesystem, $accessor)) {
                throw new RuntimeException(
                    'Pooled filesystem driver [' . $filesystem::class . "] does not support [{$accessor}] access.",
                );
            }

            $result = $callback($filesystem->{$accessor}());
        } catch (Throwable $operationException) {
            $lease->releaseAfterFailure($operationException);
        }

        $lease->release();

        return $result;
    }
}
