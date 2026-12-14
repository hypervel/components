<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Actions;

use Hypervel\Coroutine\Coroutine;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\LockableFile;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\Response;
use Throwable;
use UnexpectedValueException;

use function array_map;
use function rtrim;

class UpdateDomainResources
{
    protected const int CONNECT_TIMEOUT_SECONDS = 10;

    protected const int REQUEST_TIMEOUT_SECONDS = 30;

    protected const int RESOURCE_FILE_MODE = 0644;

    public function __construct(
        protected Factory $http,
        protected Filesystem $files,
    ) {
    }

    /**
     * Update the official domain resources.
     *
     * @return list<ResourceUpdateResult>
     */
    public function handle(string $targetDirectory): array
    {
        try {
            $this->files->ensureDirectoryExists($targetDirectory);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return array_map(
                fn (DomainResource $resource) => new ResourceUpdateResult(
                    resource: $resource,
                    changed: false,
                    exception: $exception,
                ),
                DomainResource::cases(),
            );
        }

        return array_map(
            fn (DomainResource $resource) => $this->update(
                $resource,
                $targetDirectory,
            ),
            DomainResource::cases(),
        );
    }

    /**
     * Update one official domain resource.
     */
    protected function update(
        DomainResource $resource,
        string $targetDirectory,
    ): ResourceUpdateResult {
        try {
            $contents = $this->download($resource);
            $resource->parse($contents);
            $candidateVersion = $resource->version($contents);
            $directory = new LockableFile($targetDirectory, 'r');

            try {
                // The directory stays in place when a writer replaces either list.
                $directory->getExclusiveLock(true);

                return $this->publish($resource, $targetDirectory, $contents, $candidateVersion);
            } finally {
                $directory->close();
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return new ResourceUpdateResult(
                resource: $resource,
                changed: false,
                exception: $exception,
            );
        }
    }

    /**
     * Compare the candidate with the installed list while holding the directory lock.
     */
    protected function publish(
        DomainResource $resource,
        string $targetDirectory,
        string $contents,
        string $candidateVersion,
    ): ResourceUpdateResult {
        $target = rtrim($targetDirectory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . $resource->filename();

        if ($this->files->missing($target)) {
            $this->files->replace(
                $target,
                $contents,
                self::RESOURCE_FILE_MODE,
            );

            return new ResourceUpdateResult($resource, true);
        }

        $existing = $this->files->get($target);

        if ($existing === $contents) {
            return new ResourceUpdateResult($resource, false);
        }

        try {
            $resource->parse($existing);
            $existingVersion = $resource->version($existing);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->files->replace(
                $target,
                $contents,
                self::RESOURCE_FILE_MODE,
            );

            return new ResourceUpdateResult($resource, true);
        }

        if ($resource->isNewer($existingVersion, $candidateVersion)) {
            return new ResourceUpdateResult($resource, false);
        }

        if ($existingVersion === $candidateVersion) {
            throw new UnexpectedValueException(
                'The downloaded ' . $resource->displayName()
                . " differs from the existing resource at version {$candidateVersion}.",
            );
        }

        $this->files->replace(
            $target,
            $contents,
            self::RESOURCE_FILE_MODE,
        );

        return new ResourceUpdateResult($resource, true);
    }

    /**
     * Download one official domain resource.
     */
    protected function download(DomainResource $resource): string
    {
        /** @var Response $response */
        $response = $this->http
            ->createPendingRequest()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::REQUEST_TIMEOUT_SECONDS)
            ->get($resource->sourceUrl());

        return $response->throw()->body();
    }
}
