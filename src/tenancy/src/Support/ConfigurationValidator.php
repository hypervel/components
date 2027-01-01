<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Cron\CronExpression;
use Hypervel\Auth\AuthConfig;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Redis\RedisConfig;
use Hypervel\Support\ConfigurationUrlParser;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Resolution\DenyAllTenantHeaderTrust;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\TenantResolverRegistry;
use InvalidArgumentException;
use ReflectionClass;
use UnitEnum;

use function array_any;
use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function class_exists;
use function count;
use function filter_var;
use function gettype;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function intdiv;
use function is_a;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ltrim;
use function parse_url;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

class ConfigurationValidator
{
    /**
     * Create the tenancy configuration validator.
     */
    public function __construct(
        protected Repository $config,
        protected Container $container,
        protected CacheFactory $cache,
        protected DomainNormalizer $domains,
        protected DomainRoleRegistry $roles,
        protected TenantResolverRegistry $resolvers,
        protected RedisConfig $redis,
        protected UrlGenerator $urls,
    ) {
    }

    /**
     * Validate configuration that is safe to inspect when the application boots.
     */
    public function validate(): void
    {
        $this->validateTenantModel();
        $usesStockGrantsTable = $this->validateAccessGrantModel();
        $roles = $this->validateRoles();
        $this->validatePathResolver();
        $this->validatePlatformDomains($roles);
        $this->validateSurfaces($roles);
        $this->validateDnsResolver();
        $this->validateCors($roles);
        $this->validateDurations();
        $sessionMode = $this->validateSessions($roles);
        $this->validateAccessDenialStatus();
        $this->validateAuthenticatableShapes($roles, $sessionMode, $usesStockGrantsTable);
        $this->validatePasswordBrokers();
        $this->validateHeaderTrust($roles);
        $this->validateResolutionCacheStore();
        $this->validateTenantCacheStores();
        $this->validateTenantDisks();
        $this->validateRedisPurgeConnections();
        $this->validateDataOperationLockStore();
        $this->validateFailoverQueueConnections();
        $this->validateRls();
        $this->validateSchedules();
    }

    /**
     * Validate the configured tenant model.
     */
    protected function validateTenantModel(): void
    {
        $modelClass = $this->config->string('tenancy.tenant_model');

        if (! is_a($modelClass, Tenant::class, true)) {
            throw MisconfigurationException::because(
                "tenant_model [{$modelClass}] must extend [" . Tenant::class . '] so lifecycle, landlord, slug, and cache behavior remain intact.',
            );
        }

        $defaultConnection = $this->config->string('database.default');
        $tenant = new $modelClass;
        $modelConnection = $tenant->getConnectionName()
            ?? $defaultConnection;

        if ($modelConnection !== $defaultConnection) {
            throw MisconfigurationException::because(
                "tenant_model [{$modelClass}] effective connection [{$modelConnection}] must match database.default [{$defaultConnection}]. Keep the tenant root and every tenant-owned table on the application default connection.",
            );
        }
    }

    /**
     * Validate the configured access-grants model and report whether it uses the stock table.
     */
    protected function validateAccessGrantModel(): bool
    {
        $grantModelClass = $this->config->string('tenancy.access_grants.model');

        if (
            ! is_a($grantModelClass, TenantAccessGrant::class, true)
            || ! (new ReflectionClass($grantModelClass))->isInstantiable()
        ) {
            throw MisconfigurationException::because(
                "access_grants.model [{$grantModelClass}] must be an instantiable subclass of [" . TenantAccessGrant::class . '].',
            );
        }

        return (new $grantModelClass)->getTable() === 'tenant_access_grants';
    }

    /**
     * Validate domain roles.
     *
     * @return array<string, DomainRole>
     */
    protected function validateRoles(): array
    {
        $scheme = match ($this->urls->formatScheme()) {
            'http://' => 'http',
            'https://' => 'https',
            default => throw MisconfigurationException::because(
                'the application URL scheme must be [http] or [https]. Set APP_URL to an HTTP(S) origin or enable FORCE_HTTPS.',
            ),
        };

        $roles = $this->roles->all();

        foreach ($roles as $name => $role) {
            if (AuthConfig::guard($this->config, $role->guard) === null) {
                throw MisconfigurationException::because(
                    "role [{$name}] names missing auth guard [{$role->guard}].",
                );
            }

            if (! $this->resolvers->has($role->resolver)) {
                throw MisconfigurationException::because(
                    "role [{$name}] names unknown resolver [{$role->resolver}].",
                );
            }

            if ($role->isLandlord() && $role->resolver !== 'domain') {
                throw MisconfigurationException::because(
                    "role [{$name}] resolves from its configured landlord surface and must use the [domain] resolver.",
                );
            }

            if (! in_array($role->session, [
                null,
                'platform',
                'isolated',
            ], true)) {
                throw MisconfigurationException::because(
                    "role [{$name}] session must be [platform], [isolated], or null.",
                );
            }

            if (
                $role->onUnresolved !== 'abort'
                && ! str_starts_with($role->onUnresolved, 'redirect:')
                && ! $this->isInstantiableOrBoundImplementation(
                    $role->onUnresolved,
                    UnresolvedTenantHandler::class,
                )
            ) {
                throw MisconfigurationException::because(
                    "role [{$name}] on_unresolved must be [abort], a non-empty [redirect:<url>], or an implementation of ["
                    . UnresolvedTenantHandler::class
                    . "] that is instantiable or bound in a provider's register() method.",
                );
            }

            if (
                str_starts_with($role->onUnresolved, 'redirect:')
                && trim(substr($role->onUnresolved, 9)) === ''
            ) {
                throw MisconfigurationException::because(
                    "role [{$name}] has an empty on_unresolved redirect.",
                );
            }

            if (
                $role->port !== null
                && (
                    $role->port < 1
                    || $role->port > 65535
                    || ($scheme === 'https' && $role->port === 443)
                    || ($scheme === 'http' && $role->port === 80)
                )
            ) {
                throw MisconfigurationException::because(
                    "role [{$name}] port must be a valid non-default port for [{$scheme}]. Omit the port for the scheme default.",
                );
            }
        }

        if ($roles === []) {
            throw MisconfigurationException::because(
                'at least one domain role must be configured.',
            );
        }

        $originRole = $this->config->nullableString('tenancy.urls.origin_role');

        if ($originRole !== null && ! isset($roles[$originRole])) {
            throw MisconfigurationException::because(
                'urls.origin_role must be null or name a configured role.',
            );
        }

        return $roles;
    }

    /**
     * Validate path resolver configuration that does not require schema access.
     */
    protected function validatePathResolver(): void
    {
        $parameter = $this->config->string('tenancy.resolvers.path.parameter');
        $bindingField = $this->config->string('tenancy.resolvers.path.binding_field');
        $allowedFields = $this->config->array(
            'tenancy.resolvers.path.allowed_binding_fields',
        );

        if (trim($parameter) === '') {
            throw MisconfigurationException::because(
                'resolvers.path.parameter must be a non-empty string.',
            );
        }

        if (trim($bindingField) === '') {
            throw MisconfigurationException::because(
                'resolvers.path.binding_field must be a non-empty string.',
            );
        }

        if (
            $allowedFields === []
            || ! array_is_list($allowedFields)
            || array_any(
                $allowedFields,
                fn (mixed $field): bool => ! is_string($field)
                    || trim($field) === '',
            )
            || count(array_unique($allowedFields)) !== count(
                $allowedFields,
            )
        ) {
            throw MisconfigurationException::because(
                'resolvers.path.allowed_binding_fields must be a non-empty list of unique, non-empty field names.',
            );
        }

        if (! in_array($bindingField, $allowedFields, true)) {
            throw MisconfigurationException::because(
                "resolvers.path.binding_field [{$bindingField}] must be listed in resolvers.path.allowed_binding_fields.",
            );
        }
    }

    /**
     * Validate fixed application surfaces.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validateSurfaces(array $roles): void
    {
        $seen = [];
        $landlordHosts = $this->config->array(
            'tenancy.surfaces.landlord',
        );

        if (count($landlordHosts) > 1) {
            throw MisconfigurationException::because(
                'surfaces.landlord may contain at most one hostname. Use an edge redirect when changing the landlord hostname.',
            );
        }

        foreach ($this->config->array('tenancy.surfaces') as $role => $hosts) {
            if (
                ! is_string($role)
                || ! isset($roles[$role])
                || ! is_array($hosts)
            ) {
                throw MisconfigurationException::because(
                    'surfaces must map configured role names to hostname lists.',
                );
            }

            foreach ($hosts as $host) {
                if (! is_string($host) || $host === '') {
                    throw MisconfigurationException::because(
                        "surface [{$role}] contains an invalid hostname.",
                    );
                }

                $normalized = $this->normalizeSurfaceHost($host, $role);

                if (isset($seen[$normalized])) {
                    throw MisconfigurationException::because(
                        "surface hostname [{$normalized}] is assigned to both [{$seen[$normalized]}] and [{$role}].",
                    );
                }

                $seen[$normalized] = $role;
            }
        }

        $landlordRegistrableDomain = null;

        foreach ($landlordHosts as $host) {
            if (! is_string($host)) {
                continue;
            }

            try {
                $landlordRegistrableDomain = $this->domains
                    ->normalize($host)
                    ->registrableDomain;
            } catch (InvalidDomainException $exception) {
                throw MisconfigurationException::because(
                    "landlord surface [{$host}] must be a registrable domain: {$exception->getMessage()}",
                );
            }
        }

        if ($landlordRegistrableDomain === null) {
            return;
        }

        $comparedHosts = [];

        foreach ($this->config->array('tenancy.surfaces') as $role => $hosts) {
            if ($role === DomainRole::LANDLORD_NAME || ! is_array($hosts)) {
                continue;
            }

            $comparedHosts = [...$comparedHosts, ...$hosts];
        }

        $cookieDomain = $this->config->nullableString('tenancy.session.platform_cookie_domain');

        if ($cookieDomain !== null && $cookieDomain !== '') {
            $comparedHosts[] = ltrim($cookieDomain, '.');
        }

        foreach (
            $this->config->array('tenancy.domains.platform_domains') as $attributes
        ) {
            if (is_array($attributes) && isset($attributes['base_domain'])) {
                $comparedHosts[] = $attributes['base_domain'];
            }
        }

        foreach ($comparedHosts as $host) {
            if (! is_string($host) || $host === '') {
                continue;
            }

            $registrableDomain = $this->registrableDomainIfAvailable($host);

            if (
                $registrableDomain !== null
                && $registrableDomain === $landlordRegistrableDomain
            ) {
                throw MisconfigurationException::because(
                    "landlord registrable domain [{$registrableDomain}] overlaps a tenant, central, or shared-session surface. Use a separate registrable domain for the landlord.",
                );
            }
        }
    }

    /**
     * Validate configured platform-domain surfaces.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validatePlatformDomains(array $roles): void
    {
        $bases = [];
        $primaryRoles = [];

        foreach (
            $this->config->array('tenancy.domains.platform_domains') as $key => $attributes
        ) {
            if (
                ! is_string($key)
                || $key === ''
                || ! is_array($attributes)
            ) {
                throw MisconfigurationException::because(
                    'domains.platform_domains must map non-empty stable keys to option arrays.',
                );
            }

            $baseDomain = $attributes['base_domain'] ?? null;
            $role = $attributes['role'] ?? null;
            $primary = $attributes['primary'] ?? null;

            if (! is_string($baseDomain) || $baseDomain === '') {
                throw MisconfigurationException::because(
                    "platform domain [{$key}] must define a non-empty base_domain.",
                );
            }

            try {
                $normalizedBase = $this->domains
                    ->normalize($baseDomain)
                    ->hostname;
            } catch (InvalidDomainException $exception) {
                throw MisconfigurationException::because(
                    "platform domain [{$key}] has an invalid base_domain: {$exception->getMessage()}",
                );
            }

            if (! is_string($role) || ! isset($roles[$role])) {
                throw MisconfigurationException::because(
                    "platform domain [{$key}] must name a configured role.",
                );
            }

            if ($role === DomainRole::LANDLORD_NAME) {
                throw MisconfigurationException::because(
                    "platform domain [{$key}] cannot use the landlord role. Configure the landlord hostname through tenancy.surfaces.landlord.",
                );
            }

            if (! is_bool($primary)) {
                throw MisconfigurationException::because(
                    "platform domain [{$key}] primary must be a boolean.",
                );
            }

            if (isset($bases[$normalizedBase])) {
                throw MisconfigurationException::because(
                    "platform domains [{$bases[$normalizedBase]}] and [{$key}] use the same normalized base [{$normalizedBase}].",
                );
            }

            if ($primary && isset($primaryRoles[$role])) {
                throw MisconfigurationException::because(
                    "platform domains [{$primaryRoles[$role]}] and [{$key}] are both primary for role [{$role}].",
                );
            }

            $bases[$normalizedBase] = $key;

            if ($primary) {
                $primaryRoles[$role] = $key;
            }
        }
    }

    /**
     * Validate tenant and landlord CORS configuration.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validateCors(array $roles): void
    {
        $seen = [];

        foreach (
            $this->config->array('tenancy.cors.allowed_role_pairs') as $pair
        ) {
            if (
                ! is_array($pair)
                || count($pair) !== 2
                || ! array_key_exists('origin', $pair)
                || ! array_key_exists('target', $pair)
                || ! is_string($pair['origin'])
                || ! is_string($pair['target'])
                || ! isset($roles[$pair['origin']], $roles[$pair['target']])
                || $roles[$pair['origin']]->isLandlord()
                || $roles[$pair['target']]->isLandlord()
            ) {
                throw MisconfigurationException::because(
                    'cors.allowed_role_pairs entries must contain only [origin] and [target] naming configured non-landlord roles.',
                );
            }

            $key = "{$pair['origin']}\0{$pair['target']}";

            if (isset($seen[$key])) {
                throw MisconfigurationException::because(
                    "cors role pair [{$pair['origin']} -> {$pair['target']}] is duplicated.",
                );
            }

            $seen[$key] = true;
        }

        $origins = [];

        foreach (
            $this->config->array('tenancy.cors.landlord_origins') as $origin
        ) {
            if (
                ! is_string($origin)
                || $this->canonicalOrigin($origin) !== $origin
            ) {
                throw MisconfigurationException::because(
                    'cors.landlord_origins must contain canonical HTTP(S) origins without paths, query strings, fragments, user information, or explicit default ports.',
                );
            }

            if (isset($origins[$origin])) {
                throw MisconfigurationException::because(
                    "landlord CORS origin [{$origin}] is duplicated.",
                );
            }

            $origins[$origin] = true;
        }
    }

    /**
     * Validate package durations.
     */
    protected function validateDurations(): void
    {
        $positiveIntegers = [
            'tenancy.cache.ttl',
            'tenancy.cache.negative_ttl',
            'tenancy.handoff.ttl_seconds',
            'tenancy.impersonation.ttl_seconds',
            'tenancy.impersonation.retention_days',
            'tenancy.domains.reverify_after_hours',
            'tenancy.domains.disable_after_failures',
            'tenancy.purge.grace_days',
            'tenancy.data_operations.chunk_size',
            'tenancy.data_operations.chunk_bytes',
            'tenancy.data_operations.file_concurrency',
            'tenancy.data_operations.chunks_per_delivery',
            'tenancy.data_operations.tries',
            'tenancy.data_operations.timeout',
            'tenancy.data_operations.overlap_expire_after',
        ];

        foreach ($positiveIntegers as $key) {
            $value = $this->config->integer($key);

            if ($value <= 0) {
                throw MisconfigurationException::because(
                    "[{$key}] must be a positive integer.",
                );
            }
        }

        if ($this->config->integer('tenancy.data_operations.chunk_bytes') > intdiv(
            PHP_INT_MAX,
            $this->config->integer('tenancy.data_operations.chunks_per_delivery'),
        )) {
            throw MisconfigurationException::because(
                'data_operations.chunk_bytes multiplied by chunks_per_delivery must fit in an integer.',
            );
        }

        if (
            $this->config->integer('tenancy.cache.negative_ttl')
            > $this->config->integer('tenancy.cache.ttl')
        ) {
            throw MisconfigurationException::because(
                'cache.negative_ttl cannot exceed cache.ttl.',
            );
        }

        $backoff = $this->config->array(
            'tenancy.data_operations.backoff',
        );

        if (
            $backoff === []
            || array_any(
                $backoff,
                fn (mixed $seconds): bool => ! is_int($seconds)
                    || $seconds <= 0,
            )
        ) {
            throw MisconfigurationException::because(
                'data_operations.backoff must contain positive integers.',
            );
        }
    }

    /**
     * Validate tenant session configuration and return the validated mode.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validateSessions(array $roles): string
    {
        $mode = $this->config->string('tenancy.session.mode');

        if (! in_array($mode, ['strict', 'shared'], true)) {
            throw MisconfigurationException::because(
                'session.mode must be [strict] or [shared].',
            );
        }

        $landlordRole = $roles[DomainRole::LANDLORD_NAME] ?? null;

        if ($landlordRole?->session === 'platform') {
            throw MisconfigurationException::because(
                '[tenancy.roles.landlord.session] must be [isolated] or null; the landlord surface cannot use [platform] sessions.',
            );
        }

        $hasPlatformSession = array_any(
            $roles,
            fn (DomainRole $role): bool => $role->session === 'platform',
        );
        $cookieDomain = $this->config->nullableString('tenancy.session.platform_cookie_domain');

        if (
            $mode === 'shared'
            && $hasPlatformSession
            && ($cookieDomain === null || $cookieDomain === '')
        ) {
            throw MisconfigurationException::because(
                'shared platform sessions require session.platform_cookie_domain.',
            );
        }

        return $mode;
    }

    /**
     * Validate the tenant-access denial status.
     */
    protected function validateAccessDenialStatus(): void
    {
        $status = $this->config->integer(
            'tenancy.access_denial_status',
        );

        if (! in_array($status, [403, 404], true)) {
            throw MisconfigurationException::because(
                'access_denial_status must be [403] or [404].',
            );
        }
    }

    /**
     * Validate authenticatable model shapes.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validateAuthenticatableShapes(
        array $roles,
        string $sessionMode,
        bool $usesStockGrantsTable,
    ): void {
        foreach ($roles as $role) {
            $model = $this->providerModelForGuard($role->guard);

            if ($model === null) {
                continue;
            }

            $traits = class_uses_recursive($model);
            $usesTenantScope = in_array(TenantScoped::class, $traits, true);
            $usesAccessGrants = in_array(
                HasTenantAccessGrants::class,
                $traits,
                true,
            );

            if ($usesTenantScope && $usesAccessGrants) {
                throw MisconfigurationException::because(
                    "authenticatable [{$model}] combines tenant-owned identity with global tenant access grants. Choose ["
                    . TenantScoped::class . '] or ['
                    . HasTenantAccessGrants::class
                    . '], never both.',
                );
            }

            if (
                $sessionMode === 'shared'
                && $role->session === 'platform'
                && $usesTenantScope
            ) {
                throw MisconfigurationException::because(
                    "role [{$role->name}] uses shared platform sessions with tenant-owned authenticatable [{$model}]. Use isolated sessions or a global identity with tenant access grants.",
                );
            }

            if ($role->resolver === 'token' && $usesTenantScope) {
                throw MisconfigurationException::because(
                    "role [{$role->name}] uses token resolution before tenant context with tenant-owned authenticatable [{$model}]. Use a global identity with tenant access grants for token-resolver roles.",
                );
            }

            if ($usesAccessGrants) {
                if (! (new ReflectionClass($model))->isInstantiable()) {
                    throw MisconfigurationException::because(
                        "grant-backed authenticatable [{$model}] must be an instantiable model class because tenancy constructs it to inspect its key behavior.",
                    );
                }

                if ($usesStockGrantsTable) {
                    $this->validateGrantAuthenticatableKeyLayout(new $model, $traits);
                }
            }
        }
    }

    /**
     * Validate a grant-backed authenticatable against the stock morph key layout.
     *
     * @param array<class-string, class-string> $traits
     */
    protected function validateGrantAuthenticatableKeyLayout(
        Model $instance,
        array $traits,
    ): void {
        $family = $this->knownPrimaryKeyFamily($instance, $traits);

        if ($family === null) {
            return;
        }

        $expected = match (SchemaBuilder::$defaultMorphKeyType) {
            'uuid' => 'uuid',
            'ulid' => 'ulid',
            default => 'int',
        };

        if ($family === $expected) {
            return;
        }

        $remedy = match ($family) {
            'uuid' => 'Call Schema::morphUsingUuids() during application boot before migrating, or use an application-owned access-grants table.',
            'ulid' => 'Call Schema::morphUsingUlids() during application boot before migrating, or use an application-owned access-grants table.',
            default => 'Use the default integer morph key layout before migrating, or use an application-owned access-grants table.',
        };

        throw MisconfigurationException::because(
            'grant-backed authenticatable [' . $instance::class
            . "] uses [{$family}] primary keys, which conflicts with the configured [{$expected}] stock morph key layout. {$remedy}",
        );
    }

    /**
     * Infer a model's primary-key family when its type or key-generating trait identifies it.
     *
     * @param array<class-string, class-string> $traits
     */
    protected function knownPrimaryKeyFamily(Model $model, array $traits): ?string
    {
        if (in_array(strtolower($model->getKeyType()), ['int', 'integer'], true)) {
            return 'int';
        }

        if (! in_array($model->getKeyName(), $model->uniqueIds(), true)) {
            return null;
        }

        if (isset($traits[HasUuids::class])) {
            return 'uuid';
        }

        if (isset($traits[HasUlids::class])) {
            return 'ulid';
        }

        return null;
    }

    /**
     * Validate password broker isolation.
     */
    protected function validatePasswordBrokers(): void
    {
        foreach ($this->config->array('auth.passwords', []) as $name => $broker) {
            if (! is_array($broker)) {
                continue;
            }

            $provider = $broker['provider'] ?? null;
            $model = is_string($provider)
                ? $this->providerModel($provider)
                : null;

            if (
                $model === null
                || ! in_array(
                    TenantScoped::class,
                    class_uses_recursive($model),
                    true,
                )
            ) {
                continue;
            }

            $store = $broker['store'] ?? $this->config->string('cache.default');

            if (
                ($broker['driver'] ?? null) !== 'cache'
                || ! is_string($store)
                || ($this->cacheStoreConfiguration($store)['driver'] ?? null) !== 'tenant'
            ) {
                $hint = ($broker['driver'] ?? null) === 'cache'
                    && $store === 'tenant'
                    && $this->config->nullableArray('cache.stores.tenant', null) === null
                        ? " The default [tenant] cache store requires a configured Redis cache store (cache.stores.redis with driver 'redis'), or define cache.stores.tenant explicitly over a supported backing store."
                        : " Configure the broker with ['driver' => 'cache', 'store' => 'tenant'] (or another store using the [tenant] driver).";

                throw MisconfigurationException::because(
                    "password broker [{$name}] serves tenant-owned authenticatable [{$model}] and must use the cache driver with a tenant-scoped cache store.{$hint}",
                );
            }
        }
    }

    /**
     * Validate the header trust boundary.
     *
     * @param array<string, DomainRole> $roles
     */
    protected function validateHeaderTrust(array $roles): void
    {
        if (! array_any(
            $roles,
            fn (DomainRole $role): bool => $role->resolver === 'header',
        )) {
            return;
        }

        $trust = $this->container->make(TenantHeaderTrust::class);

        if ($trust instanceof DenyAllTenantHeaderTrust) {
            throw MisconfigurationException::because(
                'a header-resolver role requires an application binding for ['
                . TenantHeaderTrust::class
                . '] that verifies the caller provenance.',
            );
        }
    }

    /**
     * Validate the custom-domain DNS resolver class.
     */
    protected function validateDnsResolver(): void
    {
        $resolver = $this->config->string(
            'tenancy.domains.dns_resolver',
        );

        if (! $this->isInstantiableOrBoundImplementation(
            $resolver,
            DnsResolver::class,
        )) {
            throw MisconfigurationException::because(
                "domains.dns_resolver [{$resolver}] must name an implementation of ["
                . DnsResolver::class
                . "] that is instantiable or bound in a provider's register() method.",
            );
        }
    }

    /** @return null|array<array-key, mixed> */
    private function cacheStoreConfiguration(string $name): ?array
    {
        $store = $this->config->array('cache.stores', [])[$name] ?? null;
        if ($store !== null && ! is_array($store)) {
            throw new InvalidArgumentException("Configuration value for key [cache.stores.{$name}] must be an array or null, " . gettype($store) . ' given.');
        }

        return $store;
    }

    /**
     * Validate the resolution cache store.
     */
    protected function validateResolutionCacheStore(): void
    {
        $resolutionStore = $this->config->string(
            'tenancy.cache.store',
        );
        $store = $this->cacheStoreConfiguration($resolutionStore);

        if ($store === null) {
            throw MisconfigurationException::because(
                "tenancy.cache.store [{$resolutionStore}] does not name a configured cache store. Add it to cache.stores or choose an existing store.",
            );
        }

        if (! is_string($store['driver'] ?? null) || $store['driver'] === '') {
            throw MisconfigurationException::because(
                "tenancy.cache.store [{$resolutionStore}] must name a cache.stores entry with a non-empty string driver.",
            );
        }

        $this->container->make(TenancyCache::class)->validateStore();
    }

    /**
     * Require a credential cache that is usable before tenant resolution.
     */
    public function validateCredentialCache(string $package): void
    {
        $store = $this->config->nullableString("{$package}.cache.store", null);
        if ($store === '') {
            throw MisconfigurationException::because("{$package}.cache.store cannot be empty. Use null for the default store.");
        }

        $store ??= $this->config->string('cache.default');
        if (($this->cacheStoreConfiguration($store)['driver'] ?? null) === 'tenant') {
            throw MisconfigurationException::because(
                "{$package}.cache.store [{$store}] cannot use the [tenant] driver. Credentials are read before tenant resolution and invalidated during central maintenance; select a shared cache store.",
            );
        }
    }

    /**
     * Validate every tenant cache store backing.
     */
    protected function validateTenantCacheStores(): void
    {
        $stores = $this->config->array('cache.stores', []);
        foreach ($stores as $name => $store) {
            if (
                ! is_array($store)
                || ($store['driver'] ?? null) !== 'tenant'
            ) {
                continue;
            }

            $backing = $store['store'] ?? null;

            if (
                $name === ''
                || ! is_string($backing)
                || $backing === ''
            ) {
                throw MisconfigurationException::because(
                    'each cache store using the [tenant] driver must have a non-empty name and name its backing store.',
                );
            }

            $driver = $stores[$backing]['driver'] ?? null;

            if (! in_array($driver, ['redis', 'array'], true)) {
                throw MisconfigurationException::because(
                    "tenant cache store [{$name}] backing [{$backing}] must use [redis] or [array] so tenant-only flush can enumerate logical keys.",
                );
            }
        }
    }

    /**
     * Validate every tenant filesystem disk.
     */
    protected function validateTenantDisks(): void
    {
        $disks = $this->config->array('filesystems.disks', []);

        foreach ($disks as $name => $disk) {
            if (
                ! is_array($disk)
                || ($disk['driver'] ?? null) !== 'tenant'
            ) {
                continue;
            }

            $base = $disk['disk'] ?? null;
            $baseDisk = is_string($base)
                ? ($disks[$base] ?? null)
                : null;

            if (
                ! is_string($name)
                || $name === ''
                || ! is_string($base)
                || $base === ''
                || ! is_array($baseDisk)
            ) {
                throw MisconfigurationException::because(
                    'each filesystem disk using the [tenant] driver must have a non-empty name and name a configured base disk.',
                );
            }

            if (($baseDisk['driver'] ?? null) === 'tenant') {
                throw MisconfigurationException::because(
                    "tenant filesystem disk [{$name}] base [{$base}] cannot use the [tenant] driver. Name an independently constructible disk.",
                );
            }

            $options = TenantFilesystemDriver::backingDiskOptions($disk);

            if ($options !== []) {
                throw MisconfigurationException::because(
                    "tenant filesystem disk [{$name}] must configure [" . implode(', ', $options) . "] on its base disk [{$base}], not on the outer tenant disk.",
                );
            }

            $resolver = $disk['config'] ?? null;

            if ($resolver === null) {
                continue;
            }

            if (
                ! is_string($resolver)
                || $resolver === ''
                || ! class_exists($resolver)
                || ! is_a(
                    $resolver,
                    TenantDiskConfigResolver::class,
                    true,
                )
                || ! (new ReflectionClass($resolver))->isInstantiable()
            ) {
                throw MisconfigurationException::because(
                    "tenant filesystem disk [{$name}] config must name an instantiable implementation of ["
                    . TenantDiskConfigResolver::class
                    . '].',
                );
            }
        }
    }

    /**
     * Validate the Redis connections owned by tenant purge.
     */
    protected function validateRedisPurgeConnections(): void
    {
        $connections = $this->config->array(
            'tenancy.redis.purge_connections',
        );

        if (! array_is_list($connections)) {
            throw MisconfigurationException::because(
                'redis.purge_connections must be a list of configured Redis connection names.',
            );
        }

        $names = [];
        $seen = [];

        foreach ($connections as $connection) {
            if (
                ! is_string($connection)
                || $connection === ''
                || isset($seen[$connection])
            ) {
                throw MisconfigurationException::because(
                    'redis.purge_connections must contain unique, non-empty configured Redis connection names.',
                );
            }

            $seen[$connection] = true;
            $names[] = $connection;
        }

        foreach ($names as $connection) {
            try {
                $this->redis->connectionConfig($connection);
            } catch (InvalidArgumentException $exception) {
                throw MisconfigurationException::because(
                    "redis.purge_connections names Redis connection [{$connection}], which is not configured correctly: {$exception->getMessage()}",
                    $exception,
                );
            }
        }
    }

    /**
     * Validate the data-operation lock store.
     */
    protected function validateDataOperationLockStore(): void
    {
        $name = $this->config->string(
            'tenancy.data_operations.lock_store',
        );

        if ($name === 'tenant') {
            throw MisconfigurationException::because(
                'data_operations.lock_store cannot use the contextual [tenant] cache store.',
            );
        }

        $storeConfiguration = $this->cacheStoreConfiguration($name);

        if ($storeConfiguration === null) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$name}] does not name a configured cache store. Add it to cache.stores with the [redis] or [database] driver.",
            );
        }

        $driver = $storeConfiguration['driver'] ?? null;

        if (! in_array($driver, ['redis', 'database'], true)) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$name}] must use the distributed [redis] or [database] cache driver.",
            );
        }

        $store = $this->cache->store($name)->getStore();

        if (! $store instanceof LockProvider || ! $store->supportsLocks()) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$name}] does not provide locks.",
            );
        }

        if (! $store->lock('tenancy:configuration-check', 1) instanceof RefreshableLock) {
            throw MisconfigurationException::because(
                "data_operations.lock_store [{$name}] must create refreshable locks.",
            );
        }
    }

    /**
     * Validate failover queue connections agree with their target connections on central policy.
     */
    protected function validateFailoverQueueConnections(): void
    {
        $connections = $this->config->array('queue.connections', []);
        $defaultConnection = $this->config->nullableString('queue.default', null);

        foreach ($connections as $name => $connection) {
            if (
                ! is_array($connection)
                || ($connection['driver'] ?? null) !== 'failover'
                || ! is_array($connection['connections'] ?? null)
            ) {
                continue;
            }

            $expected = $this->config->boolean("queue.connections.{$name}.central", false);

            foreach ($connection['connections'] as $target) {
                $target = $target instanceof UnitEnum ? (string) enum_value($target) : $target;
                $target = $target === null || $target === '' ? $defaultConnection : $target;

                if (! is_string($target) || ! is_array($connections[$target] ?? null)) {
                    continue;
                }

                if ($this->config->boolean("queue.connections.{$target}.central", false) !== $expected) {
                    throw MisconfigurationException::because(
                        "failover queue connection [{$name}] and target connection [{$target}] must have the same [central] setting so job context and locks use the same tenancy policy.",
                    );
                }
            }
        }
    }

    /**
     * Validate PostgreSQL RLS connection configuration.
     */
    protected function validateRls(): void
    {
        if (! $this->config->boolean('tenancy.rls.enabled')) {
            return;
        }

        $connection = $this->nonEmptyString('database.default');
        $managementConnection = $this->nonEmptyString(
            'tenancy.rls.management_connection',
        );
        $additionalConnections = $this->config->array(
            'tenancy.rls.additional_connections',
        );
        $this->nonEmptyString('tenancy.rls.owner_role');
        $tenantVariable = $this->nonEmptyString(
            'tenancy.rls.tenant_variable',
        );
        $bypassVariable = $this->nonEmptyString(
            'tenancy.rls.bypass_variable',
        );

        if ($connection === $managementConnection) {
            throw MisconfigurationException::because(
                'database.default and rls.management_connection must be distinct connection names.',
            );
        }

        if (! array_is_list($additionalConnections)) {
            throw MisconfigurationException::because(
                'rls.additional_connections must be a list of configured PostgreSQL connection names.',
            );
        }

        $seen = [$connection => true, $managementConnection => true];

        foreach ($additionalConnections as $additionalConnection) {
            if (
                ! is_string($additionalConnection)
                || $additionalConnection === ''
                || isset($seen[$additionalConnection])
            ) {
                throw MisconfigurationException::because(
                    'rls.additional_connections must contain distinct, non-empty PostgreSQL connection names other than the runtime and management connections.',
                );
            }

            $seen[$additionalConnection] = true;
        }

        $parser = new ConfigurationUrlParser;
        foreach ([$connection, $managementConnection, ...$additionalConnections] as $name) {
            $settings = $parser->parseConfiguration($this->config->array('database.connections', [])[ConnectionName::parse($name)->base] ?? []);
            if (($settings['driver'] ?? null) !== 'pgsql') {
                throw MisconfigurationException::because(
                    "RLS connection [{$name}] must name a configured PostgreSQL connection.",
                );
            }
        }

        if ($tenantVariable === $bypassVariable) {
            throw MisconfigurationException::because(
                'rls.tenant_variable and rls.bypass_variable must be distinct.',
            );
        }
    }

    /**
     * Validate package cron expressions.
     */
    protected function validateSchedules(): void
    {
        foreach ([
            'tenancy.credential_pruning',
            'tenancy.domains.checks',
        ] as $section) {
            $this->config->boolean("{$section}.enabled");
            $key = "{$section}.schedule";
            $expression = $this->config->string($key);

            if (! CronExpression::isValidExpression($expression)) {
                throw MisconfigurationException::because(
                    "[{$key}] is not a valid cron expression.",
                );
            }
        }
    }

    /**
     * Return the Eloquent model used by an auth guard.
     *
     * @return null|class-string<Model>
     */
    protected function providerModelForGuard(string $guard): ?string
    {
        $provider = AuthConfig::guardString($this->config, $guard, 'provider');

        return $provider !== null
            ? $this->providerModel($provider)
            : null;
    }

    /**
     * Return the Eloquent model used by an auth provider.
     *
     * @return null|class-string<Model>
     */
    protected function providerModel(string $provider): ?string
    {
        $model = AuthConfig::providerModel($this->config, $provider);

        if ($model === null || ! is_a($model, Model::class, true)) {
            return null;
        }

        return $model;
    }

    /**
     * Determine whether a contract implementation is instantiable or bound.
     */
    protected function isInstantiableOrBoundImplementation(
        string $implementation,
        string $contract,
    ): bool {
        return is_a($implementation, $contract, true)
            && (
                (new ReflectionClass($implementation))->isInstantiable()
                || $this->container->bound($implementation)
            );
    }

    /**
     * Normalize a fixed application-surface hostname.
     */
    protected function normalizeSurfaceHost(
        string $host,
        string $role,
    ): string {
        $isBracketed = str_starts_with($host, '[')
            && str_ends_with($host, ']');
        $bracketedLiteral = $isBracketed
            ? substr($host, 1, -1)
            : null;

        if (
            $bracketedLiteral !== null
            && filter_var(
                $bracketedLiteral,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6,
            ) !== false
        ) {
            throw MisconfigurationException::because(
                "surface [{$role}] hostname [{$host}] uses URI brackets; configure the bare IPv6 literal [{$bracketedLiteral}] without brackets.",
            );
        }

        $isIpv6 = filter_var(
            $host,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6,
        ) !== false;

        if (
            $host !== trim($host)
            || str_contains($host, '://')
            || str_contains($host, '/')
            || (! $isIpv6 && str_contains($host, ':'))
        ) {
            throw MisconfigurationException::because(
                "surface [{$role}] hostname [{$host}] must be a hostname without a scheme, port, or path.",
            );
        }

        try {
            return $this->domains->normalizeSurfaceHostname($host);
        } catch (InvalidDomainException $exception) {
            throw MisconfigurationException::because(
                "surface [{$role}] has an invalid hostname [{$host}]: {$exception->getMessage()}",
            );
        }
    }

    /**
     * Return a registrable domain when the host has one.
     */
    protected function registrableDomainIfAvailable(string $host): ?string
    {
        $host = strtolower(rtrim(ltrim($host, '.'), '.'));

        if (
            $host === 'localhost'
            || filter_var($host, FILTER_VALIDATE_IP) !== false
        ) {
            return null;
        }

        try {
            return $this->domains->normalize($host)->registrableDomain;
        } catch (InvalidDomainException $exception) {
            throw MisconfigurationException::because(
                "hostname [{$host}] cannot be compared with the landlord boundary: {$exception->getMessage()}",
            );
        }
    }

    /**
     * Return a canonical serialized HTTP origin.
     */
    protected function canonicalOrigin(string $origin): ?string
    {
        if ($origin !== trim($origin)) {
            return null;
        }

        $parts = parse_url($origin);

        if (
            ! is_array($parts)
            || array_diff(
                array_keys($parts),
                ['scheme', 'host', 'port'],
            ) !== []
            || ! isset($parts['scheme'], $parts['host'])
            || ! is_string($parts['scheme'])
            || ! is_string($parts['host'])
        ) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(rtrim($parts['host'], '.'));

        if (
            ! in_array($scheme, ['http', 'https'], true)
            || $host === ''
        ) {
            return null;
        }

        $plainHost = trim($host, '[]');

        if (
            $plainHost !== 'localhost'
            && filter_var($plainHost, FILTER_VALIDATE_IP) === false
        ) {
            try {
                $host = $this->domains->normalize($host)->hostname;
            } catch (InvalidDomainException) {
                return null;
            }
        }

        if (filter_var($plainHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = "[{$plainHost}]";
        }

        $port = $parts['port'] ?? null;

        if (
            $port !== null
            && (
                ! is_int($port)
                || $port < 1
                || $port > 65535
                || ($scheme === 'https' && $port === 443)
                || ($scheme === 'http' && $port === 80)
            )
        ) {
            return null;
        }

        return "{$scheme}://{$host}"
            . ($port === null ? '' : ":{$port}");
    }

    /**
     * Return a required non-empty string option.
     */
    protected function nonEmptyString(string $key): string
    {
        $value = $this->config->string($key);

        if ($value === '') {
            throw MisconfigurationException::because(
                "[{$key}] must be a non-empty string.",
            );
        }

        return $value;
    }
}
