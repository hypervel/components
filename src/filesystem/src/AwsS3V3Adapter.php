<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Aws\S3\S3Client;
use Closure;
use DateTimeInterface;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\StreamWrapper;
use Hypervel\Support\Traits\Conditionable;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function array_merge;

class AwsS3V3Adapter extends FilesystemAdapter
{
    use Conditionable;

    /**
     * The AWS S3 client.
     */
    protected S3Client $client;

    /**
     * Create a new AwsS3V3FilesystemAdapter instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(FilesystemOperator $driver, FlysystemAdapter $adapter, #[SensitiveParameter] array $config, S3Client $client)
    {
        $config['directory_separator'] = '/';

        parent::__construct($driver, $adapter, $config);

        $this->client = $client;
    }

    /**
     * Get the URL for the file at the given path.
     *
     * @throws RuntimeException
     */
    public function url(string $path): string
    {
        $prefixedPath = $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path));

        // If an explicit base URL has been set on the disk configuration then we will use
        // it as the base URL instead of the default path. This allows the developer to
        // have full control over the base path for this filesystem's generated URLs.
        if (isset($this->config['url'])) {
            return $this->concatPathToUrl($this->config['url'], $prefixedPath);
        }

        return $this->client->getObjectUrl(
            $this->config['bucket'],
            $prefixedPath
        );
    }

    /**
     * Determine if temporary URLs can be generated.
     */
    public function providesTemporaryUrls(): bool
    {
        return true;
    }

    /**
     * Determine if temporary upload URLs can be generated.
     */
    public function providesTemporaryUploadUrls(): bool
    {
        return true;
    }

    /**
     * Get a temporary URL for the file at the given path.
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string
    {
        $command = $this->client->getCommand('GetObject', array_merge([
            'Bucket' => $this->config['bucket'],
            'Key' => $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path)),
        ], $options));

        $uri = $this->client->createPresignedRequest(
            $command,
            $expiration,
            $options
        )->getUri();

        // If an explicit base URL has been set on the disk configuration then we will use
        // it as the base URL instead of the default path. This allows the developer to
        // have full control over the base path for this filesystem's generated URLs.
        if (isset($this->config['temporary_url'])) {
            $uri = $this->replaceBaseUrl($uri, $this->config['temporary_url']);
        }

        return (string) $uri;
    }

    /**
     * Get a temporary upload URL for the file at the given path.
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array
    {
        $command = $this->client->getCommand('PutObject', array_merge([
            'Bucket' => $this->config['bucket'],
            'Key' => $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path)),
        ], $options));

        $signedRequest = $this->client->createPresignedRequest(
            $command,
            $expiration,
            $options
        );

        $uri = $signedRequest->getUri();

        // If an explicit base URL has been set on the disk configuration then we will use
        // it as the base URL instead of the default path. This allows the developer to
        // have full control over the base path for this filesystem's generated URLs.
        if (isset($this->config['temporary_url'])) {
            $uri = $this->replaceBaseUrl($uri, $this->config['temporary_url']);
        }

        return [
            'url' => (string) $uri,
            'headers' => $signedRequest->getHeaders(),
        ];
    }

    /**
     * Get a resource to read the file without dropping configured HTTP options.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStream(string $path): mixed
    {
        try {
            return $this->readStreamWithOptions($path);
        } catch (UnableToReadFile $exception) {
            if ($this->throwsExceptions()) {
                throw $exception;
            }

            $this->report($exception);

            return null;
        }
    }

    /**
     * Get a resource to read a byte range without downloading the full object.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStreamRange(string $path, ?int $start, ?int $end): mixed
    {
        [$start, $end] = $this->normalizeStreamRange($start, $end);

        if ($start === null && $end === null) {
            return $this->readStream($path);
        }

        try {
            return $this->readStreamRangeOrFail($path, $start, $end);
        } catch (UnableToReadFile $exception) {
            if ($this->throwsExceptions()) {
                throw $exception;
            }

            $this->report($exception);

            return null;
        }
    }

    /**
     * Open a whole-object or ranged stream without applying the disk's failure policy.
     *
     * @return resource
     */
    public function readStreamRangeOrFail(string $path, ?int $start = null, ?int $end = null): mixed
    {
        [$start, $end] = $this->normalizeStreamRange($start, $end);

        return $this->readStreamWithOptions(
            $path,
            $start === null && $end === null ? [] : ['Range' => "bytes={$start}-{$end}"],
        );
    }

    /**
     * Read an object while preserving configured options and operation-owned keys.
     *
     * @param array<string, mixed> $operationOptions
     * @return resource
     */
    private function readStreamWithOptions(string $path, array $operationOptions = []): mixed
    {
        $prefixedPath = $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path));

        try {
            $options = $this->config['options'] ?? [];
            $options['Bucket'] = $this->config['bucket'];
            $options['Key'] = $prefixedPath;

            foreach ($operationOptions as $key => $value) {
                $options[$key] = $value;
            }

            if (($this->config['stream_reads'] ?? true) && ! isset($options['@http']['stream'])) {
                $options['@http']['stream'] = true;
            }

            $command = $this->client->getCommand('GetObject', $options);
            // Decoder streams must retain cancellation and close their body with the resource.
            return StreamWrapper::detach($this->client->execute($command)->get('Body'));
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }
    }

    /**
     * Get a Flysystem operator that preserves native ranged reads.
     */
    public function getOperator(): FilesystemOperator
    {
        return new FilesystemOperatorAdapter(
            fn (Closure $operation): mixed => $operation($this->getDriver()),
            $this->readStreamRangeOrFail(...),
            $this->readStreamRangeOrFail(...),
        );
    }

    /**
     * Get the underlying S3 client.
     */
    public function getClient(): S3Client
    {
        return $this->client;
    }
}
