<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Pool;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use LogicException;
use Throwable;

use function array_map;
use function array_replace;
use function hash;
use function json_encode;
use function spl_object_id;

class PoolManager
{
    /**
     * @var array<string, SshPool>
     */
    protected array $pools = [];

    protected int $sessionReservations = 0;

    /**
     * Create an SSH pool manager.
     */
    public function __construct(
        protected Container $container,
        protected Repository $config,
    ) {
    }

    /**
     * Get or create a pool for the pending connection identity.
     */
    public function pool(PendingConnection $connection, Driver $driver, string $profile = 'default'): SshPool
    {
        $key = $this->key($connection, $profile);

        if (isset($this->pools[$key])) {
            return $this->pools[$key];
        }

        return $this->pools[$key] = new SshPool(
            container: $this->container,
            name: $key,
            poolManager: $this,
            pendingConnection: $connection->physicalRecipe(),
            driver: $driver,
            config: $this->profileConfig($profile),
        );
    }

    /**
     * Get the stable pool key for a pending connection identity.
     */
    public function key(PendingConnection $connection, string $profile = 'default'): string
    {
        return hash('sha256', json_encode([
            'route' => $this->identity($connection),
            'profile' => $profile,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Get the worker-local context key for a pending connection identity.
     */
    public function contextKey(PendingConnection $connection, ?string $profile = 'default'): string
    {
        return hash('sha256', json_encode([
            'route' => $this->identity($connection, includeVerifierIdentity: true),
            'profile' => $profile,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Determine whether the full route has a stable warm-pool identity.
     */
    public function supportsPooling(PendingConnection $connection): bool
    {
        if ($connection->hostKeyVerifier() !== null) {
            return false;
        }

        foreach ($connection->bastions() as $bastion) {
            if (! $this->supportsPooling($bastion)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reserve one worker-wide pooled SSH session slot.
     */
    public function tryReserveSession(): bool
    {
        $maxSessions = $this->config->integer('ssh.max_pooled_sessions');

        if ($maxSessions > 0 && $this->sessionReservations >= $maxSessions) {
            return false;
        }

        ++$this->sessionReservations;

        return true;
    }

    /**
     * Release one worker-wide pooled SSH session slot.
     */
    public function releaseSessionReservation(): void
    {
        if ($this->sessionReservations <= 0) {
            throw new LogicException('Cannot release an SSH pooled session reservation that is not held.');
        }

        --$this->sessionReservations;
    }

    /**
     * Forget an unused pool when it is still registered under its key.
     */
    public function forget(string $key, SshPool $pool): void
    {
        if (($this->pools[$key] ?? null) === $pool) {
            unset($this->pools[$key]);
        }
    }

    /**
     * Remove all SSH pools and close their connections.
     *
     * Closes worker-shared pools; connections already checked out by
     * concurrent coroutines are destroyed on release.
     */
    #[BootOrTestsOnly]
    public function purgeAll(): void
    {
        $pools = $this->pools;
        $this->pools = [];
        $firstException = null;

        foreach ($pools as $pool) {
            try {
                $pool->close();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Get the worker's reserved session count, including pending creation.
     */
    public function getSessionReservationCount(): int
    {
        return $this->sessionReservations;
    }

    /**
     * Evict one session from the idle pool with the oldest release time.
     */
    public function evictOneIdleSession(): bool
    {
        $candidate = null;

        foreach ($this->pools as $pool) {
            if ($pool->getIdleCount() === 0) {
                continue;
            }

            if ($candidate === null || $pool->lastReleaseAt() < $candidate->lastReleaseAt()) {
                $candidate = $pool;
            }
        }

        if ($candidate === null) {
            return false;
        }

        return $candidate->evictOneIdleConnection();
    }

    /**
     * Get merged pool config for a named profile.
     *
     * @return array<string, mixed>
     */
    protected function profileConfig(string $profile): array
    {
        $default = $this->config->array('ssh.pools.default');
        $profileConfig = $profile === 'default'
            ? []
            : $this->config->array("ssh.pools.{$profile}", []);

        return array_replace($default, $profileConfig);
    }

    /**
     * Build the recursive physical identity for one SSH route.
     *
     * @return array<string, mixed>
     */
    protected function identity(
        PendingConnection $connection,
        bool $includeVerifierIdentity = false,
        bool $includeEstablishmentTimeouts = false,
    ): array {
        $algorithms = $connection->getAlgorithms()
            ?? SshAlgorithms::fromArray($this->config->array('ssh.algorithms'))
            ?? new SshAlgorithms;
        $hostKeyPolicy = $connection->hostKeyPolicy()
            ?? ($connection->hostKeyFingerprint() !== null
                ? HostKeyPolicy::Strict
                : $this->config->enum('ssh.host_key.policy', HostKeyPolicy::class));
        $identity = [
            'host' => $connection->host(),
            'port' => $connection->getPort(),
            'username' => $connection->username(),
            'credential' => $connection->credential()?->fingerprintForPooling() ?? 'none',
            'group' => $connection->getGroup(),
            'host_key_policy' => $hostKeyPolicy->value,
            'host_key_fingerprint' => $connection->hostKeyFingerprint()?->sha256(),
            'algorithms' => $algorithms->cacheKey(),
            'bastions' => array_map(
                fn (PendingConnection $bastion): array => $this->identity(
                    $bastion,
                    $includeVerifierIdentity,
                    includeEstablishmentTimeouts: true,
                ),
                $connection->bastions(),
            ),
        ];

        if ($includeVerifierIdentity) {
            $identity['host_key_verifier'] = $connection->hostKeyVerifier() === null
                ? null
                : spl_object_id($connection->hostKeyVerifier());
        }

        if ($includeEstablishmentTimeouts) {
            $identity['connect_timeout'] = $connection->getConnectTimeout();
            $identity['auth_timeout'] = $connection->getAuthTimeout();
        }

        return $identity;
    }
}
