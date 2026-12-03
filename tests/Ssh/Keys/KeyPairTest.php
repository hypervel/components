<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Keys;

use Hypervel\Ssh\Keys\EcdsaCurve;
use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\PublicKey;
use Hypervel\Ssh\Keys\SshKey;
use Hypervel\Tests\TestCase;

class KeyPairTest extends TestCase
{
    /**
     * Assert key generation supports the planned key families.
     */
    public function testGenerateSupportsKeyFamilies(): void
    {
        $this->assertSame(KeyType::Ed25519, KeyPair::generate(KeyType::Ed25519)->type());
        $this->assertSame(KeyType::Rsa, KeyPair::generate(KeyType::Rsa, bits: 2048)->type());
        $this->assertSame(KeyType::Ecdsa, KeyPair::generate(KeyType::Ecdsa, curve: EcdsaCurve::Nistp256)->type());
    }

    /**
     * Assert generated comments are preserved across both key views.
     */
    public function testGeneratePreservesCommentAcrossKeyViews(): void
    {
        $pair = KeyPair::generate(KeyType::Ed25519, comment: 'deploy@example');

        $this->assertSame('deploy@example', $pair->comment());
        $this->assertSame('deploy@example', $pair->privateKey()->comment());
        $this->assertSame('deploy@example', $pair->publicKey()->comment());
    }

    /**
     * Assert matching parts create a key pair and preserve the provided public comment.
     */
    public function testFromPartsAcceptsMatchingParts(): void
    {
        $generated = KeyPair::generate(KeyType::Ed25519);
        $publicKey = PublicKey::fromString($generated->publicKey()->toOpenSsh('uploaded@example'));

        $pair = KeyPair::fromParts($generated->privateKey(), $publicKey);

        $this->assertSame($generated->fingerprint()->sha256(), $pair->fingerprint()->sha256());
        $this->assertSame('uploaded@example', $pair->comment());
    }

    /**
     * Assert mismatched parts are rejected.
     */
    public function testFromPartsRejectsMismatchedParts(): void
    {
        $this->expectException(InvalidKeyException::class);

        KeyPair::fromParts(
            KeyPair::generate(KeyType::Ed25519)->privateKey(),
            KeyPair::generate(KeyType::Ed25519)->publicKey(),
        );
    }

    /**
     * Assert the detecting loader returns the correct value object.
     */
    public function testDetectingLoaderReturnsPublicOrPrivateKey(): void
    {
        $pair = KeyPair::generate(KeyType::Ed25519);

        $this->assertInstanceOf(PublicKey::class, SshKey::fromString($pair->publicKey()->toOpenSsh()));
        $this->assertInstanceOf(PrivateKey::class, SshKey::fromString($pair->privateKey()->toOpenSsh()));
    }
}
