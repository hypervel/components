<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;

class SentryCloudFilesystem implements Cloud, DecoratedFilesystem, FlysystemFilesystem, InvalidatesPool
{
    use CloudFilesystemDecorator;

    /**
     * Create a new cloud filesystem decorator.
     *
     * @param array<string, mixed> $defaultData
     */
    public function __construct(Cloud $filesystem, array $defaultData, bool $recordSpans, bool $recordBreadcrumbs)
    {
        $this->filesystem = $filesystem;
        $this->defaultData = $defaultData;
        $this->recordSpans = $recordSpans;
        $this->recordBreadcrumbs = $recordBreadcrumbs;
    }
}
