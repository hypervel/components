<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TenantArchivePathTest extends TestCase
{
    /**
     * Normalize a relative archive prefix and derive its paths.
     */
    public function testItNormalizesARelativePrefixAndDerivesPaths(): void
    {
        $path = TenantArchivePath::from('exports\acme/');

        $this->assertSame('exports/acme', $path->prefix);
        $this->assertSame(
            'exports/acme/manifest.json',
            $path->manifest(),
        );
        $this->assertSame(
            'exports/acme.tenancy-tmp/019be89d-6cec-7d65-8d27-a977a6039c61',
            $path->temporaryPrefix(
                '019be89d-6cec-7d65-8d27-a977a6039c61',
            ),
        );
        $this->assertSame(
            'exports/acme/tenants/000001-2-abc.ndjson',
            $path->finalObject(
                'tenants/000001-2-abc.ndjson',
            ),
        );
        $this->assertSame(
            'exports/acme.tenancy-tmp/019be89d-6cec-7d65-8d27-a977a6039c61/tenants/000001-2-abc.ndjson',
            $path->temporaryObject(
                '019be89d-6cec-7d65-8d27-a977a6039c61',
                'tenants/000001-2-abc.ndjson',
            ),
        );
    }

    /**
     * Reject an invalid archive prefix.
     */
    #[DataProvider('invalidPathProvider')]
    public function testItRejectsAnInvalidArchivePrefix(string $path): void
    {
        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('valid relative prefix');

        TenantArchivePath::from($path);
    }

    /**
     * Provide invalid archive prefixes.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidPathProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'root' => ['/'];
        yield 'unix absolute' => ['/exports/acme'];
        yield 'windows absolute' => ['C:\exports\acme'];
        yield 'uri' => ['s3://bucket/acme'];
        yield 'current directory' => ['exports/./acme'];
        yield 'parent directory' => ['exports/../acme'];
        yield 'manifest path' => ['exports/acme/manifest.json'];
    }
}
