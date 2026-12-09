<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Closure;
use DateTimeInterface;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\StreamWrapper;
use Hypervel\Support\Arr;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter as FlysystemGoogleCloudAdapter;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use Throwable;

use function ltrim;
use function parse_url;
use function trim;

class GoogleCloudStorageAdapter extends FilesystemAdapter
{
    public const string DEFAULT_API_ENDPOINT = 'https://storage.googleapis.com';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        FilesystemOperator $driver,
        FlysystemGoogleCloudAdapter $adapter,
        protected array $config,
        protected StorageClient $client
    ) {
        parent::__construct($driver, $adapter, $config);
    }

    /**
     * Get the URL for the file at the given path.
     *
     * @throws RuntimeException
     */
    public function url(string $path): string
    {
        $storageApiUri = Arr::get($this->config, 'storageApiUri')
            ?: static::DEFAULT_API_ENDPOINT . '/' . ltrim(Arr::get($this->config, 'bucket'), '/');

        return $this->concatPathToUrl($storageApiUri, $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path)));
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
        return $this->getBucket()
            ->object($this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path)))
            ->signedUrl($expiration, $this->applyStorageApiUriOptions($options));
    }

    /**
     * Get a temporary upload URL for the file at the given path.
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array
    {
        $signingOptions = [
            'version' => 'v4',
            ...$this->applyStorageApiUriOptions($options),
            'method' => 'PUT',
        ];

        $headers = $signingOptions['headers'] ?? [];

        if (! empty($signingOptions['contentType'])) {
            $headers['Content-Type'] = $signingOptions['contentType'];
        }

        if (! empty($signingOptions['contentMd5'])) {
            $headers['Content-MD5'] = $signingOptions['contentMd5'];
        }

        return [
            'url' => $this->getBucket()->object($this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path)))->signedUrl($expiration, $signingOptions),
            'headers' => $headers,
        ];
    }

    /**
     * Get a resource to read the file.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStream(string $path): mixed
    {
        try {
            return $this->readStreamRangeOrFail($path);
        } catch (UnableToReadFile $exception) {
            throw_if($this->throwsExceptions(), $exception);
            $this->report($exception);

            return null;
        }
    }

    /**
     * Get a resource to read the partial file.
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
            throw_if($this->throwsExceptions(), $exception);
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
        $options = ($this->config['stream_reads'] ?? true) ? ['restOptions' => ['stream' => true]] : [];

        if ($start !== null || $end !== null) {
            $options['restOptions']['headers']['Range'] = "bytes={$start}-{$end}";
        }

        return $this->readStreamWithOptions($path, $options);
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
     * Get the underlying GCS client.
     */
    public function getClient(): StorageClient
    {
        return $this->client;
    }

    /**
     * Read an object without applying the disk's failure policy.
     *
     * @param array<string, mixed> $options
     * @return resource
     */
    private function readStreamWithOptions(string $path, array $options): mixed
    {
        $prefixedPath = $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path));

        try {
            // Decoder streams must retain cancellation and close their body with the resource.
            return StreamWrapper::detach($this->getBucket()->object($prefixedPath)->downloadAsStream($options));
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }
    }

    /**
     * Apply a plain-origin storage API URI as bucket-bound signing options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function applyStorageApiUriOptions(array $options): array
    {
        $uri = Arr::get($this->config, 'storageApiUri');

        if (! $uri || isset($options['bucketBoundHostname'])) {
            return $options;
        }

        $parts = parse_url($uri);

        if (
            ! isset($parts['scheme'], $parts['host'])
            || trim($parts['path'] ?? '', '/') !== ''
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return $options;
        }

        return $options + [
            'bucketBoundHostname' => $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
            'scheme' => $parts['scheme'],
        ];
    }

    private function getBucket(): Bucket
    {
        return $this->client->bucket(Arr::get($this->config, 'bucket'));
    }
}
