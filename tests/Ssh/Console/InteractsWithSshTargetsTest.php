<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Console;

use ErrorException;
use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Console\Concerns\InteractsWithSshTargets;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Tester\CommandTester;

use function file_put_contents;

class InteractsWithSshTargetsTest extends TestCase
{
    protected TestSshTargetsCommand $command;

    protected Filesystem $filesystem;

    protected string $scratchPath;

    protected string $identityPath;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->command = new TestSshTargetsCommand(
            $this->app->make(SshManager::class),
            $this->app->make('config'),
        );
        $this->command->setHypervel($this->app);
        $this->filesystem = new Filesystem;
        $this->scratchPath = ParallelTesting::tempDir('InteractsWithSshTargetsTest');
        $this->identityPath = $this->scratchPath . '/identity';
        $this->filesystem->deleteDirectory($this->scratchPath);
        $this->filesystem->ensureDirectoryExists($this->scratchPath);

        file_put_contents(
            $this->identityPath,
            KeyPair::generate(KeyType::Ecdsa)->privateKey()->toOpenSsh(),
        );
        FilesystemFunctions::reset();
    }

    #[Override]
    protected function tearDown(): void
    {
        FilesystemFunctions::reset();
        $this->filesystem->deleteDirectory($this->scratchPath);

        parent::tearDown();
    }

    /**
     * Assert destinations and bastions are fully configured.
     */
    public function testBuildsConfiguredDestinationsAndBastions(): void
    {
        $status = $this->execute([
            'targets' => ['node-a', '[2001:db8::5]:2222'],
            '--username' => 'deploy',
            '--agent' => true,
            '--through' => ['jump@bastion.internal:2200'],
            '--fingerprint' => [
                'node-a=SHA256:destination',
                'bastion.internal:2200=SHA256:bastion',
            ],
            '--group' => 'tenant-a',
            '--pool' => 'tenant',
        ]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([
            ['host' => 'node-a', 'port' => 22, 'endpoint' => 'node-a:22'],
            ['host' => '2001:db8::5', 'port' => 2222, 'endpoint' => '[2001:db8::5]:2222'],
        ], $this->command->targets());
        $this->assertInstanceOf(AgentCredential::class, $this->command->credential);

        $connection = $this->command->connection;
        $this->assertInstanceOf(PendingConnection::class, $connection);
        $this->assertSame('node-a', $connection->host());
        $this->assertSame(22, $connection->getPort());
        $this->assertSame('deploy', $connection->username());
        $this->assertSame('tenant-a', $connection->getGroup());
        $this->assertSame('tenant', $connection->getPoolProfile());
        $this->assertSame('SHA256:destination', $connection->hostKeyFingerprint()?->sha256());

        $this->assertCount(1, $connection->bastions());
        $bastion = $connection->bastions()[0];
        $this->assertSame('bastion.internal', $bastion->host());
        $this->assertSame(2200, $bastion->getPort());
        $this->assertSame('jump', $bastion->username());
        $this->assertSame('tenant-a', $bastion->getGroup());
        $this->assertSame($this->command->credential, $bastion->credential());
        $this->assertSame('SHA256:bastion', $bastion->hostKeyFingerprint()?->sha256());
    }

    /**
     * Assert a password is read through a hidden prompt.
     */
    public function testPromptsForPassword(): void
    {
        $status = $this->execute([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--password' => true,
        ], ['secret']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertInstanceOf(PasswordCredential::class, $this->command->credential);
        $this->assertSame('secret', $this->command->credential->password());
    }

    /**
     * Assert an identity is parsed once after option validation.
     */
    public function testImportsPrivateKeyCredential(): void
    {
        $status = $this->execute([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--identity' => $this->identityPath,
        ]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertInstanceOf(PrivateKeyCredential::class, $this->command->credential);
        $this->assertSame('identity', $this->command->authenticationMethod());
        $this->assertNotNull($this->command->privateKey());
        $this->assertNotNull($this->command->credentialImportMilliseconds());
        $this->assertFalse($this->command->encryptedKeyImport());
    }

    /**
     * Assert identity-read warnings retain the option exception contract.
     */
    public function testIdentityReadWarningThrowsInvalidArgumentException(): void
    {
        $failure = new ErrorException('file_get_contents warning');
        FilesystemFunctions::failNext('file_get_contents', $failure);

        try {
            $this->execute([
                'targets' => ['node-a'],
                '--username' => 'deploy',
                '--identity' => $this->identityPath,
            ]);
            $this->fail('Expected the identity-read warning to be normalized.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame("The SSH identity file [{$this->identityPath}] could not be read.", $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Assert exactly one authentication method is required.
     */
    public function testRejectsAmbiguousAuthentication(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--identity' => $this->identityPath,
            '--agent' => true,
        ], 'Choose exactly one');
    }

    /**
     * Assert key passphrases require identity authentication.
     */
    public function testRejectsKeyPassphraseWithoutIdentity(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--agent' => true,
            '--key-passphrase' => true,
        ], '--key-passphrase option requires --identity');
    }

    /**
     * Assert unreadable identity files fail before secret input.
     */
    public function testRejectsUnreadableIdentity(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--identity' => $this->identityPath . '.missing',
        ], 'is not readable');
    }

    /**
     * Assert unmatched fingerprint mappings fail before building a connection.
     */
    public function testRejectsUnmatchedFingerprint(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--agent' => true,
            '--fingerprint' => ['node-b=SHA256:other'],
        ], 'does not match a configured destination or bastion');
    }

    /**
     * Assert duplicate fingerprint mappings are rejected.
     */
    public function testRejectsDuplicateFingerprint(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--agent' => true,
            '--fingerprint' => [
                'node-a=SHA256:first',
                'node-a:22=SHA256:second',
            ],
        ], 'was provided more than once');
    }

    /**
     * Assert raw bastion host strings are rejected.
     */
    public function testRejectsUnconfiguredBastion(): void
    {
        $this->assertInputIsRejected([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--agent' => true,
            '--through' => ['bastion.internal:22'],
        ], 'user@host:port');
    }

    public function testOnlyOmissionSelectsADefault(): void
    {
        $valid = ['targets' => ['node-a'], '--username' => 'deploy', '--agent' => true];

        foreach ([
            ['--username' => ''],
            ['--group' => null],
            ['--pool' => ''],
            ['--remote-dir' => null],
            ['--through' => null],
            ['--fingerprint' => null],
            ['--identity' => ''],
        ] as $overrides) {
            $this->assertInputIsRejected($overrides + $valid, 'option requires a value');
        }
    }

    /**
     * Assert the command rejects the input before resolving a credential.
     *
     * @param array<string, mixed> $input
     */
    protected function assertInputIsRejected(array $input, string $message): void
    {
        $tester = new CommandTester($this->command);

        $this->assertSame(Command::FAILURE, $tester->execute($input));
        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertNull($this->command->credential);
    }

    /**
     * Execute the target test command.
     *
     * @param array<string, mixed> $input
     * @param list<string> $answers
     */
    protected function execute(array $input, array $answers = []): int
    {
        $tester = new CommandTester($this->command);
        $tester->setInputs($answers);

        return $tester->execute($input);
    }
}

class TestSshTargetsCommand extends Command
{
    use InteractsWithSshTargets;

    /**
     * The console command signature.
     */
    protected ?string $signature = <<<'COMMAND'
ssh:test-targets
        {targets*}
        {--username=}
        {--identity=}
        {--key-passphrase}
        {--agent}
        {--password}
        {--fingerprint=*}
        {--through=*}
        {--group=}
        {--pool=default}
        {--remote-dir=}
COMMAND;

    public ?Credential $credential = null;

    public ?PendingConnection $connection = null;

    public function __construct(
        protected SshManager $manager,
        protected Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->prepareSshTargets();
        $this->credential = $this->resolveSshCredential();
        $this->connection = $this->newSshConnection($this->sshTargetSpecifications()[0], $this->credential);

        return self::SUCCESS;
    }

    /**
     * Get normalized targets.
     *
     * @return list<array{host: string, port: int, endpoint: string}>
     */
    public function targets(): array
    {
        return $this->sshTargetSpecifications();
    }

    /**
     * Get the selected authentication method.
     */
    public function authenticationMethod(): string
    {
        return $this->sshAuthenticationMethod();
    }

    /**
     * Get the imported private key.
     */
    public function privateKey(): ?PrivateKey
    {
        return $this->sshPrivateKey();
    }

    /**
     * Get the credential import duration.
     */
    public function credentialImportMilliseconds(): ?float
    {
        return $this->sshCredentialImportMilliseconds();
    }

    /**
     * Determine if an encrypted key was imported.
     */
    public function encryptedKeyImport(): bool
    {
        return $this->sshEncryptedKeyImport();
    }

    /**
     * Get the SSH manager used by the command.
     */
    protected function sshManager(): SshManager
    {
        return $this->manager;
    }

    /**
     * Get the configuration repository used by the command.
     */
    protected function sshConfig(): Repository
    {
        return $this->config;
    }
}
