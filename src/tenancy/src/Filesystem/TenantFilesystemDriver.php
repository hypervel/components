<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Filesystem;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Filesystem\ScopedCloudFilesystemProxy;
use Hypervel\Filesystem\ScopedFilesystemProxy;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant as TenantModel;
use Hypervel\Tenancy\TenancyManager;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\WhitespacePathNormalizer;
use RuntimeException;
use TypeError;

use function array_diff;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_values;
use function get_debug_type;
use function implode;
use function is_a;
use function is_array;
use function is_string;
use function reset;

class TenantFilesystemDriver
{
    /**
     * The disk construction options only the backing disk applies.
     *
     * A tenant disk adds the tenant's root and an optional child prefix. An
     * option on it would build a separate variant of the backing disk, with
     * pools that settings changes and purges could not find.
     *
     * @var list<string>
     */
    protected const array BACKING_DISK_OPTIONS = ['visibility', 'throw', 'report', 'read-only', 'pool'];

    /**
     * The checks of each disk's tenant-specific configurations, by disk name.
     *
     * @var array<string, list<Closure(array<string, mixed>, Tenant): void>>
     */
    protected array $resolutionValidators = [];

    /**
     * Create the tenant filesystem driver.
     */
    public function __construct(
        protected FilesystemFactory $filesystems,
        protected Repository $config,
        protected Container $container,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Return the options a tenant disk configuration sets that only its backing disk applies.
     *
     * @param array<string, mixed> $configuration
     * @return list<string>
     */
    public static function backingDiskOptions(array $configuration): array
    {
        return array_values(array_filter(
            self::BACKING_DISK_OPTIONS,
            static fn (string $option): bool => array_key_exists($option, $configuration),
        ));
    }

    /**
     * Check every configuration a disk's config resolver returns, before the disk is built from it.
     *
     * On the shared driver, the validator runs for every later tenant
     * resolution of the disk; it throws to refuse one.
     *
     * @param Closure(array<string, mixed>, Tenant): void $validator
     */
    #[BootOnly(whenShared: true)]
    public function validateResolutionsUsing(string $disk, Closure $validator): void
    {
        $this->resolutionValidators[$disk][] = $validator;
    }

    /**
     * Create a tenant-scoped filesystem.
     *
     * A scoped disk configured over a tenant disk arrives here with its
     * prefix, which is kept beneath the tenant's root.
     *
     * @param array<string, mixed> $configuration
     */
    public function create(array $configuration, ?string $name = null): Filesystem
    {
        [$baseName, $baseConfiguration, $resolver] = $this
            ->resolveConfiguration($configuration);
        $options = self::backingDiskOptions($configuration);

        if ($options !== []) {
            throw MisconfigurationException::because(
                'the tenant filesystem driver does not apply [' . implode(', ', $options) . "]. Configure them on the backing disk [{$baseName}], or on a scoped disk beneath the tenant disk.",
            );
        }

        $base = $this->filesystems->disk($baseName);
        $prefix = $this->prefixResolver(
            $baseName,
            (new WhitespacePathNormalizer)->normalizePath((string) ($configuration['prefix'] ?? '')),
        );

        $disk = $resolver === null
            ? $base
            : fn (): Filesystem => $this->resolveDisk(
                $resolver,
                $this->tenancy->tenantOrFail(),
                $baseConfiguration,
                $name,
            );

        return $this->createScopedProxy($base, $disk, $prefix);
    }

    /**
     * Capture pooled disks from a tenant's pre-change configuration.
     *
     * Custom disk configurations are resolved eagerly so callers can
     * invalidate the old pools after a committed settings change.
     *
     * @return list<InvalidatesPool>
     */
    public function capturePooledDisks(Tenant $tenant, ?Tenant $proposed = null): array
    {
        $pooled = [];

        foreach ($this->tenantDiskConfigurations() as $name => $configuration) {
            [, $baseConfiguration, $resolver] = $this
                ->resolveConfiguration($configuration);

            if ($resolver === null) {
                continue;
            }

            $disk = $this->resolveDisk(
                $resolver,
                $tenant,
                $baseConfiguration,
                $name,
                $proposed,
            );

            if ($disk instanceof InvalidatesPool) {
                $pooled[] = $disk;
            }
        }

        return $pooled;
    }

    /**
     * Invalidate previously captured filesystem pools.
     *
     * @param iterable<InvalidatesPool> $disks
     */
    public function invalidatePooledDisks(iterable $disks): void
    {
        foreach ($disks as $disk) {
            $disk->invalidatePool();
        }
    }

    /**
     * Check the entire UUID root, including siblings outside a configured child prefix.
     *
     * @return list<string>
     */
    public function claimImportRoots(Model&Tenant $tenant): array
    {
        $disks = $this->tenantDiskConfigurations();
        $this->visitRoots($tenant, $disks, deleting: false);

        return array_keys($disks);
    }

    /**
     * Require the same tenant disks before resuming writes.
     *
     * @param list<string> $roots
     */
    public function ensureImportRootsMatch(array $roots): void
    {
        $names = array_keys($this->tenantDiskConfigurations());
        $changed = array_diff($names, $roots) ?: array_diff($roots, $names);
        if ($changed !== []) {
            throw TenantImportException::destinationConflict(reset($changed));
        }
    }

    /**
     * Delete all tenant roots on purge, or just the claimed roots on import discard.
     */
    public function deleteTenantRoot(Model&Tenant $tenant): void
    {
        $disks = $this->tenantDiskConfigurations();
        if ($tenant instanceof TenantModel && $tenant->isDiscardingImportShell()) {
            $roots = $tenant->import_finalization['roots'] ?? [];
            foreach ($roots as $name) {
                if (! isset($disks[$name])) {
                    throw TenantImportException::destinationConflict($name);
                }
            }
            $disks = array_intersect_key($disks, array_flip($roots));
        }

        $this->visitRoots($tenant, $disks, deleting: true);
    }

    /**
     * Resolve each root the same way for import admission and deletion.
     *
     * @param array<string, array<string, mixed>> $disks
     */
    private function visitRoots(Model&Tenant $tenant, array $disks, bool $deleting): void
    {
        ConnectionResolver::releaseIdleConnections();
        $this->tenancy->forTenant(
            $tenant,
            function () use ($tenant, $disks, $deleting): void {
                foreach ($disks as $name => $configuration) {
                    [
                        $baseName,
                        $baseConfiguration,
                        $resolver,
                    ] = $this->resolveConfiguration($configuration);
                    $base = $this->filesystems->disk($baseName);
                    $disk = $resolver === null
                        ? $base
                        : $this->resolveDisk(
                            $resolver,
                            $tenant,
                            $baseConfiguration,
                            $name,
                        );
                    $prefix = $this->prefixResolver($baseName);
                    $scoped = $this->createScopedProxy(
                        $base,
                        $disk,
                        $prefix,
                    );

                    if (! $deleting) {
                        if (! $disk instanceof FlysystemFilesystem || ! $disk->supportsFlysystem()) {
                            throw MisconfigurationException::because("tenant disk [{$name}] requires a Flysystem backing disk to check the import destination.");
                        }

                        // A read-through disk lists only its primary but deletes both sides.
                        $root = $prefix();
                        if ($disk->withDriver(static fn (FilesystemOperator $driver): bool => $driver->has($root))) {
                            throw TenantImportException::destinationConflict($name);
                        }
                    } elseif (! $scoped->deleteDirectory('')) {
                        throw new RuntimeException(
                            "Unable to delete the root of tenant disk [{$name}]. Retry the purge after repairing the disk.",
                        );
                    }

                    if ($resolver !== null && $disk instanceof InvalidatesPool) {
                        $this->invalidatePooledDisks([$disk]);
                    }
                }
            },
        );
    }

    /**
     * Resolve and validate one tenant disk configuration.
     *
     * @param array<string, mixed> $configuration
     * @return array{string, array<string, mixed>, ?TenantDiskConfigResolver}
     */
    protected function resolveConfiguration(
        array $configuration,
    ): array {
        // Storage::build() bypasses configured-disk boot validation.
        $baseName = $configuration['disk'] ?? null;

        if (! is_string($baseName) || $baseName === '') {
            throw MisconfigurationException::because(
                'the tenant filesystem driver must name a configured base disk.',
            );
        }

        $baseConfiguration = $this->config->nullableArray("filesystems.disks.{$baseName}", null);

        if ($baseConfiguration === null) {
            throw MisconfigurationException::because(
                "the tenant filesystem base disk [{$baseName}] is not configured.",
            );
        }

        if (($baseConfiguration['driver'] ?? null) === 'tenant') {
            throw MisconfigurationException::because(
                "the tenant filesystem base disk [{$baseName}] cannot use the [tenant] driver. Name an independently constructible disk.",
            );
        }

        $resolverClass = $configuration['config'] ?? null;

        if ($resolverClass === null) {
            return [$baseName, $baseConfiguration, null];
        }

        if (
            ! is_string($resolverClass)
            || $resolverClass === ''
            || ! is_a($resolverClass, TenantDiskConfigResolver::class, true)
        ) {
            throw MisconfigurationException::because(
                'tenant filesystem config must name an implementation of ['
                . TenantDiskConfigResolver::class
                . '].',
            );
        }

        $resolver = $this->container->make($resolverClass);

        if (! $resolver instanceof TenantDiskConfigResolver) {
            throw MisconfigurationException::because(
                "tenant filesystem config [{$resolverClass}] did not resolve to ["
                . TenantDiskConfigResolver::class
                . '].',
            );
        }

        return [$baseName, $baseConfiguration, $resolver];
    }

    /**
     * Resolve one tenant-specific disk, after the disk's validators accept its configuration.
     *
     * @param array<string, mixed> $baseConfiguration
     */
    protected function resolveDisk(
        TenantDiskConfigResolver $resolver,
        Tenant $tenant,
        array $baseConfiguration,
        ?string $name,
        ?Tenant $proposed = null,
    ): Filesystem {
        $configuration = $resolver->resolve(
            $tenant,
            $baseConfiguration,
        );

        if (($configuration['driver'] ?? null) === 'tenant') {
            throw MisconfigurationException::because(
                'a tenant disk config resolver must return a final non-tenant disk configuration.',
            );
        }

        if ($name !== null) {
            foreach ($this->resolutionValidators[$name] ?? [] as $validator) {
                $validator($configuration, $tenant);
            }
        }

        if ($proposed !== null && $name !== null && $configuration !== $resolver->resolve($proposed, $baseConfiguration)) {
            throw TenantImportException::destinationConflict($name);
        }

        return $this->filesystems->build($configuration);
    }

    /**
     * Return every configured tenant disk.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function tenantDiskConfigurations(): array
    {
        $tenantDisks = [];

        foreach (
            $this->config->array('filesystems.disks') as $name => $configuration
        ) {
            if (
                ! is_string($name)
                || ! is_array($configuration)
                || ($configuration['driver'] ?? null) !== 'tenant'
            ) {
                continue;
            }

            $tenantDisks[$name] = $configuration;
        }

        return $tenantDisks;
    }

    /**
     * Create a scoped proxy matching the base disk's capability.
     *
     * @param Filesystem $base capability source for selecting the proxy type
     * @param (Closure(): Filesystem)|Filesystem $disk
     * @param Closure(): string $prefix
     */
    protected function createScopedProxy(
        Filesystem $base,
        Filesystem|Closure $disk,
        Closure $prefix,
    ): Filesystem {
        if (! $base instanceof Cloud) {
            return new ScopedFilesystemProxy($disk, $prefix);
        }

        if (! $disk instanceof Cloud && ! $disk instanceof Closure) {
            throw new TypeError(
                'Tenant disk resolver returned [' . get_debug_type($disk)
                . '] beneath a Cloud-capable base. Return a disk implementing ['
                . Cloud::class
                . '] or configure a non-Cloud base disk.',
            );
        }

        // @phpstan-ignore argument.type (the tenant's disk resolver runs later, for each tenant)
        return new ScopedCloudFilesystemProxy($disk, $prefix);
    }

    /**
     * Create a fail-closed tenant path-prefix resolver, with a normalized child prefix beneath the tenant's root.
     *
     * @return Closure(): string
     */
    protected function prefixResolver(string $baseDisk, string $child = ''): Closure
    {
        return fn (): string => ($this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forDisk($baseDisk))
            . ($child === '' ? '' : '/' . $child);
    }
}
