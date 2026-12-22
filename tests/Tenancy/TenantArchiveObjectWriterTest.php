<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectWriter;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;

use function fwrite;
use function hash;
use function rewind;
use function stream_get_contents;
use function strlen;
use function substr;

class TenantArchiveObjectWriterTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the writer publishes and verifies deterministic row bytes.
     */
    public function testWritesAndVerifiesDeterministicObject(): void
    {
        $stored = null;
        $writeStream = null;
        $readStream = null;
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('writeStream')
            ->with(
                'archive/tables/t-tenants/0000000000000000001.ndjson',
                Argument::satisfies(is_resource(...)),
            )
            ->resolves(
                static function (
                    string $path,
                    mixed $stream,
                ) use (&$stored, &$writeStream): bool {
                    $writeStream = $stream;
                    $stored = stream_get_contents($stream);

                    return true;
                },
            );
        $disk->expects('readStream')
            ->resolves(
                function () use (&$stored, &$readStream): mixed {
                    $readStream = $this->stream($stored);

                    return $readStream;
                },
            );
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);

        $header = (new TenantArchiveObjectWriter(
            new TenantArchiveObjectReader,
        ))->write(
            $disk,
            'archive/' . $object->path,
            $object,
            $this->operationUuid(),
            $this->groupIdentity('tenants-v1'),
            [['b' => 2, 'a' => 1]],
        );

        $this->assertSame(1, $header->rowCount);
        $this->assertSame(strlen($stored), $header->objectBytes);
        $this->assertSame(64, $header->rowBytes);
        $this->assertSame(hash('xxh128', "{\"a\":1,\"b\":2}\n"), $header->bodyChecksum);
        $this->assertSame(
            "{\"a\":1,\"b\":2}\n",
            substr($stored, TenantArchiveObjectHeader::BYTE_LENGTH),
        );
        $this->assertFalse(\is_resource($writeStream));
        $this->assertFalse(\is_resource($readStream));
    }

    /**
     * Assert each object continues the verified sequence.
     */
    public function testWritesCumulativeObjectSequence(): void
    {
        $stored = [];
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('writeStream')
            ->times(2)
            ->resolves(
                static function (
                    string $path,
                    mixed $stream,
                ) use (&$stored): bool {
                    $stored[$path] = stream_get_contents($stream);

                    return true;
                },
            );
        $disk->expects('readStream')
            ->times(2)
            ->resolves(
                function (string $path) use (&$stored): mixed {
                    return $this->stream($stored[$path]);
                },
            );
        $writer = new TenantArchiveObjectWriter(
            new TenantArchiveObjectReader,
        );
        $firstObject = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);
        $secondObject = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 2);
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $first = $writer->write(
            $disk,
            'archive/' . $firstObject->path,
            $firstObject,
            $this->operationUuid(),
            $groupIdentity,
            [['id' => 'one', 'details' => ['€', null, true, (new TenantArchiveRowCodec)->encodeBinary("\0a")]]],
        );
        $second = $writer->write(
            $disk,
            'archive/' . $secondObject->path,
            $secondObject,
            $this->operationUuid(),
            $groupIdentity,
            [['id' => 'two'], ['id' => 'three']],
            $first,
        );

        $this->assertSame(3, $second->cumulativeRowCount);
        $this->assertSame(9, $first->rowBytes);
        $this->assertSame(8, $second->rowBytes);
        $this->assertSame(9, $second->largestRowBytes);
        $this->assertSame($first->operationUuid, $second->operationUuid);
        $this->assertNotSame(
            $first->headerChecksum,
            $second->headerChecksum,
        );
    }

    /**
     * Assert a failed upload closes its package-owned stream.
     */
    public function testClosesStreamWhenUploadFails(): void
    {
        $writeStream = null;
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('writeStream')
            ->resolves(
                static function (
                    string $path,
                    mixed $stream,
                ) use (&$writeStream): bool {
                    $writeStream = $stream;

                    return false;
                },
            );
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to write tenant archive object');

        try {
            (new TenantArchiveObjectWriter(
                new TenantArchiveObjectReader,
            ))->write(
                $disk,
                'archive/' . $object->path,
                $object,
                $this->operationUuid(),
                $this->groupIdentity('tenants-v1'),
                [['id' => 'one']],
            );
        } finally {
            $this->assertFalse(\is_resource($writeStream));
        }
    }

    /**
     * Assert an empty chunk cannot create an archive object.
     */
    public function testRejectsEmptyObject(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $object = TenantArchiveObject::create(TenantArchiveGroup::table('tenants'), 1);

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('header facts are invalid');

        (new TenantArchiveObjectWriter(
            new TenantArchiveObjectReader,
        ))->write(
            $disk,
            'archive/' . $object->path,
            $object,
            $this->operationUuid(),
            $this->groupIdentity('tenants-v1'),
            [],
        );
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
