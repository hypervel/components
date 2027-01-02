<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Json;
use Hypervel\Support\LazyCollection;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PharData;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

use function base_convert;
use function basename;
use function copy;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_put_contents;
use function filemtime;
use function ftruncate;
use function function_exists;
use function get_error_handler;
use function getenv;
use function getmypid;
use function glob;
use function hex2bin;
use function Hypervel\Coroutine\go;
use function Hypervel\Coroutine\parallel;
use function Hypervel\Grpc\Resources\Proto\publishGrpcHealthProtocolFile;
use function is_dir;
use function is_link;
use function is_writable;
use function json_encode;
use function mb_strlen;
use function min;
use function posix_geteuid;
use function publishAaguids;
use function readlink;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function sprintf;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function stream_wrapper_unregister;
use function strlen;
use function substr;
use function substr_replace;
use function symlink;
use function sys_get_temp_dir;
use function touch;
use function umask;
use function var_export;

class FilesystemTest extends TestCase
{
    use VerifiesDoubles;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('FilesystemTest');

        (new Filesystem)->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $files = new Filesystem;
        $files->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testGetRetrievesFiles(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'Hello World');
        $files = new Filesystem;
        $this->assertSame('Hello World', $files->get($this->tempDir . '/file.txt'));
    }

    public function testPutStoresFiles(): void
    {
        $files = new Filesystem;
        $files->put($this->tempDir . '/file.txt', 'Hello World');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Hello World');
    }

    public function testLines(): void
    {
        $path = $this->tempDir . '/file.txt';

        $contents = ' ' . PHP_EOL . ' spaces around ' . PHP_EOL . PHP_EOL . 'Line 2' . PHP_EOL . '1 trailing empty line ->' . PHP_EOL . PHP_EOL;
        file_put_contents($path, $contents);

        $files = new Filesystem;
        $this->assertInstanceOf(LazyCollection::class, $files->lines($path));

        $this->assertSame(
            [' ', ' spaces around ', '', 'Line 2', '1 trailing empty line ->', '', ''],
            $files->lines($path)->all()
        );

        // an empty file:
        ftruncate(fopen($path, 'w'), 0);
        $this->assertSame([''], $files->lines($path)->all());
    }

    public function testLinesThrowsExceptionNonexisitingFile(): void
    {
        $this->expectExceptionObject(new FileNotFoundException('File does not exist at path ' . __DIR__ . '/unknown-file.txt.'));

        (new Filesystem)->lines(__DIR__ . '/unknown-file.txt');
    }

    public function testReplaceCreatesFile(): void
    {
        $tempFile = $this->tempDir . '/file.txt';

        $filesystem = new Filesystem;

        $filesystem->replace($tempFile, 'Hello World');
        $this->assertStringEqualsFile($tempFile, 'Hello World');
    }

    public function testReplaceUsesOrdinaryFilePermissionsByDefault(): void
    {
        $path = $this->tempDir . '/ordinary.txt';
        $originalUmask = umask(0027);

        try {
            (new Filesystem)->replace($path, 'created');

            $this->assertSame(0640, $this->getFilePermissions($path));

            chmod($path, 0755);
            (new Filesystem)->replace($path, 'replaced');

            $this->assertSame(0640, $this->getFilePermissions($path));

            chmod($path, 0600);
            (new Filesystem)->replace($path, 'private');

            $this->assertSame(0600, $this->getFilePermissions($path));
        } finally {
            umask($originalUmask);
        }
    }

    public function testReplaceWritesContentsBeforeApplyingARestrictiveMode(): void
    {
        $path = $this->tempDir . '/read-only.txt';

        (new Filesystem)->replace($path, 'protected contents', 0444);

        $this->assertStringEqualsFile($path, 'protected contents');
        $this->assertSame(0444, $this->getFilePermissions($path));
    }

    public function testReplaceRejectsAMissingTargetDirectoryAndRemovesTheFallbackTempFile(): void
    {
        $prefix = 'hypervel-replace-' . getmypid() . '-missing-';
        $directory = $this->tempDir . '/missing';
        $path = $directory . '/' . $prefix;
        $before = $this->temporaryFilesWithPrefix($prefix);

        try {
            (new Filesystem)->replace($path, 'contents');
            $this->fail('Expected replacement into a missing directory to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to create a temporary file in [{$directory}].", $exception->getMessage());
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame($before, $this->temporaryFilesWithPrefix($prefix));
    }

    public function testReplaceRejectsAnUnwritableTargetDirectoryAndRemovesTheFallbackTempFile(): void
    {
        $directory = $this->tempDir . '/unwritable';
        mkdir($directory, 0555);

        if (is_writable($directory)) {
            chmod($directory, 0755);
            $this->markTestSkipped('The current user can write to directories without write permission.');
        }

        $prefix = 'hypervel-replace-' . getmypid() . '-unwritable-';
        $path = $directory . '/' . $prefix;
        $before = $this->temporaryFilesWithPrefix($prefix);

        try {
            (new Filesystem)->replace($path, 'contents');
            $this->fail('Expected replacement into an unwritable directory to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to create a temporary file in [{$directory}].", $exception->getMessage());
        } finally {
            chmod($directory, 0755);
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame($before, $this->temporaryFilesWithPrefix($prefix));
    }

    #[TestWith(['filesystem'])]
    #[TestWith(['grpc'])]
    #[TestWith(['passkeys'])]
    public function testAtomicPublicationRejectsFallbackToAnotherFilesystem(string $publisher): void
    {
        if (! is_writable('/dev/shm') || stat('/dev/shm')['dev'] === stat(sys_get_temp_dir())['dev']) {
            $this->markTestSkipped('A second writable filesystem is required.');
        }

        require_once dirname(__DIR__, 2) . '/src/grpc/resources/proto/sync-health-protocol.php';
        require_once dirname(__DIR__, 2) . '/src/passkeys/scripts/sync-aaguids.php';

        $directory = '/dev/shm/' . basename($this->tempDir);
        $name = 'hypervel-replace-' . getmypid();
        $path = $directory . '/' . $name;
        $files = new Filesystem;
        [$publish, $prefix] = match ($publisher) {
            'filesystem' => [$files->replace(...), $name],
            'grpc' => [publishGrpcHealthProtocolFile(...), '.grpc-health-'],
            'passkeys' => [publishAaguids(...), '.aaguids-'],
        };

        if (! is_link($directory) && is_dir($directory)) {
            chmod($directory, 0700);
        }
        $files->deleteDirectory($directory);
        mkdir($directory, 0700);
        try {
            file_put_contents($path, 'original');
            chmod($directory, 0555);
            if (is_writable($directory)) {
                $this->markTestSkipped('The current user can write to directories without write permission.');
            }

            $before = $this->temporaryFilesWithPrefix($prefix);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs("Unable to create a temporary file in [{$directory}].");
            try {
                $publish($path, 'replacement');
            } finally {
                $this->assertSame('original', file_get_contents($path));
                $this->assertSame($before, $this->temporaryFilesWithPrefix($prefix));
            }
        } finally {
            chmod($directory, 0700);
            $files->deleteDirectory($directory);
        }
    }

    public function testReplaceInFileCorrectlyReplaces(): void
    {
        $tempFile = $this->tempDir . '/file.txt';

        $filesystem = new Filesystem;

        $filesystem->put($tempFile, 'Hello World');
        $filesystem->replaceInFile('Hello World', 'Hello Taylor', $tempFile);
        $this->assertStringEqualsFile($tempFile, 'Hello Taylor');
    }

    public function testReplaceInFileFailsWhenTheSourceCannotBeRead(): void
    {
        $path = $this->tempDir . '/missing.txt';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Unable to read file at path [{$path}].");

        (new Filesystem)->replaceInFile('old', 'new', $path);
    }

    public function testReplaceInFileFailsWhenTheReplacementIsOnlyPartiallyWritten(): void
    {
        FilesystemTestStreamWrapper::reset('Hello World');
        FilesystemTestStreamWrapper::$zeroWriteAfter = 5;
        stream_wrapper_register('hypervel-filesystem-test', FilesystemTestStreamWrapper::class);

        try {
            (new Filesystem)->replaceInFile('World', 'Taylor', 'hypervel-filesystem-test://file');
            $this->fail('A partial replacement write should fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Unable to write the complete contents of file', $exception->getMessage());
        } finally {
            stream_wrapper_unregister('hypervel-filesystem-test');
        }
    }

    public function testReplaceWhenUnixSymlinkExists(): void
    {
        $tempFile = $this->tempDir . '/file.txt';
        $symlinkDir = $this->tempDir . '/symlink_dir';
        $symlink = "{$symlinkDir}/symlink.txt";

        mkdir($symlinkDir);
        symlink($tempFile, $symlink);

        // Prevent changes to symlink_dir
        chmod($symlinkDir, 0555);

        // Test with a weird non-standard umask.
        $umask = 0131;
        $originalUmask = umask($umask);

        try {
            $filesystem = new Filesystem;

            // Test replacing non-existent file.
            $filesystem->replace($tempFile, 'Hello World');
            $this->assertStringEqualsFile($tempFile, 'Hello World');
            $this->assertSame(0666 & ~$umask, $this->getFilePermissions($tempFile));

            // Test replacing existing file.
            $filesystem->replace($tempFile, 'Something Else');
            $this->assertStringEqualsFile($tempFile, 'Something Else');
            $this->assertSame(0666 & ~$umask, $this->getFilePermissions($tempFile));

            // Test replacing symlinked file.
            $filesystem->replace($symlink, 'Yet Something Else Again');
            $this->assertStringEqualsFile($tempFile, 'Yet Something Else Again');
            $this->assertSame(0666 & ~$umask, $this->getFilePermissions($tempFile));
        } finally {
            umask($originalUmask);

            // Reset changes to symlink_dir
            chmod($symlinkDir, 0777 - $originalUmask);
        }
    }

    public function testSetChmod(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'Hello World');
        $files = new Filesystem;
        $files->chmod($this->tempDir . '/file.txt', 0755);
        $filePermission = substr(sprintf('%o', fileperms($this->tempDir . '/file.txt')), -4);
        $this->assertSame('0755', $filePermission);
    }

    public function testSetChmodAcceptsZeroMode(): void
    {
        $path = $this->tempDir . '/zero-mode.txt';
        file_put_contents($path, 'Hello World');

        try {
            $this->assertTrue((new Filesystem)->chmod($path, 0000));
            $this->assertSame(0, $this->getFilePermissions($path));
        } finally {
            chmod($path, 0600);
        }
    }

    public function testGetChmod(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'Hello World');
        chmod($this->tempDir . '/file.txt', 0755);

        $files = new Filesystem;
        $filePermission = $files->chmod($this->tempDir . '/file.txt');
        $this->assertSame('0755', $filePermission);
    }

    public function testGetChmodReturnsFalseWhenPermissionsCannotBeRead(): void
    {
        $this->assertFalse((new Filesystem)->chmod($this->tempDir . '/missing.txt'));
    }

    public function testDeleteRemovesFiles(): void
    {
        file_put_contents($this->tempDir . '/file1.txt', 'Hello World');
        file_put_contents($this->tempDir . '/file2.txt', 'Hello World');
        file_put_contents($this->tempDir . '/file3.txt', 'Hello World');

        $files = new Filesystem;
        $files->delete($this->tempDir . '/file1.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/file1.txt');

        $files->delete([$this->tempDir . '/file2.txt', $this->tempDir . '/file3.txt']);
        $this->assertFileDoesNotExist($this->tempDir . '/file2.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/file3.txt');
    }

    public function testPrependExistingFiles(): void
    {
        $files = new Filesystem;
        $files->put($this->tempDir . '/file.txt', 'World');
        $files->prepend($this->tempDir . '/file.txt', 'Hello ');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Hello World');
    }

    public function testPrependNewFiles(): void
    {
        $files = new Filesystem;
        $files->prepend($this->tempDir . '/file.txt', 'Hello World');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Hello World');
    }

    public function testMissingFile(): void
    {
        $files = new Filesystem;
        $this->assertTrue($files->missing($this->tempDir . '/file.txt'));
    }

    public function testExistsReturnsFalseForPharUri(): void
    {
        $files = new Filesystem;
        $this->assertFalse($files->exists('phar:///some/archive.phar/entry'));
        $this->assertFalse($files->exists('PHAR:///some/archive.phar/entry'));
    }

    public function testIsFileReturnsFalseForPharUri(): void
    {
        $files = new Filesystem;
        $this->assertFalse($files->isFile('phar:///some/archive.phar/entry'));
        $this->assertFalse($files->isFile('PHAR:///some/archive.phar/entry'));
    }

    public function testGetThrowsExceptionForPharUri(): void
    {
        $files = new Filesystem;
        $this->expectException(FileNotFoundException::class);
        $files->get('phar:///some/archive.phar/entry');
    }

    #[RequiresPhpExtension('phar')]
    public function testFilesInsideTheRunningPharCanBeRead(): void
    {
        $phar = $this->tempDir . '/app.phar';

        file_put_contents($this->tempDir . '/run.php', '<?php
            declare(strict_types=1);

            use Hypervel\Filesystem\Filesystem;

            require ' . var_export(realpath(__DIR__ . '/../../vendor/autoload.php'), true) . ';
            require __DIR__."/Filesystem.php";

            $files = new class extends Filesystem
            {
                /**
                 * Determine whether the path passes the archive boundary check.
                 */
                public function allows(string $path): bool
                {
                    return ! $this->hasDangerousStreamWrapper($path);
                }
            };

            $running = Phar::running();

            echo $files->get($running."/file.txt"), "|", $files->get($running."/dir/file.txt"), "|", json_encode([
                $files->allows($running."\\\file.txt"),
                $files->allows($running."\\\dir/file.txt"),
                $files->allows($running."\\\dir\\\file.txt"),
                $files->allows($running.".evil/file.txt"),
                $files->allows($running."X/file.txt"),
                $files->allows($running."X\\\file.txt"),
                $files->exists("phar:///some/archive.phar/entry"),
            ]);

            $foreign = $running."\\\foreign.phar/file.txt";
            echo "|", file_get_contents($foreign), "|", var_export($files->exists($foreign), true);
        ');

        file_put_contents($this->tempDir . '/build.php', '<?php
            declare(strict_types=1);

            $phar = new Phar(' . var_export($phar, true) . ');
            $phar->addFile(' . var_export(realpath(__DIR__ . '/../../src/filesystem/src/Filesystem.php'), true) . ', "Filesystem.php");
            $phar->addFile(' . var_export($this->tempDir . '/run.php', true) . ', "run.php");
            $phar->addFromString("file.txt", "Hello from phar");
            $phar->addFromString("dir/file.txt", "Hello from nested");
            $phar->setStub(\'<?php Phar::mapPhar("app.phar"); require "phar://app.phar/run.php"; __HALT_COMPILER();\');

            $foreign = new Phar(' . var_export($this->tempDir . '/foreign.phar', true) . ');
            $foreign->addFromString("file.txt", "Hello from foreign");
            copy(' . var_export($this->tempDir . '/foreign.phar', true) . ', ' . var_export($phar . '\foreign.phar', true) . ');
        ');

        (new Process([PHP_BINARY, '-d', 'phar.readonly=0', $this->tempDir . '/build.php'], timeout: 10))->mustRun();

        $process = new Process([PHP_BINARY, $phar], timeout: 10);
        $process->mustRun();

        $this->assertSame('Hello from phar|Hello from nested|[false,false,false,false,false,false,false]|Hello from foreign|false', $process->getOutput());
    }

    #[RequiresPhpExtension('phar')]
    public function testExistingForeignArchiveCannotBeReadOrRequired(): void
    {
        $archive = new PharData($this->tempDir . '/upload.tar');
        $archive['shell.php'] = '<?php throw new RuntimeException("Archive script executed.");';
        copy($this->tempDir . '/upload.tar', $this->tempDir . '/avatar.jpg');
        $path = 'phar://' . $this->tempDir . '/avatar.jpg/shell.php';
        $files = new Filesystem;

        $this->assertTrue(file_exists($path));
        $this->assertFalse($files->exists($path));
        $this->assertFalse($files->isFile($path));

        $this->expectException(FileNotFoundException::class);

        $files->getRequire($path);
    }

    public function testDeleteDirectory(): void
    {
        mkdir($this->tempDir . '/foo');
        file_put_contents($this->tempDir . '/foo/file.txt', 'Hello World');
        $files = new Filesystem;
        $this->assertTrue($files->deleteDirectory($this->tempDir . '/foo'));
        $this->assertDirectoryDoesNotExist($this->tempDir . '/foo');
        $this->assertFileDoesNotExist($this->tempDir . '/foo/file.txt');
    }

    public function testDeleteDirectoryRemovesLinkWithoutDeletingTargetContents(): void
    {
        $target = $this->tempDir . '/target';
        $link = $this->tempDir . '/link';
        mkdir($target);
        file_put_contents($target . '/file.txt', 'Hello World');
        symlink($target, $link);

        $this->assertTrue((new Filesystem)->deleteDirectory($link));
        $this->assertFalse(is_link($link));
        $this->assertDirectoryExists($target);
        $this->assertFileExists($target . '/file.txt');
    }

    public function testDeleteDirectoryRemovesBrokenLink(): void
    {
        $link = $this->tempDir . '/broken-link';
        symlink($this->tempDir . '/missing-target', $link);

        $this->assertTrue((new Filesystem)->deleteDirectory($link));
        $this->assertFalse(is_link($link));
    }

    public function testDeleteDirectoryReturnFalseWhenNotADirectory(): void
    {
        mkdir($this->tempDir . '/bar');
        file_put_contents($this->tempDir . '/bar/file.txt', 'Hello World');
        $files = new Filesystem;
        $this->assertFalse($files->deleteDirectory($this->tempDir . '/bar/file.txt'));
    }

    public function testDeleteDirectoryReturnsFalseWhenAnotherProcessRemovesItAfterTheCheck(): void
    {
        $directory = $this->tempDir . '/removed-by-another-process';
        mkdir($directory);
        $files = new class extends Filesystem {
            private bool $checked = false;

            /**
             * Remove the directory after reading its initial metadata.
             */
            public function isDirectory(string $directory): bool
            {
                $exists = parent::isDirectory($directory);

                if (! $this->checked) {
                    $this->checked = true;
                    // In-process removal clears PHP's stat cache and would hide the race.
                    exec('rmdir ' . escapeshellarg($directory), $output, $status);

                    if ($status !== 0) {
                        throw new RuntimeException('The external directory removal failed.');
                    }
                }

                return $exists;
            }
        };

        $this->assertFalse($files->deleteDirectory($directory));
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function testDeleteDirectoryReportsFailureAfterAttemptingEveryEntry(): void
    {
        $directory = $this->tempDir . '/exhaustive-delete';
        mkdir($directory);
        file_put_contents($directory . '/first.txt', 'first');
        file_put_contents($directory . '/second.txt', 'second');
        $filesystem = new RecordingDeleteFilesystem;

        $this->assertFalse($filesystem->deleteDirectory($directory));
        $this->assertEqualsCanonicalizing(
            [$directory . '/first.txt', $directory . '/second.txt'],
            $filesystem->deleted
        );
    }

    public function testDeleteDirectoriesReportsFailureAfterAttemptingEveryDirectory(): void
    {
        $filesystem = new RecordingDirectoryDeleteFilesystem;

        $this->assertFalse($filesystem->deleteDirectories('/root'));
        $this->assertSame(['/root/first', '/root/second'], $filesystem->deleted);
    }

    public function testDeleteDirectoriesDoesNotTraverseLinkedChildren(): void
    {
        $parent = $this->tempDir . '/parent';
        $child = $parent . '/child';
        $target = $this->tempDir . '/target';
        $link = $parent . '/linked-child';
        mkdir($child, 0777, true);
        mkdir($target);
        file_put_contents($child . '/child.txt', 'child');
        file_put_contents($target . '/target.txt', 'target');
        symlink($target, $link);

        $this->assertTrue((new Filesystem)->deleteDirectories($parent));
        $this->assertDirectoryDoesNotExist($child);
        $this->assertFalse(is_link($link));
        $this->assertDirectoryExists($target);
        $this->assertFileExists($target . '/target.txt');
    }

    public function testCleanDirectory(): void
    {
        mkdir($this->tempDir . '/baz');
        file_put_contents($this->tempDir . '/baz/file.txt', 'Hello World');
        $files = new Filesystem;
        $files->cleanDirectory($this->tempDir . '/baz');
        $this->assertDirectoryExists($this->tempDir . '/baz');
        $this->assertFileDoesNotExist($this->tempDir . '/baz/file.txt');
    }

    public function testCleanDirectoryEmptiesLinkedDirectory(): void
    {
        $target = $this->tempDir . '/clean-target';
        $link = $this->tempDir . '/clean-link';
        mkdir($target);
        file_put_contents($target . '/file.txt', 'Hello World');
        symlink($target, $link);

        $this->assertTrue((new Filesystem)->cleanDirectory($link));
        $this->assertTrue(is_link($link));
        $this->assertDirectoryExists($target);
        $this->assertFileDoesNotExist($target . '/file.txt');
    }

    public function testMacro(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'Hello World');
        $files = new Filesystem;
        $tempDir = $this->tempDir;
        $files->macro('getFoo', function () use ($files, $tempDir) {
            return $files->get($tempDir . '/foo.txt');
        });
        $this->assertSame('Hello World', $files->getFoo());
    }

    public function testFilesMethod(): void
    {
        mkdir($this->tempDir . '/views');
        file_put_contents($this->tempDir . '/views/1.txt', '1');
        file_put_contents($this->tempDir . '/views/2.txt', '2');
        mkdir($this->tempDir . '/views/_layouts');
        $files = new Filesystem;
        $results = $files->files($this->tempDir . '/views');
        $this->assertInstanceOf(SplFileInfo::class, $results[0]);
        $this->assertInstanceOf(SplFileInfo::class, $results[1]);
        unset($files);
    }

    public function testReadingListedFilesPreservesWarningsFromOtherCoroutines(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'contents');
        [$file] = (new Filesystem)->files($this->tempDir);
        $warnings = [];
        $handler = static function (int $level) use (&$warnings): void {
            $warnings[] = $level;
        };
        set_error_handler($handler);

        try {
            [$contents] = parallel([
                $file->getContents(...),
                function () use ($handler): void {
                    $this->assertNotSame($handler, get_error_handler());
                    hex2bin('zz');
                },
            ]);
            $this->assertSame($handler, get_error_handler());
        } finally {
            restore_error_handler();
        }

        $this->assertSame('contents', $contents);
        $this->assertSame([E_WARNING], $warnings);
    }

    public function testReadingADeletedFileFromAListingReportsTheFailedRead(): void
    {
        $path = $this->tempDir . '/gone.txt';
        touch($path);
        [$file] = (new Filesystem)->allFiles($this->tempDir);
        unlink($path);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("file_get_contents({$path}): Failed to open stream: No such file or directory");
        $file->getContents();
    }

    public function testCopyDirectoryReturnsFalseIfSourceIsntDirectory(): void
    {
        $files = new Filesystem;
        $this->assertFalse($files->copyDirectory($this->tempDir . '/breeze/boom/foo/bar/baz', $this->tempDir));
    }

    public function testCopyDirectoryMovesEntireDirectory(): void
    {
        mkdir($this->tempDir . '/tmp', 0777, true);
        file_put_contents($this->tempDir . '/tmp/foo.txt', '');
        file_put_contents($this->tempDir . '/tmp/bar.txt', '');
        mkdir($this->tempDir . '/tmp/nested', 0777, true);
        file_put_contents($this->tempDir . '/tmp/nested/baz.txt', '');

        $files = new Filesystem;
        $files->copyDirectory($this->tempDir . '/tmp', $this->tempDir . '/tmp2');
        $this->assertDirectoryExists($this->tempDir . '/tmp2');
        $this->assertFileExists($this->tempDir . '/tmp2/foo.txt');
        $this->assertFileExists($this->tempDir . '/tmp2/bar.txt');
        $this->assertDirectoryExists($this->tempDir . '/tmp2/nested');
        $this->assertFileExists($this->tempDir . '/tmp2/nested/baz.txt');
    }

    public function testMoveDirectoryMovesEntireDirectory(): void
    {
        mkdir($this->tempDir . '/tmp2', 0777, true);
        file_put_contents($this->tempDir . '/tmp2/foo.txt', '');
        file_put_contents($this->tempDir . '/tmp2/bar.txt', '');
        mkdir($this->tempDir . '/tmp2/nested', 0777, true);
        file_put_contents($this->tempDir . '/tmp2/nested/baz.txt', '');

        $files = new Filesystem;
        $files->moveDirectory($this->tempDir . '/tmp2', $this->tempDir . '/tmp3');
        $this->assertDirectoryExists($this->tempDir . '/tmp3');
        $this->assertFileExists($this->tempDir . '/tmp3/foo.txt');
        $this->assertFileExists($this->tempDir . '/tmp3/bar.txt');
        $this->assertDirectoryExists($this->tempDir . '/tmp3/nested');
        $this->assertFileExists($this->tempDir . '/tmp3/nested/baz.txt');
        $this->assertDirectoryDoesNotExist($this->tempDir . '/tmp2');
    }

    public function testMoveDirectoryMovesEntireDirectoryAndOverwrites(): void
    {
        mkdir($this->tempDir . '/tmp4', 0777, true);
        file_put_contents($this->tempDir . '/tmp4/foo.txt', '');
        file_put_contents($this->tempDir . '/tmp4/bar.txt', '');
        mkdir($this->tempDir . '/tmp4/nested', 0777, true);
        file_put_contents($this->tempDir . '/tmp4/nested/baz.txt', '');
        mkdir($this->tempDir . '/tmp5', 0777, true);
        file_put_contents($this->tempDir . '/tmp5/foo2.txt', '');
        file_put_contents($this->tempDir . '/tmp5/bar2.txt', '');

        $files = new Filesystem;
        $files->moveDirectory($this->tempDir . '/tmp4', $this->tempDir . '/tmp5', true);
        $this->assertDirectoryExists($this->tempDir . '/tmp5');
        $this->assertFileExists($this->tempDir . '/tmp5/foo.txt');
        $this->assertFileExists($this->tempDir . '/tmp5/bar.txt');
        $this->assertDirectoryExists($this->tempDir . '/tmp5/nested');
        $this->assertFileExists($this->tempDir . '/tmp5/nested/baz.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/tmp5/foo2.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/tmp5/bar2.txt');
        $this->assertDirectoryDoesNotExist($this->tempDir . '/tmp4');
    }

    public function testMoveDirectoryReturnsFalseWhileOverwritingAndUnableToDeleteDestinationDirectory(): void
    {
        mkdir($this->tempDir . '/tmp6', 0777, true);
        file_put_contents($this->tempDir . '/tmp6/foo.txt', '');
        mkdir($this->tempDir . '/tmp7', 0777, true);

        $files = Double::for(Filesystem::class)->passthru();
        $files->expects('deleteDirectory')->returns(false);
        $this->assertFalse($files->moveDirectory($this->tempDir . '/tmp6', $this->tempDir . '/tmp7', true));
    }

    public function testGetThrowsExceptionNonexisitingFile(): void
    {
        $this->expectExceptionObject(new FileNotFoundException('File does not exist at path ' . $this->tempDir . '/unknown-file.txt.'));

        (new Filesystem)->get($this->tempDir . '/unknown-file.txt');
    }

    public function testGetThrowsAFrameworkExceptionWhenTheFileDisappearsBeforeReading(): void
    {
        $path = $this->tempDir . '/vanished.txt';

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIsOrContains("Unable to read file at path {$path}.");

        (new VanishingReadFilesystem)->get($path);
    }

    public function testSharedGetThrowsAFrameworkExceptionWhenTheFileDisappearsBeforeOpening(): void
    {
        $path = $this->tempDir . '/vanished.txt';

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIsOrContains("Unable to read file at path {$path}.");

        (new VanishingReadFilesystem)->get($path, true);
    }

    public function testGetRequireReturnsProperly(): void
    {
        file_put_contents($this->tempDir . '/file.php', '<?php return "Howdy?"; ?>');
        $files = new Filesystem;
        $this->assertSame('Howdy?', $files->getRequire($this->tempDir . '/file.php'));
    }

    public function testGetRequireThrowsExceptionNonExistingFile(): void
    {
        $this->expectExceptionObject(new FileNotFoundException('File does not exist at path ' . $this->tempDir . '/unknown-file.txt.'));

        (new Filesystem)->getRequire($this->tempDir . '/unknown-file.txt');
    }

    public function testJsonReturnsDecodedJsonData(): void
    {
        file_put_contents($this->tempDir . '/file.json', '{"foo": "bar"}');
        $files = new Filesystem;
        $this->assertSame(['foo' => 'bar'], $files->json($this->tempDir . '/file.json'));
    }

    public function testJsonReturnsNullIfJsonDataIsInvalid(): void
    {
        file_put_contents($this->tempDir . '/file.json', '{"foo":');
        $files = new Filesystem;
        $this->assertNull($files->json($this->tempDir . '/file.json'));
    }

    public function testJsonReadsTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        file_put_contents($this->tempDir . '/file.json', Json::encode($value));

        $this->assertSame($value, (new Filesystem)->json($this->tempDir . '/file.json'));
    }

    public function testJsonRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index <= Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        file_put_contents(
            $this->tempDir . '/file.json',
            json_encode($value, JSON_THROW_ON_ERROR, Json::MAXIMUM_NESTING_DEPTH + 1)
        );

        $this->assertNull((new Filesystem)->json($this->tempDir . '/file.json'));
    }

    public function testJsonSupportsThrowingDecodeFlags(): void
    {
        file_put_contents($this->tempDir . '/file.json', '{"foo":');

        $this->expectException(JsonException::class);

        (new Filesystem)->json($this->tempDir . '/file.json', JSON_THROW_ON_ERROR);
    }

    public function testAppendAddsDataToFile(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'foo');
        $files = new Filesystem;
        $bytesWritten = $files->append($this->tempDir . '/file.txt', 'bar');
        $this->assertEquals(mb_strlen('bar', '8bit'), $bytesWritten);
        $this->assertFileExists($this->tempDir . '/file.txt');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'foobar');
    }

    public function testMoveMovesFiles(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $files->move($this->tempDir . '/foo.txt', $this->tempDir . '/bar.txt');
        $this->assertFileExists($this->tempDir . '/bar.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/foo.txt');
    }

    public function testLinkUsesTheExactDestinationWhenSymlinkIsDisabled(): void
    {
        mkdir($this->tempDir . '/existing');

        $script = <<<'PHP'
require $argv[1];
$files = new Hypervel\Filesystem\Filesystem;
echo json_encode([$files->link('-target', 'link'), $files->link('source', 'existing')]);
PHP;
        $process = new Process([PHP_BINARY, '-d', 'disable_functions=symlink', '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php'], $this->tempDir);
        $process->mustRun();

        $this->assertSame('[true,false]', $process->getOutput());
        $this->assertSame('-target', readlink($this->tempDir . '/link'));
        $this->assertSame(['.', '..'], scandir($this->tempDir . '/existing'));
    }

    public function testLinkReportsSuccessAfterAnotherProcessWasWaitedOnWhenSymlinkIsDisabled(): void
    {
        // Holding the output open after ln exits lets Swoole's child signal handler collect it first.
        mkdir($this->tempDir . '/bin');
        file_put_contents($this->tempDir . '/bin/ln', "#!/bin/sh\nPATH=\${PATH#*:}\nln \"\$@\" || exit\nsleep 0.1 &\n");
        chmod($this->tempDir . '/bin/ln', 0755);

        $script = <<<'PHP'
require $argv[1];
Hypervel\Coroutine\run(static function (): void {
    proc_close(proc_open(['sleep', '0.01'], [], $pipes));
    echo json_encode((new Hypervel\Filesystem\Filesystem)->link('target', 'link'));
});
PHP;
        $process = new Process(
            [PHP_BINARY, '-d', 'disable_functions=symlink', '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            $this->tempDir,
            ['PATH' => $this->tempDir . '/bin:' . getenv('PATH')],
        );
        $process->mustRun();

        $this->assertSame('true', $process->getOutput());
        $this->assertSame('target', readlink($this->tempDir . '/link'));
    }

    public function testRelativeLinkThrowsWhenLinkCreationFails(): void
    {
        $filesystem = new StubLinkFilesystem(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Unable to create a relative link');

        $filesystem->relativeLink('/root/target.txt', '/root/link.txt');
    }

    public function testRelativeLinkAcceptsANullResultFromAnOverride(): void
    {
        $this->expectNotToPerformAssertions();

        (new StubLinkFilesystem(null))->relativeLink('/root/target.txt', '/root/link.txt');
    }

    public function testNameReturnsName(): void
    {
        file_put_contents($this->tempDir . '/foobar.txt', 'foo');
        $filesystem = new Filesystem;
        $this->assertSame('foobar', $filesystem->name($this->tempDir . '/foobar.txt'));
    }

    public function testExtensionReturnsExtension(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertSame('txt', $files->extension($this->tempDir . '/foo.txt'));
    }

    public function testBasenameReturnsBasename(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertSame('foo.txt', $files->basename($this->tempDir . '/foo.txt'));
    }

    public function testDirnameReturnsDirectory(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertEquals($this->tempDir, $files->dirname($this->tempDir . '/foo.txt'));
    }

    public function testTypeIdentifiesFile(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertSame('file', $files->type($this->tempDir . '/foo.txt'));
    }

    public function testTypeIdentifiesDirectory(): void
    {
        mkdir($this->tempDir . '/foo-dir');
        $files = new Filesystem;
        $this->assertSame('dir', $files->type($this->tempDir . '/foo-dir'));
    }

    public function testNativeMetadataFailuresReturnFalse(): void
    {
        $path = $this->tempDir . '/missing.txt';
        $filesystem = new Filesystem;

        $this->assertFalse($filesystem->type($path));
        $this->assertFalse($filesystem->size($path));
        $this->assertFalse($filesystem->lastModified($path));
        $this->assertFalse($filesystem->hash($path));
    }

    public function testSizeOutputsSize(): void
    {
        $size = file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertEquals($size, $files->size($this->tempDir . '/foo.txt'));
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testMimeTypeOutputsMimeType(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        $this->assertSame('text/plain', $files->mimeType($this->tempDir . '/foo.txt'));
    }

    #[RequiresPhpExtension('fileinfo')]
    public function testMimeTypeReturnsFalseWhenDetectionFails(): void
    {
        $files = new Filesystem;

        $this->assertFalse($files->mimeType($this->tempDir . '/missing.txt'));
    }

    public function testGuessExtensionReturnsNullWhenMimeDetectionFails(): void
    {
        $this->assertNull((new MissingMimeTypeFilesystem)->guessExtension('/missing.txt'));
    }

    public function testIsWritable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Permission checks are unreliable when running as root.');
        }

        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        @chmod($this->tempDir . '/foo.txt', 0444);
        $this->assertFalse($files->isWritable($this->tempDir . '/foo.txt'));
        @chmod($this->tempDir . '/foo.txt', 0777);
        $this->assertTrue($files->isWritable($this->tempDir . '/foo.txt'));
    }

    public function testIsReadable(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $files = new Filesystem;
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Permission checks are unreliable when running as root.');
        }

        chmod($this->tempDir . '/foo.txt', 0000);
        $this->assertFalse($files->isReadable($this->tempDir . '/foo.txt'));
        chmod($this->tempDir . '/foo.txt', 0777);
        $this->assertTrue($files->isReadable($this->tempDir . '/foo.txt'));
        $this->assertFalse($files->isReadable($this->tempDir . '/doesnotexist.txt'));
    }

    public function testIsDirEmpty(): void
    {
        mkdir($this->tempDir . '/foo-dir');
        file_put_contents($this->tempDir . '/foo-dir/.hidden', 'foo');
        mkdir($this->tempDir . '/bar-dir');
        file_put_contents($this->tempDir . '/bar-dir/foo.txt', 'foo');
        mkdir($this->tempDir . '/baz-dir');
        mkdir($this->tempDir . '/baz-dir/.hidden');
        mkdir($this->tempDir . '/quz-dir');
        mkdir($this->tempDir . '/quz-dir/not-hidden');

        $files = new Filesystem;

        $this->assertTrue($files->isEmptyDirectory($this->tempDir . '/foo-dir', true));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/foo-dir'));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/bar-dir', true));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/bar-dir'));
        $this->assertTrue($files->isEmptyDirectory($this->tempDir . '/baz-dir', true));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/baz-dir'));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/quz-dir', true));
        $this->assertFalse($files->isEmptyDirectory($this->tempDir . '/quz-dir'));
    }

    public function testGlobDistinguishesNoMatchesFromFailure(): void
    {
        $files = new Filesystem;
        $this->assertSame([], $files->glob($this->tempDir . '/missing-*.php'));

        $this->expectException(RuntimeException::class);
        $files->glob(str_repeat('a', 5000), GLOB_ERR);
    }

    public function testGlobFindsFiles(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        file_put_contents($this->tempDir . '/bar.txt', 'bar');
        $files = new Filesystem;
        $glob = $files->glob($this->tempDir . '/*.txt');
        $this->assertContains($this->tempDir . '/foo.txt', $glob);
        $this->assertContains($this->tempDir . '/bar.txt', $glob);
    }

    public function testAllFilesFindsFiles(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        file_put_contents($this->tempDir . '/bar.txt', 'bar');
        $files = new Filesystem;
        $allFiles = [];
        foreach ($files->allFiles($this->tempDir) as $file) {
            $allFiles[] = $file->getFilename();
        }
        $this->assertContains('foo.txt', $allFiles);
        $this->assertContains('bar.txt', $allFiles);
    }

    public function testDirectoriesFindsDirectories(): void
    {
        mkdir($this->tempDir . '/film');
        mkdir($this->tempDir . '/music');
        $files = new Filesystem;
        $directories = $files->directories($this->tempDir);
        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'film', $directories);
        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'music', $directories);
    }

    public function testAllDirectoriesFindsDirectories(): void
    {
        mkdir($this->tempDir . '/film');
        mkdir($this->tempDir . '/music');
        mkdir($this->tempDir . '/music/rock');
        mkdir($this->tempDir . '/music/blues');

        $directories = (new Filesystem)->allDirectories($this->tempDir);

        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'film', $directories);
        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'music', $directories);
        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'music' . DIRECTORY_SEPARATOR . 'rock', $directories);
        $this->assertContains($this->tempDir . DIRECTORY_SEPARATOR . 'music' . DIRECTORY_SEPARATOR . 'blues', $directories);
    }

    public function testMakeDirectory(): void
    {
        $files = new Filesystem;
        $this->assertTrue($files->makeDirectory($this->tempDir . '/created'));
        $this->assertFileExists($this->tempDir . '/created');
    }

    public function testEnsureDirectoryExistsThrowsWhenCreationFails(): void
    {
        $path = $this->tempDir . '/uncreatable';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Unable to create directory [{$path}].");

        (new FailingDirectoryFilesystem)->ensureDirectoryExists($path);
    }

    public function testEnsureDirectoryExistsAcceptsAConcurrentCreator(): void
    {
        $filesystem = new ConcurrentDirectoryFilesystem;

        $filesystem->ensureDirectoryExists($this->tempDir . '/concurrently-created');

        $this->assertSame(2, $filesystem->directoryChecks);
        $this->assertSame(1, $filesystem->creationAttempts);
    }

    public function testRequireOnceRequiresFileProperly(): void
    {
        $filesystem = new Filesystem;
        mkdir($this->tempDir . '/scripts');
        file_put_contents($this->tempDir . '/scripts/foo.php', '<?php function random_function_xyz(){};');
        $filesystem->requireOnce($this->tempDir . '/scripts/foo.php');
        file_put_contents($this->tempDir . '/scripts/foo.php', '<?php function random_function_xyz_changed(){};');
        $filesystem->requireOnce($this->tempDir . '/scripts/foo.php');
        $this->assertTrue(function_exists('random_function_xyz'));
        $this->assertFalse(function_exists('random_function_xyz_changed'));
    }

    public function testRequireOnceThrowsExceptionNonexisitingFile(): void
    {
        $this->expectExceptionObject(new FileNotFoundException('File does not exist at path ' . __DIR__ . '/unknown-file.txt.'));

        (new Filesystem)->requireOnce(__DIR__ . '/unknown-file.txt');
    }

    public function testCopyCopiesFileProperly(): void
    {
        $filesystem = new Filesystem;
        $data = 'contents';
        mkdir($this->tempDir . '/text');
        file_put_contents($this->tempDir . '/text/foo.txt', $data);
        $filesystem->copy($this->tempDir . '/text/foo.txt', $this->tempDir . '/text/foo2.txt');
        $this->assertFileExists($this->tempDir . '/text/foo2.txt');
        $this->assertEquals($data, file_get_contents($this->tempDir . '/text/foo2.txt'));
    }

    public function testHasSameHashChecksFileHashes(): void
    {
        $filesystem = new Filesystem;

        mkdir($this->tempDir . '/text');
        file_put_contents($this->tempDir . '/text/foo.txt', 'contents');
        file_put_contents($this->tempDir . '/text/foo2.txt', 'contents');
        file_put_contents($this->tempDir . '/text/foo3.txt', 'invalid');

        $this->assertTrue($filesystem->hasSameHash($this->tempDir . '/text/foo.txt', $this->tempDir . '/text/foo2.txt'));
        $this->assertFalse($filesystem->hasSameHash($this->tempDir . '/text/foo.txt', $this->tempDir . '/text/foo3.txt'));
        $this->assertFalse($filesystem->hasSameHash($this->tempDir . '/text/foo4.txt', $this->tempDir . '/text/foo.txt'));
        $this->assertFalse($filesystem->hasSameHash($this->tempDir . '/text/foo.txt', $this->tempDir . '/text/foo4.txt'));
    }

    public function testIsFileChecksFilesProperly(): void
    {
        $filesystem = new Filesystem;
        mkdir($this->tempDir . '/help');
        file_put_contents($this->tempDir . '/help/foo.txt', 'contents');
        $this->assertTrue($filesystem->isFile($this->tempDir . '/help/foo.txt'));
        $this->assertFalse($filesystem->isFile($this->tempDir . './help'));
    }

    public function testFilesMethodReturnsFileInfoObjects(): void
    {
        mkdir($this->tempDir . '/objects');
        file_put_contents($this->tempDir . '/objects/1.txt', '1');
        file_put_contents($this->tempDir . '/objects/2.txt', '2');
        mkdir($this->tempDir . '/objects/bar');
        $files = new Filesystem;
        $this->assertContainsOnlyInstancesOf(SplFileInfo::class, $files->files($this->tempDir . '/objects'));
        unset($files);
    }

    public function testAllFilesReturnsFileInfoObjects(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        file_put_contents($this->tempDir . '/bar.txt', 'bar');
        $files = new Filesystem;
        $this->assertContainsOnlyInstancesOf(SplFileInfo::class, $files->allFiles($this->tempDir));
    }

    public function testHashWithDefaultValue(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $filesystem = new Filesystem;
        $this->assertSame('79aef92e83454121ab6e5f64077e7d8a', $filesystem->hash($this->tempDir . '/foo.txt'));
    }

    public function testHash(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'foo');
        $filesystem = new Filesystem;
        $this->assertSame('acbd18db4cc2f85cedef654fccc4a4d8', $filesystem->hash($this->tempDir . '/foo.txt', 'md5'));
        $this->assertSame('0beec7b5ea3f0fdbc95d0dd47f3c5bc275da8a33', $filesystem->hash($this->tempDir . '/foo.txt', 'sha1'));
        $this->assertSame('76d3bc41c9f588f7fcd0d5bf4718f8f84b1c41b20882703100b9eb9413807c01', $filesystem->hash($this->tempDir . '/foo.txt', 'sha3-256'));
    }

    public function testLastModifiedReturnsTimestamp(): void
    {
        $path = $this->tempDir . '/timestamp.txt';
        file_put_contents($path, 'test content');

        $filesystem = new Filesystem;
        $timestamp = $filesystem->lastModified($path);

        $this->assertIsInt($timestamp);
        $this->assertGreaterThan(0, $timestamp);
        $this->assertEquals(filemtime($path), $timestamp);
    }

    public function testFileCreationAndContentVerification(): void
    {
        $files = new Filesystem;

        $testContent = 'This is a test file content';
        $filePath = $this->tempDir . '/test.txt';

        $files->put($filePath, $testContent);

        $this->assertTrue($files->exists($filePath));
        $this->assertSame($testContent, $files->get($filePath));
        $this->assertEquals(strlen($testContent), $files->size($filePath));
    }

    public function testDirectoryOperationsWithSubdirectories(): void
    {
        $files = new Filesystem;

        $dirPath = $this->tempDir . '/test_dir';
        $subDirPath = $dirPath . '/sub_dir';

        $this->assertTrue($files->makeDirectory($dirPath));
        $this->assertTrue($files->isDirectory($dirPath));

        $this->assertTrue($files->makeDirectory($subDirPath));
        $this->assertTrue($files->isDirectory($subDirPath));

        $filePath = $subDirPath . '/test.txt';
        $files->put($filePath, 'test content');

        $this->assertTrue($files->exists($filePath));

        $allFiles = $files->allFiles($dirPath);

        $this->assertCount(1, $allFiles);
        $this->assertSame('test.txt', $allFiles[0]->getFilename());
        $this->assertSame('sub_dir', $allFiles[0]->getRelativePath());
        $this->assertSame('sub_dir/test.txt', $allFiles[0]->getRelativePathname());
    }

    public function testConcurrentCoroutineSharedGetAndLockedPut(): void
    {
        $files = new Filesystem;
        $path = $this->tempDir . '/concurrent.txt';
        $content = str_repeat('abcdef', 10000); // 60 KiB

        $results = [];
        $channel = new \Hypervel\Engine\Channel(10);

        for ($i = 0; $i < 10; ++$i) {
            go(function () use ($files, $path, $content, $channel) {
                $files->put($path, $content, true);
                $read = $files->get($path, true);
                $channel->push(strlen($read) === strlen($content));
            });
        }

        for ($i = 0; $i < 10; ++$i) {
            $results[] = $channel->pop(5.0);
        }

        // All coroutines should have read the complete content — no partial reads
        $this->assertCount(10, $results);
        foreach ($results as $index => $result) {
            $this->assertTrue($result, "Coroutine {$index} got a partial or corrupt read");
        }
    }

    private function getFilePermissions(string $file): int
    {
        $filePerms = fileperms($file);
        $filePerms = substr(sprintf('%o', $filePerms), -3);

        return (int) base_convert($filePerms, 8, 10);
    }

    /**
     * Get system temporary files beginning with the given prefix.
     *
     * @return list<string>
     */
    private function temporaryFilesWithPrefix(string $prefix): array
    {
        $files = glob(sys_get_temp_dir() . '/' . $prefix . '*') ?: [];
        sort($files);

        return $files;
    }
}

class VanishingReadFilesystem extends Filesystem
{
    /**
     * Simulate a file disappearing after the initial metadata check.
     */
    public function isFile(string $file): bool
    {
        return true;
    }
}

class FailingDirectoryFilesystem extends Filesystem
{
    public function isDirectory(string $directory): bool
    {
        return false;
    }

    public function makeDirectory(string $path, int $mode = 0755, bool $recursive = false, bool $force = false): bool
    {
        return false;
    }
}

class ConcurrentDirectoryFilesystem extends Filesystem
{
    public int $directoryChecks = 0;

    public int $creationAttempts = 0;

    public function isDirectory(string $directory): bool
    {
        return ++$this->directoryChecks > 1;
    }

    public function makeDirectory(string $path, int $mode = 0755, bool $recursive = false, bool $force = false): bool
    {
        ++$this->creationAttempts;

        return false;
    }
}

class RecordingDeleteFilesystem extends Filesystem
{
    /** @var list<string> */
    public array $deleted = [];

    public function delete($paths): bool
    {
        $this->deleted[] = $paths;

        return ! str_ends_with($paths, '/first.txt');
    }
}

class RecordingDirectoryDeleteFilesystem extends Filesystem
{
    /** @var list<string> */
    public array $deleted = [];

    public function directories(array|string $directory, array|string|int $depth = 0): array
    {
        return ['/root/first', '/root/second'];
    }

    public function deleteDirectory(string $directory, bool $preserve = false): bool
    {
        $this->deleted[] = $directory;

        return $directory !== '/root/first';
    }
}

class StubLinkFilesystem extends Filesystem
{
    public function __construct(private ?bool $result)
    {
    }

    public function link(string $target, string $link): ?bool
    {
        return $this->result;
    }

    public function isFile(string $file): bool
    {
        return true;
    }
}

class MissingMimeTypeFilesystem extends Filesystem
{
    public function mimeType(string $path): string|false
    {
        return false;
    }
}

class FilesystemTestStreamWrapper
{
    public mixed $context;

    public static string $contents = '';

    public static ?int $zeroWriteAfter = null;

    private int $position = 0;

    public static function reset(string $contents): void
    {
        self::$contents = $contents;
        self::$zeroWriteAfter = null;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (str_contains($mode, 'w')) {
            self::$contents = '';
        }

        return true;
    }

    public function stream_read(int $count): string
    {
        $contents = substr(self::$contents, $this->position, $count);
        $this->position += strlen($contents);

        return $contents;
    }

    public function stream_write(string $data): int
    {
        if (self::$zeroWriteAfter !== null && $this->position >= self::$zeroWriteAfter) {
            return 0;
        }

        $length = self::$zeroWriteAfter === null
            ? strlen($data)
            : min(strlen($data), self::$zeroWriteAfter - $this->position);

        self::$contents = substr_replace(self::$contents, substr($data, 0, $length), $this->position, $length);
        $this->position += $length;

        return $length;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$contents);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen(self::$contents) + $offset,
        };

        if ($position < 0) {
            return false;
        }

        $this->position = $position;

        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        return ['size' => strlen(self::$contents)];
    }
}
