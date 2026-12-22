<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Casts\AsTenantSettings;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Database\Archive\TenantArchiveStatementLimits;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Builders\TenantRootBuilder;
use Hypervel\Tenancy\Observers\TenantCacheObserver;
use Hypervel\Tenancy\Observers\TenantObserver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Testing\Factories\TenantFactory;
use InvalidArgumentException;

use function array_map;
use function array_unique;
use function array_values;
use function gmp_init;
use function gmp_strval;
use function in_array;
use function preg_match;
use function sprintf;
use function str_pad;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property TenantStatus $status
 * @property array<string, mixed> $settings
 * @property ?CarbonInterface $activated_at
 * @property ?CarbonInterface $archived_at
 * @property ?CarbonInterface $purge_eligible_at
 * @property ?CarbonInterface $purge_started_at
 * @property ?string $imported_manifest_hash
 * @property null|array{roots?: list<string>, participants?: list<string>, discarded_participants?: array<array-key, true>, skipped_rows?: array<string, int>, cleaner_progress?: array<string, array<string, mixed>|true>} $import_finalization
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read HasMany<TenantDomain, $this> $domains
 *
 * @mixin Builder<Tenant>
 */
#[ObservedBy([TenantObserver::class, TenantCacheObserver::class])]
#[UseEloquentBuilder(TenantRootBuilder::class)]
#[UseFactory(TenantFactory::class)]
class Tenant extends Model implements TenantContract
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    use HasUuids;

    public const string LANDLORD_KEY = '00000000-0000-0000-0000-000000000000';

    public const string LANDLORD_SLUG = 'landlord';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Fillable] would merge with a replacement model's $fillable instead of letting it replace this list)
    protected array $fillable = [
        'id',
        'name',
        'slug',
        'status',
        'settings',
        'archived_at',
        'purge_eligible_at',
        'purge_started_at',
        'imported_manifest_hash',
    ];

    /**
     * Whether a lifecycle or import action owns the current mutation.
     */
    private bool $lifecycleMutation = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'settings' => AsTenantSettings::class,
            'activated_at' => 'datetime',
            'archived_at' => 'datetime',
            'purge_eligible_at' => 'datetime',
            'purge_started_at' => 'datetime',
            'import_finalization' => 'array',
        ];
    }

    /**
     * Return the tenant's domains.
     *
     * @return HasMany<TenantDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class, 'tenant_id');
    }

    /**
     * Return the serving primary domain for a role.
     */
    public function primaryDomain(string $type): ?TenantDomain
    {
        return $this->domains()
            ->where('type', $type)
            ->where('is_primary', true)
            ->where('is_verified', true)
            ->where('is_validated', true)
            ->whereNotNull('activated_at')
            ->whereNull('disabled_at')
            ->first();
    }

    /**
     * Return the tenant's stable internal identity.
     */
    public function getTenantKey(): string
    {
        return (string) $this->getKey();
    }

    /**
     * Return the canonical compact spelling of the stable key.
     */
    public function shortKey(): string
    {
        return gmp_strval(
            gmp_init(str_replace('-', '', $this->getTenantKey()), 16),
            36,
        );
    }

    /**
     * Decode a canonical compact tenant key.
     */
    public static function keyFromShortKey(string $shortKey): ?string
    {
        if (preg_match('/\A(?:0|[1-9a-z][0-9a-z]{0,24})\z/', $shortKey) !== 1) {
            return null;
        }

        $hexadecimal = gmp_strval(gmp_init($shortKey, 36), 16);

        if (strlen($hexadecimal) > 32) {
            return null;
        }

        $hexadecimal = str_pad($hexadecimal, 32, '0', STR_PAD_LEFT);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hexadecimal, 0, 8),
            substr($hexadecimal, 8, 4),
            substr($hexadecimal, 12, 4),
            substr($hexadecimal, 16, 4),
            substr($hexadecimal, 20),
        );
    }

    /**
     * Determine whether a stable tenant key uses its canonical representation.
     */
    public static function isCanonicalKey(string $key): bool
    {
        return $key === self::LANDLORD_KEY
            || ($key === strtolower($key) && Str::isUuid($key, 7));
    }

    /**
     * Return the tenant's public mutable identifier.
     */
    public function getTenantIdentifier(): string
    {
        return $this->slug;
    }

    /**
     * Determine whether the tenant may resolve publicly.
     */
    public function isActive(): bool
    {
        return in_array($this->status, [
            TenantStatus::Active,
            TenantStatus::Maintenance,
        ], true);
    }

    /**
     * Determine whether the tenant's recovery window is open.
     *
     * An archived tenant without a purge deadline satisfies neither lifecycle eligibility predicate.
     */
    final public function isRecoveryWindowOpen(): bool
    {
        return ! $this->isLandlord()
            && $this->status === TenantStatus::Archived
            && $this->purge_eligible_at !== null
            && CarbonImmutable::now()->lt($this->purge_eligible_at);
    }

    /**
     * Determine whether a replacement import is discarding this unfinished tenant.
     */
    final public function isDiscardingImportShell(): bool
    {
        return $this->status === TenantStatus::Archived
            && $this->purge_started_at !== null
            && $this->activated_at === null
            && $this->imported_manifest_hash !== null;
    }

    /**
     * Determine whether the tenant is eligible for ordinary purge.
     *
     * An archived tenant without a purge deadline satisfies neither lifecycle eligibility predicate.
     */
    final public function isOrdinaryPurgeEligible(): bool
    {
        return ! $this->isLandlord()
            && (
                $this->status === TenantStatus::Provisioning
                || (
                    $this->status === TenantStatus::Archived
                    && $this->purge_eligible_at !== null
                    && ! CarbonImmutable::now()->lt($this->purge_eligible_at)
                )
            );
    }

    /**
     * Determine whether ordinary writes are frozen for a tenant state.
     */
    final public static function isWriteFrozenState(
        TenantStatus $status,
        ?string $manifestHash,
    ): bool {
        return $status === TenantStatus::Archived
            || (
                $status === TenantStatus::Provisioning
                && $manifestHash !== null
            );
    }

    /**
     * Restrict a base query to tenant rows that are not write-frozen.
     *
     * @internal
     */
    final public static function applyNotWriteFrozenFilter(
        QueryBuilder $query,
        ?string $table = null,
    ): void {
        $prefix = $table !== null ? "{$table}." : '';

        $query->where("{$prefix}status", '!=', TenantStatus::Archived->value)
            ->where(static function (QueryBuilder $nested) use ($prefix): void {
                $nested->where("{$prefix}status", '!=', TenantStatus::Provisioning->value)
                    ->orWhereNull("{$prefix}imported_manifest_hash");
            });
    }

    /**
     * Return the tenant's lifecycle status.
     */
    public function getTenantStatus(): TenantStatus
    {
        return $this->status;
    }

    /**
     * Return when the tenant most recently became active.
     */
    public function getTenantActivatedAt(): ?DateTimeInterface
    {
        return $this->activated_at;
    }

    /**
     * Determine whether this is the landlord tenant.
     */
    public function isLandlord(): bool
    {
        return $this->getTenantKey() === self::LANDLORD_KEY;
    }

    /**
     * Run a callback with this tenant established.
     *
     * @template TResult
     *
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function execute(Closure $callback): mixed
    {
        return Container::getInstance()
            ->make(TenancyManager::class)
            ->forTenant($this, $callback);
    }

    /**
     * Perform a model insert operation.
     *
     * @param Builder<static> $query
     */
    protected function performInsert(Builder $query): bool
    {
        if ($query instanceof TenantRootBuilder) {
            $query->allowInstancePersistence($this);
        }

        return parent::performInsert($query);
    }

    /**
     * Check the import shell after creating observers have filled its lifecycle fields.
     *
     * @internal
     * @return array<string, mixed>
     */
    public function getDatabaseAttributesForInsert(): array
    {
        $attributes = parent::getDatabaseAttributesForInsert();

        if ($this->lifecycleMutation && isset($attributes['imported_manifest_hash'])) {
            $connection = $this->getConnection();
            if ($connection instanceof MySqlConnection) {
                (new TenantArchiveStatementLimits)->ensureRootFits($connection, $this->getTable(), $attributes);
            }
        }

        return $attributes;
    }

    /**
     * Perform a model update operation.
     *
     * @param Builder<static> $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if ($query instanceof TenantRootBuilder) {
            $query->allowInstancePersistence($this);
        }

        return parent::performUpdate($query);
    }

    /**
     * Perform the actual delete query on this tenant.
     */
    protected function performDeleteOnModel(): void
    {
        $query = $this->setKeysForSaveQuery($this->newModelQuery());

        if ($query instanceof TenantRootBuilder) {
            $query->allowInstancePersistence($this);
        }

        $query->delete();

        $this->exists = false;
    }

    /**
     * Scope the query to customer tenants.
     *
     * @param Builder<Tenant> $builder
     * @return Builder<Tenant>
     */
    #[Scope]
    protected function customers(Builder $builder): Builder
    {
        return $builder->whereKeyNot(self::LANDLORD_KEY);
    }

    /**
     * Run a mutation owned by a lifecycle or import action.
     *
     * @internal
     */
    public function withLifecycleMutation(Closure $callback): mixed
    {
        $this->lifecycleMutation = true;

        try {
            return $callback();
        } finally {
            $this->lifecycleMutation = false;
        }
    }

    /**
     * Determine whether the current mutation is action-owned.
     *
     * @internal
     */
    public function lifecycleMutationAllowed(): bool
    {
        return $this->lifecycleMutation;
    }

    /**
     * Normalize a tenant slug.
     */
    public function normalizeSlug(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * Determine whether a normalized tenant slug is reserved.
     */
    public function isReservedSlug(string $slug): bool
    {
        return in_array($slug, $this->reservedSlugs(), true);
    }

    /**
     * Interact with the tenant's slug.
     *
     * @return Attribute<never, string>
     */
    protected function slug(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $slug = $this->normalizeSlug($value);

            if ($slug === '') {
                throw new InvalidArgumentException('Tenant slugs cannot be empty.');
            }

            if ($this->getKey() !== self::LANDLORD_KEY && $this->isReservedSlug($slug)) {
                throw new InvalidArgumentException("Tenant slug [{$slug}] is reserved.");
            }

            return $slug;
        });
    }

    /**
     * Return the reserved tenant slugs.
     *
     * @return list<string>
     */
    protected function reservedSlugs(): array
    {
        $configured = Container::getInstance()
            ->make('config')
            ->array('tenancy.slugs.reserved');

        return array_values(array_unique([
            ...array_map(
                static fn (mixed $slug): string => strtolower((string) $slug),
                $configured,
            ),
            self::LANDLORD_SLUG,
        ]));
    }
}
