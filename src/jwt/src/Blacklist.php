<?php

declare(strict_types=1);

namespace Hypervel\Jwt;

use Carbon\CarbonInterface;
use Hypervel\Jwt\Contracts\BlacklistContract;
use Hypervel\Jwt\Contracts\StorageContract;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Date;
use InvalidArgumentException;

use function ceil;
use function is_int;
use function is_string;

class Blacklist implements BlacklistContract
{
    /**
     * Create a new blacklist instance.
     */
    public function __construct(
        protected readonly StorageContract $storage,
        protected ?int $refreshTTL,
        protected int $gracePeriod = 0,
        protected readonly int $leeway = 0,
        protected string $key = 'jti'
    ) {
        JwtLifetime::validateRefreshWindow($refreshTTL, $leeway);
        self::validateGracePeriod($gracePeriod);
    }

    /**
     * Add the token (jti claim) to the blacklist.
     */
    public function add(array $payload): bool
    {
        $expiration = $payload['exp'] ?? null;

        if ($expiration === null) {
            return $this->addForeverWithGracePeriod($payload);
        }

        $expiresAt = $this->timestamp($expiration)->addSeconds($this->leeway);
        $issuedAt = $payload['iat'] ?? null;

        // Only a present iat can extend the boundary. Refresh rejects a missing iat
        // before reaching the infinite-refresh return, so expiration alone bounds acceptance.
        if ($issuedAt !== null) {
            if ($this->refreshTTL === null) {
                return $this->addForeverWithGracePeriod($payload);
            }

            $expiresAt = $expiresAt->max(
                $this->timestamp($issuedAt)->addMinutes($this->refreshTTL)->addSeconds($this->leeway)
            );
        }

        $expiresAt = $expiresAt->addMinute();
        $now = Date::now();

        // The unified boundary covers expiration acceptance and the refresh window,
        // each including leeway, so terminal tokens need no cache I/O.
        if ($expiresAt <= $now) {
            return true;
        }

        return $this->storage->add(
            $this->getKey($payload),
            ['valid_until' => $this->getGraceTimestamp()],
            // @phpstan-ignore argument.type (The expiration check above guarantees at least one minute after rounding up.)
            (int) ceil($now->diffInMinutes($expiresAt)) * 60,
        );
    }

    /**
     * Add the token (jti claim) to the blacklist indefinitely.
     */
    public function addForever(array $payload): bool
    {
        return $this->storage->forever($this->getKey($payload), 'forever');
    }

    /**
     * Add the token to the blacklist indefinitely after its grace period.
     *
     * @param array<string, mixed> $payload
     */
    protected function addForeverWithGracePeriod(array $payload): bool
    {
        return $this->storage->add($this->getKey($payload), ['valid_until' => $this->getGraceTimestamp()], null);
    }

    /**
     * Determine whether the token has been blacklisted.
     */
    public function has(array $payload): bool
    {
        $value = $this->storage->get($this->getKey($payload));

        if ($value === 'forever') {
            return true;
        }
        if (! $value) {
            return false;
        }

        return ! $this->timestamp($value['valid_until'])->isFuture();
    }

    /**
     * Remove the token (jti claim) from the blacklist.
     */
    public function remove(array $payload): void
    {
        $this->storage->destroy($this->getKey($payload));
    }

    /**
     * Remove all tokens from the blacklist.
     */
    public function clear(): void
    {
        $this->storage->flush();
    }

    /**
     * Get the timestamp when the blacklist comes into effect
     * This defaults to immediate (0 seconds).
     */
    protected function getGraceTimestamp(): int
    {
        return Date::now()->addSeconds($this->gracePeriod)->getTimestamp();
    }

    /**
     * Set the grace period.
     *
     * On the shared blacklist, runtime mutation affects every subsequent
     * request and races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setGracePeriod(int $gracePeriod): static
    {
        self::validateGracePeriod($gracePeriod);
        $this->gracePeriod = $gracePeriod;

        return $this;
    }

    private static function validateGracePeriod(int $gracePeriod): void
    {
        if ($gracePeriod < 0) {
            throw new InvalidArgumentException('jwt.blacklist_grace_period must be nonnegative seconds.');
        }
    }

    public function getGracePeriod(): int
    {
        return $this->gracePeriod;
    }

    /**
     * Get the unique key held within the blacklist.
     *
     * @param array<string, mixed> $payload
     */
    public function getKey(array $payload): string
    {
        $key = $payload[$this->key] ?? null;

        if (is_string($key) && $key !== '') {
            return $key;
        }

        if (is_int($key)) {
            return (string) $key;
        }

        throw new TokenInvalidException("Claim `{$this->key}` is missing or invalid in payload for blacklist");
    }

    /**
     * Set the unique key held within the blacklist.
     *
     * On the shared blacklist, runtime mutation affects every subsequent
     * request and races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Set the refresh time limit.
     *
     * On the shared blacklist, runtime mutation affects every subsequent
     * request and races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setRefreshTTL(?int $ttl): static
    {
        JwtLifetime::validateRefreshWindow($ttl, $this->leeway);
        $this->refreshTTL = $ttl;

        return $this;
    }

    /**
     * Get the refresh time limit.
     */
    public function getRefreshTTL(): ?int
    {
        return $this->refreshTTL;
    }

    /**
     * Create a date from a Unix timestamp.
     */
    protected function timestamp(int $timestamp): CarbonInterface
    {
        return Date::createFromTimestamp($timestamp);
    }
}
