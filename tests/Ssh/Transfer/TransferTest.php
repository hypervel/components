<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Transfer;

use Closure;
use ErrorException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Sftp\FileAttributes;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Transfer\DirectorySync;
use Hypervel\Ssh\Transfer\DirectorySyncPlanner;
use Hypervel\Ssh\Transfer\DirectoryUploader;
use Hypervel\Ssh\Transfer\Downloader;
use Hypervel\Ssh\Transfer\LocalDirectory;
use Hypervel\Ssh\Transfer\RemoteDirectory;
use Hypervel\Ssh\Transfer\Uploader;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\ControllableStreamWrapper;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_key_first;
use function dirname;
use function file_exists;
use function file_put_contents;
use function filemtime;
use function filesize;
use function glob;
use function is_dir;
use function is_resource;
use function lstat;
use function ltrim;
use function stream_wrapper_unregister;
use function symlink;
use function time;
use function touch;

class TransferTest extends TestCase
{
    use VerifiesDoubles;

    protected const STREAM_SCHEME = 'hypervel-transfer-test';

    protected string $tempDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('SshTransferTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
        ControllableStreamWrapper::reset();
        FilesystemFunctions::reset();

        $this->assertTrue(stream_wrapper_register(self::STREAM_SCHEME, ControllableStreamWrapper::class));
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);
        ControllableStreamWrapper::reset();
        FilesystemFunctions::reset();
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Assert uploader writes in chunks and renames atomically.
     */
    public function testUploaderWritesChunksAndRenamesAtomically(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'abcdef');

        $sftp = new TransferTestSftp($this->tempDir . '/remote');
        $bytes = (new Uploader($sftp, 2))->upload($localPath, '/app/current.txt');

        $this->assertSame(6, $bytes);
        $this->assertSame('abcdef', file_get_contents($this->tempDir . '/remote/app/current.txt'));
        $this->assertSame('/app/current.txt', $sftp->renamedTo);
    }

    /**
     * Assert downloader writes remote contents locally.
     */
    public function testDownloaderWritesRemoteContentsLocally(): void
    {
        $remoteRoot = $this->tempDir . '/remote';
        mkdir($remoteRoot . '/app', 0777, true);
        file_put_contents($remoteRoot . '/app/current.txt', 'abcdef');

        $localPath = $this->tempDir . '/downloaded.txt';
        $bytes = (new Downloader(new TransferTestSftp($remoteRoot), 2))->download('/app/current.txt', $localPath);

        $this->assertSame(6, $bytes);
        $this->assertSame('abcdef', file_get_contents($localPath));
    }

    /**
     * Assert uploader closes its local stream when the remote stream cannot open.
     */
    public function testUploaderClosesLocalStreamWhenRemoteOpenFails(): void
    {
        $localPath = $this->streamPath('uploader-local');
        ControllableStreamWrapper::$contents[$localPath] = 'payload';

        try {
            (new Uploader(new TransferOpenFailureSftp(writeFailure: true), 2))
                ->upload($localPath, '/app/current.txt');
            $this->fail('Expected the remote stream open to fail.');
        } catch (SftpException $exception) {
            $this->assertSame('remote write open failed', $exception->getMessage());
        }

        $this->assertContains("close:{$localPath}", ControllableStreamWrapper::$events);
    }

    /**
     * Assert downloader closes its remote stream when the local stream cannot open.
     */
    public function testDownloaderClosesRemoteStreamWhenLocalOpenFails(): void
    {
        $remotePath = $this->streamPath('downloader-remote');
        ControllableStreamWrapper::$contents[$remotePath] = 'payload';

        try {
            (new Downloader(new TransferControlledSftp(readPath: $remotePath), 2))
                ->download('/app/current.txt', $this->tempDir . '/missing/current.txt');
            $this->fail('Expected the local stream open to fail.');
        } catch (SftpException $exception) {
            $this->assertStringContainsString('Unable to resolve the local directory', $exception->getMessage());
        }

        $this->assertContains("close:{$remotePath}", ControllableStreamWrapper::$events);
    }

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testUploaderFailurePreservesTargetAndPrimaryError(?bool $canceled): void
    {
        $localPath = $this->streamPath('uploader-read-failure');
        ControllableStreamWrapper::$contents[$localPath] = 'new-value';
        ControllableStreamWrapper::$readFailures[$localPath] = 2;

        $remoteRoot = $this->tempDir . '/remote';
        mkdir($remoteRoot . '/app', 0777, true);
        file_put_contents($remoteRoot . '/app/current.txt', 'old-value');

        $sftp = new TransferTestSftp($remoteRoot);
        $sftp->deleteFailure = $canceled === null ? null : new RuntimeException('Delete failed.', previous: $canceled ? new CanceledException('Canceled.') : null);

        try {
            (new Uploader($sftp, 2))->upload($localPath, '/app/current.txt');
            $this->fail('Expected the local read to fail.');
        } catch (RuntimeException $exception) {
            if ($canceled === true) {
                $this->assertSame($sftp->deleteFailure, $exception);
            } else {
                $this->assertSame("Unable to read local file [{$localPath}].", $exception->getMessage());
            }
        }

        $this->assertSame('old-value', file_get_contents($remoteRoot . '/app/current.txt'));
        $this->assertSame([], glob($remoteRoot . '/app/current.txt.*.part'));
    }

    /**
     * Assert download failure preserves the old target and removes its local temp file.
     */
    public function testDownloaderFailurePreservesTargetAndRemovesTemporaryFile(): void
    {
        $remoteStreamPath = $this->streamPath('downloader-read-failure');
        ControllableStreamWrapper::$contents[$remoteStreamPath] = 'new-value';
        ControllableStreamWrapper::$readFailures[$remoteStreamPath] = 2;

        $localPath = $this->tempDir . '/downloaded.txt';
        file_put_contents($localPath, 'old-value');

        try {
            (new Downloader(new TransferControlledSftp(readPath: $remoteStreamPath), 2))
                ->download('/app/current.txt', $localPath);
            $this->fail('Expected the remote read to fail.');
        } catch (SftpException $exception) {
            $this->assertSame('Unable to read remote file [/app/current.txt].', $exception->getMessage());
        }

        $this->assertSame('old-value', file_get_contents($localPath));
        $this->assertSame([], glob($this->tempDir . '/.downloaded.txt.*'));
    }

    /**
     * Assert uploader rejects a remote stream that stops accepting a chunk.
     */
    public function testUploaderRejectsShortRemoteWrite(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'abcdef');

        $remoteStreamPath = $this->streamPath('uploader-write-failure');
        ControllableStreamWrapper::$writeLimits[$remoteStreamPath] = 2;
        $sftp = new TransferControlledSftp(writePath: $remoteStreamPath);

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('Unable to write remote file [/app/current.txt].');

        try {
            (new Uploader($sftp, 6))->upload($localPath, '/app/current.txt');
        } finally {
            $this->assertSame('ab', ControllableStreamWrapper::$contents[$remoteStreamPath]);
            $this->assertCount(1, $sftp->deleted);
            $this->assertContains("close:{$remoteStreamPath}", ControllableStreamWrapper::$events);
        }
    }

    /**
     * Assert downloader exact-writes each local chunk.
     */
    public function testDownloaderRejectsShortLocalWrite(): void
    {
        $localStreamPath = $this->streamPath('downloader-write-failure');
        ControllableStreamWrapper::$writeLimits[$localStreamPath] = 2;
        $stream = fopen($localStreamPath, 'wb');
        $this->assertIsResource($stream);

        try {
            $this->expectException(SftpException::class);
            $this->expectExceptionMessage('Unable to write local file [/local/current.txt].');

            (new TransferDownloaderHarness)->write($stream, 'abcdef', '/local/current.txt');
        } finally {
            fclose($stream);
            $this->assertSame('ab', ControllableStreamWrapper::$contents[$localStreamPath]);
        }
    }

    /**
     * Assert a failed local atomic rename keeps the existing target and removes the temp file.
     */
    public function testDownloaderRenameFailurePreservesExistingTarget(): void
    {
        $remoteRoot = $this->tempDir . '/remote';
        mkdir($remoteRoot . '/app', 0777, true);
        file_put_contents($remoteRoot . '/app/current.txt', 'contents');

        $localPath = $this->tempDir . '/target-directory';
        mkdir($localPath);
        $failure = new ErrorException('rename warning');
        FilesystemFunctions::failNext('rename', $failure);

        try {
            (new Downloader(new TransferTestSftp($remoteRoot), 2))->download('/app/current.txt', $localPath);
            $this->fail('Expected the local atomic rename to fail.');
        } catch (SftpException $exception) {
            $this->assertSame("Unable to replace local file [{$localPath}].", $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertDirectoryExists($localPath);
        $this->assertSame([], glob($this->tempDir . '/.target-directory.*'));
    }

    /**
     * Assert filesystem warnings retain the transfer exception contracts.
     */
    public function testFilesystemWarningsThrowSftpExceptions(): void
    {
        $localPath = $this->tempDir . '/local.txt';

        foreach ($this->filesystemOperations($localPath) as [$function, $message, $operation]) {
            $failure = new ErrorException("{$function} warning");
            FilesystemFunctions::failNext($function, $failure);

            try {
                $operation();
                $this->fail("Expected the {$function} warning to be normalized.");
            } catch (SftpException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertSame($failure, $exception->getPrevious());
            }
        }

        $this->assertSame([], glob($this->tempDir . '/.local.txt.*'));
    }

    public function testFilesystemCancellationKeepsItsIdentity(): void
    {
        $localPath = $this->tempDir . '/local.txt';

        foreach ($this->filesystemOperations($localPath) as [$function, , $operation]) {
            $cancellation = new CanceledException("{$function} canceled");
            FilesystemFunctions::failNext($function, $cancellation);

            try {
                $operation();
                $this->fail("Expected the {$function} cancellation to escape.");
            } catch (CanceledException $exception) {
                $this->assertSame($cancellation, $exception);
            }
        }

        $this->assertSame([], glob($this->tempDir . '/.local.txt.*'));
    }

    /**
     * Assert uploader cleans its temp file and preserves the target when the remote rename fails.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testUploaderRenameFailurePreservesExistingTarget(bool $withFallback): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'new-value');

        $remoteRoot = $this->tempDir . '/remote';
        mkdir($remoteRoot . '/app', 0777, true);
        file_put_contents($remoteRoot . '/app/current.txt', 'old-value');

        $sftp = new TransferTestSftp($remoteRoot);
        $sftp->failRename = true;
        $replaceExisting = $withFallback ? static fn (): int => 127 : null;

        try {
            (new Uploader($sftp, 2, $replaceExisting))->upload($localPath, '/app/current.txt');
            $this->fail('Expected the remote atomic rename to fail.');
        } catch (SftpException $exception) {
            $this->assertSame(
                $withFallback ? 'Unable to replace remote file [/app/current.txt]: mv exited with code 127.' : 'remote rename failed',
                $exception->getMessage(),
            );
        }

        $this->assertSame('old-value', file_get_contents($remoteRoot . '/app/current.txt'));
        $this->assertSame([], glob($remoteRoot . '/app/current.txt.*.part'));
    }

    public function testAtomicUploadFailsWhenTheServerIgnoresTheReplacementCommand(): void
    {
        $local = $this->tempDir . '/local';
        $remote = $this->tempDir . '/remote';
        $sftp = new TransferTestSftp($remote);
        $sftp->failRename = true;
        file_put_contents($local, 'new');
        file_put_contents($remote . '/target', 'old');
        $connection = Double::for(new Connection)->passthru();
        $connection->expects('sftp')->resolves(fn (Closure $callback) => $callback($sftp));
        $connection->expects('run')->returns(CommandResult::success());

        try {
            $connection->upload(new OperationContext('upload', null, 10, 5), $local, '/target');
            $this->fail('An ignored replacement command must fail the upload.');
        } catch (SftpException $exception) {
            $this->assertSame('The server did not confirm replacement of remote file [/target].', $exception->getMessage());
        }

        $this->assertSame('old', file_get_contents($remote . '/target'));
        $this->assertSame([], glob($remote . '/target.*.part'));
    }

    /**
     * Assert requested modes are applied at the correct publication boundary.
     */
    public function testUploaderAppliesRequestedModesAtTheCorrectBoundary(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');

        $atomicSftp = new TransferTestSftp($this->tempDir . '/atomic-remote');
        (new Uploader($atomicSftp, 2))->upload($localPath, '/app/current.txt', mode: 04640);

        $temporaryPath = array_key_first($atomicSftp->permissions);
        $this->assertIsString($temporaryPath);
        $this->assertSame([[0640, ''], [04640, 'payload']], $atomicSftp->permissions[$temporaryPath]);
        $this->assertSame("open:{$temporaryPath}", $atomicSftp->operations[0]);
        $this->assertSame("chmod:{$temporaryPath}", $atomicSftp->operations[1]);
        $this->assertSame("chmod:{$temporaryPath}", $atomicSftp->operations[2]);
        $this->assertSame("rename:{$temporaryPath}:/app/current.txt", $atomicSftp->operations[3]);

        $directSftp = new TransferTestSftp($this->tempDir . '/direct-remote');
        (new Uploader($directSftp, 2))->upload($localPath, '/app/current.txt', atomic: false, mode: 0600);

        $this->assertSame([[0600, '']], $directSftp->permissions['/app/current.txt']);
        $this->assertSame(['open:/app/current.txt', 'chmod:/app/current.txt'], $directSftp->operations);
    }

    /**
     * Assert directory uploader uploads nested files.
     */
    public function testDirectoryUploaderUploadsNestedFiles(): void
    {
        $localRoot = $this->tempDir . '/local';
        mkdir($localRoot . '/nested', 0777, true);
        mkdir($localRoot . '/nested/empty');
        symlink($localRoot . '/nested', $localRoot . '/link');
        file_put_contents($localRoot . '/one.txt', 'one');
        file_put_contents($localRoot . '/nested/two.txt', 'two');

        $remoteRoot = $this->tempDir . '/remote';
        $sftp = new TransferTestSftp($remoteRoot);
        $result = (new DirectoryUploader($sftp, 2))->upload($localRoot, '/app');

        $this->assertEqualsCanonicalizing(['/app', '/app/one.txt', '/app/nested/two.txt'], $sftp->attributeLookups);
        $this->assertSame(2, $result->count());
        $this->assertSame(6, $result->bytes());
        $this->assertDirectoryExists($remoteRoot . '/app/nested/empty');
        $this->assertDirectoryDoesNotExist($remoteRoot . '/app/link');
        $this->assertSame('one', file_get_contents($remoteRoot . '/app/one.txt'));
        $this->assertSame('two', file_get_contents($remoteRoot . '/app/nested/two.txt'));
    }

    public function testAtomicUploadRejectsIncompleteDestinationPermissionsBeforeWriting(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');
        $sftp = Double::for(Sftp::class)->strict();
        $sftp->expects('entryAttributes')->with('/target')->returns(new FileAttributes(['size' => 7]));

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('Unable to determine the permissions of remote path [/target].');
        (new Uploader($sftp))->upload($localPath, '/target');
    }

    public function testAnEmptyDirectoryCannotBeUploadedOverAFile(): void
    {
        $local = $this->tempDir . '/empty';
        mkdir($local);
        $sftp = new TransferTestSftp($this->tempDir);
        file_put_contents($this->tempDir . '/file', 'contents');

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('The remote transfer path [/file] is not a directory.');
        (new DirectoryUploader($sftp))->upload($local, '/file');
    }

    /**
     * Assert directory sync skips current files, uploads changed files, and deletes extraneous files.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDirectorySyncUploadsSkipsAndDeletes(bool $delete): void
    {
        $localRoot = $this->tempDir . '/local';
        $remoteRoot = $this->tempDir . '/remote';
        mkdir($localRoot . '/nested', 0777, true);
        mkdir($localRoot . '/nested/empty');
        mkdir($remoteRoot . '/app/nested', 0777, true);
        mkdir($localRoot . '/nested/new/child', 0777, true);
        file_put_contents($localRoot . '/nested/new/child/file', 'added');

        file_put_contents($localRoot . '/123', 'same');
        file_put_contents($remoteRoot . '/app/123', 'same');
        touch($remoteRoot . '/app/123', time() + 60);

        file_put_contents($localRoot . '/nested/changed.txt', 'new');
        file_put_contents($remoteRoot . '/app/nested/changed.txt', 'old');
        file_put_contents($remoteRoot . '/app/456', 'remove');
        mkdir($remoteRoot . '/app/empty-dir', 0777, true);

        $sftp = new TransferTestSftp($remoteRoot);
        $result = (new DirectorySync($sftp, 2))->sync($localRoot, '/app', delete: $delete, checksum: true);

        $lookups = [
            '/app', '/app/123', '/app/nested', '/app/nested/changed.txt', '/app/nested/changed.txt',
            '/app/nested/new/child/file',
            ...($delete ? ['/app/456', '/app/empty-dir'] : ['/app/nested/empty', '/app/nested/new']),
        ];
        $this->assertEqualsCanonicalizing($lookups, $sftp->attributeLookups);

        $this->assertSame(['nested/changed.txt' => 3, 'nested/new/child/file' => 5], $result->uploaded());
        $this->assertSame(['123'], $result->skipped());
        $this->assertSame($delete ? ['456', 'empty-dir/'] : [], $result->deleted());
        $this->assertDirectoryExists($remoteRoot . '/app/nested/empty');
        $this->assertSame('new', file_get_contents($remoteRoot . '/app/nested/changed.txt'));
        $this->assertSame(! $delete, file_exists($remoteRoot . '/app/456'));
        $this->assertSame(! $delete, is_dir($remoteRoot . '/app/empty-dir'));
    }

    #[TestWith([['mode' => 0100644], 'a size'])]
    #[TestWith([['mode' => 0100644, 'size' => 0], 'an mtime'])]
    public function testDirectorySyncRequiresMetadataBeforeSkippingAFile(array $attributes, string $missing): void
    {
        touch($this->tempDir . '/data', 0);
        $sftp = Double::for(Sftp::class)->strict();
        $sftp->expects('entryAttributes')->with('/data')->returns(new FileAttributes($attributes));

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage("Remote path [/data] did not include {$missing}.");
        (new DirectorySyncPlanner($sftp))->plan(new LocalDirectory($this->tempDir), new RemoteDirectory($sftp, '/'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDirectorySyncRejectsADirectoryInPlaceOfALocalFile(bool $delete): void
    {
        mkdir($this->tempDir . '/local');
        file_put_contents($this->tempDir . '/local/data', '');
        $remote = $this->tempDir . '/remote';
        mkdir($remote . '/data', 0777, true);

        $this->expectExceptionMessage('The remote transfer path [/data] is not a regular file.');
        (new DirectorySync(new TransferTestSftp($remote)))->sync($this->tempDir . '/local', '/', delete: $delete);
    }

    /**
     * Build a controlled stream path.
     */
    protected function streamPath(string $name): string
    {
        return self::STREAM_SCHEME . '://' . $name;
    }

    /**
     * Get each transfer operation with the filesystem function that can fail inside it.
     *
     * @return list<array{string, string, Closure(): mixed}>
     */
    protected function filesystemOperations(string $localPath): array
    {
        return [
            [
                'fopen',
                "Unable to open local file [{$localPath}] for reading.",
                fn () => (new Uploader(new TransferOpenFailureSftp))->upload($localPath, '/app/current.txt'),
            ],
            [
                'tempnam',
                "Unable to create a local temporary file for [{$localPath}].",
                fn () => (new Downloader(new TransferOpenFailureSftp))->download('/app/current.txt', $localPath),
            ],
            [
                'fopen',
                "Unable to open local file [{$localPath}] for writing.",
                fn () => (new Downloader(new TransferOpenFailureSftp))->download('/app/current.txt', $localPath),
            ],
            [
                'chmod',
                "Unable to set local file permissions for [{$localPath}].",
                fn () => (new Downloader(new TransferOpenFailureSftp))->download('/app/current.txt', $localPath),
            ],
            [
                'rename',
                "Unable to replace local file [{$localPath}].",
                fn () => (new Downloader(new TransferOpenFailureSftp))->download('/app/current.txt', $localPath),
            ],
            [
                'hash_file',
                "Unable to hash local file [{$localPath}].",
                fn () => (new TransferDirectorySyncPlannerHarness)->hashLocal($localPath),
            ],
        ];
    }
}

class TransferOpenFailureSftp extends Sftp
{
    public function __construct(
        protected bool $writeFailure = false,
        protected bool $readFailure = false,
    ) {
        parent::__construct(1);
    }

    public function entryAttributes(string $remotePath): ?FileAttributes
    {
        return null;
    }

    /**
     * Fail or open a fake readable remote stream.
     */
    public function readStream(string $remotePath): mixed
    {
        if ($this->readFailure) {
            throw new SftpException('remote read open failed');
        }

        return fopen('php://temp', 'rb');
    }

    /**
     * Fail or open a fake writable remote stream.
     */
    public function writeStream(string $remotePath): mixed
    {
        if ($this->writeFailure) {
            throw new SftpException('remote write open failed');
        }

        return fopen('php://temp', 'wb');
    }

    /**
     * Ignore cleanup for a stream that never opened.
     */
    public function delete(string $remotePath): void
    {
    }
}

class TransferControlledSftp extends Sftp
{
    /**
     * @var array<int, string>
     */
    public array $deleted = [];

    public function __construct(
        protected ?string $readPath = null,
        protected ?string $writePath = null,
    ) {
        parent::__construct(1);
    }

    public function entryAttributes(string $remotePath): ?FileAttributes
    {
        return null;
    }

    /**
     * Open the controlled readable stream.
     */
    public function readStream(string $remotePath): mixed
    {
        $stream = fopen($this->readPath ?? throw new RuntimeException('No controlled read path.'), 'rb');

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to open the controlled read stream.');
        }

        return $stream;
    }

    /**
     * Open the controlled writable stream.
     */
    public function writeStream(string $remotePath): mixed
    {
        $stream = fopen($this->writePath ?? throw new RuntimeException('No controlled write path.'), 'wb');

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to open the controlled write stream.');
        }

        return $stream;
    }

    /**
     * Record controlled cleanup.
     */
    public function delete(string $remotePath): void
    {
        $this->deleted[] = $remotePath;
    }

    /**
     * Record a controlled final rename.
     */
    public function rename(string $from, string $to): void
    {
    }
}

class TransferDownloaderHarness extends Downloader
{
    public function __construct()
    {
        parent::__construct(new TransferOpenFailureSftp);
    }

    /**
     * Write a chunk through the downloader's exact-write boundary.
     *
     * @param resource $stream
     */
    public function write(mixed $stream, string $contents, string $localPath): int
    {
        return $this->writeChunk($stream, $contents, $localPath);
    }
}

class TransferDirectorySyncPlannerHarness extends DirectorySyncPlanner
{
    public function __construct()
    {
        parent::__construct(new TransferOpenFailureSftp);
    }

    /**
     * Hash a local file through the sync planner.
     */
    public function hashLocal(string $localPath): string
    {
        return $this->localHash($localPath);
    }
}

class TransferTestSftp extends Sftp
{
    /** @var list<string> */
    public array $attributeLookups = [];

    public ?RuntimeException $deleteFailure = null;

    public ?string $renamedTo = null;

    public bool $failRename = false;

    /**
     * @var array<string, list<array{int, string}>>
     */
    public array $permissions = [];

    /**
     * @var array<int, string>
     */
    public array $operations = [];

    public function __construct(
        protected string $remoteRoot,
    ) {
        parent::__construct('Resource id #1');

        if (! is_dir($this->remoteRoot)) {
            mkdir($this->remoteRoot, 0777, true);
        }
    }

    public function entryAttributes(string $remotePath): ?FileAttributes
    {
        $this->attributeLookups[] = $remotePath;
        $attributes = @lstat($this->path($remotePath));

        return $attributes === false ? null : new FileAttributes($attributes);
    }

    /**
     * Open a fake readable remote file stream.
     */
    public function readStream(string $remotePath): mixed
    {
        return fopen($this->path($remotePath), 'rb');
    }

    /**
     * Open a fake writable remote file stream.
     */
    public function writeStream(string $remotePath): mixed
    {
        $path = $this->path($remotePath);
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $this->operations[] = "open:{$remotePath}";

        return fopen($path, 'wb');
    }

    /**
     * Rename a fake remote path.
     */
    public function rename(string $from, string $to): void
    {
        $this->operations[] = "rename:{$from}:{$to}";

        if ($this->failRename) {
            throw new SftpException('remote rename failed');
        }

        rename($this->path($from), $this->path($to));
        $this->renamedTo = $to;
    }

    /**
     * Change a fake remote path mode.
     */
    public function chmod(string $remotePath, int $mode): void
    {
        $this->operations[] = "chmod:{$remotePath}";
        $this->permissions[$remotePath][] = [$mode, file_get_contents($this->path($remotePath)) ?: ''];

        chmod($this->path($remotePath), $mode);
    }

    /**
     * Delete a fake remote path.
     */
    public function delete(string $remotePath): void
    {
        @unlink($this->path($remotePath));
        if ($this->deleteFailure !== null) {
            throw $this->deleteFailure;
        }
    }

    /**
     * Remove a fake remote directory.
     */
    public function removeDirectory(string $remotePath): void
    {
        rmdir($this->path($remotePath));
    }

    /**
     * Determine if a fake remote path exists.
     */
    public function exists(string $remotePath): bool
    {
        return file_exists($this->path($remotePath));
    }

    /**
     * Create a fake remote directory.
     */
    public function makeDirectory(string $remotePath, int $mode = 0777, bool $recursive = false): void
    {
        mkdir($this->path($remotePath), $mode, $recursive);
    }

    /**
     * Get fake remote file size.
     */
    public function size(string $remotePath): int
    {
        return filesize($this->path($remotePath)) ?: 0;
    }

    /**
     * Get fake remote file modification time.
     */
    public function lastModified(string $remotePath): int
    {
        return filemtime($this->path($remotePath)) ?: 0;
    }

    protected function scanDirectory(string $remotePath): array
    {
        return scandir($this->path($remotePath));
    }

    /**
     * Resolve a fake remote path to a local path.
     */
    protected function path(string $remotePath): string
    {
        return $this->remoteRoot . '/' . ltrim($remotePath, '/');
    }
}
