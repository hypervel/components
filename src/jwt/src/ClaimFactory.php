<?php

declare(strict_types=1);

namespace Hypervel\Jwt;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Jwt\Contracts\JwtSubject;
use Hypervel\Jwt\Exceptions\JwtException;
use Hypervel\Jwt\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\Facades\Date;

use function array_diff_key;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function hash;
use function hash_equals;
use function implode;
use function is_object;
use function method_exists;
use function sort;

class ClaimFactory
{
    /**
     * Claims that belong to a single token and are rebuilt when it is refreshed.
     */
    protected const array MANAGED_REFRESH_CLAIMS = ['iat', 'nbf', 'exp', 'jti'];

    /**
     * Identity claims derived from the user and provider.
     */
    protected const array RESERVED_CUSTOM_CLAIMS = ['sub', 'prv'];

    /**
     * @var array<string, string>
     */
    protected static array $subjectModelHashes = [];

    protected ?string $issuer;

    protected bool $lockSubject;

    /**
     * Create a new claim factory.
     */
    public function __construct(
        Repository $config,
        protected ?TenancyIntegration $tenancy = null,
    ) {
        $issuer = $config->nullableString('jwt.issuer');

        $this->issuer = ($issuer === null || $issuer === '') ? null : $issuer;
        $this->lockSubject = $config->boolean('jwt.lock_subject');
    }

    /**
     * Build claims for a newly issued token.
     *
     * @param array<string, mixed> $customClaims
     * @return array<string, mixed>
     */
    public function make(
        Authenticatable $user,
        UserProvider $provider,
        ?int $ttl,
        array $customClaims = [],
    ): array {
        $claims = [
            'sub' => $this->subjectIdentifier($user),
        ];

        if ($this->lockSubject && method_exists($provider, 'getModel')) {
            $claims['prv'] = $this->subjectModelHash($provider->getModel());
        }

        if ($this->tenancy !== null) {
            $tenantKey = $this->tenancy->claimForUser($user);

            if ($tenantKey !== null) {
                $claims[TenancyIntegration::TENANT_CLAIM] = $tenantKey;
            }
        }

        if ($user instanceof JwtSubject) {
            $subjectClaims = $user->getJwtCustomClaims();
            $this->rejectReservedCustomClaims($subjectClaims);

            $claims = array_merge($claims, $subjectClaims);
        }

        $this->rejectReservedCustomClaims($customClaims);

        return $this->withDefaults(array_merge($claims, $customClaims), $ttl);
    }

    /**
     * Build claims for a refreshed token.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string> $persistentClaims
     * @param array<string, mixed> $customClaims
     * @return array<string, mixed>
     */
    public function refresh(
        array $payload,
        ?int $ttl,
        bool $refreshIssuedAt,
        bool $resetClaims,
        array $persistentClaims,
        array $customClaims = [],
    ): array {
        $carried = $resetClaims
            ? array_intersect_key($payload, array_flip($persistentClaims))
            : $payload;

        $this->rejectReservedCustomClaims($customClaims);

        $claims = array_merge(
            array_diff_key($carried, array_flip(self::MANAGED_REFRESH_CLAIMS)),
            $refreshIssuedAt ? [] : ['iat' => $payload['iat']],
            $customClaims,
            ['sub' => $payload['sub']],
        );

        if (array_key_exists('prv', $payload)) {
            $claims['prv'] = $payload['prv'];
        }

        if ($this->tenancy !== null) {
            $claims = $this->tenancy->carryTenantClaim($payload, $claims);
        }

        return $this->withDefaults($claims, $ttl);
    }

    /**
     * Determine the subject identifier for a user.
     */
    public function subjectIdentifier(Authenticatable $user): mixed
    {
        return $user instanceof JwtSubject
            ? $user->getJwtIdentifier()
            : $user->getAuthIdentifier();
    }

    /**
     * Check whether a decoded token belongs to the configured provider model.
     *
     * @param array<string, mixed> $payload
     */
    public function subjectMatchesProvider(array $payload, UserProvider $provider): bool
    {
        if (! $this->lockSubject || ! method_exists($provider, 'getModel')) {
            return true;
        }

        $model = $provider->getModel();

        return isset($payload['prv'])
            && hash_equals($this->subjectModelHash($model), (string) $payload['prv']);
    }

    /**
     * Reject custom claims owned by the package.
     *
     * @param array<string, mixed> $claims
     */
    protected function rejectReservedCustomClaims(array $claims): void
    {
        $reservedClaims = $this->tenancy !== null
            ? [...self::RESERVED_CUSTOM_CLAIMS, ...$this->tenancy->reservedClaims()]
            : self::RESERVED_CUSTOM_CLAIMS;

        $reserved = array_intersect(array_keys($claims), $reservedClaims);

        if ($reserved !== []) {
            sort($reserved);

            throw new JwtException('Custom JWT claims may not override reserved claims: ' . implode(', ', $reserved) . '.');
        }
    }

    /**
     * Stamp standard claims, then apply caller claims on top.
     *
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    protected function withDefaults(array $claims, ?int $ttl): array
    {
        JwtLifetime::validateTokenTtl($ttl);
        $now = Date::now();

        $defaults = [
            'iat' => $now->getTimestamp(),
            'nbf' => $now->getTimestamp(),
        ];

        if ($ttl !== null) {
            $defaults['exp'] = $now->addMinutes($ttl)->getTimestamp();
        }

        if ($this->issuer !== null) {
            $defaults['iss'] = $this->issuer;
        }

        return array_merge($defaults, $claims);
    }

    /**
     * Hash the subject model class.
     */
    protected function subjectModelHash(string|object $model): string
    {
        $class = is_object($model) ? $model::class : $model;

        return static::$subjectModelHashes[$class] ??= hash('xxh128', $class);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$subjectModelHashes = [];
    }
}
