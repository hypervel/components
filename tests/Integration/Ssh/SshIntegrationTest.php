<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use ErrorException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Console\StreamRoundTrip;
use Hypervel\Ssh\Console\WorkloadPayload;
use Hypervel\Ssh\Contracts\KnownHostRepository;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Events\CommandFailed;
use Hypervel\Ssh\Events\DirectorySynced;
use Hypervel\Ssh\Events\FileTransferFailed;
use Hypervel\Ssh\Events\RsyncFailed;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Events\SessionDisconnected;
use Hypervel\Ssh\Exceptions\AuthenticationException;
use Hypervel\Ssh\Exceptions\CommandException;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\HostKey\HostKeyMismatchException;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;
use ReflectionMethod;
use ReflectionProperty;

use function array_keys;
use function basename;
use function bin2hex;
use function clearstatcache;
use function error_reporting;
use function escapeshellarg;
use function fgets;
use function file_exists;
use function file_put_contents;
use function function_exists;
use function fwrite;
use function hash;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function is_resource;
use function random_bytes;
use function restore_error_handler;
use function set_error_handler;
use function setlocale;
use function shell_exec;
use function sort;
use function ssh2_send_eof;
use function str_repeat;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function touch;
use function trigger_error;
use function trim;
use function usleep;

class SshIntegrationTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    private const int SSH_DAEMON_PORT = 22;

    private const int SSH_ECHO_PORT = 9000;

    private const string SSH_SERVER_A_FINGERPRINT = 'SHA256:dzTzYmqsf1rO15agdnMFW2Rx9rD7rQhXRYk3YlvnZ7A';

    private const string SSH_SERVER_B_FINGERPRINT = 'SHA256:ZfcGgbdgXljvWTseBvjDGsVkRv+ryfIJ7sYH8W6NRak';

    /**
     * Assert command execution works against a real SSH server.
     */
    public function testItRunsACommandAgainstARealSshServer(): void
    {
        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run('printf hypervel-ssh');

        $this->assertTrue($result->successful());
        $this->assertSame('hypervel-ssh', $result->output());
        $this->assertSame('', $result->errorOutput());
    }

    /**
     * Assert command input reaches the remote process before stdin closes.
     */
    public function testItWritesCommandInputBeforeClosingStdin(): void
    {
        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run('cat', input: "first line\nsecond line");

        $this->assertTrue($result->successful());
        $this->assertSame("first line\nsecond line", $result->output());
    }

    /**
     * Assert nonzero exits preserve output and dispatch one command-failure event.
     */
    public function testItReturnsNonzeroCommandResultsAndDispatchesFailure(): void
    {
        $events = [];
        $this->app->make('events')->listen(CommandFailed::class, function (CommandFailed $event) use (&$events): void {
            $events[] = $event;
        });
        $command = "sh -c 'printf stdout-body; printf stderr-body >&2; exit 7'";

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->operationId('integration-command-failure')
            ->run($command);

        $this->assertTrue($result->failed());
        $this->assertSame(7, $result->exitCode());
        $this->assertSame('stdout-body', $result->output());
        $this->assertSame('stderr-body', $result->errorOutput());
        $this->assertCount(1, $events);
        $this->assertSame('integration-command-failure', $events[0]->operationId);
        $this->assertSame($command, $events[0]->command);
        $this->assertInstanceOf(CommandException::class, $events[0]->exception);
    }

    /**
     * Assert capture-free commands stream bytes without retaining result or event output.
     */
    #[WithConfig('ssh.events.capture_output', true)]
    public function testItStreamsLargeOutputWithoutCapturingIt(): void
    {
        $stdoutBytes = 0;
        $stderrBytes = 0;
        $events = [];
        $this->app->make('events')->listen(CommandExecuted::class, function (CommandExecuted $event) use (&$events): void {
            $events[] = $event;
        });

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run(
                "sh -c 'yes o | head -c 1048576; yes e | head -c 1048576 >&2'",
                function (StreamType $type, string $chunk) use (&$stdoutBytes, &$stderrBytes): void {
                    if ($type === StreamType::Stdout) {
                        $stdoutBytes += strlen($chunk);
                    } else {
                        $stderrBytes += strlen($chunk);
                    }
                },
                capture: false,
            );

        $this->assertTrue($result->successful());
        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertSame(1048576, $stdoutBytes);
        $this->assertSame(1048576, $stderrBytes);
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->stdout);
        $this->assertNull($events[0]->stderr);
    }

    /**
     * Assert sudo commands accept the configured password and reject an invalid one.
     */
    public function testItRunsSudoCommandsAndRejectsAnInvalidPassword(): void
    {
        if ($this->sshTestSudoPassword() === '') {
            $this->markTestSkipped('Set SSH_TEST_SUDO_PASSWORD to run sudo command integration tests.');
        }

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run('id -u', sudo: true, sudoPassword: $this->sshTestSudoPassword());

        $this->assertSame('0', trim($result->output()));
        $this->assertStringNotContainsString('hypervel-sudo-', $result->errorOutput());

        $result = $this->sshConnection()->withoutHostKeyVerification()
            ->run('exit 23', sudoPassword: $this->sshTestSudoPassword(), tty: true);
        $this->assertSame(23, $result->exitCode());
        $this->assertSame('', trim($result->output()));

        $withoutPrompt = $this->sshConnection()->withoutHostKeyVerification()->run(
            'cat',
            input: 'command input',
            sudoPassword: $this->sshTestSudoPassword(),
            sudoUser: $this->sshTestUsername(),
        );
        $this->assertSame('command input', $withoutPrompt->throw()->output());

        // The SSH fixture disables sudo credential caching so this must authenticate again.
        foreach ([false, true] as $tty) {
            try {
                $this->sshConnection()
                    ->withoutHostKeyVerification()
                    ->readTimeout(2)
                    ->run('id -u', sudo: true, sudoPassword: 'invalid-sudo-password', tty: $tty);

                $this->fail('Expected sudo to reject the invalid password.');
            } catch (SudoAuthenticationException $exception) {
                $this->assertSame('Sudo authentication failed for the SSH command.', $exception->getMessage());
            }
        }
    }

    /**
     * Assert the whole-command deadline remains distinct from output inactivity.
     */
    public function testItTimesOutACommandThatContinuesProducingOutput(): void
    {
        try {
            $this->sshConnection()
                ->withoutHostKeyVerification()
                ->timeout(1)
                ->readTimeout(5)
                ->run("sh -c 'while true; do printf x; sleep 0.05; done'", capture: false);

            $this->fail('Expected the whole-command deadline to expire.');
        } catch (TimeoutException $exception) {
            $this->assertSame('The SSH command timed out after 1 seconds.', $exception->getMessage());
        }
    }

    /**
     * Assert connection warnings are normalized to the package exception contract.
     */
    public function testItReportsAClosedPortAsAConnectionException(): void
    {
        try {
            $this->sshManager()
                ->to('127.0.0.1')
                ->port(1)
                ->withoutHostKeyVerification()
                ->run('true');

            $this->fail('Expected the closed SSH port to reject the connection.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Unable to connect to SSH host [127.0.0.1:1].', $exception->getMessage());
        }
    }

    /**
     * Assert finite commands close stdin when no input is supplied.
     */
    public function testItClosesCommandStdinWhenNoInputIsSupplied(): void
    {
        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->readTimeout(1)
            ->run('cat');

        $this->assertTrue($result->successful());
        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
    }

    /**
     * Assert warm pooled checkouts emit the current logical operation metadata.
     */
    public function testPooledReuseKeepsLogicalOperationEventsCurrent(): void
    {
        $connected = [];
        $disconnected = [];
        $events = $this->app->make('events');
        $events->listen(SessionConnected::class, function (SessionConnected $event) use (&$connected): void {
            $connected[] = [$event->operationId, $event->correlationId, $event->reused];
        });
        $events->listen(SessionDisconnected::class, function (SessionDisconnected $event) use (&$disconnected): void {
            $disconnected[] = [$event->operationId, $event->correlationId];
        });
        $connection = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:metadata')
            ->pooled()
            ->operationId('integration-operation-1')
            ->correlationId('integration-correlation-1');

        $this->assertSame('first', $connection->run('printf first')->output());

        $connection
            ->operationId('integration-operation-2')
            ->correlationId('integration-correlation-2');

        $this->assertSame('second', $connection->run('printf second')->output());

        $this->sshManager()->poolManager()->purgeAll();

        $this->assertSame([
            ['integration-operation-1', 'integration-correlation-1', false],
            ['integration-operation-2', 'integration-correlation-2', true],
        ], $connected);
        $this->assertSame([
            ['integration-operation-1', 'integration-correlation-1'],
            ['integration-operation-2', 'integration-correlation-2'],
        ], $disconnected);
    }

    /**
     * Assert a due checkout heartbeat succeeds on a real SSH channel.
     */
    public function testPooledHeartbeatProbesARealSshChannelWhenDue(): void
    {
        $profile = $this->app->make('config')->array('ssh.pools.default');
        $profile['heartbeat_interval'] = 0.01;
        $profile['heartbeat_timeout'] = 1.0;
        $this->app->make('config')->set('ssh.pools.integration-heartbeat', $profile);
        $reused = [];
        $this->app->make('events')->listen(SessionConnected::class, function (SessionConnected $event) use (&$reused): void {
            $reused[] = $event->reused;
        });
        $connection = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:heartbeat')
            ->pooled('integration-heartbeat');

        $this->assertSame('first', $connection->run('printf first')->output());
        usleep(20_000);
        $this->assertSame('second', $connection->run('printf second')->output());

        $this->assertSame([false, true], $reused);
    }

    /**
     * Assert stderr can be drained before stdout without blocking the command.
     */
    public function testItDrainsStderrBeforeStdout(): void
    {
        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run("sh -c 'printf stderr-first >&2; printf stdout-after'");

        $this->assertTrue($result->successful());
        $this->assertSame('stdout-after', $result->output());
        $this->assertSame('stderr-first', $result->errorOutput());
    }

    public function testCommandReadsOutputWhileSendingLargeInput(): void
    {
        $input = str_repeat("0123456789abcdef\n", 262144);
        $connection = $this->sshConnection()->withoutHostKeyVerification();
        $result = $connection->run('cat', input: $input);

        $this->assertSame($input, $result->output());
        $this->assertTrue($result->successful());
    }

    public function testPtyCommandReceivesEndOfInput(): void
    {
        $connection = $this->sshConnection()->withoutHostKeyVerification()->readTimeout(2);
        foreach (["hello\n", 'hello'] as $input) {
            $result = $connection->run('printf "bytes=%s" "$(wc -c)"', input: $input, tty: true);
            $this->assertStringEndsWith('bytes=' . strlen($input), trim($result->throw()->output()));
        }
    }

    public function testRelativeSftpPathsUseTheLoginDirectory(): void
    {
        $this->sshConnection()->withoutHostKeyVerification()->session(fn (Session $session) => $session->sftp(function (Sftp $sftp): void {
            $path = 'hypervel-sftp-' . bin2hex(random_bytes(8));

            try {
                $sftp->put($path, 'contents', 0600);
                $this->assertContains($path, $sftp->files(''));
                $this->assertSame('contents', $sftp->get($path));
                $this->assertSame(0600, $sftp->attributes($path)->mode() & 0777);
            } finally {
                if ($sftp->exists($path)) {
                    $sftp->delete($path);
                }
            }
        }));
    }

    public function testSignalledCommandReportsFailure(): void
    {
        $result = $this->sshConnection()->withoutHostKeyVerification()->run('kill -TERM $$');

        $this->assertTrue($result->failed());
    }

    /**
     * Assert large stderr output cannot fill the channel window and deadlock stdout.
     */
    public function testItDrainsLargeStderrBeforeStdout(): void
    {
        $probe = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run('command -v dd >/dev/null && command -v tr >/dev/null');

        if ($probe->failed()) {
            $this->markTestSkipped('Install dd and tr on the SSH test server to run large stderr drain tests.');
        }

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run('dd if=/dev/zero bs=1048576 count=4 2>/dev/null | tr "\000" e >&2; printf stdout-after-window');

        $this->assertTrue($result->successful());
        $this->assertSame('stdout-after-window', $result->output());
        $this->assertSame(4 * 1024 * 1024, strlen($result->errorOutput()));
        $this->assertSame('e', $result->errorOutput()[0]);
        $this->assertSame('e', $result->errorOutput()[strlen($result->errorOutput()) - 1]);
    }

    /**
     * Assert command output callbacks receive the correct stream types in order.
     */
    public function testItStreamsInterleavedStdoutAndStderrCallbacks(): void
    {
        $events = [];

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->run(
                "sh -c 'printf out-1; sleep 1; printf err-1 >&2; sleep 1; printf out-2; sleep 1; printf err-2 >&2'",
                function (StreamType $type, string $chunk) use (&$events): void {
                    $events[] = [$type, $chunk];
                },
            );

        $this->assertTrue($result->successful());
        $this->assertSame('out-1out-2', $result->output());
        $this->assertSame('err-1err-2', $result->errorOutput());
        $this->assertSame([
            [StreamType::Stdout, 'out-1'],
            [StreamType::Stderr, 'err-1'],
            [StreamType::Stdout, 'out-2'],
            [StreamType::Stderr, 'err-2'],
        ], $events);
    }

    /**
     * Assert a silent command times out and stops on a signal-capable server.
     */
    public function testItTimesOutWhenACommandProducesNoOutput(): void
    {
        $directory = escapeshellarg($this->sshRemoteDirectory);

        try {
            $this->sshConnection()
                ->withoutHostKeyVerification()
                ->readTimeout(1)
                ->run("cd {$directory} && echo \$\$ > command.pid && exec sleep 15");
            $this->fail('Expected the silent command to time out.');
        } catch (TimeoutException $exception) {
            $this->assertSame('The SSH command produced no output for 1 seconds.', $exception->getMessage());
        }

        if ($this->usesSshFixture() && function_exists('ssh2_send_signal')) {
            $this->assertTrue($this->sshFixtureConnection()->run(
                "cd {$directory} && read -r pid < command.pid || exit 1; "
                . 'for attempt in 1 2 3 4 5 6 7 8 9 10; do kill -0 "$pid" 2>/dev/null || exit 0; sleep 0.1; done; exit 1',
            )->successful(), 'The timed-out command is still running on the server.');
        }
    }

    /**
     * Assert a channel timeout cannot contaminate later SFTP work on the same session.
     */
    public function testChannelReadTimeoutDoesNotLeakIntoSftpOperations(): void
    {
        $remotePath = "{$this->sshRemoteDirectory}/timeout-isolation.fifo";

        $this->sshConnection()
            ->withoutHostKeyVerification()
            ->readTimeout(1)
            ->session(function (Session $session) use ($remotePath): void {
                if ($session->run('command -v mkfifo >/dev/null')->failed()) {
                    $this->markTestSkipped('Install mkfifo on the SSH test server to run channel timeout isolation tests.');
                }

                $session->run('mkfifo ' . escapeshellarg($remotePath))->throw();
                $terminal = $session->terminal();

                try {
                    $terminal->write("exec sleep 10\n");

                    while (true) {
                        $terminal->read();
                    }
                } catch (TimeoutException $exception) {
                    $this->assertSame('The SSH terminal read timed out without output.', $exception->getMessage());
                } finally {
                    $terminal->close();
                }

                $writer = 'nohup sh -c '
                    . escapeshellarg('sleep 2; : > ' . escapeshellarg($remotePath))
                    . ' >/dev/null 2>&1 </dev/null &';
                $session->run($writer)->throw();

                $elapsed = $session->sftp(function (Sftp $sftp) use ($remotePath): float {
                    $startedAt = hrtime(true);
                    $stream = $sftp->readStream($remotePath);

                    try {
                        return (hrtime(true) - $startedAt) / 1_000_000_000;
                    } finally {
                        fclose($stream);
                    }
                });

                $this->assertGreaterThanOrEqual(1.5, $elapsed);
            });
    }

    /**
     * Assert strict verification accepts the committed server identity.
     */
    public function testItAcceptsTheCommittedHostKey(): void
    {
        $this->requireSshFixture();

        $result = $this->sshConnection()
            ->verifyFingerprint(self::SSH_SERVER_A_FINGERPRINT)
            ->run('printf strict-host-key');

        $this->assertTrue($result->successful());
        $this->assertSame('strict-host-key', $result->output());
    }

    /**
     * Assert strict host-key mismatches include the actual fingerprint and key type.
     */
    public function testItReportsHostKeyTypeOnStrictMismatch(): void
    {
        try {
            $this->sshConnection()
                ->verifyFingerprint('SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA')
                ->run('true');

            $this->fail('Expected strict host-key verification to reject the mismatched fingerprint.');
        } catch (HostKeyMismatchException $exception) {
            $this->assertSame('SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', $exception->expected()->sha256());
            $this->assertStringStartsWith('SHA256:', $exception->actual()->sha256());
            $this->assertNotNull($exception->keyType());
        }
    }

    /**
     * Assert accept-new stores once, matches later, and rejects a changed real key.
     */
    public function testAcceptNewStoresAndRetainsTheFirstRealHostKey(): void
    {
        $this->requireSshFixture();
        $repository = new SshIntegrationKnownHostRepository;
        $this->app->instance(KnownHostRepository::class, $repository);
        $this->sshManager()->poolManager()->purgeAll();
        $this->sshManager()->forgetDrivers();

        $first = $this->sshConnection()
            ->acceptNewHostKeys()
            ->run('printf first-contact');
        $second = $this->sshConnection()
            ->acceptNewHostKeys()
            ->run('printf known-contact');

        $this->assertSame('first-contact', $first->output());
        $this->assertSame('known-contact', $second->output());
        $this->assertSame(self::SSH_SERVER_A_FINGERPRINT, $repository->fingerprint?->sha256());
        $this->assertSame(1, $repository->storeCount);

        try {
            $this->sshOneHopConnection()
                ->acceptNewHostKeys()
                ->run('true');

            $this->fail('Expected accept-new verification to reject the changed host key.');
        } catch (HostKeyMismatchException $exception) {
            $this->assertSame(self::SSH_SERVER_A_FINGERPRINT, $exception->expected()->sha256());
            $this->assertSame(self::SSH_SERVER_B_FINGERPRINT, $exception->actual()->sha256());
            $this->assertNotNull($exception->keyType());
            $this->assertSame(self::SSH_SERVER_A_FINGERPRINT, $repository->fingerprint?->sha256());
            $this->assertSame(1, $repository->storeCount);
        }
    }

    /**
     * Assert the encrypted fixture key authenticates with its passphrase.
     */
    public function testItAuthenticatesWithAnEncryptedPrivateKey(): void
    {
        $this->assertPrivateKeyAuthentication('encrypted', 'ssh-test-passphrase');
    }

    /**
     * Assert RSA client keys authenticate through their native path.
     */
    public function testItAuthenticatesWithAnRsaPrivateKey(): void
    {
        $this->assertPrivateKeyAuthentication('rsa');
    }

    /**
     * Assert ECDSA client keys authenticate through their native path.
     */
    public function testItAuthenticatesWithAnEcdsaPrivateKey(): void
    {
        $this->assertPrivateKeyAuthentication('ecdsa');
    }

    /**
     * Assert private-key authentication warnings use the package exception contract.
     */
    public function testItRejectsAnUnauthorizedPrivateKeyWithAuthenticationException(): void
    {
        $this->requireSshFixture();
        $privateKey = (new Filesystem)->get(self::SSH_CLIENT_KEYS . 'ssh_test_b');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage("Authentication failed for SSH user [{$this->sshTestUsername()}].");

        $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshTestUsername())
            ->usingKey($privateKey)
            ->withoutHostKeyVerification()
            ->run('true');
    }

    /**
     * Assert password authentication works when a safe build and password are configured.
     */
    public function testItAuthenticatesWithPasswordWhenConfigured(): void
    {
        $result = $this->sshPasswordConnection()
            ->withoutHostKeyVerification()
            ->run('printf password-auth');

        $this->assertTrue($result->successful());
        $this->assertSame('password-auth', $result->output());
    }

    /**
     * Assert password authentication warnings use the package exception contract.
     */
    public function testItRejectsAnInvalidPasswordWithAuthenticationException(): void
    {
        if (! $this->hasSshTestPassword()) {
            $this->markTestSkipped('Set SSH_TEST_PASSWORD to run invalid password SSH integration tests.');
        }

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage("Authentication failed for SSH user [{$this->sshTestUsername()}].");

        $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshTestUsername())
            ->usingPassword('invalid-integration-password')
            ->withoutHostKeyVerification()
            ->run('true');
    }

    /**
     * Assert process-agent authentication works when configured.
     */
    public function testItAuthenticatesWithTheProcessAgentWhenConfigured(): void
    {
        $result = $this->withSshAgent(fn () => $this->sshAgentConnection()
            ->withoutHostKeyVerification()
            ->run('printf agent-auth'));

        $this->assertTrue($result->successful());
        $this->assertSame('agent-auth', $result->output());
    }

    /**
     * Assert direct tunnels and local forwards preserve saturated byte streams.
     */
    public function testForwardingPreservesConcurrentSaturatedByteStreams(): void
    {
        $this->requireSshFixture();

        $payload = new WorkloadPayload(2 * 1024 * 1024);
        $inactivityTimeout = $this->app->make('config')->integer('ssh.defaults.read_timeout');

        [$direct, $forwarded] = parallel([
            function () use ($payload, $inactivityTimeout): int {
                $tunnel = $this->sshConnection()
                    ->withoutHostKeyVerification()
                    ->tunnel('127.0.0.1', self::SSH_ECHO_PORT);

                try {
                    return StreamRoundTrip::run($tunnel->stream(), $payload, $inactivityTimeout);
                } finally {
                    $tunnel->close();
                }
            },
            function () use ($payload, $inactivityTimeout): int {
                $forward = $this->sshConnection()
                    ->withoutHostKeyVerification()
                    ->forwardLocal('127.0.0.1:0', '127.0.0.1:' . self::SSH_ECHO_PORT)
                    ->start();
                $client = null;

                try {
                    $client = stream_socket_client('tcp://' . $forward->address(), $errorCode, $errorMessage, 2);

                    if (! is_resource($client)) {
                        throw new SshException("Unable to connect to the SSH local forward: {$errorMessage} ({$errorCode}).");
                    }

                    return StreamRoundTrip::run($client, $payload, $inactivityTimeout);
                } finally {
                    if (is_resource($client)) {
                        fclose($client);
                    }

                    $forward->stop();
                }
            },
        ]);

        $this->assertSame($payload->size(), $direct);
        $this->assertSame($payload->size(), $forwarded);
    }

    /**
     * Assert tunnel-open warnings are normalized to the package exception contract.
     */
    public function testItReportsAClosedTunnelPortAsAnSshException(): void
    {
        $this->expectException(SshException::class);
        $this->expectExceptionMessage('Unable to open SSH tunnel to [127.0.0.1:1].');

        $this->sshConnection()
            ->withoutHostKeyVerification()
            ->tunnel('127.0.0.1', 1);
    }

    /**
     * Assert interactive terminals support resize, I/O, exit status, and closure.
     */
    public function testItUsesAnInteractiveTerminalAgainstARealSshServer(): void
    {
        $closed = 0;
        $terminal = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->readTimeout(3)
            ->terminal()
            ->onClose(function () use (&$closed): void {
                ++$closed;
            });
        $output = '';

        try {
            $this->assertNull($terminal->exitStatus());
            $terminal->resize(132, 43);
            $terminal->write("stty size; printf '__terminal_complete__\\n'; exit 23\n");

            while (! $terminal->eof()) {
                $output .= $terminal->read();
            }

            $this->assertStringContainsString('43 132', $output);
            $this->assertStringContainsString('__terminal_complete__', $output);
            $this->assertSame(23, $terminal->exitStatus());
        } finally {
            $terminal->close();
            $terminal->close();
        }

        $this->assertSame(1, $closed);
    }

    /**
     * Assert a local forward accepts multiple clients on an OS-assigned port.
     */
    public function testItForwardsMultipleLocalClientsAndStopsCleanly(): void
    {
        $forward = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->forwardLocal('127.0.0.1:0', '127.0.0.1:' . self::SSH_DAEMON_PORT)
            ->start();

        try {
            $address = $forward->address();
            $readBanner = function () use ($address): string {
                $client = stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 2);

                if (! is_resource($client)) {
                    throw new SshException("Unable to connect to the SSH local forward: {$errorMessage} ({$errorCode}).");
                }

                try {
                    stream_set_timeout($client, 2);

                    return (string) fgets($client);
                } finally {
                    fclose($client);
                }
            };

            [$firstBanner, $secondBanner] = parallel([$readBanner, $readBanner]);

            $this->assertSame(0, $forward->listenPort);
            $this->assertNotSame('127.0.0.1:0', $address);
            $this->assertStringStartsWith('SSH-2.0-', $firstBanner);
            $this->assertStringStartsWith('SSH-2.0-', $secondBanner);
        } finally {
            $forward->stop();
        }
    }

    public function testParallelSyncPreservesEmptyDirectoriesWithOneCheckoutWhenNoFilesNeedUploading(): void
    {
        $local = ParallelTesting::tempDir('SshEmptyDirectorySync');
        $remote = "{$this->sshRemoteDirectory}/empty-tree";
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($local);
        $filesystem->makeDirectory("{$local}/nested/empty", 0777, true);
        $connection = $this->sshConnection()->withoutHostKeyVerification();
        $checkouts = 0;
        $this->app->make('events')->listen(SessionConnected::class, function () use (&$checkouts): void {
            ++$checkouts;
        });

        try {
            $connection->uploadDirectory($local, $remote, concurrency: 2);
            $this->assertTrue($connection->run('test -d ' . escapeshellarg("{$remote}/nested/empty"))->successful());

            $checkouts = 0;
            $this->assertSame([], $connection->sync($local, $remote, concurrency: 2)->uploaded());
            $this->assertSame(1, $checkouts);

            $filesystem->deleteDirectory("{$local}/nested");
            $checkouts = 0;
            $result = $connection->sync($local, $remote, concurrency: 2, delete: true);
            $this->assertSame(['nested/empty/', 'nested/'], $result->deleted());
            $this->assertSame(1, $checkouts);
        } finally {
            $filesystem->deleteDirectory($local);
        }
    }

    /**
     * Assert upload and download work against a real SSH server.
     */
    public function testItUploadsAndDownloadsFilesAgainstARealSshServer(): void
    {
        $filesystem = new Filesystem;
        $localDirectory = ParallelTesting::tempDir('SshIntegrationTransferTest');
        $filesystem->deleteDirectory($localDirectory);
        $filesystem->makeDirectory($localDirectory, 0777, true, true);
        $localSource = "{$localDirectory}/upload.txt";
        $localDestination = "{$localDirectory}/download.txt";
        $localTree = "{$localDirectory}/tree";
        $filesystem->makeDirectory("{$localTree}/nested", 0777, true, true);
        file_put_contents($localSource, 'transfer-body');
        file_put_contents("{$localTree}/123", 'root-body');
        file_put_contents("{$localTree}/nested/child.txt", 'child-body');

        try {
            $remotePath = "{$this->sshRemoteDirectory}/café's transfer.txt";
            $connection = $this->sshConnection()->withoutHostKeyVerification();

            $this->assertSame(13, $connection->upload($localSource, $remotePath, mode: 0700));
            file_put_contents($localSource, 'updated-value');
            $locale = setlocale(LC_CTYPE, '0');
            try {
                setlocale(LC_CTYPE, 'C');
                $this->assertSame(13, $connection->upload($localSource, $remotePath));
            } finally {
                setlocale(LC_CTYPE, $locale);
            }
            $remoteMode = $connection->session(fn (Session $session) => $session->sftp(fn (Sftp $sftp) => $sftp->attributes($remotePath)->mode()));
            $this->assertSame(0700, $remoteMode & 0777);
            touch($localDestination);
            chmod($localDestination, 0600);
            $this->assertSame(13, $connection->download($remotePath, $localDestination));
            clearstatcache(true, $localDestination);
            $this->assertSame(0600, fileperms($localDestination) & 0777);
            $this->assertSame('updated-value', file_get_contents($localDestination));

            $remoteTree = "{$this->sshRemoteDirectory}/tree";
            $treeTarget = "{$this->sshRemoteDirectory}/releases";
            $connection->run('mkdir ' . escapeshellarg($treeTarget) . ' && ln -s ' . escapeshellarg($treeTarget) . ' ' . escapeshellarg($remoteTree))->throw();
            $events = [];
            $this->app->make('events')->listen(DirectorySynced::class, function (DirectorySynced $event) use (&$events): void {
                $events[] = [$event->uploaded, $event->skipped, $event->deleted];
            });

            $uploaded = $connection->uploadDirectory("{$localTree}/../tree", $remoteTree, concurrency: 2);

            $this->assertSame([
                123 => 9,
                'nested/child.txt' => 10,
            ], $uploaded->files());

            $treeContents = $connection->run(
                'cat ' . escapeshellarg("{$treeTarget}/123") . ' '
                . escapeshellarg("{$treeTarget}/nested/child.txt")
            );
            $this->assertSame('root-bodychild-body', $treeContents->output());

            $shared = "{$this->sshRemoteDirectory}/shared";
            $link = "{$remoteTree}/shared";
            $connection->run('mkdir ' . escapeshellarg($shared) . ' && touch ' . escapeshellarg("{$shared}/keep")
                . ' && ln -s ' . escapeshellarg($shared) . ' ' . escapeshellarg($link))->throw();
            mkdir("{$localTree}/shared");
            file_put_contents("{$localTree}/shared/new.txt", 'new');
            $failures = [];
            $this->app->make('events')->listen(FileTransferFailed::class, function (FileTransferFailed $event) use (&$failures): void {
                $failures[] = $event;
            });
            try {
                $connection->uploadDirectory($localTree, $remoteTree, concurrency: 2);
                $this->fail('Expected uploading through a child directory link to fail.');
            } catch (SftpException $exception) {
                $this->assertCount(1, $failures);
                $this->assertSame($exception, $failures[0]->exception);
                $this->assertSame($localTree, $failures[0]->sourcePath);
                $this->assertSame($remoteTree, $failures[0]->destinationPath);
            }

            $this->assertTrue($connection->run('test ! -e ' . escapeshellarg("{$shared}/new.txt"))->successful());
            $filesystem->deleteDirectory("{$localTree}/shared");
            file_put_contents("{$localTree}/123", 'replacement');
            $connection->sync($localTree, $remoteTree, concurrency: 2, delete: true, checksum: true);
            $this->assertSame([[2, 0, 0], [1, 1, 1]], $events);
            $this->assertSame('replacement', $connection->run('cat ' . escapeshellarg("{$remoteTree}/123"))->throw()->output());
            $this->assertTrue($connection->run('test -f ' . escapeshellarg("{$shared}/keep"))->successful());
        } finally {
            $filesystem->deleteDirectory($localDirectory);
        }
    }

    /**
     * Assert concurrent transfers use independent real SSH sessions.
     */
    public function testItUploadsFilesConcurrentlyAcrossIndependentSessions(): void
    {
        $filesystem = new Filesystem;
        $localDirectory = ParallelTesting::tempDir('SshIntegrationConcurrentTransferTest');
        $filesystem->deleteDirectory($localDirectory);
        $filesystem->makeDirectory($localDirectory, 0777, true, true);
        $firstPath = "{$localDirectory}/first.txt";
        $secondPath = "{$localDirectory}/second.txt";
        file_put_contents($firstPath, str_repeat('a', 262144));
        file_put_contents($secondPath, str_repeat('b', 262144));

        try {
            $results = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->uploadMany(
                    ['first' => $firstPath, 'second' => $secondPath],
                    $this->sshRemoteDirectory,
                    concurrency: 2,
                );

            $this->assertSame(['first' => 262144, 'second' => 262144], $results);

            $checksums = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->run('sha256sum '
                    . escapeshellarg("{$this->sshRemoteDirectory}/first.txt") . ' '
                    . escapeshellarg("{$this->sshRemoteDirectory}/second.txt"))
                ->throw()
                ->output();

            $this->assertStringContainsString(hash('sha256', str_repeat('a', 262144)), $checksums);
            $this->assertStringContainsString(hash('sha256', str_repeat('b', 262144)), $checksums);
        } finally {
            $filesystem->deleteDirectory($localDirectory);
        }
    }

    /**
     * Assert scripts run in stdin and temporary-file modes.
     */
    public function testItRunsScriptsAgainstARealSshServer(): void
    {
        $connection = $this->sshConnection()->withoutHostKeyVerification();

        $connection->session(function ($ssh): void {
            $stdinResult = $ssh->script('printf "stdin:$1:$RELEASE_ID"')
                ->args(['arg'])
                ->env(['RELEASE_ID' => '42'])
                ->run();

            $fileResult = $ssh->script('printf "file:$1:$RELEASE_ID"')
                ->asTemporaryFile($this->sshRemoteDirectory)
                ->args(['arg'])
                ->env(['RELEASE_ID' => '43'])
                ->run();

            $this->assertSame('stdin:arg:42', $stdinResult->output());
            $this->assertSame('file:arg:43', $fileResult->output());
        });
    }

    /**
     * Assert SFTP filesystem-style operations work against a real SSH server.
     */
    public function testItUsesSftpOperationsAgainstARealSshServer(): void
    {
        $remotePath = "{$this->sshRemoteDirectory}/sftp.txt";
        $renamedPath = "{$this->sshRemoteDirectory}/sftp-renamed.txt";
        $directoryPath = "{$this->sshRemoteDirectory}/sftp-directory";
        $streamPath = "{$directoryPath}/stream.txt";

        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh) use ($remotePath, $renamedPath, $directoryPath, $streamPath): void {
            $ssh->sftp(function (Sftp $sftp) use ($remotePath, $renamedPath, $directoryPath, $streamPath): void {
                $sftp->put($remotePath, 'sftp-body');

                $this->assertTrue($sftp->exists($remotePath));
                $this->assertSame('sftp-body', $sftp->get($remotePath));
                $this->assertSame(9, $sftp->size($remotePath));
                $this->assertSame(9, $sftp->attributes($remotePath)->size());
                $this->assertGreaterThan(0, $sftp->lastModified($remotePath));

                $sftp->chmod($remotePath, 0640);
                $sftp->rename($remotePath, $renamedPath);

                $this->assertTrue($sftp->exists($renamedPath));

                $sftp->delete($renamedPath);
                $this->assertFalse($sftp->exists($renamedPath));

                $sftp->makeDirectory($directoryPath);
                $this->assertContains(basename($directoryPath), $sftp->directories($this->sshRemoteDirectory));

                $writeStream = $sftp->writeStream($streamPath);
                try {
                    $this->assertSame(11, fwrite($writeStream, 'stream-body'));
                } finally {
                    fclose($writeStream);
                }

                $readStream = $sftp->readStream($streamPath);
                try {
                    $this->assertSame('stream-body', stream_get_contents($readStream));
                } finally {
                    fclose($readStream);
                }

                $sftp->delete($streamPath);
                $sftp->removeDirectory($directoryPath);
                $this->assertFalse($sftp->exists($directoryPath));
            });
        });
    }

    /**
     * Assert SFTP paths keep "#" and "?" characters.
     */
    public function testSftpPathsKeepHashAndQuestionMarkCharacters(): void
    {
        $names = ['report#1.txt', 'report?1.txt'];

        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh) use ($names): void {
            $ssh->sftp(function (Sftp $sftp) use ($names): void {
                foreach ($names as $name) {
                    $sftp->put("{$this->sshRemoteDirectory}/{$name}", "body of {$name}");
                }

                $files = $sftp->files($this->sshRemoteDirectory);
                sort($files);
                $this->assertSame($names, $files);

                foreach ($names as $name) {
                    $path = "{$this->sshRemoteDirectory}/{$name}";

                    $this->assertSame("body of {$name}", $sftp->get($path));

                    $sftp->delete($path);
                    $this->assertFalse($sftp->exists($path));
                }
            });
        });
    }

    /**
     * Assert missing SFTP paths retain the package exception contract.
     */
    public function testMissingSftpPathsThrowSftpExceptions(): void
    {
        $missingDirectory = "{$this->sshRemoteDirectory}/missing-" . bin2hex(random_bytes(8));

        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh) use ($missingDirectory): void {
            $ssh->sftp(function (Sftp $sftp) use ($missingDirectory): void {
                $operations = [
                    [
                        "Unable to open remote file [{$missingDirectory}/file.txt] for reading.",
                        fn () => $sftp->readStream("{$missingDirectory}/file.txt"),
                    ],
                    [
                        "Unable to open remote file [{$missingDirectory}/file.txt] for writing.",
                        fn () => $sftp->writeStream("{$missingDirectory}/file.txt"),
                    ],
                    [
                        "Unable to read remote file [{$missingDirectory}/file.txt].",
                        fn () => $sftp->get("{$missingDirectory}/file.txt"),
                    ],
                    [
                        "Unable to list remote directory [{$missingDirectory}].",
                        fn () => $sftp->files($missingDirectory),
                    ],
                ];

                foreach ($operations as [$message, $operation]) {
                    try {
                        $result = $operation();

                        if (is_resource($result)) {
                            fclose($result);
                        }

                        $this->fail('Expected the missing SFTP path to fail.');
                    } catch (SftpException $exception) {
                        $this->assertSame($message, $exception->getMessage());
                        $this->assertInstanceOf(ErrorException::class, $exception->getPrevious());
                    }
                }
            });
        });
    }

    /**
     * Assert quiet SFTP URL stat does not hide warnings from sibling coroutines.
     */
    public function testSftpWrapperStatIsQuietWithoutSuppressingSiblingWarnings(): void
    {
        $remotePath = "{$this->sshRemoteDirectory}/sftp-stat.txt";
        $missingPath = "{$this->sshRemoteDirectory}/sftp-missing.txt";

        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh) use ($remotePath, $missingPath): void {
            $ssh->sftp(function (Sftp $sftp) use ($remotePath, $missingPath): void {
                $sftp->put($remotePath, 'sftp-body');
                $wrapperPath = new ReflectionMethod($sftp, 'wrapperPath');
                $existingWrapperPath = $wrapperPath->invoke($sftp, $remotePath);
                $missingWrapperPath = $wrapperPath->invoke($sftp, $missingPath);
                $warnings = [];

                set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
                    if ((error_reporting() & $severity) !== 0) {
                        $warnings[] = $message;
                    }

                    return true;
                });

                try {
                    [$exists] = parallel([
                        fn (): array => [file_exists($existingWrapperPath), file_exists($missingWrapperPath)],
                        function (): void {
                            trigger_error('visible sibling warning', E_USER_WARNING);
                        },
                    ]);
                } finally {
                    restore_error_handler();
                    $sftp->delete($remotePath);
                }

                $this->assertSame([true, false], $exists);
                $this->assertSame(['visible sibling warning'], $warnings);
            });
        });
    }

    /**
     * Assert writes after local EOF fail without warnings or read-EOF mutation.
     */
    public function testSshChannelWriteAfterLocalEofIsWarningFree(): void
    {
        $terminal = $this->sshConnection()->withoutHostKeyVerification()->terminal();
        $warnings = [];

        try {
            $terminal->write("cat >/dev/null; sleep 5\n");
            $stream = (new ReflectionProperty($terminal, 'stream'))->getValue($terminal);

            $this->assertIsResource($stream);
            $this->assertTrue(ssh2_send_eof($stream));
            $this->assertFalse($terminal->eof());

            set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
                if ((error_reporting() & $severity) !== 0) {
                    $warnings[] = $message;
                }

                return true;
            });

            try {
                $terminal->write('closed');
                $this->fail('Expected the remotely closed channel write to fail.');
            } catch (SshException $exception) {
                $this->assertSame('Unable to write to the SSH terminal.', $exception->getMessage());
            } finally {
                restore_error_handler();
            }

            $this->assertFalse($terminal->eof());
        } finally {
            $terminal->close();
        }

        $this->assertSame([], $warnings);
    }

    /**
     * Assert SFTP directory listing works against a real SSH server.
     */
    public function testItListsSftpDirectoriesAgainstARealSshServer(): void
    {
        $remotePath = "{$this->sshRemoteDirectory}/sftp-listed.txt";

        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh) use ($remotePath): void {
            $ssh->sftp(function (Sftp $sftp) use ($remotePath): void {
                $sftp->put($remotePath, 'sftp-body');

                $this->assertContains(basename($remotePath), $sftp->files($this->sshRemoteDirectory));

                $sftp->delete($remotePath);
            });
        });
    }

    /**
     * Assert directory sync works against a real SSH server.
     */
    public function testItSynchronizesDirectoriesAgainstARealSshServer(): void
    {
        $filesystem = new Filesystem;
        $localDirectory = ParallelTesting::tempDir('SshIntegrationSyncTest');
        $filesystem->deleteDirectory($localDirectory);
        $filesystem->makeDirectory($localDirectory, 0777, true, true);
        file_put_contents("{$localDirectory}/app.txt", 'sync-body');

        try {
            $remoteDirectory = "{$this->sshRemoteDirectory}/sync";
            $result = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->sync($localDirectory, $remoteDirectory, delete: true, checksum: true);

            $secondResult = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->sync($localDirectory, $remoteDirectory, delete: true, checksum: true);

            $this->assertSame(['app.txt'], array_keys($result->uploaded()));
            $this->assertSame([], $secondResult->uploaded());
            $this->assertSame(['app.txt'], $secondResult->skipped());
            $this->assertSame([], $secondResult->deleted());
            $cat = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->run('cat ' . escapeshellarg("{$remoteDirectory}/app.txt"));

            $this->assertSame('sync-body', $cat->output());
        } finally {
            $filesystem->deleteDirectory($localDirectory);
        }
    }

    /**
     * Assert privileged uploads work when sudo credentials are configured.
     */
    public function testItUploadsThroughSudoWhenConfigured(): void
    {
        if ($this->sshTestSudoPassword() === '') {
            $this->markTestSkipped('Set SSH_TEST_SUDO_PASSWORD to run sudo upload integration tests.');
        }

        $filesystem = new Filesystem;
        $localDirectory = ParallelTesting::tempDir('SshIntegrationSudoUploadTest');
        $filesystem->deleteDirectory($localDirectory);
        $filesystem->makeDirectory($localDirectory, 0777, true, true);
        $localSource = "{$localDirectory}/sudo-upload.txt";
        file_put_contents($localSource, 'sudo-body');

        try {
            $remotePath = "{$this->sshRemoteDirectory}/sudo-upload.txt";
            $this->sshConnection()->withoutHostKeyVerification()->upload(
                localPath: $localSource,
                remotePath: $remotePath,
                sudo: true,
                mode: 0644,
                sudoPassword: $this->sshTestSudoPassword(),
            );

            $result = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->run('cat ' . escapeshellarg($remotePath));

            $this->assertSame('sudo-body', $result->output());
        } finally {
            $filesystem->deleteDirectory($localDirectory);
        }
    }

    /**
     * Assert rsync works against a real SSH server when the local binary exists.
     */
    public function testItRunsRsyncAgainstARealSshServer(): void
    {
        if (trim((string) shell_exec('command -v rsync 2>/dev/null')) === '') {
            $this->markTestSkipped('Install rsync to run SSH rsync integration tests.');
        }

        $connection = $this->sshConnection()->acceptNewHostKeys();
        if ($connection->credential() instanceof PasswordCredential) {
            $this->markTestSkipped('Use a key or agent authentication to run rsync tests.');
        }

        $filesystem = new Filesystem;
        $localDirectory = ParallelTesting::tempDir('SshIntegrationRsyncTest');
        $filesystem->deleteDirectory($localDirectory);
        $filesystem->makeDirectory($localDirectory, 0777, true, true);
        file_put_contents("{$localDirectory}/rsync.txt", 'rsync-body');
        $knownHostsFile = "{$localDirectory}/known_hosts";
        file_put_contents($knownHostsFile, '');
        $failedEvents = [];
        $this->app->make('events')->listen(RsyncFailed::class, function (RsyncFailed $event) use (&$failedEvents): void {
            $failedEvents[] = $event;
        });

        try {
            $remoteDirectory = "{$this->sshRemoteDirectory}/rsync";
            $result = $connection->rsync("{$localDirectory}/", $remoteDirectory)
                ->knownHostsFile($knownHostsFile)
                ->archive()
                ->delete()
                ->partial()
                ->run();

            $this->assertTrue($result->successful());
            $this->assertNotSame('', trim((string) file_get_contents($knownHostsFile)));

            $cat = $this->sshConnection()
                ->withoutHostKeyVerification()
                ->run('cat ' . escapeshellarg("{$remoteDirectory}/rsync.txt"));

            $this->assertSame('rsync-body', $cat->output());

            $failed = $connection->rsync("{$localDirectory}/missing/", $remoteDirectory)
                ->knownHostsFile($knownHostsFile)
                ->archive()
                ->run();

            $this->assertTrue($failed->failed());
            $this->assertCount(1, $failedEvents);
            $this->assertSame("{$localDirectory}/missing/", $failedEvents[0]->source);
            $this->assertSame($remoteDirectory, $failedEvents[0]->destination);
            $this->assertInstanceOf(SshException::class, $failedEvents[0]->exception);
        } finally {
            $filesystem->deleteDirectory($localDirectory);
        }
    }

    /**
     * Verify that the primary fixture user can authenticate with the given key.
     */
    protected function assertPrivateKeyAuthentication(string $type, ?string $passphrase = null): void
    {
        $this->requireSshFixture();
        $privateKey = (new Filesystem)->get(self::SSH_CLIENT_KEYS . 'ssh_test_a_' . $type);

        $result = $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshTestUsername())
            ->usingKey($privateKey, passphrase: $passphrase)
            ->withoutHostKeyVerification()
            ->run("printf {$type}-key-auth");

        $this->assertTrue($result->successful(), "{$type} private-key authentication failed.");
        $this->assertSame("{$type}-key-auth", $result->output());
    }
}

class SshIntegrationKnownHostRepository implements KnownHostRepository
{
    public int $storeCount = 0;

    public function __construct(
        public ?HostKeyFingerprint $fingerprint = null,
    ) {
    }

    /**
     * Find the stored host-key fingerprint for a target.
     */
    public function find(SshTarget $target): ?HostKeyFingerprint
    {
        return $this->fingerprint;
    }

    /**
     * Store the host-key fingerprint for a target.
     */
    public function store(SshTarget $target, HostKeyFingerprint $fingerprint): void
    {
        ++$this->storeCount;
        $this->fingerprint = $fingerprint;
    }

    /**
     * Forget the stored host-key fingerprint for a target.
     */
    public function forget(SshTarget $target): void
    {
        $this->fingerprint = null;
    }
}
