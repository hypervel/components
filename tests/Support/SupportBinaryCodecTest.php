<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Support\BinaryCodec;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

use function array_is_list;
use function bin2hex;
use function str_repeat;

class SupportBinaryCodecTest extends TestCase
{
    private const string UTF8_SAFE_BINARY_UUID = '21107c1e-6448-43c2-b80b-40491d165946';

    public function testFormatsReturnsDefaultFormats(): void
    {
        $this->assertSame(['uuid', 'ulid'], BinaryCodec::formats());
    }

    public function testRegisterAddsCustomFormat(): void
    {
        BinaryCodec::register(
            'hex',
            static fn (Uuid|Ulid|string|null $value): ?string => null,
            static fn (?string $value): ?string => null,
        );

        $this->assertContains('hex', BinaryCodec::formats());
    }

    public function testFormatsReturnsAListAfterOverridingABuiltInFormat(): void
    {
        BinaryCodec::register(
            'uuid',
            static fn (Uuid|Ulid|string|null $value): ?string => null,
            static fn (?string $value): ?string => null,
        );
        BinaryCodec::register(
            'hex',
            static fn (Uuid|Ulid|string|null $value): ?string => null,
            static fn (?string $value): ?string => null,
        );

        $formats = BinaryCodec::formats();

        $this->assertSame(['uuid', 'ulid', 'hex'], $formats);
        $this->assertTrue(array_is_list($formats));
    }

    public function testRegisterOverridesDefaultFormat(): void
    {
        BinaryCodec::register(
            'uuid',
            static fn (Uuid|Ulid|string|null $value): ?string => 'custom-encode',
            static fn (?string $value): ?string => 'custom-decode',
        );

        $this->assertSame('custom-encode', BinaryCodec::encode('test', 'uuid'));
        $this->assertSame('custom-decode', BinaryCodec::decode('test', 'uuid'));
    }

    #[DataProvider('nullAndBlankProvider')]
    public function testEncodeReturnsNullForNullAndBlank(?string $value): void
    {
        $this->assertNull(BinaryCodec::encode($value, 'uuid'));
        $this->assertNull(BinaryCodec::encode($value, 'ulid'));
    }

    #[DataProvider('nullAndBlankProvider')]
    public function testDecodeReturnsNullForNullAndBlank(?string $value): void
    {
        $this->assertNull(BinaryCodec::decode($value, 'uuid'));
        $this->assertNull(BinaryCodec::decode($value, 'ulid'));
    }

    /**
     * Provide null and blank values.
     */
    public static function nullAndBlankProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace' => [" \t\n"],
        ];
    }

    public function testBlankValuesDoNotReachCustomOrInvalidFormats(): void
    {
        BinaryCodec::register(
            'custom',
            static fn (Uuid|Ulid|string|null $value): ?string => 'custom-encode',
            static fn (?string $value): ?string => 'custom-decode',
        );
        BinaryCodec::register(
            'uuid',
            static fn (Uuid|Ulid|string|null $value): ?string => 'custom-encode',
            static fn (?string $value): ?string => 'custom-decode',
        );

        foreach ([null, '', " \t\n", str_repeat(' ', 16)] as $blank) {
            $this->assertNull(BinaryCodec::encode($blank, 'custom'));
            $this->assertNull(BinaryCodec::decode($blank, 'custom'));
            $this->assertNull(BinaryCodec::encode($blank, 'uuid'));
            $this->assertNull(BinaryCodec::decode($blank, 'uuid'));
            $this->assertNull(BinaryCodec::encode($blank, 'invalid'));
            $this->assertNull(BinaryCodec::decode($blank, 'invalid'));
        }
    }

    public function testNullByteBinaryValuesReachCustomAndOverriddenCodecs(): void
    {
        $ipv4Zero = str_repeat("\0", 4);
        $nilUuid = str_repeat("\0", 16);

        BinaryCodec::register(
            'custom',
            static fn (Uuid|Ulid|string|null $value): string => bin2hex((string) $value),
            static fn (?string $value): string => bin2hex((string) $value),
        );
        BinaryCodec::register(
            'uuid',
            static fn (Uuid|Ulid|string|null $value): string => bin2hex((string) $value),
            static fn (?string $value): string => bin2hex((string) $value),
        );

        $this->assertSame('00000000', BinaryCodec::encode($ipv4Zero, 'custom'));
        $this->assertSame('00000000', BinaryCodec::decode($ipv4Zero, 'custom'));
        $this->assertSame(str_repeat('00', 16), BinaryCodec::encode($nilUuid, 'uuid'));
        $this->assertSame(str_repeat('00', 16), BinaryCodec::decode($nilUuid, 'uuid'));
    }

    #[DataProvider('invalidFormatValueProvider')]
    public function testEncodeThrowsOnInvalidFormat(string $value): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Format [invalid] is invalid.'));

        BinaryCodec::encode($value, 'invalid');
    }

    #[DataProvider('invalidFormatValueProvider')]
    public function testDecodeThrowsOnInvalidFormat(string $value): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Format [invalid] is invalid.'));

        BinaryCodec::decode($value, 'invalid');
    }

    /**
     * Provide non-blank values that must trigger invalid-format errors.
     */
    public static function invalidFormatValueProvider(): array
    {
        return [
            'string' => ['value'],
            'null bytes' => [str_repeat("\0", 16)],
        ];
    }

    public function testUuidEncodeFromString(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $this->assertSame(Uuid::fromString($uuid)->toBinary(), BinaryCodec::encode($uuid, 'uuid'));
    }

    public function testUuidEncodeFromBinary(): void
    {
        $bytes = Uuid::fromString(self::UTF8_SAFE_BINARY_UUID)->toBinary();

        $this->assertSame($bytes, BinaryCodec::encode($bytes, 'uuid'));
    }

    public function testUuidEncodeFromInstance(): void
    {
        $uuid = Uuid::fromString('550e8400-e29b-41d4-a716-446655440000');

        $this->assertSame($uuid->toBinary(), BinaryCodec::encode($uuid, 'uuid'));
        $this->assertSame($uuid->toBinary(), BinaryCodec::encode($uuid, 'ulid'));
    }

    public function testUuidDecodeFromBinary(): void
    {
        $uuid = self::UTF8_SAFE_BINARY_UUID;
        $bytes = Uuid::fromString($uuid)->toBinary();

        $this->assertSame($uuid, BinaryCodec::decode($bytes, 'uuid'));
    }

    public function testUuidDecodeFromString(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $this->assertSame($uuid, BinaryCodec::decode($uuid, 'uuid'));
    }

    public function testUlidEncodeFromString(): void
    {
        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        $this->assertSame(Ulid::fromString($ulid)->toBinary(), BinaryCodec::encode($ulid, 'ulid'));
    }

    public function testUlidEncodeFromBinary(): void
    {
        $bytes = Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV')->toBinary();

        $this->assertSame($bytes, BinaryCodec::encode($bytes, 'ulid'));
    }

    public function testUlidEncodeFromInstance(): void
    {
        $ulid = Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $this->assertSame($ulid->toBinary(), BinaryCodec::encode($ulid, 'ulid'));
        $this->assertSame($ulid->toBinary(), BinaryCodec::encode($ulid, 'uuid'));
    }

    public function testUlidDecodeFromBinary(): void
    {
        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $bytes = Ulid::fromString($ulid)->toBinary();

        $this->assertSame($ulid, BinaryCodec::decode($bytes, 'ulid'));
    }

    public function testUlidDecodeFromString(): void
    {
        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        $this->assertSame($ulid, BinaryCodec::decode($ulid, 'ulid'));
    }

    public function testNilUuidBinaryRoundTrip(): void
    {
        $bytes = str_repeat("\0", 16);
        $uuid = '00000000-0000-0000-0000-000000000000';

        $this->assertSame($bytes, BinaryCodec::encode($bytes, 'uuid'));
        $this->assertSame($uuid, BinaryCodec::decode($bytes, 'uuid'));
        $this->assertSame($bytes, BinaryCodec::encode($uuid, 'uuid'));
        $this->assertSame($uuid, BinaryCodec::decode(BinaryCodec::encode($uuid, 'uuid'), 'uuid'));
    }

    public function testZeroUlidBinaryRoundTrip(): void
    {
        $bytes = str_repeat("\0", 16);
        $ulid = str_repeat('0', 26);

        $this->assertSame($bytes, BinaryCodec::encode($bytes, 'ulid'));
        $this->assertSame($ulid, BinaryCodec::decode($bytes, 'ulid'));
        $this->assertSame($bytes, BinaryCodec::encode($ulid, 'ulid'));
        $this->assertSame($ulid, BinaryCodec::decode(BinaryCodec::encode($ulid, 'ulid'), 'ulid'));
    }

    #[DataProvider('spaceBuiltInBinaryProvider')]
    public function testSpaceBuiltInBinaryValuesRoundTrip(string $format, string $binary): void
    {
        $text = match ($format) {
            'uuid' => Uuid::fromBinary($binary)->toString(),
            'ulid' => Ulid::fromBinary($binary)->toString(),
        };

        $this->assertSame($binary, BinaryCodec::encode($binary, $format));
        $this->assertSame($text, BinaryCodec::decode($binary, $format));
        $this->assertSame($binary, BinaryCodec::encode($text, $format));
    }

    /**
     * Provide 16-byte whitespace binary identifiers for built-in formats.
     */
    public static function spaceBuiltInBinaryProvider(): array
    {
        return [
            'space uuid' => ['uuid', str_repeat(' ', 16)],
            'space ulid' => ['ulid', str_repeat(' ', 16)],
        ];
    }

    #[DataProvider('wrongLengthNullBinaryProvider')]
    public function testWrongLengthNullBinaryThrowsForBuiltInFormats(string $format, string $operation): void
    {
        $this->expectException(InvalidArgumentException::class);

        $bytes = str_repeat("\0", 4);

        if ($operation === 'encode') {
            BinaryCodec::encode($bytes, $format);
        } else {
            BinaryCodec::decode($bytes, $format);
        }
    }

    /**
     * Provide built-in format and operation pairs for wrong-length NUL binary checks.
     */
    public static function wrongLengthNullBinaryProvider(): array
    {
        return [
            'encode uuid' => ['uuid', 'encode'],
            'decode uuid' => ['uuid', 'decode'],
            'encode ulid' => ['ulid', 'encode'],
            'decode ulid' => ['ulid', 'decode'],
        ];
    }

    public function testIsBinary(): void
    {
        // Non-string values
        $this->assertFalse(BinaryCodec::isBinary(null));
        $this->assertFalse(BinaryCodec::isBinary(123));
        $this->assertFalse(BinaryCodec::isBinary([]));

        // Empty string
        $this->assertFalse(BinaryCodec::isBinary(''));

        // Valid UTF-8 strings
        $this->assertFalse(BinaryCodec::isBinary('hello'));
        $this->assertFalse(BinaryCodec::isBinary('héllo'));
        $this->assertFalse(BinaryCodec::isBinary('日本語'));

        // Binary data with null byte
        $this->assertTrue(BinaryCodec::isBinary("hello\0world"));
        $this->assertTrue(BinaryCodec::isBinary("\0"));

        // Invalid UTF-8 sequences
        $this->assertTrue(BinaryCodec::isBinary("\xFF\xFE"));
        $this->assertTrue(BinaryCodec::isBinary("\xE3\x81"));

        // Binary identifier bytes can still look like text
        $this->assertFalse(BinaryCodec::isBinary(Uuid::fromString(self::UTF8_SAFE_BINARY_UUID)->toBinary()));
    }
}
