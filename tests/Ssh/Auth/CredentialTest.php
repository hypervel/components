<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Auth;

use Exception;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Tests\TestCase;

use function json_encode;
use function print_r;
use function serialize;
use function var_export;

class CredentialTest extends TestCase
{
    /**
     * Assert password credentials redact secret surfaces.
     */
    public function testPasswordCredentialRedactsSecretSurfaces(): void
    {
        $credential = new PasswordCredential('secret-password');

        $this->assertSame('secret-password', $credential->password());
        $this->assertSame('[redacted]', (string) $credential);
        $this->assertSame('"[redacted]"', json_encode($credential));
        $this->assertStringNotContainsString('secret-password', print_r($credential, true));
        $this->assertStringNotContainsString('secret-password', var_export($credential, true));
    }

    /**
     * Assert private key credentials redact key material.
     */
    public function testPrivateKeyCredentialRedactsSecretSurfaces(): void
    {
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();
        $privateKeyContents = $privateKey->toOpenSsh();
        $credential = new PrivateKeyCredential($privateKey);

        $this->assertStringNotContainsString($privateKeyContents, print_r($credential, true));
        $this->assertStringNotContainsString($privateKeyContents, var_export($credential, true));
    }

    public function testPrivateKeyCredentialRejectsAnUnrelatedPublicKey(): void
    {
        $this->expectException(InvalidKeyException::class);

        new PrivateKeyCredential(KeyPair::generate()->privateKey(), KeyPair::generate()->publicKey());
    }

    /**
     * Assert credentials cannot be serialized with secret material.
     */
    public function testCredentialsCannotBeSerialized(): void
    {
        foreach ([
            new PasswordCredential('secret-password'),
            new PrivateKeyCredential(KeyPair::generate(KeyType::Ed25519)->privateKey()),
        ] as $credential) {
            try {
                serialize($credential);
                $this->fail('Expected credential serialization to fail.');
            } catch (Exception $exception) {
                $this->assertSame("Serialization of 'SensitiveParameterValue' is not allowed", $exception->getMessage());
            }
        }
    }

    /**
     * Assert credential pool fingerprints are stable and secret-free.
     */
    public function testPoolFingerprintsAreStableAndSecretFree(): void
    {
        $password = new PasswordCredential('secret-password');
        $samePassword = new PasswordCredential('secret-password');
        $agent = new AgentCredential;

        $this->assertSame($password->fingerprintForPooling(), $samePassword->fingerprintForPooling());
        $this->assertNotSame($password->fingerprintForPooling(), $agent->fingerprintForPooling());
        $this->assertStringNotContainsString('secret-password', $password->fingerprintForPooling());
    }

    /**
     * Assert agent credentials are process-agent markers.
     */
    public function testAgentCredentialIsProcessAgentMarker(): void
    {
        $agent = new AgentCredential;

        $this->assertSame((new AgentCredential)->fingerprintForPooling(), $agent->fingerprintForPooling());
        $this->assertSame('[redacted]', (string) $agent);
    }
}
