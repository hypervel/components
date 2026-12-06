<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Keys;

use Hypervel\Ssh\Keys\KeyFingerprint;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\Keys\PublicKey;
use Hypervel\Tests\TestCase;
use ReflectionMethod;

class PublicKeyTest extends TestCase
{
    /**
     * Assert uploaded OpenSSH public keys expose identity information.
     */
    public function testUploadedOpenSshPublicKeyExposesIdentityInformation(): void
    {
        $pair = KeyPair::generate(KeyType::Ed25519, comment: 'deploy@example');
        $publicKey = PublicKey::fromString($pair->publicKey()->toOpenSsh());

        $this->assertSame(KeyType::Ed25519, $publicKey->type());
        $this->assertSame('deploy@example', $publicKey->comment());
        $this->assertInstanceOf(KeyFingerprint::class, $publicKey->fingerprint());
        $this->assertStringStartsWith('SHA256:', $publicKey->fingerprint()->sha256());
        $this->assertStringStartsWith('ssh-ed25519 ', $publicKey->toOpenSsh());
    }

    /**
     * Assert public key export can override the OpenSSH comment.
     */
    public function testOpenSshExportCanOverrideComment(): void
    {
        $publicKey = KeyPair::generate(KeyType::Ed25519, comment: 'old@example')->publicKey();

        $this->assertStringEndsWith(' new@example', $publicKey->toOpenSsh('new@example'));
    }

    /**
     * Assert PKCS8 export returns a public key block.
     */
    public function testPkcs8ExportReturnsPublicKeyBlock(): void
    {
        $publicKey = KeyPair::generate(KeyType::Rsa, bits: 2048)->publicKey();

        $this->assertStringStartsWith('-----BEGIN PUBLIC KEY-----', $publicKey->toPkcs8());
    }

    /**
     * Assert phpseclib wrappers are not exposed publicly.
     */
    public function testPhpseclibWrapperIsNotPublicApi(): void
    {
        $this->assertTrue((new ReflectionMethod(PublicKey::class, 'toPhpseclib'))->isProtected());
    }
}
