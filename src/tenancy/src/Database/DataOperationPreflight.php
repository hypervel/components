<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Tenancy\Contracts\CleansDiscardedImports;
use Hypervel\Tenancy\Contracts\ResumableTenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use InvalidArgumentException;

use function array_any;
use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function min;
use function trim;

class DataOperationPreflight
{
    public const int SAFETY_MARGIN_SECONDS = 60;

    /**
     * Create the data-operation preflight service.
     */
    public function __construct(
        protected Repository $config,
        protected Container $container,
        protected DatabaseManager $database,
        protected FilesystemFactory $filesystems,
        protected TenantTableGraph $graph,
        protected SurfaceMatcher $surfaces,
    ) {
    }

    /**
     * Validate ownership schema, live domains, and queue requirements.
     *
     * @return list<TenantTableNode>
     */
    public function validate(): array
    {
        $tables = $this->validateSchema(forArchive: false);
        $this->validateQueue();

        return $tables;
    }

    /**
     * Validate archive schema, live domains, and queue requirements for tenant export.
     *
     * @return list<TenantTableNode>
     */
    public function validateForExport(): array
    {
        $tables = $this->validateSchema(forArchive: true);
        $this->validateQueue();

        return $tables;
    }

    /**
     * Validate ownership or archive schema and live domains without checking the queue.
     *
     * @return list<TenantTableNode>
     */
    public function validateSchema(bool $forArchive = false): array
    {
        $tables = $forArchive ? $this->graph->archiveTables() : $this->graph->tables();
        $this->validatePathBindingColumns();
        $this->validateTenantDomainRows();

        return $tables;
    }

    /**
     * Validate archive schema and queue requirements for tenant import.
     *
     * @return list<TenantTableNode>
     */
    public function validateForImport(): array
    {
        $tables = $this->graph->archiveTables();
        $this->validatePathBindingColumns();
        $this->validateQueue();

        return $tables;
    }

    /**
     * Resolve independent datasets in a stable order across deliveries.
     *
     * @internal
     * @return array<array-key, TenantArchiveParticipant>
     */
    public function archiveParticipants(): array
    {
        $participants = [];
        foreach ($this->container->tagged(TenantArchiveParticipant::TAG) as $participant) {
            if (! $participant instanceof TenantArchiveParticipant) {
                throw MisconfigurationException::because('Every tenant archive participant must implement [' . TenantArchiveParticipant::class . '].');
            }

            $key = $participant->key();
            if (trim($key) === '' || $participant->version() < 1) {
                throw MisconfigurationException::because('Tenant archive participants need a nonempty key and a positive version.');
            }
            if (isset($participants[$key])) {
                throw MisconfigurationException::because("Tenant archive participant [{$key}] may only be registered once.");
            }

            $participants[$key] = $participant;
        }
        ksort($participants, SORT_STRING);

        return $participants;
    }

    /**
     * Pin the ordered source declarations without serializing the services.
     *
     * @internal
     * @param array<array-key, TenantArchiveParticipant> $participants
     * @return list<array{key: string, version: int}>
     */
    public static function participantVersions(array $participants): array
    {
        $versions = [];
        foreach ($participants as $key => $participant) {
            $versions[] = ['key' => (string) $key, 'version' => $participant->version()];
        }

        return $versions;
    }

    /**
     * Resolve all required setup steps before running any of them.
     *
     * @internal
     * @return list<TenantImportFinalizer>
     */
    public function importFinalizers(): array
    {
        $finalizers = [];
        foreach ($this->container->tagged(TenantImportFinalizer::TAG) as $finalizer) {
            if (! $finalizer instanceof TenantImportFinalizer) {
                throw MisconfigurationException::because(
                    'Every service tagged as a tenant import finalizer must implement [' . TenantImportFinalizer::class . '].',
                );
            }

            $finalizers[] = $finalizer;
        }

        return $finalizers;
    }

    /**
     * Validate ownership schema and queue requirements without interpreting live domains.
     *
     * @return list<TenantTableNode>
     */
    public function validateSchemaAndQueue(): array
    {
        $tables = $this->graph->tables();
        $this->validatePathBindingColumns();
        $this->validateQueue();

        return $tables;
    }

    /**
     * Validate schema, queue, and external-state requirements for tenant purge.
     *
     * @return list<TenantTableNode>
     */
    public function validateForPurge(): array
    {
        $nodes = $this->validateSchemaAndQueue();
        $this->validateExternalStateCleaners();

        return $nodes;
    }

    /**
     * Validate and return the cleaners responsible for this operation.
     *
     * @return list<TenantExternalStateCleaner>
     */
    public function validateExternalStateCleaners(bool $discardingImport = false): array
    {
        $cleaners = $this->externalStateCleaners($discardingImport);
        foreach ($cleaners as $cleaner) {
            $cleaner->validate();
        }

        return $cleaners;
    }

    /**
     * Resolve the registered cleaners eligible for purge or import discard.
     *
     * @return list<TenantExternalStateCleaner>
     */
    public function externalStateCleaners(bool $discardingImport = false): array
    {
        $cleaners = [];
        $resumableClasses = [];

        foreach ($this->container->tagged(TenantExternalStateCleaner::TAG) as $cleaner) {
            if (! $cleaner instanceof TenantExternalStateCleaner) {
                throw MisconfigurationException::because(
                    'Every service tagged as a tenant external-state cleaner must implement [' . TenantExternalStateCleaner::class . '].',
                );
            }

            if ($discardingImport && ! $cleaner instanceof CleansDiscardedImports) {
                continue;
            }

            if ($cleaner instanceof ResumableTenantExternalStateCleaner) {
                if (isset($resumableClasses[$cleaner::class])) {
                    throw MisconfigurationException::because(
                        'Resumable tenant external-state cleaner [' . $cleaner::class . '] may only be registered once.',
                    );
                }

                $resumableClasses[$cleaner::class] = true;
            }

            $cleaners[] = $cleaner;
        }

        return $cleaners;
    }

    /**
     * Return every registered tenant cache invalidator.
     *
     * @internal
     *
     * @return list<TenantCacheInvalidator>
     */
    public function cacheInvalidators(): array
    {
        $invalidators = [];

        foreach ($this->container->tagged(TenantCacheInvalidator::TAG) as $invalidator) {
            if (! $invalidator instanceof TenantCacheInvalidator) {
                throw MisconfigurationException::because(
                    'Every service tagged as a tenant cache invalidator must implement [' . TenantCacheInvalidator::class . '].',
                );
            }

            $invalidators[] = $invalidator;
        }

        return $invalidators;
    }

    /**
     * Check storage, replica tracking and the services required for archives.
     */
    public function validateExportStorage(): void
    {
        $name = $this->exportDiskName();

        $this->exportDisk($name);
        $this->exportCommitId();
        $this->archiveParticipants();
        $this->importFinalizers();
    }

    /**
     * Capture the minimum replica position for an export on a split connection.
     */
    public function exportCommitId(): ?string
    {
        if (! $this->config->boolean('tenancy.export.use_read_replica')) {
            return null;
        }

        $connection = $this->database->connection($this->tenantModel()->getConnectionName());
        $name = $connection->getName();

        $reader = $name === null ? null : $this->config->array('database.connections', [])[$name]['read'] ?? null;
        if ($reader !== null && ! is_array($reader)) {
            throw new InvalidArgumentException("The read settings for database connection [{$name}] must be an array.");
        }

        return $reader === null ? null : $connection->getLastCommitId();
    }

    /**
     * Return the configured export disk name.
     */
    public function exportDiskName(): string
    {
        $name = $this->config->nullableString('tenancy.export.disk');

        if ($name === null || trim($name) === '') {
            throw MisconfigurationException::because(
                'export.disk must name the Flysystem-backed disk used for tenant archives.',
            );
        }

        return $name;
    }

    /**
     * Return the named export disk, which must be Flysystem-backed so archive listings can stream.
     *
     * @throws MisconfigurationException when the disk is not Flysystem-backed
     */
    public function exportDisk(string $name): FlysystemFilesystem
    {
        $disk = $this->filesystems->disk($name);

        if (! $disk instanceof FlysystemFilesystem || ! $disk->supportsFlysystem()) {
            throw MisconfigurationException::because(
                "export.disk [{$name}] must be a Flysystem-backed disk so data operations can stream archive listings.",
            );
        }

        return $disk;
    }

    /**
     * Validate physical path-binding fields against the tenant schema.
     */
    protected function validatePathBindingColumns(): void
    {
        $tenant = $this->tenantModel();
        $table = $tenant->getTable();
        $schema = $this->database
            ->connection($tenant->getConnectionName())
            ->getSchemaBuilder();
        $columns = $schema->getColumnListing($table);
        $indexes = $schema->getIndexes($table);

        /** @var list<string> $fields */
        $fields = $this->config->array(
            'tenancy.resolvers.path.allowed_binding_fields',
        );

        foreach ($fields as $field) {
            if ($field === 'short_key') {
                continue;
            }

            if (! in_array($field, $columns, true)) {
                throw MisconfigurationException::because(
                    "path binding field [{$table}.{$field}] does not exist. Add the physical column with a single-column unique index or remove it from resolvers.path.allowed_binding_fields.",
                );
            }

            if (! array_any(
                $indexes,
                static fn (array $index): bool => $index['columns']
                    === [$field]
                    && ! $index['partial']
                    && ($index['unique'] || $index['primary']),
            )) {
                throw MisconfigurationException::because(
                    "path binding field [{$table}.{$field}] must have a non-partial single-column unique index. Add one or remove the field from resolvers.path.allowed_binding_fields.",
                );
            }
        }
    }

    /**
     * Validate live tenant-domain rows against current configuration.
     */
    protected function validateTenantDomainRows(): void
    {
        $domains = $this->connection()->table((new TenantDomain)->getTable())->requireWriter();

        /** @var list<string> $knownRoles */
        $knownRoles = array_values(array_filter(
            array_keys($this->config->array('tenancy.roles')),
            static fn (mixed $role): bool => is_string($role)
                && $role !== DomainRole::LANDLORD_NAME,
        ));
        $invalidRoleQuery = clone $domains;

        if ($knownRoles !== []) {
            $invalidRoleQuery->whereNotIn('type', $knownRoles);
        }

        $invalidRole = $invalidRoleQuery->value('type');

        if ($invalidRole !== null) {
            $message = $invalidRole === DomainRole::LANDLORD_NAME
                ? 'uses the reserved landlord role. Disable or remove the row; the landlord hostname belongs only in tenancy.surfaces.landlord'
                : "uses unknown role [{$invalidRole}]. Restore that tenancy.roles entry, change the row through TenantDomainManager, or remove it";

            throw MisconfigurationException::because(
                "a tenant domain {$message} before running a data operation.",
            );
        }

        $partial = (clone $domains)
            ->where(function (QueryBuilder $query): void {
                $query->whereNull('platform_domain_key')
                    ->where(function (QueryBuilder $query): void {
                        $query->whereNotNull('subdomain')
                            ->orWhereNotNull('base_domain');
                    });
            })
            ->orWhere(function (QueryBuilder $query): void {
                $query->whereNotNull('platform_domain_key')
                    ->where(function (QueryBuilder $query): void {
                        $query->whereNull('subdomain')
                            ->orWhereNull('base_domain');
                    });
            })
            ->value('id');

        if ($partial !== null) {
            throw MisconfigurationException::because(
                "tenant domain [{$partial}] has a partial platform composition. Platform rows must set platform_domain_key, subdomain, and base_domain together; custom rows must leave all three null.",
            );
        }

        /** @var list<string> $knownKeys */
        $knownKeys = array_keys(
            $this->config->array('tenancy.domains.platform_domains'),
        );
        $unknownQuery = (clone $domains)
            ->whereNotNull('platform_domain_key');

        if ($knownKeys !== []) {
            $unknownQuery->whereNotIn('platform_domain_key', $knownKeys);
        }

        $unknown = $unknownQuery->value('platform_domain_key');

        if ($unknown !== null) {
            throw MisconfigurationException::because(
                "tenant domains use unknown platform key [{$unknown}]. Restore its tenancy.domains.platform_domains entry or remove those platform rows before running a data operation.",
            );
        }

        foreach ($this->config->array(
            'tenancy.domains.platform_domains',
        ) as $key => $platform) {
            if (! is_string($key) || ! is_array($platform)) {
                continue;
            }

            $role = $platform['role'] ?? null;

            if (! is_string($role)) {
                continue;
            }

            $mismatchedRole = (clone $domains)
                ->where('platform_domain_key', $key)
                ->where('type', '!=', $role)
                ->value('type');

            if ($mismatchedRole !== null) {
                throw MisconfigurationException::because(
                    "tenant domains using platform key [{$key}] have role [{$mismatchedRole}] but current config requires [{$role}]. Restore the previous role, reconfigure the platform entry, or remove the mismatched rows before running a data operation.",
                );
            }
        }

        $landlordRegistrableDomain = $this->surfaces
            ->landlordRegistrableDomain();

        if ($landlordRegistrableDomain === null) {
            return;
        }

        $collision = (clone $domains)
            ->where(
                'registrable_domain',
                $landlordRegistrableDomain,
            )
            ->value('id');

        if ($collision !== null) {
            throw MisconfigurationException::because(
                "tenant domain [{$collision}] overlaps landlord registrable domain [{$landlordRegistrableDomain}]. Disable or remove the tenant-domain row, or move the landlord surface to a separate registrable domain before running a data operation.",
            );
        }
    }

    /**
     * Validate the durable data-operation queue and timing contract.
     */
    public function validateQueue(): void
    {
        $name = $this->config->string('tenancy.data_operations.connection');

        if (trim($name) === '') {
            throw MisconfigurationException::because(
                'data_operations.connection must name a configured durable asynchronous queue connection.',
            );
        }

        $connection = $this->config->nullableArray("queue.connections.{$name}", null);

        if ($connection === null) {
            throw MisconfigurationException::because(
                "data_operations.connection [{$name}] is not configured in queue.connections.",
            );
        }

        $driver = $connection['driver'] ?? null;

        if (
            ! is_string($driver)
            || ! in_array($driver, [
                'redis',
                'database',
                'beanstalkd',
                'sqs',
            ], true)
        ) {
            $driver = is_string($driver) ? $driver : 'missing';

            throw MisconfigurationException::because(
                "data_operations.connection [{$name}] uses [{$driver}] but must use a durable asynchronous driver: [redis], [database], [beanstalkd], or [sqs].",
            );
        }

        $queue = $this->config->string('tenancy.data_operations.queue');

        if (trim($queue) === '') {
            throw MisconfigurationException::because(
                'data_operations.queue must be a non-empty administrative queue name.',
            );
        }

        $visibility = $driver === 'sqs'
            ? $this->config->nullableInteger('tenancy.data_operations.sqs_visibility_timeout')
            : ($connection['retry_after'] ?? null);

        if (! is_int($visibility) || $visibility <= 0) {
            $setting = $driver === 'sqs'
                ? 'data_operations.sqs_visibility_timeout'
                : "queue.connections.{$name}.retry_after";

            throw MisconfigurationException::because(
                "[{$setting}] must be a positive integer matching the queue's visibility timeout.",
            );
        }

        $this->validateQueueTiming($visibility);
    }

    /**
     * Validate queue visibility, timeout, backoff, and lock ordering.
     */
    protected function validateQueueTiming(int $visibility): void
    {
        $timeout = $this->config->integer(
            'tenancy.data_operations.timeout',
        );
        $overlap = $this->config->integer(
            'tenancy.data_operations.overlap_expire_after',
        );
        $tries = $this->config->integer(
            'tenancy.data_operations.tries',
        );
        /** @var non-empty-list<int> $backoff */
        $backoff = $this->config->array(
            'tenancy.data_operations.backoff',
        );
        $maximumBackoff = max($backoff);

        if ($timeout + self::SAFETY_MARGIN_SECONDS >= $visibility) {
            throw MisconfigurationException::because(
                'the queue visibility timeout must exceed data_operations.timeout plus the '
                . self::SAFETY_MARGIN_SECONDS
                . "-second safety margin; received visibility [{$visibility}] and timeout [{$timeout}].",
            );
        }

        if ($visibility >= $overlap) {
            throw MisconfigurationException::because(
                "data_operations.overlap_expire_after [{$overlap}] must exceed the queue visibility timeout [{$visibility}].",
            );
        }

        if (
            $timeout
            + $maximumBackoff
            + self::SAFETY_MARGIN_SECONDS
            >= $overlap
        ) {
            throw MisconfigurationException::because(
                "data_operations.overlap_expire_after [{$overlap}] must exceed timeout [{$timeout}] plus maximum backoff [{$maximumBackoff}] plus the "
                . self::SAFETY_MARGIN_SECONDS
                . '-second safety margin.',
            );
        }

        if (! $this->retryScheduleCoversDeliveryMutex(
            $tries,
            $backoff,
            $timeout,
        )) {
            throw MisconfigurationException::because(
                "data_operations.tries [{$tries}] and its backoff schedule must keep a retry available through timeout [{$timeout}] plus the "
                . self::SAFETY_MARGIN_SECONDS
                . '-second delivery-lock safety margin. Increase data_operations.tries or its backoff delays.',
            );
        }
    }

    /**
     * Determine whether retries remain available when a delivery lock expires.
     *
     * @param list<int> $backoff
     */
    protected function retryScheduleCoversDeliveryMutex(
        int $tries,
        array $backoff,
        int $timeout,
    ): bool {
        $remaining = $timeout + self::SAFETY_MARGIN_SECONDS;

        for ($attempt = 1; $attempt < $tries; ++$attempt) {
            $delay = $backoff[min(
                $attempt - 1,
                count($backoff) - 1,
            )];

            if ($delay >= $remaining) {
                return true;
            }

            $remaining -= $delay;
        }

        return false;
    }

    /**
     * Return the tenant database connection.
     */
    protected function connection(): ConnectionInterface
    {
        return $this->database->connection(
            $this->tenantModel()->getConnectionName(),
        );
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        /** @var class-string<Tenant> $class */
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }
}
