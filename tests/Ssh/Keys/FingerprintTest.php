<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Keys;

use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Keys\KeyFingerprint;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

class FingerprintTest extends TestCase
{
    /**
     * Assert fingerprints normalize OpenSSH SHA256 formatting.
     */
    public function testFingerprintsNormalizeSha256Prefix(): void
    {
        $this->assertSame('SHA256:abc123', KeyFingerprint::fromSha256('abc123')->sha256());
        $this->assertSame('SHA256:abc123', HostKeyFingerprint::fromSha256('SHA256:abc123')->sha256());
    }

    /**
     * Assert fingerprints require SHA256 format.
     */
    public function testFingerprintsRejectNonSha256Format(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new KeyFingerprint('MD5:abc123');
    }

    /**
     * Assert key and host-key fingerprints are separate types.
     */
    public function testKeyAndHostKeyFingerprintsAreSeparateTypes(): void
    {
        $this->assertInstanceOf(KeyFingerprint::class, KeyFingerprint::fromSha256('abc123'));
        $this->assertInstanceOf(HostKeyFingerprint::class, HostKeyFingerprint::fromSha256('abc123'));
        $this->assertNotSame(KeyFingerprint::class, HostKeyFingerprint::class);
    }
}
