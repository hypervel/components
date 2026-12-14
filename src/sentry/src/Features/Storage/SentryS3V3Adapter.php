<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Filesystem\AwsS3V3Adapter;
use League\Flysystem\FilesystemOperator;

use function compact;
use function func_get_args;

class SentryS3V3Adapter extends AwsS3V3Adapter implements DecoratedFilesystem, InvalidatesPool
{
    use FilesystemAdapterDecorator;

    /**
     * Create a new Sentry S3 filesystem adapter.
     *
     * @param array<string, mixed> $defaultData
     */
    public function __construct(
        AwsS3V3Adapter $filesystem,
        array $defaultData,
        bool $recordSpans,
        bool $recordBreadcrumbs,
    ) {
        parent::__construct($filesystem->getDriver(), $filesystem->getAdapter(), $filesystem->getConfig(), $filesystem->getClient());

        $this->filesystem = $filesystem;
        $this->defaultData = $defaultData;
        $this->recordSpans = $recordSpans;
        $this->recordBreadcrumbs = $recordBreadcrumbs;
    }

    /**
     * Get a Flysystem operator that preserves traced native ranged reads.
     */
    public function getOperator(): FilesystemOperator
    {
        return parent::getOperator();
    }

    /**
     * Open a whole-object or ranged stream without applying the disk's failure policy.
     *
     * @return resource
     */
    public function readStreamRangeOrFail(string $path, ?int $start = null, ?int $end = null): mixed
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path', 'start', 'end'));
    }
}
