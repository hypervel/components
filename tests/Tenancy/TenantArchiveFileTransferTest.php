<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Filesystem\Factory;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFileTransfer;
use Hypervel\Tenancy\Exceptions\TenantArchiveFileReadException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function fwrite;
use function is_resource;
use function rewind;

class TenantArchiveFileTransferTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedOrShortArchiveWritesPreventPublicationAndCloseTheStream(bool $written): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $storage = Double::for(Factory::class)->strict();
        $storage->expects('disk')->with('uploads')->returns($disk);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'body');
        rewind($stream);
        $disk->expects('readStream')->with('photo')->returns($stream);
        $disk->expects('writeStream')->with('archive', $stream)->returns($written);
        if ($written) {
            $disk->expects('size')->with('archive')->returns(3);
        }

        $files = new TenantArchiveFileTransfer($storage, new Repository);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to store tenant archive file');
        try {
            $files->capture(new TenantArchiveFile('photo', 'uploads', 'photo', 4), $disk, 'archive');
        } finally {
            $this->assertFalse(is_resource($stream));
        }
    }

    public function testStaleFileCannotHideChildCancellationDuringCleanup(): void
    {
        $files = new TenantArchiveFileTransfer(Double::for(Factory::class)->strict(), new Repository(['tenancy' => ['data_operations' => ['file_concurrency' => 2]]]));
        $canceled = new CanceledException;
        try {
            $files->transfer([
                static fn () => throw new TenantArchiveFileReadException('stale'),
                static function () use ($canceled): void {
                    try {
                        throw $canceled;
                    } finally {
                        throw new RuntimeException('cleanup');
                    }
                },
            ]);
            $this->fail('The batch must fail without retrying the stale file.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($canceled, $exception->getPrevious()->getPrevious());
        }
    }
}
