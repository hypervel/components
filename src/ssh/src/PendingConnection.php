<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Events\DirectorySynced;
use Hypervel\Ssh\Events\FileTransferFailed;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\PublicKey;
use Hypervel\Ssh\Pool\PooledConnection;
use Hypervel\Ssh\Pool\SshPool;
use Hypervel\Ssh\Rsync\Rsync;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Support\EndpointParser;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Testing\SshFake;
use Hypervel\Ssh\Transfer\DirectorySyncPlanner;
use Hypervel\Ssh\Transfer\DirectorySyncResult;
use Hypervel\Ssh\Transfer\DirectoryUploadResult;
use Hypervel\Ssh\Transfer\LocalDirectory;
use Hypervel\Ssh\Transfer\RemoteDirectory;
use Hypervel\Ssh\Tunnel\LocalForward;
use Hypervel\Ssh\Tunnel\Tunnel;
use InvalidArgumentException;
use SensitiveParameter;
use SplFileInfo;
use Throwable;

use function array_map;
use function basename;
use function bin2hex;
use function count;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function is_finite;
use function is_string;
use function preg_match;
use function random_bytes;
use function rtrim;

class PendingConnection implements SshTarget
{
    protected const string CONTEXT_KEY_PREFIX = '__ssh.connection.';

    protected string $host;

    protected int $port = 22;

    protected ?string $username = null;

    protected ?Credential $credential = null;

    protected ?HostKeyFingerprint $hostKeyFingerprint = null;

    protected ?HostKeyPolicy $hostKeyPolicy = null;

    protected ?Closure $hostKeyVerifier = null;

    protected ?string $group = null;

    protected ?GovernanceLimits $governanceLimits = null;

    protected ?string $operationId = null;

    protected bool $operationIdExplicit = false;

    protected ?string $correlationId = null;

    protected bool $correlationIdExplicit = false;

    protected ?string $poolProfile = null;

    protected ?float $connectTimeout = null;

    protected ?float $authTimeout = null;

    protected ?int $commandTimeout = null;

    protected ?int $readTimeout = null;

    protected ?SshAlgorithms $algorithms = null;

    /**
     * @var array<int, self>
     */
    protected array $bastions = [];

    public function __construct(
        protected SshManager $manager,
        SshTarget|string $target,
    ) {
        if ($target instanceof SshTarget) {
            $host = $target->sshHost();
            $port = $target->sshPort();
            $this->username = $target->sshUsername();
            $this->credential = $target->sshCredential();
            $this->hostKeyFingerprint = $target->sshHostKeyFingerprint();
        } else {
            $host = $target;
            $port = $manager->defaultPort();
        }

        $this->host = $this->validateHost($host);
        $this->port = $this->validatePort($port);
    }

    /**
     * Set the SSH port.
     */
    public function port(int $port): static
    {
        $this->port = $this->validatePort($port);

        return $this;
    }

    /**
     * Set the SSH username.
     */
    public function as(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * Set the SSH credential.
     */
    public function using(Credential $credential): static
    {
        $this->credential = $credential;

        return $this;
    }

    /**
     * Authenticate using a private key.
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

        return $this->using(new PrivateKeyCredential(
            is_string($privateKey) ? PrivateKey::fromString($privateKey, $passphrase) : $privateKey,
            $publicKey,
        ));
    }

    /**
     * Authenticate using a password.
     */
    public function usingPassword(#[SensitiveParameter] string $password): static
    {
        return $this->using(new PasswordCredential($password));
    }

    /**
     * Authenticate using the SSH agent.
     */
    public function usingAgent(): static
    {
        return $this->using(new AgentCredential);
    }

    /**
     * Verify the server against a pinned host-key fingerprint.
     */
    public function verifyFingerprint(HostKeyFingerprint|string $fingerprint): static
    {
        $this->hostKeyFingerprint = is_string($fingerprint)
            ? HostKeyFingerprint::fromSha256($fingerprint)
            : $fingerprint;
        $this->hostKeyPolicy = HostKeyPolicy::Strict;
        $this->hostKeyVerifier = null;

        return $this;
    }

    /**
     * Accept new host keys on first sight.
     */
    public function acceptNewHostKeys(): static
    {
        $this->hostKeyPolicy = HostKeyPolicy::AcceptNew;
        $this->hostKeyFingerprint = null;
        $this->hostKeyVerifier = null;

        return $this;
    }

    /**
     * Disable host-key verification for this connection.
     */
    public function withoutHostKeyVerification(): static
    {
        $this->hostKeyPolicy = HostKeyPolicy::None;
        $this->hostKeyFingerprint = null;
        $this->hostKeyVerifier = null;

        return $this;
    }

    /**
     * Verify the server host key using a custom callback.
     *
     * @param callable(HostKeyFingerprint, self): bool $callback
     */
    public function verifyHostKeyUsing(callable $callback): static
    {
        $this->hostKeyVerifier = $callback instanceof Closure
            ? $callback
            : Closure::fromCallable($callback);
        $this->hostKeyPolicy = null;
        $this->hostKeyFingerprint = null;

        return $this;
    }

    /**
     * Route this connection through a bastion.
     */
    public function through(SshTarget|self|string $bastion): static
    {
        $this->bastions[] = $bastion instanceof self
            ? clone $bastion
            : $this->manager->to($bastion);

        return $this;
    }

    /**
     * Set the neutral group scope key.
     */
    public function group(?string $group): static
    {
        $this->group = $group;

        return $this;
    }

    /**
     * Set per-call governance limit overrides.
     */
    public function limits(
        ?GovernanceLimits $limits = null,
        ?int $perTarget = null,
        ?int $perGroup = null,
        ?int $rate = null,
        ?int $rateWindow = null,
        ?int $fanout = null,
    ): static {
        $this->governanceLimits = $limits ?? new GovernanceLimits(
            perTarget: $perTarget,
            perGroup: $perGroup,
            rate: $rate,
            rateWindow: $rateWindow,
            fanout: $fanout,
        );

        return $this;
    }

    /**
     * Set the operation identifier.
     */
    public function operationId(string $operationId): static
    {
        if ($operationId === '') {
            throw new InvalidArgumentException('SSH operation identifiers must not be empty.');
        }

        $this->operationId = $operationId;
        $this->operationIdExplicit = true;

        return $this;
    }

    /**
     * Set the audit correlation identifier.
     */
    public function correlationId(?string $correlationId): static
    {
        $this->correlationId = $correlationId;
        $this->correlationIdExplicit = true;

        return $this;
    }

    /**
     * Reuse this target through a named SSH pool profile.
     */
    public function pooled(string $profile = 'default'): static
    {
        if ($profile === '') {
            throw new InvalidArgumentException('SSH pool profile names must not be empty.');
        }

        $this->poolProfile = $profile;

        return $this;
    }

    /**
     * Force a fresh connection with no pool reuse.
     */
    public function fresh(): static
    {
        $this->poolProfile = null;

        return $this;
    }

    /**
     * Connect to the SSH target.
     */
    public function connect(): Session
    {
        return $this->connectForCheckout();
    }

    /**
     * Connect to the SSH target for one checked-out session.
     */
    protected function connectForCheckout(
        bool $rateGateAlreadyApplied = false,
        ?GovernanceLimits $limits = null,
        ?OperationContext $context = null,
    ): Session {
        $this->validatePoolTimeouts();

        $context ??= $this->operationContext();
        $group = $this->group;
        $hostKeyPolicy = $this->effectiveHostKeyPolicy();
        $governor = $this->manager->governor();
        $limits ??= $this->checkoutLimits();
        $usesPool = $this->poolProfile !== null
            && $this->manager->poolManager()->supportsPooling($this);
        $physicalRecipe = $usesPool ? null : $this->physicalRecipe();
        $driver = $this->manager->driver();
        $lease = $governor->acquire($this, $limits);
        $connection = null;
        $pool = null;
        $pooledConnection = null;

        try {
            $this->startLeaseRefresh($governor, $lease, $connection);

            if (! $usesPool) {
                $connection = $driver->connect($physicalRecipe, $context);
                $lease->ensureActive();
                $connection->dispatchSessionConnected($context, $hostKeyPolicy, reused: false);
                $lease->ensureActive();

                return new Session(
                    connection: $connection,
                    context: $context,
                    release: fn () => $this->releaseFreshConnection($connection, $lease, $context),
                    rateGate: fn () => $governor->gateRate($group, $limits),
                    lease: $lease,
                    rateGateAlreadyApplied: $rateGateAlreadyApplied,
                );
            }

            $pool = $this->manager
                ->poolManager()
                ->pool($this, $driver, $this->poolProfile);

            // Borrowing can wait for another holder to return an SSH connection; a fresh connect
            // releases sessions through its deadline instead.
            ConnectionResolver::releaseIdleConnections();
            $borrowedConnection = $pool->borrow();

            if (! $borrowedConnection instanceof PooledConnection) {
                $pool->discard($borrowedConnection);

                throw new SshException('The SSH pool returned an unexpected connection type.');
            }

            $pooledConnection = $borrowedConnection;
            $lease->ensureActive();
            [$connection, $reused] = $pooledConnection->checkout($context);
            $lease->ensureActive();
            $connection->dispatchSessionConnected($context, $hostKeyPolicy, $reused);
            $lease->ensureActive();

            return new Session(
                connection: $connection,
                context: $context,
                release: fn () => $this->releasePooledConnection($pool, $pooledConnection, $connection, $lease, $context),
                rateGate: fn () => $governor->gateRate($group, $limits),
                lease: $lease,
                rateGateAlreadyApplied: $rateGateAlreadyApplied,
            );
        } catch (Throwable $exception) {
            try {
                $lease->stopRefreshing();
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            try {
                if ($pool !== null && $pooledConnection !== null) {
                    $pool->discard($pooledConnection);
                } else {
                    $connection?->disconnect();
                }
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            try {
                $lease->release();
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }
    }

    /**
     * Run operations inside one scoped SSH session.
     */
    public function session(callable $callback): mixed
    {
        $this->validatePoolTimeouts();
        $contextKey = $this->contextKey();

        /** @var null|ScopedSession $outer */
        $outer = CoroutineContext::get($contextKey);
        $checkout = $this;
        if ($outer !== null) {
            $settings = $outer->withOverrides(
                $this->governanceLimits,
                $this->operationIdExplicit ? $this->operationId : null,
                $this->connectTimeout,
                $this->authTimeout,
            );
            if ($this->matchesScope($outer)) {
                return $settings->run($contextKey, $outer, $callback);
            }

            $checkout = clone $this;
            $checkout->connectTimeout = $settings->connectTimeout;
            $checkout->authTimeout = $settings->authTimeout;
            $checkout->governanceLimits = $settings->explicitLimits;
            $checkout->commandTimeout ??= $outer->context->commandTimeout;
            $checkout->readTimeout ??= $outer->context->readTimeout;
            if (! $checkout->correlationIdExplicit) {
                $checkout->correlationId = $outer->context->correlationId;
            }
            if ($settings->explicitOperationId !== null) {
                $checkout->operationId($settings->explicitOperationId);
            }
        }

        $context = $checkout->operationContext();
        $limits = $checkout->checkoutLimits();
        $session = $checkout->connectForCheckout(limits: $limits, context: $context);
        $scope = new ScopedSession(
            session: $session,
            context: $context,
            limits: $checkout->governanceLimits?->withFallback($limits) ?? $limits,
            explicitLimits: $checkout->governanceLimits,
            explicitOperationId: $checkout->operationIdExplicit ? $context->operationId : null,
            connectTimeout: $checkout->connectTimeout,
            authTimeout: $checkout->authTimeout,
        );
        $operationException = null;

        try {
            return $scope->run($contextKey, $outer, $callback);
        } catch (Throwable $exception) {
            $operationException = $exception;

            throw $exception;
        } finally {
            try {
                $session->disconnect();
            } catch (Throwable $exception) {
                throw Coroutine::preferCancellation($operationException, $exception);
            }
        }
    }

    /**
     * Run a command on the SSH target.
     *
     * @param array<string, bool|float|int|string> $env
     */
    public function run(
        string $command,
        ?callable $output = null,
        #[SensitiveParameter]
        ?string $input = null,
        array $env = [],
        bool $sudo = false,
        #[SensitiveParameter]
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
        bool $tty = false,
        bool $capture = true,
    ): CommandResult {
        return $this->runOneOffOperation(fn (Session $session): CommandResult => $session->run(
            command: $command,
            output: $output,
            input: $input,
            env: $env,
            sudo: $sudo,
            sudoPassword: $sudoPassword,
            sudoUser: $sudoUser,
            tty: $tty,
            capture: $capture,
        ));
    }

    /**
     * Run a command in a new coroutine.
     */
    public function runAsync(string $command, ?callable $output = null, bool $capture = true): AsyncOperation
    {
        $connection = clone $this;
        $operation = new AsyncOperation($connection->getOperationId(), $connection->group);
        $registry = $this->manager->cancellationRegistry();
        $registry->register($operation);

        try {
            Coroutine::create(function () use ($operation, $registry, $connection, $command, $output, $capture): void {
                $operation->runInCoroutine(EngineCoroutine::id());
                $session = null;

                try {
                    if ($operation->cancelled()) {
                        throw new OperationCancelledException("The SSH operation [{$operation->id()}] was cancelled.");
                    }

                    $session = $connection->connect();

                    if ($operation->cancelled()) {
                        throw new OperationCancelledException("The SSH operation [{$operation->id()}] was cancelled.");
                    }

                    $result = $session->run($command, $output, capture: $capture);

                    if ($operation->cancelled()) {
                        throw new OperationCancelledException("The SSH operation [{$operation->id()}] was cancelled.");
                    }

                    // Publish success only after teardown so a disconnect failure remains observable.
                    $session->disconnect();
                    $session = null;
                    $operation->succeed($result);
                } catch (Throwable $exception) {
                    $operation->fail($operation->cancelled() && ! $exception instanceof OperationCancelledException
                        ? new OperationCancelledException("The SSH operation [{$operation->id()}] was cancelled.")
                        : $exception);
                } finally {
                    if ($session !== null) {
                        try {
                            $session->disconnect();
                        } catch (Throwable) {
                            // Preserve the operation failure already published above.
                        }
                    }

                    $registry->unregister($operation);
                }
            });
        } catch (Throwable $exception) {
            $registry->unregister($operation);

            throw $exception;
        }

        return $operation;
    }

    /**
     * Upload a local file to a remote path.
     */
    public function upload(
        string $localPath,
        string $remotePath,
        bool $sudo = false,
        ?int $mode = null,
        ?string $owner = null,
        #[SensitiveParameter]
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
    ): int {
        return $this->runOneOffOperation(
            fn (Session $session): int => $session->upload($localPath, $remotePath, $sudo, $mode, $owner, $sudoPassword, $sudoUser),
        );
    }

    /**
     * Download a remote file to a local path.
     */
    public function download(string $remotePath, string $localPath): int
    {
        return $this->runOneOffOperation(
            fn (Session $session): int => $session->download($remotePath, $localPath),
        );
    }

    /**
     * Upload a local directory to a remote directory.
     */
    public function uploadDirectory(string $localDirectory, string $remoteDirectory, ?int $concurrency = null): DirectoryUploadResult
    {
        $concurrency = $this->transferConcurrency($concurrency);

        if ($concurrency <= 1 || $this->manager->driver() instanceof SshFake) {
            return $this->runOneOffOperation(
                fn (Session $session): DirectoryUploadResult => $session->uploadDirectory($localDirectory, $remoteDirectory),
            );
        }

        $startedAt = hrtime(true);

        try {
            $source = new LocalDirectory($localDirectory);
            $this->withScopedSftp(function (Sftp $sftp) use ($source, $remoteDirectory): void {
                (new RemoteDirectory($sftp, $remoteDirectory))->prepare($source);
            });

            $result = new DirectoryUploadResult($this->uploadDirectoryFiles($source->files, $remoteDirectory, $concurrency));
        } catch (Throwable $exception) {
            $this->dispatchDirectoryFailed($localDirectory, $remoteDirectory, $startedAt, $exception);

            throw $exception;
        }

        $this->dispatchDirectorySynced($localDirectory, $remoteDirectory, $startedAt, $result->count());

        return $result;
    }

    /**
     * Synchronize a local directory to a remote directory.
     */
    public function sync(string $localDirectory, string $remoteDirectory, ?int $concurrency = null, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $concurrency = $this->transferConcurrency($concurrency);

        if ($concurrency <= 1 || $this->manager->driver() instanceof SshFake) {
            return $this->runOneOffOperation(
                fn (Session $session): DirectorySyncResult => $session->sync($localDirectory, $remoteDirectory, $delete, $checksum),
            );
        }

        $startedAt = hrtime(true);

        try {
            $source = new LocalDirectory($localDirectory);
            [$plan, $deleted] = $this->withScopedSftp(function (Sftp $sftp) use ($source, $remoteDirectory, $delete, $checksum): array {
                $directory = new RemoteDirectory($sftp, $remoteDirectory);
                $planner = new DirectorySyncPlanner($sftp, $this->manager->transferBufferSize());
                $plan = $planner->plan($source, $directory, $delete, $checksum);
                $directory->createDirectories($plan->directoriesToCreate());

                return [$plan, $plan->filesToUpload() === [] ? $planner->deleteRemoteEntries($plan) : []];
            });

            $uploaded = $this->uploadDirectoryFiles($plan->filesToUpload(), $remoteDirectory, $concurrency);
            if ($uploaded !== [] && ($plan->filesToDelete() !== [] || $plan->directoriesToDelete() !== [])) {
                $deleted = $this->withScopedSftp(fn (Sftp $sftp): array => (new DirectorySyncPlanner($sftp, $this->manager->transferBufferSize()))
                    ->deleteRemoteEntries($plan));
            }
        } catch (Throwable $exception) {
            $this->dispatchDirectoryFailed($localDirectory, $remoteDirectory, $startedAt, $exception);

            throw $exception;
        }

        $this->dispatchDirectorySynced($localDirectory, $remoteDirectory, $startedAt, count($uploaded), count($plan->skipped()), count($deleted));

        return new DirectorySyncResult($uploaded, $plan->skipped(), $deleted);
    }

    /**
     * Upload multiple files with bounded concurrency.
     *
     * @param iterable<int|string, string> $files
     * @return array<int|string, int>
     */
    public function uploadMany(iterable $files, string $remoteDirectory, ?int $concurrency = null): array
    {
        $concurrency = $this->transferConcurrency($concurrency);
        $operations = [];

        foreach ($files as $key => $localPath) {
            $remotePath = rtrim($remoteDirectory, '/') . '/' . basename($localPath);
            $connection = clone $this;

            $operations[$key] = fn (): int => $connection->upload($localPath, $remotePath);
        }

        // Each upload runs in its own coroutine while this caller waits.
        ConnectionResolver::releaseIdleConnections();

        return parallel($operations, $concurrency);
    }

    /**
     * Create an rsync builder for this target.
     */
    public function rsync(string $source, string $destination): Rsync
    {
        $driver = $this->manager->driver();

        return new Rsync(
            connection: $this,
            process: $this->manager->processFactory(),
            governor: $this->manager->governor(),
            config: $this->manager->getContainer()->make('config'),
            events: $this->manager->events(),
            source: $source,
            destination: $destination,
            fake: $driver instanceof SshFake ? $driver : null,
        );
    }

    /**
     * Open an interactive terminal on a dedicated session.
     *
     * @param null|array<string, string> $environment
     */
    public function terminal(string $term = 'xterm-256color', int $width = 80, int $height = 25, ?array $environment = null): Terminal
    {
        $governor = $this->manager->governor();
        $limits = $this->checkoutLimits();
        $governor->gateRate($this->group, $limits);
        $session = $this->connectForCheckout(rateGateAlreadyApplied: true, limits: $limits);

        try {
            return $session->terminal($term, $width, $height, $environment)
                ->onClose(fn () => $session->disconnect());
        } catch (Throwable $exception) {
            try {
                $session->disconnect();
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }
    }

    /**
     * Open a direct SSH tunnel on a dedicated session.
     */
    public function tunnel(string $host, int $port): Tunnel
    {
        $host = $this->validateHost($host);
        $port = $this->validatePort($port);
        $governor = $this->manager->governor();
        $limits = $this->checkoutLimits();
        $governor->gateRate($this->group, $limits);
        $session = $this->connectForCheckout(rateGateAlreadyApplied: true, limits: $limits);

        try {
            return $session->tunnel($host, $port)
                ->onClose(fn () => $session->disconnect());
        } catch (Throwable $exception) {
            try {
                $session->disconnect();
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }
    }

    /**
     * Create a local forward through this SSH target.
     */
    public function forwardLocal(string $listen, string $to): LocalForward
    {
        [$listenHost, $listenPort] = EndpointParser::parse($listen, allowEphemeralPort: true);
        [$remoteHost, $remotePort] = EndpointParser::parse($to);

        return new LocalForward($this, $listenHost, $listenPort, $remoteHost, $remotePort);
    }

    /**
     * Get the SSH host.
     */
    public function host(): string
    {
        return $this->host;
    }

    /**
     * Get the SSH host for target contracts.
     */
    public function sshHost(): string
    {
        return $this->host;
    }

    /**
     * Get the SSH port.
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Get the SSH port for target contracts.
     */
    public function sshPort(): int
    {
        return $this->port;
    }

    /**
     * Get the SSH username.
     */
    public function username(): ?string
    {
        return $this->username;
    }

    /**
     * Get the SSH username for target contracts.
     */
    public function sshUsername(): ?string
    {
        return $this->username;
    }

    /**
     * Get the SSH credential.
     */
    public function credential(): ?Credential
    {
        return $this->credential;
    }

    /**
     * Get the SSH credential for target contracts.
     */
    public function sshCredential(): ?Credential
    {
        return $this->credential;
    }

    /**
     * Get the pinned host-key fingerprint.
     */
    public function hostKeyFingerprint(): ?HostKeyFingerprint
    {
        return $this->hostKeyFingerprint;
    }

    /**
     * Get the pinned host-key fingerprint for target contracts.
     */
    public function sshHostKeyFingerprint(): ?HostKeyFingerprint
    {
        return $this->hostKeyFingerprint;
    }

    /**
     * Get the host-key verification policy override.
     */
    public function hostKeyPolicy(): ?HostKeyPolicy
    {
        return $this->hostKeyPolicy;
    }

    /**
     * Get the custom host-key verifier.
     */
    public function hostKeyVerifier(): ?Closure
    {
        return $this->hostKeyVerifier;
    }

    /**
     * Get the neutral group scope key.
     */
    public function getGroup(): ?string
    {
        return $this->group;
    }

    /**
     * Get per-call governance limit overrides.
     */
    public function getGovernanceLimits(): ?GovernanceLimits
    {
        return $this->governanceLimits;
    }

    /**
     * Get the operation identifier.
     */
    public function getOperationId(): string
    {
        return $this->operationId ??= bin2hex(random_bytes(16));
    }

    /**
     * Get the audit correlation identifier.
     */
    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    /**
     * Get the configured pool profile.
     */
    public function getPoolProfile(): ?string
    {
        return $this->poolProfile;
    }

    /**
     * Get the credential-free target identity.
     */
    public function targetIdentity(): TargetIdentity
    {
        return new TargetIdentity(
            host: $this->host,
            port: $this->port,
            username: $this->username,
            group: $this->group,
        );
    }

    /**
     * Get configured bastions.
     *
     * @return array<int, self>
     */
    public function bastions(): array
    {
        return $this->bastions;
    }

    /**
     * Replace the configured bastion chain.
     *
     * @param array<int, self> $bastions
     */
    public function withBastions(array $bastions): static
    {
        $this->bastions = array_map(fn (self $bastion): self => clone $bastion, $bastions);

        return $this;
    }

    /**
     * Set the connection timeout.
     */
    public function connectTimeout(float $seconds): static
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('SSH connection timeouts must be finite and positive.');
        }

        $this->connectTimeout = $seconds;

        return $this;
    }

    /**
     * Set the authentication timeout.
     */
    public function authTimeout(float $seconds): static
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('SSH authentication timeouts must be finite and positive.');
        }

        $this->authTimeout = $seconds;

        return $this;
    }

    /**
     * Set the command timeout.
     */
    public function timeout(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('SSH command timeouts must be positive.');
        }

        $this->commandTimeout = $seconds;

        return $this;
    }

    /**
     * Set the channel read timeout.
     */
    public function readTimeout(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('SSH channel read timeouts must be positive.');
        }

        $this->readTimeout = $seconds;

        return $this;
    }

    /**
     * Configure SSH algorithm policy.
     */
    public function algorithms(callable|SshAlgorithms $algorithms): static
    {
        if ($algorithms instanceof SshAlgorithms) {
            $this->algorithms = $algorithms;

            return $this;
        }

        $policy = new SshAlgorithms;
        $algorithms($policy);
        $this->algorithms = $policy;

        return $this;
    }

    /**
     * Get the configured connection timeout.
     */
    public function getConnectTimeout(): ?float
    {
        return $this->connectTimeout;
    }

    /**
     * Get the configured authentication timeout.
     */
    public function getAuthTimeout(): ?float
    {
        return $this->authTimeout;
    }

    /**
     * Get the configured command timeout.
     */
    public function getCommandTimeout(): ?int
    {
        return $this->commandTimeout;
    }

    /**
     * Get the configured read timeout.
     */
    public function getReadTimeout(): ?int
    {
        return $this->readTimeout;
    }

    /**
     * Get the configured algorithm policy.
     */
    public function getAlgorithms(): ?SshAlgorithms
    {
        return $this->algorithms;
    }

    /**
     * Reset per-operation identifiers when cloning for fan-out work.
     */
    public function __clone(): void
    {
        if (! $this->operationIdExplicit) {
            $this->operationId = null;
        }

        $this->algorithms = $this->algorithms === null ? null : clone $this->algorithms;
        $this->bastions = array_map(fn (self $bastion): self => clone $bastion, $this->bastions);
    }

    /**
     * Create a deep physical connection recipe for pool storage or connection establishment.
     */
    public function physicalRecipe(): self
    {
        $recipe = clone $this;
        $recipe->clearOperationState();

        return $recipe;
    }

    /**
     * Determine whether a pinned checkout already honors the requested settings.
     */
    protected function matchesScope(ScopedSession $scope): bool
    {
        if (($this->commandTimeout !== null && $this->commandTimeout !== $scope->context->commandTimeout)
            || ($this->readTimeout !== null && $this->readTimeout !== $scope->context->readTimeout)
            || ($this->correlationIdExplicit && $this->correlationId !== $scope->context->correlationId)
            || ($this->operationIdExplicit && $this->operationId !== $scope->context->operationId)) {
            return false;
        }

        $limits = $this->governanceLimits;
        if ($limits === null) {
            return true;
        }

        if ($limits->perTarget !== null && $limits->perTarget !== $scope->limits->perTarget) {
            return false;
        }

        return $this->group === null || (
            ($limits->perGroup === null || $limits->perGroup === $scope->limits->perGroup)
            && ($limits->rate === null || $limits->rate === $scope->limits->rate)
            && (($scope->limits->rate ?? 0) === 0 || $limits->rateWindow === null || $limits->rateWindow === $scope->limits->rateWindow)
        );
    }

    /**
     * Reject establishment timeouts that a named pool cannot honor.
     */
    protected function validatePoolTimeouts(): void
    {
        if ($this->poolProfile !== null && ($this->connectTimeout !== null || $this->authTimeout !== null)) {
            throw new SshException('Per-connection connect and authentication timeouts require a fresh SSH connection. Configure pooled timeouts on the named pool profile.');
        }
    }

    /**
     * Get the coroutine context key for scoped session reuse.
     */
    protected function contextKey(): string
    {
        return self::CONTEXT_KEY_PREFIX . $this->manager->poolManager()->contextKey($this, $this->poolProfile);
    }

    /**
     * Remove logical-operation state from a physical connection recipe.
     */
    protected function clearOperationState(): void
    {
        $this->operationId = null;
        $this->operationIdExplicit = false;
        $this->correlationId = null;
        $this->correlationIdExplicit = false;
        $this->governanceLimits = null;
        $this->commandTimeout = null;
        $this->readTimeout = null;

        foreach ($this->bastions as $bastion) {
            $bastion->clearOperationState();
        }
    }

    /**
     * Release a fresh SSH connection and its governance lease.
     */
    protected function releaseFreshConnection(Connection $connection, ConnectionLease $lease, OperationContext $context): void
    {
        $firstException = null;

        try {
            $lease->stopRefreshing();
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        try {
            $connection->disconnect();
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        try {
            $connection->dispatchConnectionReleased($context, pooled: false);
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        try {
            $lease->release();
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Release a pooled SSH connection and its governance lease.
     */
    protected function releasePooledConnection(
        SshPool $pool,
        PooledConnection $pooledConnection,
        Connection $connection,
        ConnectionLease $lease,
        OperationContext $context,
    ): void {
        $firstException = null;

        try {
            $lease->stopRefreshing();
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        try {
            if ($lease->lost()) {
                $pool->discard($pooledConnection);
            } else {
                $pooledConnection->release();
            }
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        try {
            $connection->dispatchConnectionReleased($context, pooled: true);
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        try {
            $lease->release();
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Run one operation with rate gating before concurrency acquisition.
     *
     * @template TReturn
     *
     * @param callable(Session): TReturn $operation
     * @return TReturn
     */
    protected function runOneOffOperation(callable $operation): mixed
    {
        $governor = $this->manager->governor();
        $limits = $this->checkoutLimits();
        $governor->gateRate($this->group, $limits);

        $session = $this->connectForCheckout(
            rateGateAlreadyApplied: true,
            limits: $limits,
        );
        $operationException = null;

        try {
            return $operation($session);
        } catch (Throwable $exception) {
            $operationException = $exception;

            throw $exception;
        } finally {
            try {
                $session->disconnect();
            } catch (Throwable $exception) {
                throw Coroutine::preferCancellation($operationException, $exception);
            }
        }
    }

    /**
     * Get the limits that apply to external operations.
     */
    protected function checkoutLimits(): GovernanceLimits
    {
        return $this->manager->driver() instanceof SshFake
            ? new GovernanceLimits
            : $this->manager->governor()->resolveLimits($this);
    }

    /**
     * Renew the checkout lease during setup and disconnect its session if ownership is lost.
     */
    protected function startLeaseRefresh(ConnectionGovernor $governor, ConnectionLease $lease, ?Connection &$connection): void
    {
        if ($lease->hasLeases()) {
            $lease->startRefreshing($governor->leaseRefreshInterval(), static function () use (&$connection): void {
                $connection?->disconnect();
            });
            $lease->ensureActive();
        }
    }

    /**
     * Get the effective command timeout for this pending connection.
     */
    protected function effectiveCommandTimeout(): int
    {
        return $this->commandTimeout
            ?? $this->manager->getContainer()->make('config')->integer('ssh.defaults.command_timeout');
    }

    /**
     * Get the effective channel read timeout.
     */
    protected function effectiveReadTimeout(): int
    {
        return $this->readTimeout
            ?? $this->manager->getContainer()->make('config')->integer('ssh.defaults.read_timeout');
    }

    /**
     * Build the immutable context for one logical checkout.
     */
    protected function operationContext(): OperationContext
    {
        return new OperationContext(
            operationId: $this->getOperationId(),
            correlationId: $this->correlationId,
            commandTimeout: $this->effectiveCommandTimeout(),
            readTimeout: $this->effectiveReadTimeout(),
        );
    }

    /**
     * Get the effective host-key policy for logical session events.
     */
    protected function effectiveHostKeyPolicy(): HostKeyPolicy
    {
        return $this->hostKeyPolicy
            ?? ($this->hostKeyFingerprint !== null
                ? HostKeyPolicy::Strict
                : $this->manager->getContainer()->make('config')->enum('ssh.host_key.policy', HostKeyPolicy::class));
    }

    /**
     * Resolve and validate transfer concurrency.
     */
    protected function transferConcurrency(?int $concurrency): int
    {
        $concurrency ??= $this->manager->defaultTransferConcurrency();

        if ($concurrency <= 0) {
            throw new InvalidArgumentException('SSH transfer concurrency must be positive.');
        }

        return $concurrency;
    }

    /**
     * Notify listeners when all branches of a directory transfer have completed.
     */
    protected function dispatchDirectorySynced(string $local, string $remote, int $startedAt, int $uploaded, int $skipped = 0, int $deleted = 0): void
    {
        $events = $this->manager->events();
        if ($events->hasListeners(DirectorySynced::class)) {
            $context = $this->operationContext();
            $events->dispatch(new DirectorySynced(
                $context->operationId,
                $this->targetIdentity(),
                $local,
                $remote,
                $uploaded,
                $skipped,
                $deleted,
                (hrtime(true) - $startedAt) / 1e6,
                $context->correlationId,
            ));
        }
    }

    /**
     * Notify listeners when a parallel directory transfer fails.
     */
    protected function dispatchDirectoryFailed(string $local, string $remote, int $startedAt, #[SensitiveParameter] Throwable $exception): void
    {
        $events = $this->manager->events();
        if ($events->hasListeners(FileTransferFailed::class)) {
            $context = $this->operationContext();
            $events->dispatch(new FileTransferFailed(
                $context->operationId,
                $this->targetIdentity(),
                $local,
                $remote,
                $exception,
                (hrtime(true) - $startedAt) / 1e6,
                $context->correlationId,
            ));
        }
    }

    /**
     * Run a planning or cleanup step in one scoped SFTP session.
     *
     * @template T
     * @param Closure(Sftp): T $callback
     * @return T
     */
    protected function withScopedSftp(Closure $callback): mixed
    {
        return $this->session(fn (Session $session) => $session->sftp($callback));
    }

    /**
     * Upload the prepared files using separate connections for parallel branches.
     *
     * @param array<int|string, SplFileInfo> $files
     * @return array<int|string, int>
     */
    protected function uploadDirectoryFiles(array $files, string $remoteDirectory, int $concurrency): array
    {
        if ($files === []) {
            return [];
        }

        $operations = [];
        foreach ($files as $relativePath => $file) {
            $remotePath = rtrim($remoteDirectory, '/') . '/' . $relativePath;
            $connection = clone $this;

            $operations[$relativePath] = fn (): int => $connection->upload($file->getPathname(), $remotePath);
        }

        // Each upload runs in its own coroutine while this caller waits.
        ConnectionResolver::releaseIdleConnections();

        return parallel($operations, $concurrency);
    }

    /**
     * Validate an SSH host.
     */
    protected function validateHost(string $host): string
    {
        if ($host === '' || preg_match('/[\x00-\x1F\x7F]/', $host) === 1) {
            throw new InvalidArgumentException('SSH hosts must not be empty or contain ASCII control characters.');
        }

        return $host;
    }

    /**
     * Validate an SSH port.
     */
    protected function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('SSH ports must be between 1 and 65535.');
        }

        return $port;
    }
}
