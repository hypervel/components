<?php

declare(strict_types=1);

namespace Hypervel\Tests\Encryption;

use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Encryption\Encrypter;
use Hypervel\Tests\TestCase;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function base64_decode;
use function base64_encode;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function openssl_cipher_iv_length;
use function random_bytes;
use function str_repeat;
use function str_shuffle;
use function strlen;
use function substr;

class EncrypterTest extends TestCase
{
    // Payload created with (key: str_repeat('b', 16)) but will
    // "successfully" decrypt with (key: str_repeat('a', 16)), however it
    // outputs a random binary string as it is not the correct key.
    private const string PREVIOUS_KEY_PAYLOAD = 'eyJpdiI6Ilg0dFM5TVRibEFqZW54c3lQdWJoVVE9PSIsInZhbHVlIjoiRGJpa2p2ZHI3eUs0dUtRakJneUhUUT09IiwibWFjIjoiMjBjZWYxODdhNThhOTk4MTk1NTc0YTE1MDgzODU1OWE0ZmQ4MDc5ZjMxYThkOGM1ZmM1MzlmYzBkYTBjMWI1ZiIsInRhZyI6IiJ9';

    public function testEncryption(): void
    {
        $e = new Encrypter(str_repeat('a', 16));
        $encrypted = $e->encrypt('foo');
        $this->assertNotSame('foo', $encrypted);
        $this->assertSame('foo', $e->decrypt($encrypted));

        $encrypted = $e->encrypt('');
        $this->assertSame('', $e->decrypt($encrypted));

        $longString = str_repeat('a', 1000);
        $encrypted = $e->encrypt($longString);
        $this->assertSame($longString, $e->decrypt($encrypted));

        $data = ['foo' => 'bar', 'baz' => 'qux'];
        $encryptedArray = $e->encrypt($data);
        $this->assertNotSame($data, $encryptedArray);
        $this->assertSame($data, $e->decrypt($encryptedArray));
    }

    public function testRawStringEncryption(): void
    {
        $e = new Encrypter(str_repeat('a', 16));
        $encrypted = $e->encryptString('foo');
        $this->assertNotSame('foo', $encrypted);
        $this->assertSame('foo', $e->decryptString($encrypted));
    }

    public function testRawStringEncryptionWithPreviousKeys(): void
    {
        $previous = new Encrypter(str_repeat('b', 16));
        $previousValue = $previous->encryptString('foo');

        $new = new Encrypter(str_repeat('a', 16));
        $new->previousKeys([str_repeat('b', 16)]);

        $decrypted = $new->decryptString($previousValue);
        $this->assertSame('foo', $decrypted);
    }

    public function testPreviousKeysNormalizesKeyedArraysToLists(): void
    {
        $currentKey = str_repeat('a', 16);
        $firstPreviousKey = str_repeat('b', 16);
        $secondPreviousKey = str_repeat('c', 16);

        $encrypter = new Encrypter($currentKey);
        $encrypter->previousKeys([
            'old' => $firstPreviousKey,
            5 => $secondPreviousKey,
        ]);

        $this->assertSame([$firstPreviousKey, $secondPreviousKey], $encrypter->getPreviousKeys());
        $this->assertSame([$currentKey, $firstPreviousKey, $secondPreviousKey], $encrypter->getAllKeys());
    }

    public function testItValidatesMacOnPerKeyBasis(): void
    {
        $new = new Encrypter(str_repeat('a', 16));
        $new->previousKeys([str_repeat('b', 16)]);
        $this->assertSame('foo', $new->decryptString(self::PREVIOUS_KEY_PAYLOAD));
    }

    public function testItDecryptsUsingTheFirstMacValidatedKey(): void
    {
        $currentKey = str_repeat('a', 16);
        $validPreviousKey = str_repeat('b', 16);
        $invalidPreviousKey = str_repeat('c', 16);
        $encrypted = (new Encrypter($validPreviousKey))->encryptString('foo');

        $encrypter = new TrackingEncrypter($currentKey);
        $encrypter->previousKeys([$validPreviousKey, $invalidPreviousKey]);

        $this->assertSame('foo', $encrypter->decryptString($encrypted));
        $this->assertSame(
            [$currentKey, $validPreviousKey, $invalidPreviousKey],
            $encrypter->checkedKeys
        );
    }

    public function testItDoesNotDecryptWithAKeyWhoseMacDidNotValidate(): void
    {
        $encrypter = new class(str_repeat('a', 16)) extends Encrypter {
            /**
             * Select a different key from the one that encrypted the fixture.
             */
            #[Override]
            protected function validMacForKey(array $payload, string $key): bool
            {
                return $key === str_repeat('c', 16);
            }
        };
        $encrypter->previousKeys([str_repeat('c', 16), str_repeat('b', 16)]);

        $this->expectException(DecryptException::class);

        $encrypter->decryptString(self::PREVIOUS_KEY_PAYLOAD);
    }

    public function testEncryptionUsingBase64EncodedKey(): void
    {
        $e = new Encrypter(random_bytes(16));
        $encrypted = $e->encrypt('foo');
        $this->assertNotSame('foo', $encrypted);
        $this->assertSame('foo', $e->decrypt($encrypted));
    }

    public function testEncryptedLengthIsFixed(): void
    {
        $e = new Encrypter(str_repeat('a', 16));
        $lengths = [];
        for ($i = 0; $i < 100; ++$i) {
            $lengths[] = strlen($e->encrypt('foo'));
        }
        $this->assertSame(min($lengths), max($lengths));
    }

    public function testWithCustomCipher(): void
    {
        $e = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $encrypted = $e->encrypt('bar');
        $this->assertNotSame('bar', $encrypted);
        $this->assertSame('bar', $e->decrypt($encrypted));

        $e = new Encrypter(random_bytes(32), 'AES-256-GCM');
        $encrypted = $e->encrypt('foo');
        $this->assertNotSame('foo', $encrypted);
        $this->assertSame('foo', $e->decrypt($encrypted));
    }

    public function testInitializationVectorLengthsMatchOpenSsl(): void
    {
        foreach (['aes-128-cbc', 'aes-256-cbc', 'aes-128-gcm', 'aes-256-gcm'] as $cipher) {
            $encrypter = new Encrypter(Encrypter::generateKey($cipher), $cipher);
            $payload = json_decode(base64_decode($encrypter->encryptString('foo')));

            $this->assertSame(openssl_cipher_iv_length($cipher), strlen(base64_decode($payload->iv)), $cipher);
        }
    }

    public function testCipherNamesCanBeMixedCase(): void
    {
        $upper = new Encrypter(str_repeat('b', 16), 'AES-128-GCM');
        $encrypted = $upper->encrypt('bar');
        $this->assertNotSame('bar', $encrypted);

        $lower = new Encrypter(str_repeat('b', 16), 'aes-128-gcm');
        $this->assertSame('bar', $lower->decrypt($encrypted));

        $mixed = new Encrypter(str_repeat('b', 16), 'aEs-128-GcM');
        $this->assertSame('bar', $mixed->decrypt($encrypted));
    }

    public function testThatAnAeadCipherIncludesTag(): void
    {
        $e = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $encrypted = $e->encrypt('foo');
        $data = json_decode(base64_decode($encrypted));

        $this->assertEmpty($data->mac);
        $this->assertNotEmpty($data->tag);
    }

    public function testThatAnAeadTagMustBeProvidedInFullLength(): void
    {
        $e = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $encrypted = $e->encrypt('foo');
        $data = json_decode(base64_decode($encrypted));

        $this->expectExceptionObject(new DecryptException('Could not decrypt the data.'));

        $data->tag = substr($data->tag, 0, 4);
        $encrypted = base64_encode(json_encode($data));
        $e->decrypt($encrypted);
    }

    public function testThatAnAeadTagMustBePresent(): void
    {
        $encrypter = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $payload = json_decode(base64_decode($encrypter->encrypt('foo')), true);
        unset($payload['tag']);

        $this->expectException(DecryptException::class);
        $this->expectExceptionMessageIsOrContains('Could not decrypt the data.');

        $encrypter->decrypt(base64_encode(json_encode($payload)));
    }

    public function testThatAnAeadTagMustNotBeEmpty(): void
    {
        $encrypter = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $payload = json_decode(base64_decode($encrypter->encrypt('foo')), true);
        $payload['tag'] = '';

        $this->expectException(DecryptException::class);
        $this->expectExceptionMessageIsOrContains('Could not decrypt the data.');

        $encrypter->decrypt(base64_encode(json_encode($payload)));
    }

    public function testThatAnAeadTagCantBeModified(): void
    {
        $e = new Encrypter(str_repeat('b', 32), 'AES-256-GCM');
        $encrypted = $e->encrypt('foo');
        $data = json_decode(base64_decode($encrypted));

        $this->expectExceptionObject(new DecryptException('Could not decrypt the data.'));

        $data->tag[0] = $data->tag[0] === 'A' ? 'B' : 'A';
        $encrypted = base64_encode(json_encode($data));
        $e->decrypt($encrypted);
    }

    public function testThatANonAeadCipherIncludesMac(): void
    {
        $e = new Encrypter(str_repeat('b', 32), 'AES-256-CBC');
        $encrypted = $e->encrypt('foo');
        $data = json_decode(base64_decode($encrypted));

        $this->assertEmpty($data->tag);
        $this->assertNotEmpty($data->mac);
    }

    public function testDoNoAllowLongerKey(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unsupported cipher or incorrect key length. Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.'));

        new Encrypter(str_repeat('z', 32));
    }

    public function testWithBadKeyLength(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unsupported cipher or incorrect key length. Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.'));

        new Encrypter(str_repeat('a', 5));
    }

    public function testWithBadKeyLengthAlternativeCipher(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unsupported cipher or incorrect key length. Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.'));

        new Encrypter(str_repeat('a', 16), 'AES-256-GCM');
    }

    public function testWithUnsupportedCipher(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unsupported cipher or incorrect key length. Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.'));

        new Encrypter(str_repeat('c', 16), 'AES-256-CFB8');
    }

    public function testExceptionThrownWhenPayloadIsInvalid(): void
    {
        $this->expectExceptionObject(new DecryptException('The payload is invalid.'));

        $e = new Encrypter(str_repeat('a', 16));
        $payload = $e->encrypt('foo');
        $payload = str_shuffle($payload);
        $e->decrypt($payload);
    }

    public function testDecryptionExceptionIsThrownWhenUnexpectedTagIsAdded(): void
    {
        $this->expectExceptionObject(new DecryptException('Unable to use tag because the cipher algorithm does not support AEAD.'));

        $e = new Encrypter(str_repeat('a', 16));
        $payload = $e->encrypt('foo');
        $decodedPayload = json_decode(base64_decode($payload));
        $decodedPayload->tag = 'set-manually';
        $e->decrypt(base64_encode(json_encode($decodedPayload)));
    }

    public function testExceptionThrownWithDifferentKey(): void
    {
        $this->expectExceptionObject(new DecryptException('The MAC is invalid.'));

        $a = new Encrypter(str_repeat('a', 16));
        $b = new Encrypter(str_repeat('b', 16));
        $b->decrypt($a->encrypt('baz'));
    }

    public function testExceptionThrownWhenIvIsTooLong(): void
    {
        $this->expectExceptionObject(new DecryptException('The payload is invalid.'));

        $e = new Encrypter(str_repeat('a', 16));
        $payload = $e->encrypt('foo');
        $data = json_decode(base64_decode($payload), true);
        $data['iv'] .= $data['value'][0];
        $data['value'] = substr($data['value'], 1);
        $modified_payload = base64_encode(json_encode($data));
        $e->decrypt($modified_payload);
    }

    public function testSupportedMethodAcceptsAnyCasing(): void
    {
        $key = str_repeat('a', 16);

        $this->assertTrue(Encrypter::supported($key, 'AES-128-GCM'));
        $this->assertTrue(Encrypter::supported($key, 'aes-128-CBC'));
        $this->assertTrue(Encrypter::supported($key, 'aes-128-cbc'));
    }

    #[DataProvider('provideTamperedData')]
    public function testTamperedPayloadWillGetRejected(array $payload): void
    {
        $this->expectExceptionObject(new DecryptException('The payload is invalid.'));

        $enc = new Encrypter(str_repeat('x', 16));
        $enc->decrypt(base64_encode(json_encode($payload)));
    }

    /**
     * Provide tampered encrypted payloads.
     */
    public static function provideTamperedData(): array
    {
        $validIv = base64_encode(str_repeat('.', 16));

        return [
            [['iv' => ['value_in_array'], 'value' => '', 'mac' => '']],
            [['iv' => new class {}, 'value' => '', 'mac' => '']],
            [['iv' => $validIv, 'value' => ['value_in_array'], 'mac' => '']],
            [['iv' => $validIv, 'value' => new class {}, 'mac' => '']],
            [['iv' => $validIv, 'value' => '', 'mac' => ['value_in_array']]],
            [['iv' => $validIv, 'value' => '', 'mac' => null]],
            [['iv' => $validIv, 'value' => '', 'mac' => '', 'tag' => ['value_in_array']]],
            [['iv' => $validIv, 'value' => '', 'mac' => '', 'tag' => -1]],
        ];
    }

    public function testEncryptedReturnsTrueForEncryptedValue(): void
    {
        $e = new Encrypter(str_repeat('a', 16));
        $encrypted = $e->encrypt('foo');

        $this->assertTrue(Encrypter::appearsEncrypted($encrypted));
    }

    public function testEncryptedReturnsTrueForEncryptedArray(): void
    {
        $e = new Encrypter(str_repeat('a', 16));
        $encrypted = $e->encrypt(['foo' => 'bar']);

        $this->assertTrue(Encrypter::appearsEncrypted($encrypted));
    }

    public function testEncryptedReturnsFalseForPlainText(): void
    {
        $this->assertFalse(Encrypter::appearsEncrypted('foo'));
        $this->assertFalse(Encrypter::appearsEncrypted('APP_NAME=Hypervel'));
        $this->assertFalse(Encrypter::appearsEncrypted("APP_NAME=Hypervel\nAPP_ENV=local"));
    }

    public function testEncryptedReturnsFalseForNonString(): void
    {
        $this->assertFalse(Encrypter::appearsEncrypted(123));
        $this->assertFalse(Encrypter::appearsEncrypted(['foo' => 'bar']));
        $this->assertFalse(Encrypter::appearsEncrypted(null));
    }
}

class TrackingEncrypter extends Encrypter
{
    /**
     * The keys checked while validating a payload.
     *
     * @var list<string>
     */
    public array $checkedKeys = [];

    /**
     * Determine if the MAC is valid for the given payload and key.
     */
    #[Override]
    protected function validMacForKey(array $payload, string $key): bool
    {
        $this->checkedKeys[] = $key;

        return parent::validMacForKey($payload, $key);
    }
}
