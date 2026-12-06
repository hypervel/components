<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Resources;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use InvalidArgumentException;
use Pdp\Rules as PublicSuffixRules;
use Pdp\TopLevelDomains;
use RuntimeException;
use Throwable;

use function clearstatcache;
use function hrtime;
use function implode;
use function rtrim;
use function stat;

class DomainResources
{
    protected static ?LoadedDomainResource $publicSuffixList = null;

    protected static ?LoadedDomainResource $topLevelDomainList = null;

    protected string $bundledDirectory;

    protected string $storageDirectory;

    /** @var array<string, LoadedDomainResource> */
    protected array $active = [];

    /** @var array<string, int> */
    protected array $nextChecks = [];

    /** @var array<string, array{identity: string, version: string}> */
    protected array $observedFiles = [];

    /** @var array<string, string> */
    protected array $rejectedFiles = [];

    public function __construct(
        protected Filesystem $files,
        protected ExceptionHandler $exceptions,
        string $bundledDirectory,
        string $storageDirectory,
        protected int $reloadCheckSeconds,
    ) {
        if ($this->reloadCheckSeconds < 0) {
            throw new InvalidArgumentException(
                'The domain resource reload check interval cannot be negative.',
            );
        }

        $this->bundledDirectory = rtrim(
            $bundledDirectory,
            DIRECTORY_SEPARATOR,
        );
        $this->storageDirectory = rtrim(
            $storageDirectory,
            DIRECTORY_SEPARATOR,
        );
    }

    /**
     * Get the current Public Suffix List.
     */
    public function publicSuffixList(): PublicSuffixRules
    {
        /** @var PublicSuffixRules $rules */
        $rules = $this->load(DomainResource::PublicSuffixList)->data;

        return $rules;
    }

    /**
     * Get the current IANA top-level-domain list.
     */
    public function topLevelDomainList(): TopLevelDomains
    {
        /** @var TopLevelDomains $domains */
        $domains = $this->load(DomainResource::TopLevelDomainList)->data;

        return $domains;
    }

    /**
     * Load the active data for one resource.
     */
    protected function load(DomainResource $resource): LoadedDomainResource
    {
        /** @var int $now */
        $now = hrtime(true);
        $key = $resource->name;
        $active = $this->active[$key] ?? null;

        if (
            $active !== null
            && $now < ($this->nextChecks[$key] ?? 0)
        ) {
            return $active;
        }

        $loaded = $this->reconcile($resource, $active);

        $this->active[$key] = $loaded;
        $this->nextChecks[$key] = $now
            + ($this->reloadCheckSeconds * 1_000_000_000);

        return $loaded;
    }

    /**
     * Reconcile one resource with its bundled and downloaded files.
     */
    protected function reconcile(
        DomainResource $resource,
        ?LoadedDomainResource $active,
    ): LoadedDomainResource {
        $bundledPath = $this->path($this->bundledDirectory, $resource);
        $bundledIdentity = $this->fileIdentity($bundledPath);

        if ($bundledIdentity === null) {
            // Preserve the framework's path-aware missing-file exception before
            // reporting a remaining stat failure.
            $this->files->get($bundledPath);

            throw new RuntimeException(
                'Unable to stat the bundled ' . $resource->displayName()
                . " at [{$bundledPath}].",
            );
        }

        $bundled = $this->observe(
            $resource,
            $bundledPath,
            $bundledIdentity,
        );
        $storagePath = $this->path($this->storageDirectory, $resource);
        $storageIdentity = $this->fileIdentity($storagePath);

        if ($storageIdentity === null) {
            unset($this->rejectedFiles[$resource->name]);

            return $this->activate(
                $resource,
                $bundledPath,
                $bundled,
                $active,
            );
        }

        if (
            ($this->rejectedFiles[$resource->name] ?? null)
            === $storageIdentity
        ) {
            return $this->fallbackFromRejectedDownload(
                $resource,
                $storagePath,
                $bundledPath,
                $bundled,
                $active,
            );
        }

        try {
            $storage = $this->observe(
                $resource,
                $storagePath,
                $storageIdentity,
            );
        } catch (Throwable $exception) {
            $this->reject(
                $resource,
                $storagePath,
                $storageIdentity,
                $exception,
            );

            return $this->fallbackFromRejectedDownload(
                $resource,
                $storagePath,
                $bundledPath,
                $bundled,
                $active,
            );
        }

        unset($this->rejectedFiles[$resource->name]);

        if (! $resource->isNewer($storage['version'], $bundled['version'])) {
            return $this->activate(
                $resource,
                $bundledPath,
                $bundled,
                $active,
            );
        }

        try {
            return $this->activate(
                $resource,
                $storagePath,
                $storage,
                $active,
            );
        } catch (Throwable $exception) {
            $this->reject(
                $resource,
                $storagePath,
                $storageIdentity,
                $exception,
            );

            return $this->fallbackFromRejectedDownload(
                $resource,
                $storagePath,
                $bundledPath,
                $bundled,
                $active,
            );
        }
    }

    /**
     * Read version information for a file identity.
     *
     * @return array{identity: string, version: string, contents?: string}
     */
    protected function observe(
        DomainResource $resource,
        string $path,
        string $identity,
    ): array {
        $observed = $this->observedFiles[$path] ?? null;

        if ($observed !== null && $observed['identity'] === $identity) {
            return $observed;
        }

        $contents = $this->files->get($path);
        $observation = [
            'identity' => $identity,
            'version' => $resource->version($contents),
        ];
        $this->observedFiles[$path] = $observation;

        return [...$observation, 'contents' => $contents];
    }

    /**
     * Activate one selected resource identity.
     *
     * @param array{identity: string, version: string, contents?: string} $file
     */
    protected function activate(
        DomainResource $resource,
        string $path,
        array $file,
        ?LoadedDomainResource $active,
    ): LoadedDomainResource {
        if ($active?->identity === $file['identity']) {
            return $active;
        }

        $reusable = $this->reusable($resource);

        if ($reusable?->identity === $file['identity']) {
            return $reusable;
        }

        $contents = $file['contents'] ?? $this->files->get($path);
        $loaded = new LoadedDomainResource(
            resource: $resource,
            path: $path,
            identity: $file['identity'],
            version: $file['version'],
            data: $resource->parse($contents),
        );

        $this->remember($loaded);

        return $loaded;
    }

    /**
     * Fall back after rejecting a downloaded resource.
     *
     * @param array{identity: string, version: string, contents?: string} $bundled
     */
    protected function fallbackFromRejectedDownload(
        DomainResource $resource,
        string $storagePath,
        string $bundledPath,
        array $bundled,
        ?LoadedDomainResource $active,
    ): LoadedDomainResource {
        if (
            $active?->path === $storagePath
            && $resource->isNewer($active->version, $bundled['version'])
        ) {
            return $active;
        }

        return $this->activate(
            $resource,
            $bundledPath,
            $bundled,
            $active,
        );
    }

    /**
     * Report and remember a rejected downloaded file.
     */
    protected function reject(
        DomainResource $resource,
        string $path,
        string $identity,
        Throwable $exception,
    ): void {
        if (Coroutine::causedByCancellation($exception)) {
            throw $exception;
        }

        $this->rejectedFiles[$resource->name] = $identity;

        $this->exceptions->report(new RuntimeException(
            'Unable to load the downloaded ' . $resource->displayName()
            . " at [{$path}].",
            previous: $exception,
        ));
    }

    /**
     * Get the current process-static reuse object.
     */
    protected function reusable(
        DomainResource $resource,
    ): ?LoadedDomainResource {
        return match ($resource) {
            DomainResource::PublicSuffixList => static::$publicSuffixList,
            DomainResource::TopLevelDomainList => static::$topLevelDomainList,
        };
    }

    /**
     * Remember a parsed object for reuse by another loader.
     */
    protected function remember(LoadedDomainResource $loaded): void
    {
        match ($loaded->resource) {
            DomainResource::PublicSuffixList => static::$publicSuffixList = $loaded,
            DomainResource::TopLevelDomainList => static::$topLevelDomainList = $loaded,
        };
    }

    /**
     * Get the current identity of a file.
     */
    protected function fileIdentity(string $path): ?string
    {
        clearstatcache(true, $path);

        $metadata = @stat($path);

        if ($metadata === false) {
            return null;
        }

        return implode(':', [
            $path,
            $metadata['dev'],
            $metadata['ino'],
            $metadata['size'],
            $metadata['mtime'],
            $metadata['ctime'],
        ]);
    }

    /**
     * Get the path for one resource in a directory.
     */
    protected function path(
        string $directory,
        DomainResource $resource,
    ): string {
        return $directory . DIRECTORY_SEPARATOR . $resource->filename();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$publicSuffixList = null;
        static::$topLevelDomainList = null;
    }
}
