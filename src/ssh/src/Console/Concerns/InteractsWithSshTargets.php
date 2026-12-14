<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console\Concerns;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Support\EndpointParser;
use InvalidArgumentException;
use Symfony\Component\Console\Question\Question;
use Throwable;

use function array_filter;
use function array_key_first;
use function count;
use function explode;
use function hrtime;
use function is_file;
use function is_readable;
use function str_contains;
use function strpos;
use function substr;
use function trim;

/**
 * Build benchmark and soak targets from their shared console options.
 *
 * @mixin Command
 */
trait InteractsWithSshTargets
{
    /**
     * @var list<array{host: string, port: int, endpoint: string}>
     */
    protected array $sshTargets = [];

    /**
     * @var list<array{username: string, host: string, port: int, endpoint: string}>
     */
    protected array $sshBastions = [];

    /**
     * @var array<string, HostKeyFingerprint>
     */
    protected array $sshFingerprints = [];

    protected string $sshUsername = '';

    protected ?string $sshGroup = null;

    protected string $sshPoolProfile = 'default';

    protected string $sshRemoteScratchParent = '';

    protected string $sshAuthenticationMethod = '';

    protected ?Credential $sshCredential = null;

    protected ?PrivateKey $sshPrivateKey = null;

    protected ?float $sshCredentialImportMilliseconds = null;

    protected bool $sshEncryptedKeyImport = false;

    /**
     * Get the SSH manager used by the command.
     */
    abstract protected function sshManager(): SshManager;

    /**
     * Get the configuration repository used by the command.
     */
    abstract protected function sshConfig(): Repository;

    /**
     * Validate and normalize shared non-secret SSH options.
     */
    protected function prepareSshTargets(): void
    {
        $this->resetSshTargetState();

        $this->sshUsername = (string) $this->option('username');

        if (trim($this->sshUsername) === '') {
            throw new InvalidArgumentException('The --username option must not be empty.');
        }

        $this->sshGroup = $this->nullableNonemptyOption('group');
        $this->sshPoolProfile = $this->nonemptyOption('pool');
        $this->sshRemoteScratchParent = $this->option('remote-dir') === null
            ? $this->sshConfig()->string('ssh.transfers.remote_temp_dir')
            : $this->nonemptyOption('remote-dir');

        $this->prepareAuthenticationMethod();

        $defaultPort = $this->sshManager()->defaultPort();

        foreach ((array) $this->argument('targets') as $target) {
            [$host, $port] = EndpointParser::parse((string) $target, $defaultPort);
            $this->sshTargets[] = [
                'host' => $host,
                'port' => $port,
                'endpoint' => EndpointParser::format($host, $port),
            ];
        }

        if ($this->sshTargets === []) {
            throw new InvalidArgumentException('At least one SSH target is required.');
        }

        foreach ((array) $this->option('through') as $bastion) {
            $this->sshBastions[] = $this->parseBastion((string) $bastion);
        }

        $this->prepareFingerprints($defaultPort);
    }

    /**
     * Resolve the selected SSH credential after confirmation.
     */
    protected function resolveSshCredential(): Credential
    {
        if ($this->sshCredential !== null) {
            return $this->sshCredential;
        }

        if ($this->sshAuthenticationMethod === 'agent') {
            return $this->sshCredential = new AgentCredential;
        }

        if ($this->sshAuthenticationMethod === 'password') {
            return $this->sshCredential = new PasswordCredential(
                $this->secretSshInput('SSH password'),
            );
        }

        $identityPath = (string) $this->option('identity');

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $contents = file_get_contents($identityPath);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException("The SSH identity file [{$identityPath}] could not be read.", previous: $exception);
        }

        if ($contents === false) {
            throw new InvalidArgumentException("The SSH identity file [{$identityPath}] could not be read.");
        }

        $passphrase = $this->sshEncryptedKeyImport
            ? $this->secretSshInput('Private-key passphrase')
            : null;
        $startedAt = hrtime(true);

        $this->sshPrivateKey = PrivateKey::fromString($contents, $passphrase);
        $this->sshCredentialImportMilliseconds = (hrtime(true) - $startedAt) / 1e6;

        return $this->sshCredential = new PrivateKeyCredential($this->sshPrivateKey);
    }

    /**
     * Prompt for a hidden SSH value without contaminating JSON stdout.
     */
    protected function secretSshInput(string $question): string
    {
        if (! $this->hasOption('json') || ! (bool) $this->option('json')) {
            return (string) $this->secret($question);
        }

        $prompt = (new Question($question))
            ->setHidden(true)
            ->setHiddenFallback(true);

        return (string) $this->getOutput()?->getErrorStyle()->askQuestion($prompt);
    }

    /**
     * Build a newly configured SSH connection for one target.
     *
     * @param array{host: string, port: int, endpoint: string} $target
     */
    protected function newSshConnection(
        array $target,
        Credential $credential,
        bool $pooled = true,
        ?string $group = null,
    ): PendingConnection {
        $group ??= $this->sshGroup;

        $connection = $this->sshManager()
            ->to($target['host'])
            ->port($target['port'])
            ->as($this->sshUsername)
            ->using($credential)
            ->group($group);

        $this->applySshFingerprint($connection, $target['endpoint']);

        foreach ($this->sshBastions as $specification) {
            $bastion = $this->sshManager()
                ->to($specification['host'])
                ->port($specification['port'])
                ->as($specification['username'])
                ->using($credential)
                ->group($group);

            $this->applySshFingerprint($bastion, $specification['endpoint']);
            $connection->through($bastion);
        }

        return $pooled
            ? $connection->pooled($this->sshPoolProfile)
            : $connection->fresh();
    }

    /**
     * Get normalized destination specifications.
     *
     * @return list<array{host: string, port: int, endpoint: string}>
     */
    protected function sshTargetSpecifications(): array
    {
        return $this->sshTargets;
    }

    /**
     * Get normalized bastion specifications.
     *
     * @return list<array{username: string, host: string, port: int, endpoint: string}>
     */
    protected function sshBastionSpecifications(): array
    {
        return $this->sshBastions;
    }

    /**
     * Get the selected authentication method.
     */
    protected function sshAuthenticationMethod(): string
    {
        return $this->sshAuthenticationMethod;
    }

    /**
     * Get the imported private key, when one was selected.
     */
    protected function sshPrivateKey(): ?PrivateKey
    {
        return $this->sshPrivateKey;
    }

    /**
     * Get the private-key import duration in milliseconds.
     */
    protected function sshCredentialImportMilliseconds(): ?float
    {
        return $this->sshCredentialImportMilliseconds;
    }

    /**
     * Determine if an encrypted private key was imported.
     */
    protected function sshEncryptedKeyImport(): bool
    {
        return $this->sshEncryptedKeyImport;
    }

    /**
     * Get the selected pool profile.
     */
    protected function sshPoolProfile(): string
    {
        return $this->sshPoolProfile;
    }

    /**
     * Get the configured remote scratch parent.
     */
    protected function sshRemoteScratchParent(): string
    {
        return $this->sshRemoteScratchParent;
    }

    /**
     * Reset invocation-owned target state.
     */
    protected function resetSshTargetState(): void
    {
        $this->sshTargets = [];
        $this->sshBastions = [];
        $this->sshFingerprints = [];
        $this->sshUsername = '';
        $this->sshGroup = null;
        $this->sshPoolProfile = 'default';
        $this->sshRemoteScratchParent = '';
        $this->sshAuthenticationMethod = '';
        $this->sshCredential = null;
        $this->sshPrivateKey = null;
        $this->sshCredentialImportMilliseconds = null;
        $this->sshEncryptedKeyImport = false;
    }

    /**
     * Validate the selected authentication method.
     */
    private function prepareAuthenticationMethod(): void
    {
        $identity = $this->option('identity');
        $methods = array_filter([
            'identity' => $identity !== null && $identity !== '',
            'agent' => (bool) $this->option('agent'),
            'password' => (bool) $this->option('password'),
        ]);

        if (count($methods) !== 1) {
            throw new InvalidArgumentException('Choose exactly one of --identity, --agent, or --password.');
        }

        if ((bool) $this->option('key-passphrase') && ! isset($methods['identity'])) {
            throw new InvalidArgumentException('The --key-passphrase option requires --identity.');
        }

        $this->sshAuthenticationMethod = (string) array_key_first($methods);
        $this->sshEncryptedKeyImport = (bool) $this->option('key-passphrase');

        if ($this->sshAuthenticationMethod !== 'identity') {
            return;
        }

        $path = (string) $identity;

        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("The SSH identity file [{$path}] is not readable.");
        }
    }

    /**
     * Parse a configured bastion hop.
     *
     * @return array{username: string, host: string, port: int, endpoint: string}
     */
    private function parseBastion(string $bastion): array
    {
        if (! str_contains($bastion, '@')) {
            throw new InvalidArgumentException('SSH bastions must use user@host:port or user@[IPv6]:port format.');
        }

        [$username, $endpoint] = explode('@', $bastion, 2);

        if (trim($username) === '' || $endpoint === '') {
            throw new InvalidArgumentException('SSH bastions must use user@host:port or user@[IPv6]:port format.');
        }

        [$host, $port] = EndpointParser::parse($endpoint);

        return [
            'username' => $username,
            'host' => $host,
            'port' => $port,
            'endpoint' => EndpointParser::format($host, $port),
        ];
    }

    /**
     * Validate and index configured fingerprints.
     */
    private function prepareFingerprints(int $defaultPort): void
    {
        $configuredEndpoints = [];

        foreach ($this->sshTargets as $target) {
            $configuredEndpoints[$target['endpoint']] = true;
        }

        foreach ($this->sshBastions as $bastion) {
            $configuredEndpoints[$bastion['endpoint']] = true;
        }

        foreach ((array) $this->option('fingerprint') as $mapping) {
            $separator = strpos((string) $mapping, '=');

            if ($separator === false) {
                throw new InvalidArgumentException('SSH fingerprints must use endpoint=SHA256:fingerprint format.');
            }

            $endpoint = substr((string) $mapping, 0, $separator);
            $fingerprint = substr((string) $mapping, $separator + 1);
            [$host, $port] = EndpointParser::parse($endpoint, $defaultPort);
            $canonicalEndpoint = EndpointParser::format($host, $port);

            if (isset($this->sshFingerprints[$canonicalEndpoint])) {
                throw new InvalidArgumentException("The SSH fingerprint endpoint [{$canonicalEndpoint}] was provided more than once.");
            }

            if (! isset($configuredEndpoints[$canonicalEndpoint])) {
                throw new InvalidArgumentException("The SSH fingerprint endpoint [{$canonicalEndpoint}] does not match a configured destination or bastion.");
            }

            $this->sshFingerprints[$canonicalEndpoint] = HostKeyFingerprint::fromSha256($fingerprint);
        }
    }

    /**
     * Apply a configured fingerprint to one connection.
     */
    private function applySshFingerprint(PendingConnection $connection, string $endpoint): void
    {
        if (isset($this->sshFingerprints[$endpoint])) {
            $connection->verifyFingerprint($this->sshFingerprints[$endpoint]);
        }
    }

    /**
     * Get a required nonempty option.
     */
    private function nonemptyOption(string $name): string
    {
        $value = (string) $this->option($name);

        if (trim($value) === '') {
            throw new InvalidArgumentException("The --{$name} option must not be empty.");
        }

        return $value;
    }

    /**
     * Get an optional nonempty option.
     */
    private function nullableNonemptyOption(string $name): ?string
    {
        if ($this->option($name) === null) {
            return null;
        }

        return $this->nonemptyOption($name);
    }
}
