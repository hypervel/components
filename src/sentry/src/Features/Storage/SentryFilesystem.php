<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;

class SentryFilesystem implements DecoratedFilesystem, Filesystem, FlysystemFilesystem, InvalidatesPool
{
    use FilesystemDecorator;

    /**
     * Create a new filesystem decorator.
     *
     * @param array<string, mixed> $defaultData
     */
    public function __construct(Filesystem $filesystem, array $defaultData, bool $recordSpans, bool $recordBreadcrumbs)
    {
        $this->filesystem = $filesystem;
        $this->defaultData = $defaultData;
        $this->recordSpans = $recordSpans;
        $this->recordBreadcrumbs = $recordBreadcrumbs;
    }
}
