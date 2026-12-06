<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Algorithms;

use Hypervel\Ssh\Algorithms\AlgorithmSecurity;
use Hypervel\Ssh\Algorithms\Cipher;
use Hypervel\Ssh\Algorithms\Compression;
use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\Algorithms\KeyExchange;
use Hypervel\Ssh\Algorithms\Mac;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

class SshAlgorithmsTest extends TestCase
{
    /**
     * Assert enum values serialize to wire tokens.
     */
    public function testEnumValuesSerializeToWireTokens(): void
    {
        $this->assertSame('curve25519-sha256', KeyExchange::Curve25519Sha256->value);
        $this->assertSame('ssh-ed25519', HostKeyType::Ed25519->value);
        $this->assertSame('aes256-gcm@openssh.com', Cipher::Aes256Gcm->value);
        $this->assertSame('hmac-sha2-256-etm@openssh.com', Mac::HmacSha2_256Etm->value);
        $this->assertSame('none', Compression::None->value);
    }

    /**
     * Assert builder serializes symmetric algorithm policy.
     */
    public function testBuilderSerializesSymmetricPolicy(): void
    {
        $methods = (new SshAlgorithms)
            ->keyExchange(KeyExchange::Curve25519Sha256, 'vendor-kex@example.test')
            ->hostKeys(HostKeyType::Ed25519)
            ->ciphers(Cipher::Aes256Gcm, Cipher::Aes256Ctr)
            ->macs(Mac::HmacSha2_256Etm)
            ->compression(Compression::None)
            ->toMethodsArray();

        $this->assertSame('curve25519-sha256,vendor-kex@example.test', $methods['kex']);
        $this->assertSame('ssh-ed25519', $methods['hostkey']);
        $this->assertSame('aes256-gcm@openssh.com,aes256-ctr', $methods['client_to_server']['crypt']);
        $this->assertSame('aes256-gcm@openssh.com,aes256-ctr', $methods['server_to_client']['crypt']);
        $this->assertSame('hmac-sha2-256-etm@openssh.com', $methods['client_to_server']['mac']);
        $this->assertSame('none', $methods['server_to_client']['comp']);
    }

    /**
     * Assert directional overrides target only one direction.
     */
    public function testDirectionalOverrides(): void
    {
        $methods = (new SshAlgorithms)
            ->ciphers(Cipher::Aes256Gcm)
            ->clientToServer(ciphers: [Cipher::Aes128Gcm])
            ->serverToClient(macs: [Mac::HmacSha2_512Etm])
            ->toMethodsArray();

        $this->assertSame('aes128-gcm@openssh.com', $methods['client_to_server']['crypt']);
        $this->assertSame('aes256-gcm@openssh.com', $methods['server_to_client']['crypt']);
        $this->assertSame('hmac-sha2-512-etm@openssh.com', $methods['server_to_client']['mac']);
    }

    /**
     * Assert comma-containing tokens are rejected.
     */
    public function testCommaContainingTokensAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SshAlgorithms)->ciphers('aes256-ctr,aes128-ctr');
    }

    /**
     * Assert raw methods pass pre-built lists through.
     */
    public function testRawMethodsPassPrebuiltListsThrough(): void
    {
        $methods = (new SshAlgorithms)->rawCiphers('aes256-ctr,aes128-ctr')->toMethodsArray();

        $this->assertSame('aes256-ctr,aes128-ctr', $methods['client_to_server']['crypt']);
        $this->assertSame('aes256-ctr,aes128-ctr', $methods['server_to_client']['crypt']);
    }

    /**
     * Assert config arrays build an algorithm policy.
     */
    public function testFromArrayBuildsPolicyFromConfig(): void
    {
        $methods = SshAlgorithms::fromArray([
            'kex' => ['curve25519-sha256'],
            'hostkey' => 'ssh-ed25519',
            'client_to_server' => [
                'crypt' => ['aes256-ctr'],
                'mac' => ['hmac-sha2-256-etm@openssh.com'],
                'comp' => 'none',
            ],
            'server_to_client' => [
                'crypt' => ['aes128-ctr'],
            ],
        ])?->toMethodsArray();

        $this->assertSame('curve25519-sha256', $methods['kex']);
        $this->assertSame('ssh-ed25519', $methods['hostkey']);
        $this->assertSame('aes256-ctr', $methods['client_to_server']['crypt']);
        $this->assertSame('hmac-sha2-256-etm@openssh.com', $methods['client_to_server']['mac']);
        $this->assertSame('none', $methods['client_to_server']['comp']);
        $this->assertSame('aes128-ctr', $methods['server_to_client']['crypt']);
    }

    /**
     * Assert security metadata distinguishes legacy and insecure algorithms.
     */
    public function testSecurityMetadata(): void
    {
        $this->assertSame(AlgorithmSecurity::Modern, Cipher::Aes256Gcm->securityLevel());
        $this->assertSame(AlgorithmSecurity::Legacy, Cipher::Aes256Cbc->securityLevel());
        $this->assertSame(AlgorithmSecurity::Insecure, Cipher::Arcfour->securityLevel());
        $this->assertFalse(Cipher::Aes256Gcm->legacy());
        $this->assertTrue(Cipher::Aes256Cbc->legacy());
        $this->assertSame('AES-256-GCM', Cipher::Aes256Gcm->label());
    }
}
