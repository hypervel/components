<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Sftp;

use ErrorException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\ControllableStreamWrapper;
use Hypervel\Tests\TestCase;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function clearstatcache;
use function serialize;
use function stream_wrapper_unregister;

class SftpTest extends TestCase
{
    protected const STREAM_SCHEME = 'hypervel-sftp-write-test';

    protected const FAILURE_SCHEME = 'hypervel-sftp-failure-test';

    protected Filesystem $filesystem;

    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('SftpTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        $this->filesystem->makeDirectory($this->tempDir, 0777, true);
        ControllableStreamWrapper::reset();

        $this->assertTrue(stream_wrapper_register(self::STREAM_SCHEME, ControllableStreamWrapper::class));
        $this->assertTrue(stream_wrapper_register(self::FAILURE_SCHEME, SftpFailingOpenStreamWrapper::class));
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);
        stream_wrapper_unregister(self::FAILURE_SCHEME);
        ControllableStreamWrapper::reset();
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Assert put and get use remote contents.
     */
    public function testPutAndGetUseRemoteContents(): void
    {
        $path = $this->tempDir . '/put';
        $this->filesystem->put($path, '');

        $sftp = new SftpFileHarness($path);

        $sftp->put('/app/current.txt', 'contents');

        $this->assertSame('contents', $sftp->get('/app/current.txt'));
    }

    /**
     * Assert put exact-writes contents and rejects a stalled write.
     */
    public function testPutRejectsShortWrites(): void
    {
        $path = $this->streamPath('short-write');
        ControllableStreamWrapper::$writeLimits[$path] = 2;

        try {
            (new SftpControlledWriteHarness($path))->put('/app/current.txt', 'abcdef');
            $this->fail('Expected the remote write to fail.');
        } catch (SftpException $exception) {
            $this->assertSame('Unable to write remote file [/app/current.txt].', $exception->getMessage());
        }

        $this->assertSame('ab', ControllableStreamWrapper::$contents[$path]);
        $this->assertContains("close:{$path}", ControllableStreamWrapper::$events);
    }

    /**
     * Assert put applies a requested mode before writing remote contents.
     */
    public function testPutAppliesModeBeforeWritingContents(): void
    {
        $path = $this->streamPath('mode');
        $sftp = new SftpControlledWriteHarness($path);

        $sftp->put('/app/current.txt', 'abcdef', 04700);

        $this->assertSame([[0700, ''], [04700, 'abcdef']], $sftp->permissions);
        $this->assertSame('abcdef', ControllableStreamWrapper::$contents[$path]);
    }

    /**
     * Assert attributes expose size and timestamps.
     */
    public function testAttributesExposeSizeAndTimestamps(): void
    {
        $sftp = new SftpTestHarness;
        $sftp->stats['/app/current.txt'] = ['size' => 123, 'mtime' => 456, 'mode' => 0100644];

        $this->assertSame(123, $sftp->size('/app/current.txt'));
        $this->assertSame(456, $sftp->lastModified('/app/current.txt'));
        $this->assertSame(0100644, $sftp->attributes('/app/current.txt')->mode());
    }

    /**
     * Assert missing remote paths do not exist.
     */
    public function testMissingRemotePathDoesNotExist(): void
    {
        $existingPath = $this->tempDir . '/exists';
        $this->filesystem->put($existingPath, '');

        $this->assertTrue((new SftpExistsHarness($existingPath))->exists('/app/current.txt'));
        $this->assertFalse((new SftpExistsHarness($existingPath . '-missing'))->exists('/app/missing.txt'));
    }

    /**
     * Assert existence checks bypass PHP's cached URL stat result.
     */
    public function testExistsBypassesPhpUrlStatCache(): void
    {
        $this->assertTrue(stream_wrapper_register('hypervel-sftp-stat', SftpStatCacheStreamWrapper::class));
        SftpStatCacheStreamWrapper::$exists = true;

        try {
            clearstatcache();

            $sftp = new SftpExistsHarness('hypervel-sftp-stat://remote/path');

            $this->assertTrue($sftp->exists('/remote/path'));

            SftpStatCacheStreamWrapper::$exists = false;

            $this->assertFalse($sftp->exists('/remote/path'));
        } finally {
            stream_wrapper_unregister('hypervel-sftp-stat');
            clearstatcache();
        }
    }

    /**
     * Assert missing remote attributes throw SFTP exceptions.
     */
    public function testMissingRemoteAttributesThrowSftpException(): void
    {
        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('Unable to stat remote path [/app/missing.txt].');

        (new SftpTestHarness)->attributes('/app/missing.txt');
    }

    /**
     * Assert stat warnings are normalized to the SFTP exception contract.
     */
    public function testAttributeWarningsThrowSftpException(): void
    {
        $failure = new ErrorException('native stat warning');
        $sftp = new SftpTestHarness;
        $sftp->statException = $failure;

        try {
            $sftp->attributes('/app/current.txt');
            $this->fail('Expected the stat warning to be normalized.');
        } catch (SftpException $exception) {
            $this->assertSame('Unable to stat remote path [/app/current.txt].', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testAttributeCancellationKeepsItsIdentity(): void
    {
        $cancellation = new CanceledException('stat canceled');
        $sftp = new SftpTestHarness;
        $sftp->statException = $cancellation;

        try {
            $sftp->attributes('/app/current.txt');
            $this->fail('Expected the stat cancellation to escape.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    /**
     * Assert remote file-open warnings retain the SFTP exception contract.
     */
    public function testFileOpenWarningsThrowSftpExceptions(): void
    {
        $failingPath = self::FAILURE_SCHEME . '://remote/path';
        $operations = [
            ['Unable to open remote file [/app/current.txt] for reading.', fn () => (new SftpFileHarness($failingPath))->readStream('/app/current.txt')],
            ['Unable to open remote file [/app/current.txt] for writing.', fn () => (new SftpFileHarness($failingPath))->writeStream('/app/current.txt')],
            ['Unable to read remote file [/app/current.txt].', fn () => (new SftpFileHarness($failingPath))->get('/app/current.txt')],
            ['Unable to list remote directory [/app].', fn () => (new SftpFileHarness($failingPath))->files('/app')],
        ];

        foreach ($operations as [$message, $operation]) {
            try {
                $operation();
                $this->fail('Expected the filesystem warning to be normalized.');
            } catch (SftpException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertInstanceOf(ErrorException::class, $exception->getPrevious());
                $this->assertSame('Simulated filesystem warning.', $exception->getPrevious()->getMessage());
            }
        }
    }

    /**
     * Assert directory listing separates files and directories.
     */
    public function testDirectoryListingSeparatesFilesAndDirectories(): void
    {
        $sftp = new SftpTestHarness;
        $sftp->directories['/app'] = ['.', '..', 'current.txt', 'releases'];
        $sftp->stats['/app/current.txt'] = ['mode' => 0100644];
        $sftp->stats['/app/releases'] = ['mode' => 040755];

        $this->assertSame(['current.txt'], $sftp->files('/app'));
        $this->assertSame(['releases'], $sftp->directories('/app'));
    }

    /**
     * Assert directory listing does not classify entries after stat failure.
     */
    public function testDirectoryListingRejectsEntriesWithoutAttributes(): void
    {
        $sftp = new SftpTestHarness;
        $sftp->directories['/app'] = ['.', '..', 'unknown'];

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('Unable to stat remote path [/app/unknown].');

        $sftp->files('/app');
    }

    /**
     * Assert failed deletes throw SFTP exceptions.
     */
    public function testFailedDeleteThrowsSftpException(): void
    {
        $this->expectException(SftpException::class);

        (new SftpTestHarness)->delete('/missing.txt');
    }

    /**
     * Assert wrapper paths use the numeric SFTP resource id.
     */
    public function testWrapperPathUsesNumericResourceId(): void
    {
        $this->assertSame('ssh2.sftp://7/app/current.txt', (new SftpPathHarness)->pathFor('/app/current.txt'));
        $this->assertSame('ssh2.sftp://7/home/deploy/app/current.txt', (new SftpPathHarness)->pathFor('app/current.txt'));
    }

    /**
     * Assert closed SFTP handles reject later operations.
     */
    public function testClosedSftpHandleRejectsOperations(): void
    {
        $sftp = new SftpTestHarness;
        $sftp->close();

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('The SSH SFTP handle has been closed.');

        $sftp->exists('/app/current.txt');
    }

    /**
     * Assert every resource-backed operation preserves the closed-handle error.
     */
    public function testClosedSftpHandleErrorIsNotRelabeled(): void
    {
        $operations = [
            fn (Sftp $sftp) => $sftp->readStream('/app/current.txt'),
            fn (Sftp $sftp) => $sftp->writeStream('/app/current.txt'),
            fn (Sftp $sftp) => $sftp->get('/app/current.txt'),
            fn (Sftp $sftp) => $sftp->files('/app'),
            fn (Sftp $sftp) => $sftp->attributes('/app/current.txt'),
        ];

        foreach ($operations as $operation) {
            $sftp = new Sftp(7);
            $sftp->close();

            try {
                $operation($sftp);
                $this->fail('Expected the closed SFTP handle to reject the operation.');
            } catch (SftpException $exception) {
                $this->assertSame('The SSH SFTP handle has been closed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    /**
     * Assert live SFTP handles cannot serialize.
     */
    public function testSftpCannotSerialize(): void
    {
        $this->expectException(SftpException::class);

        serialize(new SftpTestHarness);
    }

    /**
     * Build a controlled stream path.
     */
    protected function streamPath(string $name): string
    {
        return self::STREAM_SCHEME . '://' . $name;
    }
}

class SftpTestHarness extends Sftp
{
    /**
     * @var array<string, string>
     */
    public array $contents = [];

    /**
     * @var array<string, array<int|string, mixed>>
     */
    public array $stats = [];

    public ?Throwable $statException = null;

    /**
     * @var array<string, array<int, string>>
     */
    public array $directories = [];

    public function __construct()
    {
        parent::__construct('Resource id #1');
    }

    /**
     * Read fake remote file contents.
     */
    protected function readContents(string $remotePath): string|false
    {
        return $this->contents[$remotePath] ?? false;
    }

    /**
     * Scan a fake remote directory.
     */
    protected function scanDirectory(string $remotePath): array
    {
        return $this->directories[$remotePath] ?? [];
    }

    /**
     * Call fake SFTP functions.
     */
    protected function callSftp(string $function, mixed ...$parameters): mixed
    {
        if ($function === 'ssh2_sftp_stat' && $this->statException !== null) {
            throw $this->statException;
        }

        return match ($function) {
            'ssh2_sftp_stat', 'ssh2_sftp_lstat' => $this->stats[$parameters[1]] ?? false,
            'ssh2_sftp_unlink' => false,
            default => true,
        };
    }
}

class SftpFileHarness extends Sftp
{
    public function __construct(
        protected string $localPath,
    ) {
        parent::__construct(7);
    }

    /**
     * Return a local path in place of an SFTP wrapper URL.
     */
    protected function wrapperPath(string $remotePath): string
    {
        return $this->localPath;
    }
}

class SftpControlledWriteHarness extends Sftp
{
    /** @var list<array{int, null|string}> */
    public array $permissions = [];

    public function __construct(
        protected string $path,
    ) {
        parent::__construct(7);
    }

    /**
     * Record the requested mode and contents visible at that point.
     */
    public function chmod(string $remotePath, int $mode): void
    {
        $this->permissions[] = [$mode, ControllableStreamWrapper::$contents[$this->path] ?? null];
    }

    /**
     * Return the controlled path in place of an SFTP wrapper URL.
     */
    protected function wrapperPath(string $remotePath): string
    {
        return $this->path;
    }
}

class SftpExistsHarness extends Sftp
{
    public function __construct(
        protected string $localPath,
    ) {
        parent::__construct(7);
    }

    /**
     * Return the local test path in place of an SFTP wrapper URL.
     */
    protected function wrapperPath(string $remotePath): string
    {
        return $this->localPath;
    }
}

class SftpStatCacheStreamWrapper
{
    public static bool $exists = true;

    public mixed $context;

    /**
     * Return the current fake remote-path attributes.
     *
     * @return array<int, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        if (! static::$exists) {
            return false;
        }

        return [
            0 => 0,
            1 => 0,
            2 => 0100644,
            3 => 1,
            4 => 0,
            5 => 0,
            6 => 0,
            7 => 1,
            8 => 0,
            9 => 0,
            10 => 0,
            11 => -1,
            12 => -1,
        ];
    }
}

class SftpPathHarness extends Sftp
{
    public function __construct()
    {
        parent::__construct(7);
    }

    protected function callSftp(string $function, mixed ...$parameters): mixed
    {
        return '/home/deploy';
    }

    /**
     * Expose wrapper path construction for tests.
     */
    public function pathFor(string $remotePath): string
    {
        return $this->wrapperPath($remotePath);
    }
}

class SftpFailingOpenStreamWrapper
{
    public mixed $context;

    /**
     * Simulate Hypervel converting a file-open warning to an exception.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        throw new ErrorException('Simulated filesystem warning.');
    }

    /**
     * Simulate Hypervel converting a directory-open warning to an exception.
     */
    public function dir_opendir(string $path, int $options): bool
    {
        throw new ErrorException('Simulated filesystem warning.');
    }
}
