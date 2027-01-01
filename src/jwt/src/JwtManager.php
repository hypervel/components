<?php

declare(strict_types=1);

namespace Hypervel\Jwt;

use DateTimeImmutable;
use Hypervel\Contracts\Container\Container;
use Hypervel\Jwt\Contracts\BlacklistContract;
use Hypervel\Jwt\Contracts\ManagerContract;
use Hypervel\Jwt\Contracts\ProviderContract;
use Hypervel\Jwt\Contracts\TemporalValidation;
use Hypervel\Jwt\Contracts\ValidationContract;
use Hypervel\Jwt\Exceptions\JwtException;
use Hypervel\Jwt\Exceptions\TokenBlacklistedException;
use Hypervel\Jwt\Exceptions\TokenExpiredException;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Jwt\Providers\Lcobucci;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Manager;
use Hypervel\Support\Str;
use SensitiveParameter;
use UnitEnum;

use function array_key_exists;

class JwtManager extends Manager implements ManagerContract
{
    protected ?BlacklistContract $blacklist = null;

    protected bool $blacklistEnabled = false;

    private readonly ?int $ttl;

    private readonly ?int $refreshTtl;

    private readonly int $leeway;

    /**
     * @var array<string, ValidationContract>
     */
    protected array $validations = [];

    /**
     * Create a new manager instance.
     */
    public function __construct(
        Container $container,
        protected ClaimFactory $claimFactory,
    ) {
        parent::__construct($container);

        $this->blacklistEnabled = $this->config->boolean('jwt.blacklist_enabled');
        $this->ttl = $this->config->nullableInteger('jwt.ttl');
        $this->refreshTtl = $this->config->nullableInteger('jwt.refresh_ttl');
        $this->leeway = $this->config->integer('jwt.leeway');

        JwtLifetime::validateTokenTtl($this->ttl);
        JwtLifetime::validateRefreshWindow($this->refreshTtl, $this->leeway);
    }

    /**
     * Create an instance of the Lcobucci JWT Driver.
     */
    public function createLcobucciDriver(): Lcobucci
    {
        return new Lcobucci(
            (string) $this->config->nullableString('jwt.secret'),
            $this->config->string('jwt.algo'),
            $this->config->array('jwt.keys'),
        );
    }

    /**
     * Get a JWT provider driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): ProviderContract
    {
        return parent::driver($driver);
    }

    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('jwt.driver');
    }

    /**
     * Encode a payload into a token.
     */
    public function encode(array $payload): string
    {
        if ($this->blacklistEnabled && ! array_key_exists('jti', $payload)) {
            $payload['jti'] = (string) Str::uuid();
        }

        return $this->driver()->encode($payload);
    }

    /**
     * Decode a token into its payload.
     */
    public function decode(#[SensitiveParameter] string $token, bool $validate = true, bool $checkBlacklist = true): array
    {
        $payload = $this->driver()->decode($token);

        if ($validate) {
            $this->validatePayload($payload);
        }

        if ($this->blacklistEnabled && $checkBlacklist && $this->blacklist()->has($payload)) {
            throw new TokenBlacklistedException('The token has been blacklisted');
        }

        return $payload;
    }

    /**
     * Run the configured validations against a decoded payload.
     *
     * @param array<string, mixed> $payload
     */
    protected function validatePayload(array $payload, bool $refresh = false): void
    {
        foreach ($this->config->array('jwt.validations') as $validation) {
            $validation = $this->getValidation($validation);

            if ($refresh && $validation instanceof TemporalValidation) {
                continue;
            }

            $validation->validate($payload);
        }
    }

    /**
     * Get the cached validation instance for the given class.
     */
    protected function getValidation(string $class): ValidationContract
    {
        if ($validation = ($this->validations[$class] ?? null)) {
            return $validation;
        }

        return $this->validations[$class] = $this->container->make($class, ['config' => $this->config->array('jwt')]);
    }

    /**
     * Refresh a token.
     */
    public function refresh(
        #[SensitiveParameter]
        string $token,
        bool $forceForever = false,
        bool $resetClaims = false,
        array $customClaims = [],
        int|false|null $ttl = false,
    ): string {
        $payload = $this->decodeForRefresh($token);
        $this->validateRefreshWindow($payload);

        $claims = $this->claimFactory->refresh(
            payload: $payload,
            ttl: $ttl === false ? $this->ttl : $ttl,
            refreshIssuedAt: $this->config->boolean('jwt.refresh_iat'),
            resetClaims: $resetClaims,
            persistentClaims: $this->config->array('jwt.persistent_claims'),
            customClaims: $customClaims,
        );

        $newToken = $this->encode($claims);

        if ($this->blacklistEnabled) {
            $this->invalidatePayload($payload, $forceForever);
        }

        return $newToken;
    }

    /**
     * Decode a token for refresh.
     *
     * @return array<string, mixed>
     */
    protected function decodeForRefresh(#[SensitiveParameter] string $token): array
    {
        $payload = $this->driver()->decode($token);

        $this->validatePayload($payload, refresh: true);

        if ($this->blacklistEnabled && $this->blacklist()->has($payload)) {
            throw new TokenBlacklistedException('The token has been blacklisted');
        }

        return $payload;
    }

    /**
     * Invalidate a token.
     */
    public function invalidate(#[SensitiveParameter] string $token, bool $forceForever = false): void
    {
        if (! $this->blacklistEnabled) {
            throw new JwtException('You must have the blacklist enabled to invalidate a token.');
        }

        $this->invalidatePayload($this->decode($token, false, false), $forceForever);
    }

    /**
     * Add an already-decoded payload to the blacklist.
     *
     * @param array<string, mixed> $payload
     */
    protected function invalidatePayload(array $payload, bool $forceForever = false): void
    {
        $persisted = $forceForever
            ? $this->blacklist()->addForever($payload)
            : $this->blacklist()->add($payload);

        if (! $persisted) {
            throw new JwtException('Unable to invalidate token because the blacklist write failed.');
        }
    }

    /**
     * Validate that the token is still refreshable.
     *
     * @param array<string, mixed> $payload
     */
    protected function validateRefreshWindow(array $payload): void
    {
        $issuedAt = $payload['iat'] ?? null;

        // Blacklist retention for missing iat payloads depends on this rejection
        // preceding the infinite-refresh return.
        if ($issuedAt === null) {
            throw new TokenInvalidException('Issued At (iat) claim is required to refresh a token.');
        }

        if ($this->refreshTtl === null) {
            return;
        }

        // Blacklist retention adds the same leeway to this deadline, so revocations
        // outlive every refresh attempt they must block.
        $refreshableUntil = DateTimeImmutable::createFromTimestamp(
            $issuedAt + ($this->refreshTtl * 60) + $this->leeway
        );

        if (Date::now() > $refreshableUntil) {
            throw new TokenExpiredException('Token has expired and can no longer be refreshed');
        }
    }

    /**
     * Determine if the blacklist is enabled.
     */
    public function hasBlacklistEnabled(): bool
    {
        return $this->blacklistEnabled;
    }

    /**
     * Get the blacklist instance.
     */
    public function blacklist(): BlacklistContract
    {
        return $this->blacklist ??= $this->container->make(BlacklistContract::class);
    }
}
