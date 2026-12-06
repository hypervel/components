<?php

declare(strict_types=1);

namespace Hypervel\Ssh\FanOut;

use Closure;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\PublicKey;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use InvalidArgumentException;
use SensitiveParameter;

use function Hypervel\Coroutine\parallel;
use function is_finite;
use function is_string;
use function min;

class PendingPool
{
    protected ?int $concurrency = null;

    /**
     * @var array<int, Closure(PendingConnection): void>
     */
    protected array $configurers = [];

    /**
     * @param iterable<int|string, SshTarget|string> $targets
     */
    public function __construct(
        protected SshManager $manager,
        protected iterable $targets,
    ) {
    }

    /**
     * Set the maximum concurrent hosts.
     */
    public function concurrency(int $concurrency): static
    {
        if ($concurrency <= 0) {
            throw new InvalidArgumentException('SSH fan-out concurrency must be positive.');
        }

        $this->concurrency = $concurrency;

        return $this;
    }

    /**
     * Set the SSH username for every target.
     */
    public function as(string $username): static
    {
        return $this->configure(function (PendingConnection $connection) use ($username): void {
            $connection->as($username);
        });
    }

    /**
     * Set the SSH port for every target.
     */
    public function port(int $port): static
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('SSH ports must be between 1 and 65535.');
        }

        return $this->configure(function (PendingConnection $connection) use ($port): void {
            $connection->port($port);
        });
    }

    /**
     * Set the SSH credential for every target.
     */
    public function using(Credential $credential): static
    {
        return $this->configure(function (PendingConnection $connection) use ($credential): void {
            $connection->using($credential);
        });
    }

    /**
     * Authenticate every target using a private key.
     */
    public function usingKey(
        #[SensitiveParameter]
        PrivateKey|string $privateKey,
        ?PublicKey $publicKey = null,
        #[SensitiveParameter]
        ?string $passphrase = null,
    ): static {
        if ($privateKey instanceof PrivateKey && $passphrase !== null) {
            throw new InvalidArgumentException('An SSH private-key passphrase may only be supplied with raw key contents.');
        }

        $credential = new PrivateKeyCredential(
            is_string($privateKey) ? PrivateKey::fromString($privateKey, $passphrase) : $privateKey,
            $publicKey,
        );

        return $this->using($credential);
    }

    /**
     * Authenticate every target using a password.
     */
    public function usingPassword(#[SensitiveParameter] string $password): static
    {
        return $this->using(new PasswordCredential($password));
    }

    /**
     * Authenticate every target using the worker SSH agent.
     */
    public function usingAgent(): static
    {
        return $this->using(new AgentCredential);
    }

    /**
     * Set the neutral group scope key for every target.
     */
    public function group(?string $group): static
    {
        return $this->configure(function (PendingConnection $connection) use ($group): void {
            $connection->group($group);
        });
    }

    /**
     * Set per-call governance limit overrides for every target.
     */
    public function limits(
        ?GovernanceLimits $limits = null,
        ?int $perTarget = null,
        ?int $perGroup = null,
        ?int $rate = null,
        ?int $rateWindow = null,
        ?int $fanout = null,
    ): static {
        return $this->configure(function (PendingConnection $connection) use ($limits, $perTarget, $perGroup, $rate, $rateWindow, $fanout): void {
            $connection->limits($limits, $perTarget, $perGroup, $rate, $rateWindow, $fanout);
        });
    }

    /**
     * Verify every target against a pinned host-key fingerprint.
     */
    public function verifyFingerprint(HostKeyFingerprint|string $fingerprint): static
    {
        return $this->configure(function (PendingConnection $connection) use ($fingerprint): void {
            $connection->verifyFingerprint($fingerprint);
        });
    }

    /**
     * Accept new host keys for every target.
     */
    public function acceptNewHostKeys(): static
    {
        return $this->configure(function (PendingConnection $connection): void {
            $connection->acceptNewHostKeys();
        });
    }

    /**
     * Disable host-key verification for every target.
     */
    public function withoutHostKeyVerification(): static
    {
        return $this->configure(function (PendingConnection $connection): void {
            $connection->withoutHostKeyVerification();
        });
    }

    /**
     * Set the connection timeout for every target.
     */
    public function connectTimeout(float $seconds): static
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('SSH connection timeouts must be finite and positive.');
        }

        return $this->configure(function (PendingConnection $connection) use ($seconds): void {
            $connection->connectTimeout($seconds);
        });
    }

    /**
     * Set the authentication timeout for every target.
     */
    public function authTimeout(float $seconds): static
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('SSH authentication timeouts must be finite and positive.');
        }

        return $this->configure(function (PendingConnection $connection) use ($seconds): void {
            $connection->authTimeout($seconds);
        });
    }

    /**
     * Set the command timeout for every target.
     */
    public function timeout(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('SSH command timeouts must be positive.');
        }

        return $this->configure(function (PendingConnection $connection) use ($seconds): void {
            $connection->timeout($seconds);
        });
    }

    /**
     * Set the read timeout for every target.
     */
    public function readTimeout(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('SSH channel read timeouts must be positive.');
        }

        return $this->configure(function (PendingConnection $connection) use ($seconds): void {
            $connection->readTimeout($seconds);
        });
    }

    /**
     * Configure SSH algorithms for every target.
     */
    public function algorithms(callable|SshAlgorithms $algorithms): static
    {
        return $this->configure(function (PendingConnection $connection) use ($algorithms): void {
            $connection->algorithms($algorithms);
        });
    }

    /**
     * Run a command on every target.
     *
     * @return array<int|string, CommandResult>
     */
    public function run(string $command): array
    {
        $connections = [];
        $fanoutLimits = [];

        foreach ($this->targets as $key => $target) {
            $connections[$key] = $connection = $this->connection($target);

            if ($this->concurrency === null) {
                $fanout = $this->manager->governor()->resolveLimits($connection)->fanout;

                if ($fanout !== null && $fanout > 0) {
                    $fanoutLimits[] = $fanout;
                }
            }
        }

        $concurrency = $this->concurrency
            ?? ($fanoutLimits === [] ? $this->manager->defaultFanOutConcurrency() : min($fanoutLimits));
        $operations = [];

        foreach ($connections as $key => $connection) {
            $operations[$key] = fn (): CommandResult => $connection->run($command);
        }

        // The governance policies may have queried; each target connects in its own coroutine.
        ConnectionResolver::releaseIdleConnections();

        return parallel($operations, $concurrency);
    }

    /**
     * Add a pending-connection configurer.
     *
     * @param Closure(PendingConnection): void $callback
     */
    protected function configure(Closure $callback): static
    {
        $this->configurers[] = $callback;

        return $this;
    }

    /**
     * Build a configured pending connection for a target.
     */
    protected function connection(SshTarget|string $target): PendingConnection
    {
        $connection = $target instanceof PendingConnection ? clone $target : $this->manager->to($target);

        foreach ($this->configurers as $configurer) {
            $configurer($connection);
        }

        return $connection;
    }
}
