<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function fwrite;
use function hash;
use function is_resource;
use function iterator_to_array;
use function rewind;
use function str_repeat;
use function stream_get_contents;
use function strlen;

class TenantArchiveObjectReaderTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert verified bodies are delivered from the local spool.
     */
    public function testReadsVerifiedObjectThroughLocalSpool(): void
    {
        $body = "{\"id\":\"one\"}\n{\"id\":\"two\"}\n";
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: $object->group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $object->sequence,
            rowCount: 2,
            bodyChecksum: hash('xxh128', $body),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($body),
            rowBytes: 6,
            largestRowBytes: 3,
        );
        $remote = $this->stream($header->encode() . $body);
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('readStream')
            ->with('archive/' . $object->path)
            ->returns($remote);

        $contents = (new TenantArchiveObjectReader)->read(
            $disk,
            'archive/' . $object->path,
            $object,
            $operationUuid,
            $groupIdentity,
            static function (
                TenantArchiveObjectHeader $verified,
                mixed $stream,
            ): array {
                return [$verified, stream_get_contents($stream)];
            },
        );

        $this->assertEquals($header, $contents[0]);
        $this->assertSame($body, $contents[1]);
        $this->assertFalse(is_resource($remote));
    }

    /**
     * Assert the shared decoder yields associative NDJSON rows.
     */
    public function testYieldsStrictNdjsonRows(): void
    {
        $stream = $this->stream(
            "{\"id\":\"one\",\"nested\":{\"enabled\":true}}\n{}\n",
        );

        try {
            $rows = iterator_to_array(
                (new TenantArchiveObjectReader)->rows(
                    $stream,
                    'archive/tables/t-tenants/0000000000000000001.ndjson',
                ),
            );
        } finally {
            fclose($stream);
        }

        $this->assertSame([
            [
                'id' => 'one',
                'nested' => ['enabled' => true],
            ],
            [],
        ], $rows);
    }

    /**
     * Assert invalid NDJSON row shapes fail loudly.
     */
    #[DataProvider('invalidNdjsonRows')]
    public function testRejectsInvalidNdjsonRows(
        string $body,
        string $message,
    ): void {
        $stream = $this->stream($body);

        try {
            iterator_to_array(
                (new TenantArchiveObjectReader)->rows(
                    $stream,
                    'archive/tables/t-tenants/0000000000000000001.ndjson',
                ),
            );

            $this->fail('The invalid NDJSON row should be rejected.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                $message,
                $exception->getMessage(),
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * Return invalid NDJSON row bodies and their expected diagnostics.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function invalidNdjsonRows(): iterable
    {
        yield 'empty line' => ["\n", 'invalid NDJSON row'];
        yield 'list' => ["[]\n", 'rows must be JSON objects'];
        yield 'scalar' => ["\"value\"\n", 'rows must be JSON objects'];
        yield 'malformed object' => ["{invalid}\n", 'malformed NDJSON'];
        yield 'carriage return' => [
            "{\"id\":\"one\"}\r\n",
            'invalid NDJSON row',
        ];
    }

    /**
     * Assert a header can classify an interrupted object without reading its body.
     */
    public function testReadsAndClosesHeaderWithoutReadingBody(): void
    {
        $body = '{"id":"incomplete';
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: $object->group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $object->sequence,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"complete\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 18,
            rowBytes: 8,
            largestRowBytes: 8,
        );
        $remote = $this->stream($header->encode() . $body);
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('readStream')
            ->with('archive/' . $object->path)
            ->returns($remote);

        $actual = (new TenantArchiveObjectReader)->readHeader(
            $disk,
            'archive/' . $object->path,
            $object,
            $operationUuid,
            $groupIdentity,
        );

        $this->assertEquals($header, $actual);
        $this->assertFalse(is_resource($remote));
    }

    /**
     * Assert a failed header verification still closes its source stream.
     */
    public function testClosesSourceWhenHeaderVerificationFails(): void
    {
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: $object->group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $object->sequence,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );
        $remote = $this->stream($header->encode());
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('readStream')->returns($remote);

        try {
            (new TenantArchiveObjectReader)->readHeader(
                $disk,
                'archive/' . $object->path,
                $object,
                '018f0f4d-0c3e-7e8c-a942-6f4ee75a6130',
                $groupIdentity,
            );

            $this->fail('A foreign operation UUID should be rejected.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                'failed verification',
                $exception->getMessage(),
            );
        } finally {
            $this->assertFalse(is_resource($remote));
        }
    }

    #[TestWith(['one', 'one', 2], 'wrong cumulative count')]
    #[TestWith(['one', 'four', 1], 'running maximum decreases')]
    #[TestWith(['four', 'one', 1], 'maximum grows beyond the next body')]
    public function testRejectsObjectFromAnotherSequence(string $original, string $replacement, int $rows): void
    {
        $body = "{\"id\":\"two\"}\n";
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $first = static function (string $id, int $count) use ($operationUuid, $groupIdentity): TenantArchiveObjectHeader {
            $contents = str_repeat("{\"id\":\"{$id}\"}\n", $count);

            return TenantArchiveObjectHeader::create(
                group: TenantArchiveGroup::table('tenants'),
                operationUuid: $operationUuid,
                groupIdentity: $groupIdentity,
                sequence: 1,
                rowCount: $count,
                bodyChecksum: hash('xxh128', $contents),
                objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($contents),
                rowBytes: strlen($id) * $count,
                largestRowBytes: strlen($id),
            );
        };
        $second = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: 2,
            rowCount: 1,
            bodyChecksum: hash('xxh128', $body),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($body),
            rowBytes: 3,
            largestRowBytes: 3,
            previous: $first($original, 1),
        );
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 2);
        $remote = $this->stream($second->encode() . $body);
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('readStream')->returns($remote);

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'does not continue its declared sequence',
        );

        try {
            (new TenantArchiveObjectReader)->read(
                $disk,
                'archive/' . $object->path,
                $object,
                $operationUuid,
                $groupIdentity,
                static fn (): null => null,
                $first($replacement, $rows),
            );
        } finally {
            $this->assertFalse(is_resource($remote));
        }
    }

    /**
     * Assert a complete header cannot hide a truncated body.
     */
    public function testRejectsTruncatedObjectBody(): void
    {
        $completeBody = "{\"id\":\"one\"}\n{\"id\":\"two\"}\n";
        $truncatedBody = "{\"id\":\"one\"}\n";
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: $object->group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $object->sequence,
            rowCount: 2,
            bodyChecksum: hash('xxh128', $completeBody),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($completeBody),
            rowBytes: 6,
            largestRowBytes: 3,
        );
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('readStream')
            ->returns($this->stream($header->encode() . $truncatedBody));

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('object body');

        (new TenantArchiveObjectReader)->read(
            $disk,
            'archive/' . $object->path,
            $object,
            $operationUuid,
            $groupIdentity,
            static fn (): null => null,
        );
    }

    /**
     * Assert every NDJSON body ends at a complete line.
     */
    public function testRejectsIncompleteFinalRow(): void
    {
        $body = '{"id":"one"}';
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: $object->group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $object->sequence,
            rowCount: 1,
            bodyChecksum: hash('xxh128', $body),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($body),
            rowBytes: 3,
            largestRowBytes: 3,
        );
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('readStream')
            ->returns($this->stream($header->encode() . $body));

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('incomplete final row');

        (new TenantArchiveObjectReader)->read(
            $disk,
            'archive/' . $object->path,
            $object,
            $operationUuid,
            $groupIdentity,
            static fn (): null => null,
        );
    }

    /**
     * Assert a later foreign link fails without reading its predecessor.
     */
    public function testRejectsLaterObjectFromAnotherIdentityDirectly(): void
    {
        $operationUuid = $this->operationUuid();
        $foreignIdentity = $this->groupIdentity('tenants-v1');
        $first = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $foreignIdentity,
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );
        $body = "{\"id\":\"two\"}\n";
        $second = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $foreignIdentity,
            sequence: 2,
            rowCount: 1,
            bodyChecksum: hash('xxh128', $body),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + strlen($body),
            rowBytes: 3,
            largestRowBytes: 3,
            previous: $first,
        );
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 2);
        $remote = $this->stream($second->encode() . $body);
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('readStream')
            ->with('archive/' . $object->path)
            ->returns($remote);

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('failed verification');

        try {
            (new TenantArchiveObjectReader)->read(
                $disk,
                'archive/' . $object->path,
                $object,
                $operationUuid,
                $this->groupIdentity('tenants-v2'),
                static fn (): null => null,
            );
        } finally {
            $this->assertFalse(is_resource($remote));
        }
    }

    /**
     * Return a readable temporary stream.
     *
     * @return resource
     */
    private function stream(string $contents): mixed
    {
        $stream = fopen('php://temp', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * Return a deterministic test group identity.
     */
    private function groupIdentity(string $value): string
    {
        return hash('xxh128', $value);
    }

    /**
     * Return a deterministic test operation UUID.
     */
    private function operationUuid(): string
    {
        return '018f0f4d-0c3e-7e8c-a942-6f4ee75a612f';
    }
}
