<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidPassphraseException;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;

use function json_encode;
use function print_r;
use function var_export;

class PrivateKeyTest extends TestCase
{
    /**
     * Assert private keys derive public key identity.
     */
    public function testPrivateKeyDerivesPublicKeyIdentity(): void
    {
        $pair = KeyPair::generate(KeyType::Ed25519, comment: 'deploy@example');
        $privateKey = PrivateKey::fromString($pair->privateKey()->toOpenSsh(comment: 'deploy@example'));
        $publicKey = $privateKey->publicKey();

        $this->assertSame($publicKey, $privateKey->publicKey());
        $this->assertSame($publicKey->fingerprint()->sha256(), $privateKey->fingerprint()->sha256());
        $this->assertSame(KeyType::Ed25519, $privateKey->type());
        $this->assertSame('deploy@example', $privateKey->comment());
    }

    /**
     * Assert encrypted OpenSSH private keys round-trip.
     */
    public function testEncryptedOpenSshPrivateKeyRoundTrips(): void
    {
        $pair = KeyPair::generate(KeyType::Ed25519, comment: 'deploy@example');
        $contents = $pair->privateKey()->toOpenSsh('secret-passphrase');
        $privateKey = PrivateKey::fromString($contents, 'secret-passphrase');
        $wrappedKey = (new ReflectionMethod($privateKey, 'toPhpseclib'))->invoke($privateKey);

        $this->assertSame($pair->fingerprint()->sha256(), $privateKey->fingerprint()->sha256());
        $this->assertSame('deploy@example', $privateKey->comment());
        $this->assertStringStartsWith('-----BEGIN OPENSSH PRIVATE KEY-----', $privateKey->toOpenSsh());
        $this->assertFalse((new ReflectionProperty($wrappedKey, 'password'))->getValue($wrappedKey));
    }

    /**
     * Assert PKCS8 export returns a private key block.
     */
    public function testPkcs8ExportReturnsPrivateKeyBlock(): void
    {
        $privateKey = KeyPair::generate(KeyType::Rsa, bits: 2048)->privateKey();

        $this->assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $privateKey->toPkcs8());
    }

    #[TestWith(['OpenSSH'])]
    #[TestWith(['PKCS8'])]
    public function testExportRejectsAnUnsupportedPassphrase(string $format): void
    {
        $key = KeyPair::generate(KeyType::Rsa, bits: 2048)->privateKey();

        $this->expectException(InvalidPassphraseException::class);

        match ($format) {
            'OpenSSH' => $key->toOpenSsh('0'),
            'PKCS8' => $key->toPkcs8('0'),
        };
    }

    /**
     * Assert private key debug surfaces are redacted.
     */
    public function testPrivateKeyDebugSurfacesAreRedacted(): void
    {
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();
        $contents = $privateKey->toOpenSsh();

        $this->assertSame('[redacted]', (string) $privateKey);
        $this->assertSame('"[redacted]"', json_encode($privateKey));
        $this->assertStringNotContainsString($contents, print_r($privateKey, true));
        $this->assertStringNotContainsString($contents, var_export($privateKey, true));
    }

    /**
     * Assert phpseclib wrappers are not exposed publicly.
     */
    public function testPhpseclibWrapperIsNotPublicApi(): void
    {
        $this->assertTrue((new ReflectionMethod(PrivateKey::class, 'toPhpseclib'))->isProtected());
    }
}
