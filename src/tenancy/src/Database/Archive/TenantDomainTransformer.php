<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\DateFactory;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\NormalizedDomain;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;

use function array_key_exists;
use function bin2hex;
use function is_array;
use function is_bool;
use function is_string;
use function preg_match;
use function random_bytes;

class TenantDomainTransformer implements TenantTableTransformer
{
    /**
     * Destination-owned proof and serving-state fields.
     *
     * @var list<string>
     */
    protected const array STATE_FIELDS = [
        'verification_token',
        'is_verified',
        'verified_at',
        'is_validated',
        'validated_at',
        'activated_at',
        'verification_checked_at',
        'verification_outcome',
        'validation_outcome',
        'verification_failures',
    ];

    /**
     * Destination-owned custom-domain fields.
     *
     * @var list<string>
     */
    protected const array CUSTOM_FIELDS = [
        'platform_domain_key',
        'subdomain',
        'base_domain',
        'registrable_domain',
        'primary_slot',
    ];

    /**
     * Destination-owned platform-domain fields.
     *
     * @var list<string>
     */
    protected const array PLATFORM_FIELDS = [
        'domain',
        'base_domain',
        'registrable_domain',
        'type',
        'primary_slot',
        'created_at',
        'updated_at',
    ];

    /**
     * Create the tenant-domain transformer.
     */
    public function __construct(
        protected Repository $config,
        protected DomainNormalizer $domains,
        protected DateFactory $dates,
        protected SurfaceMatcher $surfaces,
    ) {
    }

    /**
     * Return the archive projection version.
     */
    public function version(): string
    {
        return '2';
    }

    /**
     * Transform a tenant-domain row for export.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function export(array $row): array
    {
        $platform = $this->isPlatform($row);

        if (! $platform) {
            $id = $this->requiredString($row, 'id');
            $type = $this->requiredString($row, 'type');

            if ($type === DomainRole::LANDLORD_NAME) {
                throw TenantImportException::invalidArchive(
                    "custom domain [{$id}] cannot use the landlord role",
                );
            }

            $row['is_primary'] = false;
        }

        return $this->withoutFields(
            $row,
            $this->destinationFields($platform),
        );
    }

    /**
     * Transform a tenant-domain row for import.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function import(array $row): array
    {
        $this->validateCanonicalBehavior($row);

        return $this->isPlatform($row)
            ? $this->importPlatform($row)
            : $this->importCustom($row);
    }

    /**
     * Return destination-owned fields excluded from domain equality.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public function destinationOwnedFields(array $row): array
    {
        return $this->destinationFields($this->isPlatform($row));
    }

    /**
     * Return the platform surface represented by an archive row.
     *
     * @param array<string, mixed> $row
     * @return null|array{key: string, role: string, primary: bool}
     */
    public function platformSurface(array $row): ?array
    {
        $this->validateCanonicalBehavior($row);

        if (! $this->isPlatform($row)) {
            return null;
        }

        $key = $this->requiredString($row, 'platform_domain_key');
        [, $role] = $this->platformConfiguration($key);

        return [
            'key' => $key,
            'role' => $role,
            'primary' => $this->requiredBoolean($row, 'is_primary'),
        ];
    }

    /**
     * Ensure rebuilt destination-owned domain state is valid.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    public function ensureDestinationStateIsValid(
        array $archiveRow,
        array $destinationRow,
    ): void {
        if ($this->isPlatform($archiveRow)) {
            $this->ensurePlatformStateIsValid($archiveRow, $destinationRow);

            return;
        }

        $this->ensureCustomStateIsValid($archiveRow, $destinationRow);
    }

    /**
     * Validate the stored policy for requests to a non-primary domain.
     */
    protected function validateCanonicalBehavior(array $row): void
    {
        $behavior = $this->requiredString($row, 'canonical_behavior');

        if (DomainCanonicalBehavior::tryFrom($behavior) === null) {
            throw TenantImportException::invalidArchive("unknown domain canonical_behavior [{$behavior}]");
        }
    }

    /**
     * Resolve an archived custom domain against the destination's landlord boundary.
     *
     * @param array<string, mixed> $row
     */
    public function customDomain(array $row): NormalizedDomain
    {
        $domain = $this->domains->normalize($this->requiredString($row, 'domain'));

        if ($this->surfaces->isLandlordRegistrableDomain($domain->registrableDomain)) {
            throw TenantImportException::invalidArchive(
                "custom domain [{$domain->hostname}] overlaps the destination landlord domain [{$domain->registrableDomain}]",
            );
        }

        return $domain;
    }

    /**
     * Rebuild a custom domain for the destination.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function importCustom(array $row): array
    {
        $id = $this->requiredString($row, 'id');
        $type = $this->requiredString($row, 'type');

        if ($type === DomainRole::LANDLORD_NAME) {
            throw TenantImportException::invalidArchive(
                "custom domain [{$id}] cannot use the landlord role",
            );
        }

        if (($row['is_primary'] ?? null) !== false) {
            throw TenantImportException::invalidArchive(
                "custom domain [{$id}] must carry is_primary as false",
            );
        }

        $this->requireConfiguredRole($type, $id);

        $domain = $this->customDomain($row);

        $row['domain'] = $domain->hostname;
        $row['platform_domain_key'] = null;
        $row['subdomain'] = null;
        $row['base_domain'] = null;
        $row['registrable_domain'] = $domain->registrableDomain;
        $row['is_primary'] = false;
        $row['primary_slot'] = "domain:{$id}";
        $row['verification_token'] = bin2hex(random_bytes(32));
        $row['is_verified'] = false;
        $row['verified_at'] = null;
        $row['is_validated'] = false;
        $row['validated_at'] = null;
        $row['activated_at'] = null;
        $row['verification_checked_at'] = null;
        $row['verification_outcome'] = null;
        $row['validation_outcome'] = null;
        $row['verification_failures'] = '0';

        return $row;
    }

    /**
     * Rebuild a platform domain for the destination.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function importPlatform(array $row): array
    {
        $key = $this->requiredString($row, 'platform_domain_key');
        [$baseDomain, $type] = $this->platformConfiguration($key);
        $domain = $this->domains->compose(
            $this->requiredString($row, 'subdomain'),
            $baseDomain,
        );
        $isPrimary = $this->requiredBoolean($row, 'is_primary');
        $now = $this->dates->now()->format('Y-m-d H:i:s');

        $row['domain'] = $domain->hostname;
        $row['base_domain'] = $baseDomain->hostname;
        $row['registrable_domain'] = $domain->registrableDomain;
        $row['type'] = $type;
        $row['primary_slot'] = $isPrimary
            ? "type:{$type}"
            : 'domain:' . $this->requiredString($row, 'id');
        $row['verification_token'] = null;
        $row['is_verified'] = true;
        $row['verified_at'] = $now;
        $row['is_validated'] = true;
        $row['validated_at'] = $now;
        $row['activated_at'] = ($row['disabled_at'] ?? null) === null
            ? $now
            : null;
        $row['verification_checked_at'] = null;
        $row['verification_outcome'] = null;
        $row['validation_outcome'] = null;
        $row['verification_failures'] = '0';
        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        return $row;
    }

    /**
     * Ensure rebuilt custom-domain state is valid.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    protected function ensureCustomStateIsValid(
        array $archiveRow,
        array $destinationRow,
    ): void {
        $id = $this->requiredString($archiveRow, 'id');
        $domain = $this->customDomain($archiveRow);

        $this->ensureFieldsMatch($destinationRow, $id, [
            'domain' => $domain->hostname,
            'platform_domain_key' => null,
            'subdomain' => null,
            'base_domain' => null,
            'registrable_domain' => $domain->registrableDomain,
            'is_primary' => false,
            'primary_slot' => "domain:{$id}",
            'is_verified' => false,
            'verified_at' => null,
            'is_validated' => false,
            'validated_at' => null,
            'activated_at' => null,
            'verification_checked_at' => null,
            'verification_outcome' => null,
            'validation_outcome' => null,
            'verification_failures' => '0',
        ]);

        $token = $destinationRow['verification_token'] ?? null;

        if (
            ! is_string($token)
            || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
        ) {
            throw TenantImportException::invalidArchive(
                "destination domain [{$id}] has invalid rebuilt verification_token state",
            );
        }
    }

    /**
     * Ensure rebuilt platform-domain state is valid.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    protected function ensurePlatformStateIsValid(
        array $archiveRow,
        array $destinationRow,
    ): void {
        $id = $this->requiredString($archiveRow, 'id');
        $key = $this->requiredString($archiveRow, 'platform_domain_key');
        [$baseDomain, $role] = $this->platformConfiguration($key);
        $domain = $this->domains->compose(
            $this->requiredString($archiveRow, 'subdomain'),
            $baseDomain,
        );
        $isPrimary = $this->requiredBoolean(
            $archiveRow,
            'is_primary',
        );
        $disabled = ($archiveRow['disabled_at'] ?? null) !== null;

        $this->ensureFieldsMatch($destinationRow, $id, [
            'domain' => $domain->hostname,
            'base_domain' => $baseDomain->hostname,
            'registrable_domain' => $domain->registrableDomain,
            'type' => $role,
            'primary_slot' => $isPrimary
                ? "type:{$role}"
                : "domain:{$id}",
            'verification_token' => null,
            'is_verified' => true,
            'is_validated' => true,
            'activated_at' => $disabled
                ? null
                : ($destinationRow['verified_at'] ?? null),
            'verification_checked_at' => null,
            'verification_outcome' => null,
            'validation_outcome' => null,
            'verification_failures' => '0',
        ]);

        $verifiedAt = $this->requiredTimestamp(
            $destinationRow,
            'verified_at',
            $id,
        );

        foreach (['validated_at', 'created_at', 'updated_at'] as $field) {
            if (
                $this->requiredTimestamp($destinationRow, $field, $id)
                !== $verifiedAt
            ) {
                throw TenantImportException::invalidArchive(
                    "destination domain [{$id}] has incoherent rebuilt timestamp state",
                );
            }
        }

        if (! $disabled && $destinationRow['activated_at'] !== $verifiedAt) {
            throw TenantImportException::invalidArchive(
                "destination domain [{$id}] has incoherent activation state",
            );
        }
    }

    /**
     * Return destination platform configuration.
     *
     * @return array{NormalizedDomain, string}
     */
    protected function platformConfiguration(string $key): array
    {
        $platformDomains = $this->config->array(
            'tenancy.domains.platform_domains',
        );
        $configuration = $platformDomains[$key] ?? null;

        if (! is_array($configuration)) {
            throw TenantImportException::unknownPlatformDomain($key);
        }

        $baseDomain = $configuration['base_domain'] ?? null;
        $type = $configuration['role'] ?? null;

        if (! is_string($baseDomain) || $baseDomain === '') {
            throw MisconfigurationException::because(
                "platform domain [{$key}] must define a non-empty base_domain.",
            );
        }

        if (! is_string($type) || $type === '') {
            throw MisconfigurationException::because(
                "platform domain [{$key}] must define a configured role.",
            );
        }

        if ($type === DomainRole::LANDLORD_NAME) {
            throw MisconfigurationException::because(
                "platform domain [{$key}] cannot use the landlord role. Configure the landlord hostname through tenancy.surfaces.landlord.",
            );
        }

        $roles = $this->config->array('tenancy.roles');

        if (! isset($roles[$type]) || ! is_array($roles[$type])) {
            throw MisconfigurationException::because(
                "platform domain [{$key}] must name a configured role.",
            );
        }

        return [$this->domains->normalize($baseDomain), $type];
    }

    /**
     * Require a configured domain role.
     */
    protected function requireConfiguredRole(
        string $type,
        string $domain,
    ): void {
        $roles = $this->config->array('tenancy.roles');

        if (! isset($roles[$type]) || ! is_array($roles[$type])) {
            throw TenantImportException::invalidArchive(
                "domain [{$domain}] names role [{$type}], which is not configured in this environment",
            );
        }
    }

    /**
     * Ensure rebuilt destination fields match exactly.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $expected
     */
    protected function ensureFieldsMatch(
        array $row,
        string $domain,
        array $expected,
    ): void {
        foreach ($expected as $field => $value) {
            if (
                ! array_key_exists($field, $row)
                || $row[$field] !== $value
            ) {
                throw TenantImportException::invalidArchive(
                    "destination domain [{$domain}] has invalid rebuilt [{$field}] state",
                );
            }
        }
    }

    /**
     * Return one required rebuilt timestamp.
     *
     * @param array<string, mixed> $row
     */
    protected function requiredTimestamp(
        array $row,
        string $field,
        string $domain,
    ): string {
        $value = $row[$field] ?? null;

        if (
            ! is_string($value)
            || preg_match(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
                $value,
            ) !== 1
        ) {
            throw TenantImportException::invalidArchive(
                "destination domain [{$domain}] has invalid rebuilt [{$field}] timestamp",
            );
        }

        return $value;
    }

    /**
     * Return a required string archive field.
     *
     * @param array<string, mixed> $row
     */
    protected function requiredString(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        if (! is_string($value) || $value === '') {
            throw TenantImportException::invalidArchive(
                "tenant-domain field [{$field}] must be a non-empty string",
            );
        }

        return $value;
    }

    /**
     * Return a required boolean archive field.
     *
     * @param array<string, mixed> $row
     */
    protected function requiredBoolean(array $row, string $field): bool
    {
        $value = $row[$field] ?? null;

        if (! is_bool($value)) {
            throw TenantImportException::invalidArchive(
                "tenant-domain field [{$field}] must be a boolean",
            );
        }

        return $value;
    }

    /**
     * Determine whether a row represents a platform domain.
     *
     * @param array<string, mixed> $row
     */
    protected function isPlatform(array $row): bool
    {
        return isset($row['platform_domain_key']);
    }

    /**
     * Return fields owned by the destination for one domain shape.
     *
     * @return list<string>
     */
    protected function destinationFields(bool $platform): array
    {
        return [
            ...($platform ? self::PLATFORM_FIELDS : self::CUSTOM_FIELDS),
            ...self::STATE_FIELDS,
        ];
    }

    /**
     * Remove fields from a portable projection.
     *
     * @param array<string, mixed> $row
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    protected function withoutFields(array $row, array $fields): array
    {
        foreach ($fields as $field) {
            unset($row[$field]);
        }

        return $row;
    }
}
