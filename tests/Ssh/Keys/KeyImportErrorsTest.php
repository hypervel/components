<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\Exceptions\InvalidPassphraseException;
use Hypervel\Ssh\Keys\Exceptions\UnsupportedKeyTypeException;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\PublicKey;
use Hypervel\Ssh\Keys\SshKey;
use Hypervel\Tests\TestCase;
use phpseclib3\Crypt\DSA;
use phpseclib3\Crypt\EC;

class KeyImportErrorsTest extends TestCase
{
    /**
     * Assert invalid public key input throws a package exception.
     */
    public function testInvalidPublicKeyThrowsPackageException(): void
    {
        $this->expectException(InvalidKeyException::class);

        PublicKey::fromString('not a key');
    }

    /**
     * Assert invalid private key input throws a package exception.
     */
    public function testInvalidPrivateKeyThrowsPackageException(): void
    {
        $this->expectException(InvalidKeyException::class);

        PrivateKey::fromString('not a key');
    }

    /**
     * Assert wrong passphrases throw a package passphrase exception.
     */
    public function testWrongPassphraseThrowsPackageException(): void
    {
        // One KDF round exercises the same encrypted-key loader without spending
        // production-strength derivation time on a throwaway test fixture.
        $contents = EC::createKey('Ed25519')
            ->withPassword('correct-passphrase')
            ->toString('OpenSSH', ['rounds' => 1]);

        $this->expectException(InvalidPassphraseException::class);

        PrivateKey::fromString($contents, 'wrong-passphrase');
    }

    /**
     * Assert unsupported DSA public keys are rejected.
     */
    public function testUnsupportedDsaPublicKeyThrowsPackageException(): void
    {
        $dsaKey = DSA::createKey(1024, 160);

        $this->expectException(UnsupportedKeyTypeException::class);

        PublicKey::fromString($dsaKey->getPublicKey()->toString('OpenSSH'));
    }

    /**
     * Assert detecting loader does not leak key material in error messages.
     */
    public function testImportErrorsDoNotLeakKeyMaterialOrPassphrases(): void
    {
        $secret = 'secret-key-material';
        $passphrase = 'secret-passphrase';

        try {
            SshKey::fromString($secret, $passphrase);
            $this->fail('Expected key loading to fail.');
        } catch (InvalidPassphraseException $exception) {
            $this->assertStringNotContainsString($secret, $exception->getMessage());
            $this->assertStringNotContainsString($passphrase, $exception->getMessage());
        }
    }
}
