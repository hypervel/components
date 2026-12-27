<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\File;
use Hypervel\Http\UploadedFile;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\PartialFileException;
use Symfony\Component\HttpFoundation\File\File as SymfonyFile;

use function chmod;
use function file_get_contents;
use function file_put_contents;
use function get_error_handler;
use function hex2bin;
use function mkdir;
use function restore_error_handler;
use function set_error_handler;
use function stream_wrapper_unregister;
use function trigger_error;
use function umask;

class FileMoveTest extends TestCase
{
    private string $directory;

    /**
     * Create an isolated destination for the moves.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = ParallelTesting::tempDir('FileMove');
        (new Filesystem)->deleteDirectory($this->directory);
        mkdir($this->directory);
    }

    /**
     * Remove the moved files.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function testOnlySuccessfulUploadsCanBeMoved(): void
    {
        $file = UploadedFile::fake()->createWithContent('file.txt', 'contents');
        $moved = $file->move($this->directory, 'file.txt');
        $this->assertSame('contents', $moved->getContent());
        $this->assertSame(0o666 & ~umask(), $moved->getPerms() & 0o777);

        $partial = new UploadedFile($moved->getPathname(), 'file.txt', error: UPLOAD_ERR_PARTIAL, test: true);
        $this->expectException(PartialFileException::class);
        $partial->move($this->directory, 'partial.txt');
    }

    public function testFailedMoveKeepsTheReasonAndForwardsSiblingWarnings(): void
    {
        $target = $this->directory . '/target';
        file_put_contents($target, 'existing');
        $source = new File($this->directory . '/missing', false);
        $warnings = [];
        $handler = static function (int $level) use (&$warnings): void {
            $warnings[] = $level;
        };
        set_error_handler($handler);

        try {
            $move = Coroutine::create(function () use ($source, &$failure): void {
                try {
                    $source->move($this->directory, 'target');
                } catch (FileException $exception) {
                    $failure = $exception;
                }
            });
            try {
                $this->assertNotSame($handler, get_error_handler());
                hex2bin('zz');
            } finally {
                $this->assertTrue(Coroutine::joinUninterruptibly([$move], 2));
            }

            $this->assertSame($handler, get_error_handler());
            trigger_error('After move', E_USER_WARNING);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([E_WARNING, E_USER_WARNING], $warnings);
        $this->assertInstanceOf(FileException::class, $failure);
        $this->assertStringContainsString('"' . $source . '" to "' . $target . '"', $failure->getMessage());
        $this->assertStringContainsString('No such file or directory', $failure->getMessage());
        $this->assertSame('existing', file_get_contents($target));
    }

    public function testSuccessfulRenameWithAWarningKeepsTheCustomTarget(): void
    {
        $source = new class('filemove://source', false) extends File {
            public SymfonyFile $target;

            /**
             * Return a custom destination.
             */
            protected function getTargetFile(string $directory, ?string $name = null): SymfonyFile
            {
                return $this->target;
            }
        };
        $source->target = new class('filemove://target', false) extends SymfonyFile {};

        stream_wrapper_register('filemove', WarningOnRenameStream::class);
        try {
            $this->assertSame($source->target, $source->move($this->directory));
        } finally {
            stream_wrapper_unregister('filemove');
        }
    }
}

class WarningOnRenameStream
{
    public mixed $context;

    /**
     * Simulate a cross-device move that succeeds despite a metadata warning.
     */
    public function rename(string $from, string $to): bool
    {
        chmod(__FILE__ . '/missing', 0o600);

        return true;
    }

    /**
     * Accept the destination permissions.
     */
    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }
}
