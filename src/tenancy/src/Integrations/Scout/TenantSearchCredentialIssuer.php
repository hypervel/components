<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Scout;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\TenancyManager;
use UnhandledMatchError;

use function array_map;
use function array_unique;
use function array_values;

class TenantSearchCredentialIssuer
{
    /**
     * Create the tenant search credential issuer.
     */
    public function __construct(
        protected Repository $config,
        protected ScoutConfiguration $scout,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Issue short-lived native credentials for the current tenant.
     */
    public function issue(): TenantSearchCredentials
    {
        $tenant = $this->tenancy->tenant()
            ?? throw TenantContextMissingException::forScoutCredentials();

        if ($tenant->isLandlord()) {
            throw TenantScoutException::credentials(
                'the landlord tenant cannot receive tenant-scoped search credentials.',
            );
        }

        if ($tenant->getTenantStatus() !== TenantStatus::Active) {
            throw TenantScoutException::credentials(
                'the current tenant must be Active.',
            );
        }

        $models = $this->scout->credentialModelClasses();

        if ($models === []) {
            throw TenantScoutException::credentials(
                '[tenancy.scout.credentials.models] must expose at least one declared model.',
            );
        }

        $driver = null;
        $engine = null;
        $indexes = [];

        foreach ($models as $modelClass) {
            $model = new $modelClass;
            $modelEngine = $model->searchableUsing();
            $modelDriver = $this->scout->externalDriver(
                $modelEngine,
                $modelClass,
            );

            if ($modelDriver === null) {
                throw TenantScoutException::credentials(
                    "model [{$modelClass}] does not use an external search engine.",
                );
            }

            if ($driver !== null && $driver !== $modelDriver) {
                throw TenantScoutException::credentials(
                    'the exposed models do not use one search engine.',
                );
            }

            $driver ??= $modelDriver;
            $engine ??= $modelEngine;
            $indexes = [
                ...$indexes,
                ...$this->scout->indexesFor($modelClass, $model),
            ];
        }

        /** @var 'algolia'|'meilisearch'|'typesense' $driver */
        /** @var AlgoliaEngine|MeilisearchEngine|TypesenseEngine $engine */
        /** @var non-empty-list<string> $indexes */
        $indexes = array_values(array_unique($indexes));
        $expiresAt = CarbonImmutable::now()->addSeconds(
            $this->config->integer(
                'tenancy.scout.credentials.ttl_seconds',
            ),
        );
        $parentKey = $this->parentKey($driver);
        $this->guardSearchOnlyParentKey($driver, $parentKey);

        return match (true) {
            $engine instanceof AlgoliaEngine => $this->issueAlgolia(
                $parentKey,
                $tenant->getTenantKey(),
                $indexes,
                $expiresAt,
            ),
            $engine instanceof MeilisearchEngine => $this->issueMeilisearch(
                $engine,
                $parentKey,
                $tenant->getTenantKey(),
                $indexes,
                $expiresAt,
            ),
            $engine instanceof TypesenseEngine => $this->issueTypesense(
                $engine,
                $parentKey,
                $tenant->getTenantKey(),
                $indexes,
                $expiresAt,
            ),
            default => throw new UnhandledMatchError(
                'Scout engine [' . $engine::class . '] is supported by externalDriver() but has no credential issuance arm.',
            ),
        };
    }

    /**
     * Issue an Algolia secured API key.
     *
     * @param non-empty-list<string> $indexes
     */
    protected function issueAlgolia(
        string $parentKey,
        string $tenantKey,
        array $indexes,
        CarbonImmutable $expiresAt,
    ): TenantSearchCredentials {
        /** @var string $credential */
        $credential = SearchClient::generateSecuredApiKey($parentKey, [
            'filters' => ScoutConfiguration::TENANT_FIELD . ":{$tenantKey}",
            'restrictIndices' => $indexes,
            'validUntil' => $expiresAt->getTimestamp(),
        ]);

        return new TenantSearchCredentials(
            driver: 'algolia',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'application_id' => $this->config->string(
                    'scout.algolia.id',
                ),
            ],
        );
    }

    /**
     * Issue a Meilisearch tenant token.
     *
     * @param non-empty-list<string> $indexes
     */
    protected function issueMeilisearch(
        MeilisearchEngine $engine,
        string $parentKey,
        string $tenantKey,
        array $indexes,
        CarbonImmutable $expiresAt,
    ): TenantSearchCredentials {
        $uid = $this->config->nullableString('tenancy.scout.credentials.meilisearch.parent_key_uid', null);

        if ($uid === null || $uid === '') {
            throw TenantScoutException::credentials(
                '[tenancy.scout.credentials.meilisearch.parent_key_uid] must contain the matching search-only parent key UID.',
            );
        }

        $rules = [];

        foreach ($indexes as $index) {
            $rules[$index] = [
                'filter' => ScoutConfiguration::TENANT_FIELD
                    . " = '{$tenantKey}'",
            ];
        }

        $credential = $engine->generateTenantToken(
            searchRules: $rules,
            apiKeyUid: $uid,
            apiKey: $parentKey,
            expiresAt: $expiresAt,
        );

        return new TenantSearchCredentials(
            driver: 'meilisearch',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'host' => $this->config->string(
                    'scout.meilisearch.host',
                ),
            ],
        );
    }

    /**
     * Issue a Typesense scoped search key.
     *
     * @param non-empty-list<string> $indexes
     */
    protected function issueTypesense(
        TypesenseEngine $engine,
        string $parentKey,
        string $tenantKey,
        array $indexes,
        CarbonImmutable $expiresAt,
    ): TenantSearchCredentials {
        $client = $engine->getTypesenseClient();
        $credential = $client->keys->generateScopedSearchKey(
            $parentKey,
            [
                'filter_by' => ScoutConfiguration::TENANT_FIELD
                    . ":={$tenantKey}",
                'expires_at' => $expiresAt->getTimestamp(),
            ],
        );
        /** @var list<array<string, mixed>> $configuredNodes */
        $configuredNodes = $this->config->array(
            'scout.typesense.client-settings.nodes',
        );
        // Only browser connection fields may cross this response boundary.
        $nodes = array_map(
            static fn (array $node): array => Arr::only(
                $node,
                ['host', 'port', 'path', 'protocol'],
            ),
            $configuredNodes,
        );

        return new TenantSearchCredentials(
            driver: 'typesense',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'nodes' => $nodes,
            ],
        );
    }

    /**
     * Return the configured search-only parent key.
     *
     * @param 'algolia'|'meilisearch'|'typesense' $driver
     */
    protected function parentKey(string $driver): string
    {
        $key = $this->config->nullableString("tenancy.scout.credentials.{$driver}.parent_key", null);

        if ($key === null || $key === '') {
            throw TenantScoutException::credentials(
                "[tenancy.scout.credentials.{$driver}.parent_key] must contain a search-only parent key.",
            );
        }

        return $key;
    }

    /**
     * Reject a directly detectable write/admin parent key.
     *
     * @param 'algolia'|'meilisearch'|'typesense' $driver
     */
    protected function guardSearchOnlyParentKey(
        string $driver,
        string $parentKey,
    ): void {
        $configuredKey = match ($driver) {
            'algolia' => $this->config->nullableString('scout.algolia.secret', null),
            'meilisearch' => $this->config->nullableString('scout.meilisearch.key', null),
            'typesense' => $this->config->nullableString('scout.typesense.client-settings.api_key', null),
        };

        if ($configuredKey === $parentKey) {
            throw TenantScoutException::credentials(
                "the {$driver} parent key must be search-only and must not equal Scout's configured write/admin key. Equality is the only authority mistake that can be detected locally.",
            );
        }
    }
}
