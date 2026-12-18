<?php

declare(strict_types=1);

namespace Hypervel\Scout\Integrations\Tenancy\Exceptions;

use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Tenancy\Exceptions\TenancyException;

class TenantScoutException extends TenancyException
{
    /**
     * Create an exception for an undeclared tenant-searchable model.
     */
    public static function undeclaredModel(string $model): self
    {
        return new self("Tenant-scoped Scout model [{$model}] is neither in a conventional Models directory nor declared in [scout.tenancy.models]. Place the model in a conventional Models directory or declare it in [scout.tenancy.models] and deploy its tenant-aware index settings before searching or indexing it.");
    }

    /**
     * Create an exception for an unsupported Scout engine.
     */
    public static function unsupportedEngine(
        string $model,
        string $engine,
    ): self {
        return new self("Tenant-scoped Scout model [{$model}] uses unsupported engine [{$engine}]. Use a local engine or an engine implementing [" . PreparesPartitionedSearch::class . '] so tenancy can enforce document and filter isolation.');
    }

    /**
     * Create an exception for an engine that cannot purge tenant documents by filter.
     */
    public static function unsupportedPurgeEngine(
        string $model,
        string $engine,
    ): self {
        return new self("Tenant-scoped Scout model [{$model}] uses engine [{$engine}] which does not implement [" . DeletesByFilter::class . '] and cannot purge tenant documents.');
    }

    /**
     * Create an exception for an engine that cannot configure the reserved tenant filter attribute.
     */
    public static function unsupportedSettingsEngine(
        string $model,
        string $engine,
    ): self {
        return new self("Tenant-scoped Scout model [{$model}] uses engine [{$engine}] which does not implement [" . ConfiguresFilterAttributes::class . '] and cannot configure the reserved [' . ScoutConfiguration::TENANT_FIELD . '] filter attribute.');
    }

    /**
     * Create an exception for an unsafe Scout filter.
     */
    public static function unsafeFilter(string $model): self
    {
        return new self("Scout model [{$model}] must use exactly one [__tenant_id] equality matching the current tenant. Remove comparisons, whereIn(), or whereNotIn() constraints on the reserved field.");
    }

    /**
     * Create an exception for a raw Scout search callback.
     */
    public static function rawCallback(string $model): self
    {
        return new self("Scout's raw engine callback cannot safely scope tenant model [{$model}]. Use Builder::options() for engine options, or wrap deliberate global engine work in Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for an unsafe shared-index flush.
     */
    public static function sharedIndexFlush(string $model): self
    {
        return new self("Removing all Scout records for tenant model [{$model}] would flush its shared index. Use the global scout:flush command deliberately, or wrap explicit global work in Tenancy::withoutTenantScope().");
    }

    /**
     * Create an exception for a missing document owner.
     */
    public static function missingDocumentOwner(string $model): self
    {
        return new self("Scout document for tenant model [{$model}] requires a non-empty string [tenant_id]. Index an ordinarily hydrated tenant-owned model, or repair the source row before indexing it.");
    }

    /**
     * Create an exception for unavailable direct-search credentials.
     */
    public static function credentials(string $reason): self
    {
        return new self("Tenant search credentials cannot be issued: {$reason}");
    }
}
