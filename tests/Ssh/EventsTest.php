<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Events\HostKeyMismatched;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Tests\TestCase;

class EventsTest extends TestCase
{
    /**
     * Assert target identity is scalar and credential-free.
     */
    public function testTargetIdentitySerializesCredentialFreeFields(): void
    {
        $identity = new TargetIdentity('node.internal', 2222, 'deploy', 'tenant:1');

        $this->assertSame([
            'host' => 'node.internal',
            'port' => 2222,
            'username' => 'deploy',
            'group' => 'tenant:1',
        ], $identity->toArray());
    }

    /**
     * Assert command events retain typed payload fields.
     */
    public function testCommandExecutedEventRetainsTypedPayloadFields(): void
    {
        $identity = new TargetIdentity('node.internal', 22, 'deploy');
        $event = new CommandExecuted(
            operationId: 'op-1',
            target: $identity,
            command: 'uptime',
            exitCode: 0,
            durationMs: 12.5,
            stdout: null,
            stderr: null,
            correlationId: 'runbook-1',
        );

        $this->assertSame('op-1', $event->operationId);
        $this->assertSame($identity, $event->target);
        $this->assertSame('uptime', $event->command);
        $this->assertSame(0, $event->exitCode);
        $this->assertSame(12.5, $event->durationMs);
        $this->assertNull($event->stdout);
        $this->assertNull($event->stderr);
        $this->assertSame('runbook-1', $event->correlationId);
    }

    /**
     * Assert host-key mismatch events keep expected and actual fingerprints separate.
     */
    public function testHostKeyMismatchEventRetainsExpectedAndActualFingerprints(): void
    {
        $expected = HostKeyFingerprint::fromSha256('expected');
        $actual = HostKeyFingerprint::fromSha256('actual');
        $event = new HostKeyMismatched('op-1', new TargetIdentity('node.internal', 22), $expected, $actual, HostKeyType::Ed25519);

        $this->assertSame($expected, $event->expected);
        $this->assertSame($actual, $event->actual);
        $this->assertSame(HostKeyType::Ed25519, $event->keyType);
    }

    /**
     * Assert custom host-key mismatch events may omit an expected fingerprint.
     */
    public function testHostKeyMismatchEventCanRepresentCustomVerifierRejection(): void
    {
        $actual = HostKeyFingerprint::fromSha256('actual');
        $event = new HostKeyMismatched('op-1', new TargetIdentity('node.internal', 22), null, $actual);

        $this->assertNull($event->expected);
        $this->assertSame($actual, $event->actual);
    }
}
