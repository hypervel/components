<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\DomainEnabled;
use Hypervel\Tenancy\Events\DomainValidated;
use Hypervel\Tenancy\Events\DomainVerificationExpired;
use Hypervel\Tenancy\Events\DomainVerified;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Support\ModelPersistence;

class CustomDomainChecker
{
    /**
     * The immutable inputs used by a DNS lookup.
     *
     * @var list<string>
     */
    private const array CHECK_INPUT_COLUMNS = [
        'platform_domain_key',
        'domain',
        'verification_token',
        'type',
    ];

    /**
     * The fields a DNS outcome may write.
     *
     * Keep this list beside the inputs because every written field must
     * participate in the pre-I/O state comparison.
     *
     * @var list<string>
     */
    private const array CHECK_WRITE_COLUMNS = [
        'is_verified',
        'verified_at',
        'is_validated',
        'validated_at',
        'activated_at',
        'verification_checked_at',
        'verification_outcome',
        'validation_outcome',
        'verification_failures',
        'disabled_at',
    ];

    /**
     * Create the custom-domain checker.
     */
    public function __construct(
        protected DnsResolver $resolver,
        protected Repository $config,
        protected Dispatcher $events,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Check and advance custom-domain ownership proof.
     */
    public function verify(TenantDomain $domain): TenantDomain
    {
        [$current, $snapshot] = $this->snapshot($domain, 'verify');

        return $this->apply(
            $current,
            $snapshot,
            verification: $this->lookUpVerification($current),
        );
    }

    /**
     * Check and advance custom-domain routing proof.
     */
    public function validate(TenantDomain $domain): TenantDomain
    {
        [$current, $snapshot] = $this->snapshot($domain, 'validate');

        return $this->apply(
            $current,
            $snapshot,
            validation: $this->lookUpValidation($current),
        );
    }

    /**
     * Recheck and enable a disabled custom domain.
     */
    public function enable(TenantDomain $domain): TenantDomain
    {
        [$current, $snapshot] = $this->snapshot($domain, 'enable');

        if ($current->disabled_at === null) {
            return $current;
        }

        return $this->apply(
            $current,
            $snapshot,
            verification: $this->lookUpVerification($current),
            validation: $this->lookUpValidation($current),
            enabling: true,
        );
    }

    /**
     * Recheck an enabled custom domain.
     */
    public function check(TenantDomain $domain): TenantDomain
    {
        [$current, $snapshot] = $this->snapshot($domain, 'check');

        if ($current->disabled_at !== null) {
            return $current;
        }

        return $this->apply(
            $current,
            $snapshot,
            verification: $this->lookUpVerification($current),
            validation: $this->lookUpValidation($current),
        );
    }

    /**
     * Recheck every due custom domain.
     */
    public function checkDue(): int
    {
        $checked = 0;
        $cutoff = CarbonImmutable::now()->subHours(
            $this->config->integer(
                'tenancy.domains.reverify_after_hours',
            ),
        );

        $this->tenancy->withoutTenantScope(
            function () use (&$checked, $cutoff): void {
                // A lagging replica can select a domain again before its next check is due.
                TenantDomain::query()
                    ->requireWriter()
                    // Skip DNS for frozen tenants. The locked check in apply() remains authoritative.
                    ->whereHas(
                        'tenant',
                        static fn (Builder $query): Builder => $query
                            ->where(
                                'status',
                                '!=',
                                TenantStatus::Archived,
                            )
                            ->where(
                                function (Builder $query): void {
                                    $query->where(
                                        'status',
                                        '!=',
                                        TenantStatus::Provisioning,
                                    );
                                    $query->orWhereNull(
                                        'imported_manifest_hash',
                                    );
                                },
                            ),
                    )
                    ->where(function (Builder $query) use ($cutoff): void {
                        $query->whereNull('platform_domain_key');
                        $query->whereNull('disabled_at');
                        $query->where(
                            function (Builder $query) use ($cutoff): void {
                                $query->whereNull('verification_checked_at');
                                $query->orWhere(
                                    'verification_checked_at',
                                    '<=',
                                    $cutoff,
                                );
                            },
                        );
                    })
                    ->chunkById(
                        100,
                        function (Collection $domains) use (&$checked): void {
                            foreach ($domains as $domain) {
                                /** @var TenantDomain $domain */
                                try {
                                    $this->check($domain);
                                } catch (ModelNotFoundException $exception) {
                                    // A domain, or its tenant, may be deleted while a DNS lookup is in flight.
                                    if (($exception->getModel() === $domain::class && $exception->getIds() === [$domain->getKey()])
                                        || ($exception->getModel() === $domain->tenant()->getRelated()::class && $exception->getIds() === [$domain->tenant_id])) {
                                        continue;
                                    }

                                    throw $exception;
                                }

                                ++$checked;
                            }
                        },
                    );
            },
        );

        return $checked;
    }

    /**
     * Read the authoritative state used by one DNS lookup.
     *
     * @return array{TenantDomain, array<string, mixed>}
     */
    protected function snapshot(
        TenantDomain $domain,
        string $operation,
    ): array {
        /** @var TenantDomain $current */
        $current = $domain->newQuery()
            ->requireWriter()
            ->findOrFail($domain->getKey());

        if ($current->isPlatformManaged()) {
            throw InvalidDomainException::customOnly($operation);
        }

        return [$current, $this->state($current)];
    }

    /**
     * Look up the domain's ownership proof in DNS.
     */
    protected function lookUpVerification(TenantDomain $domain): DnsVerificationOutcome
    {
        // DNS answers can take seconds; the snapshot query's session is not needed meanwhile.
        ConnectionResolver::releaseIdleConnections();

        return $this->resolver->verify(
            $domain->domain,
            (string) $domain->verificationToken(),
        );
    }

    /**
     * Look up the domain's routing proof in DNS.
     */
    protected function lookUpValidation(TenantDomain $domain): DnsValidationOutcome
    {
        ConnectionResolver::releaseIdleConnections();

        return $this->resolver->validate(
            $domain->domain,
            $domain->type,
        );
    }

    /**
     * Apply an outcome only when the checked state is still current.
     *
     * @param array<string, mixed> $snapshot
     */
    protected function apply(
        TenantDomain $domain,
        array $snapshot,
        ?DnsVerificationOutcome $verification = null,
        ?DnsValidationOutcome $validation = null,
        bool $enabling = false,
    ): TenantDomain {
        $connection = $domain->getConnection();

        return $connection->transaction(function () use (
            $domain,
            $snapshot,
            $verification,
            $validation,
            $enabling,
            $connection,
        ): TenantDomain {
            /** @var Tenant $owner */
            $owner = $domain->tenant()
                ->getRelated()
                ->newQuery()
                ->lockForUpdate()
                ->findOrFail($domain->tenant_id);

            /** @var TenantDomain $locked */
            $locked = $domain->newQuery()
                ->lockForUpdate()
                ->findOrFail($domain->getKey());

            if (
                Tenant::isWriteFrozenState(
                    $owner->status,
                    $owner->imported_manifest_hash,
                )
                || $this->state($locked) !== $snapshot
            ) {
                return $locked;
            }

            $wasVerified = $locked->is_verified;
            $wasValidated = $locked->is_validated;
            $wasDisabled = $locked->disabled_at !== null;
            $now = CarbonImmutable::now();

            if ($verification !== null) {
                $locked->verification_checked_at = $now;
                $locked->verification_outcome = $verification;

                if ($verification === DnsVerificationOutcome::Verified) {
                    $locked->is_verified = true;
                    $locked->verified_at = $now;
                }
            }

            if ($validation !== null) {
                $locked->validation_outcome = $validation;

                if ($validation === DnsValidationOutcome::Valid) {
                    $locked->is_validated = true;
                    $locked->validated_at = $now;
                }
            }

            $completeSuccess = $verification
                === DnsVerificationOutcome::Verified
                && $validation === DnsValidationOutcome::Valid;
            $authoritativeFailure = (
                $verification?->isAuthoritativeFailure() ?? false
            ) || (
                $validation?->isAuthoritativeFailure() ?? false
            );
            $expired = false;

            if ($enabling && $completeSuccess) {
                $locked->disabled_at = null;
                $locked->verification_failures = 0;
                $locked->activated_at = null;
            } elseif ($completeSuccess) {
                $locked->verification_failures = 0;
            } elseif ($authoritativeFailure && ! $wasDisabled) {
                ++$locked->verification_failures;

                if (
                    $locked->verification_failures
                    >= $this->config->integer(
                        'tenancy.domains.disable_after_failures',
                    )
                ) {
                    $locked->disabled_at = $now;
                    $locked->activated_at = null;
                    $expired = true;
                }
            }

            ModelPersistence::save($locked);

            $becameVerified = ! $wasVerified && $locked->is_verified;
            $becameValidated = ! $wasValidated && $locked->is_validated;
            $becameEnabled = $wasDisabled
                && $locked->disabled_at === null;

            $connection->afterCommit(function () use (
                $locked,
                $becameVerified,
                $becameValidated,
                $becameEnabled,
                $expired,
            ): void {
                if (
                    $becameVerified
                    && $this->events->hasListeners(DomainVerified::class)
                ) {
                    $this->events->dispatch(new DomainVerified($locked));
                }

                if (
                    $becameValidated
                    && $this->events->hasListeners(DomainValidated::class)
                ) {
                    $this->events->dispatch(new DomainValidated($locked));
                }

                if (
                    $becameEnabled
                    && $this->events->hasListeners(DomainEnabled::class)
                ) {
                    $this->events->dispatch(new DomainEnabled($locked));
                }

                if (
                    $expired
                    && $this->events->hasListeners(
                        DomainVerificationExpired::class,
                    )
                ) {
                    $this->events->dispatch(
                        new DomainVerificationExpired($locked),
                    );
                }
            });

            return $locked;
        });
    }

    /**
     * Return the state that makes a DNS result current.
     *
     * @return array<string, mixed>
     */
    protected function state(TenantDomain $domain): array
    {
        $state = [];

        foreach ([
            ...self::CHECK_INPUT_COLUMNS,
            ...self::CHECK_WRITE_COLUMNS,
        ] as $column) {
            $state[$column] = $domain->getRawOriginal($column);
        }

        return $state;
    }
}
