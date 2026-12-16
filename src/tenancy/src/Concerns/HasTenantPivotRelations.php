<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\StrCache;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Relations\TenantBelongsToMany;
use Hypervel\Tenancy\Models\Relations\TenantMorphToMany;
use Hypervel\Tenancy\TenancyManager;

use function array_pop;
use function debug_backtrace;
use function implode;
use function preg_split;

/**
 * @phpstan-require-extends Model
 */
trait HasTenantPivotRelations
{
    /**
     * Define a tenant-owned many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param null|class-string<Model>|string $table
     * @return TenantBelongsToMany<TRelatedModel, $this>
     */
    public function tenantBelongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): TenantBelongsToMany {
        $tenancy = Container::getInstance()->make(TenancyManager::class);
        $tenantKey = $tenancy->tenantKey() ?? throw TenantContextMissingException::forPivotRelation(static::class);
        $instance = $this->newRelatedInstance($related);
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null;

        return new TenantBelongsToMany(
            $instance->newQuery(),
            $this,
            $table ?? $this->joiningTable($related, $instance),
            $foreignPivotKey ?? $this->getForeignKey(),
            $relatedPivotKey ?? $instance->getForeignKey(),
            $parentKey ?? $this->getKeyName(),
            $relatedKey ?? $instance->getKeyName(),
            $relation,
            $tenancy,
            $tenantKey,
        );
    }

    /**
     * Define a tenant-owned polymorphic many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param null|class-string<Model>|string $table
     * @return TenantMorphToMany<TRelatedModel, $this>
     */
    public function tenantMorphToMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
        bool $inverse = false,
    ): TenantMorphToMany {
        $tenancy = Container::getInstance()->make(TenancyManager::class);
        $tenantKey = $tenancy->tenantKey() ?? throw TenantContextMissingException::forPivotRelation(static::class);
        $relation = $relation ?: (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null);
        $instance = $this->newRelatedInstance($related);

        if ($table === null) {
            $words = preg_split('/(_)/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$name];
            $lastWord = array_pop($words);
            $table = implode('', $words) . StrCache::plural((string) $lastWord);
        }

        return new TenantMorphToMany(
            $instance->newQuery(),
            $this,
            $name,
            $table,
            $foreignPivotKey ?? $name . '_id',
            $relatedPivotKey ?? $instance->getForeignKey(),
            $parentKey ?? $this->getKeyName(),
            $relatedKey ?? $instance->getKeyName(),
            $relation,
            $inverse,
            $tenancy,
            $tenantKey,
        );
    }

    /**
     * Define a tenant-owned inverse polymorphic many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param null|class-string<Model>|string $table
     * @return TenantMorphToMany<TRelatedModel, $this>
     */
    public function tenantMorphedByMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): TenantMorphToMany {
        $relation = $relation ?: (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null);

        return $this->tenantMorphToMany(
            $related,
            $name,
            $table,
            $foreignPivotKey ?? $this->getForeignKey(),
            $relatedPivotKey ?? $name . '_id',
            $parentKey,
            $relatedKey,
            $relation,
            true,
        );
    }
}
