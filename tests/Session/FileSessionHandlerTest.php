<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Session\FileSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;

use function array_map;
use function glob;
use function Hypervel\Filesystem\join_paths;
use function mkdir;
use function str_repeat;
use function strlen;
use function time;
use function touch;

class FileSessionHandlerTest extends TestCase
{
    use VerifiesDoubles;

    protected Filesystem $files;

    protected FileSessionHandler $sessionHandler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = Double::for(Filesystem::class)->strict();
        $this->sessionHandler = new FileSessionHandler($this->files, '/path/to/sessions', 30);
    }

    public function testOpen(): void
    {
        $this->assertTrue($this->sessionHandler->open('/path/to/sessions', 'session_name'));
    }

    public function testClose(): void
    {
        $this->assertTrue($this->sessionHandler->close());
    }

    public function testItCreatesSessionIds(): void
    {
        $sessionId = $this->sessionHandler->create_sid();

        $this->assertIsString($sessionId);
        $this->assertNotEmpty($sessionId);
    }

    public function testValidateIdChecksFileExists(): void
    {
        $sessionId = 'session_id';
        $path = '/path/to/sessions/' . $sessionId;

        $this->files->expects('isFile')->with($path)->returns(true);

        $this->assertTrue($this->sessionHandler->validateId($sessionId));
    }

    public function testReadReturnsDataWhenFileExistsAndIsValid(): void
    {
        $sessionId = 'session_id';
        $path = '/path/to/sessions/' . $sessionId;
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-02 01:30:00'));

        $this->files->expects('isFile')->with($path)->returns(true);

        $minutesAgo30 = CarbonImmutable::parse('2025-02-02 01:00:00')->getTimestamp();
        $this->files->expects('lastModified')->with($path)->returns($minutesAgo30);
        $this->files->expects('sharedGet')->with($path)->returns('session_data');

        $result = $this->sessionHandler->read($sessionId);

        $this->assertSame('session_data', $result);
    }

    public function testReadReturnsEmptyStringWhenFileExistsButExpired(): void
    {
        $sessionId = 'session_id';
        $path = '/path/to/sessions/' . $sessionId;
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-02 01:30:01'));

        $this->files->expects('isFile')->with($path)->returns(true);

        $minutesAgo30 = CarbonImmutable::parse('2025-02-02 01:00:00')->getTimestamp();
        $this->files->expects('lastModified')->with($path)->returns($minutesAgo30);
        $this->files->expects('sharedGet')->never();

        $result = $this->sessionHandler->read($sessionId);

        $this->assertSame('', $result);
    }

    public function testReadReturnsEmptyStringWhenFileDoesNotExist(): void
    {
        $sessionId = 'non_existing_session_id';
        $path = '/path/to/sessions/' . $sessionId;

        $this->files->expects('isFile')->with($path)->returns(false);

        $result = $this->sessionHandler->read($sessionId);

        $this->assertSame('', $result);
    }

    public function testReadReturnsEmptyStringWhenTheSessionFileDisappearsBeforeReading(): void
    {
        $sessionId = 'vanished_session_id';
        $path = '/path/to/sessions/' . $sessionId;
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-02 01:30:00'));

        $this->files->expects('isFile')->with($path)->returns(true);
        $this->files->expects('lastModified')->with($path)->returns(CarbonImmutable::now()->getTimestamp());
        $this->files->expects('sharedGet')->with($path)->throws(
            new FileNotFoundException("Unable to read file at path {$path}.")
        );

        $this->assertSame('', $this->sessionHandler->read($sessionId));
    }

    public function testWriteStoresData(): void
    {
        $sessionId = 'session_id';
        $data = 'session_data';

        $this->files->expects('put')->with('/path/to/sessions/' . $sessionId, $data, true)->returns(strlen($data));

        $result = $this->sessionHandler->write($sessionId, $data);

        $this->assertTrue($result);
    }

    public function testWriteRejectsFalseAndShortFilesystemWrites(): void
    {
        $data = 'session_data';

        foreach ([false, strlen($data) - 1] as $written) {
            $files = Double::for(Filesystem::class)->strict();
            $files->expects('put')
                ->with('/path/to/sessions/session_id', $data, true)
                ->returns($written);

            $handler = new FileSessionHandler($files, '/path/to/sessions', 30);

            $this->assertFalse($handler->write('session_id', $data));
        }
    }

    public function testFailedFileWriteLeavesLiveSessionStateUntouched(): void
    {
        $sessionId = str_repeat('a', 40);
        $path = '/path/to/sessions/' . $sessionId;
        $this->files->expects('isFile')->with($path)->returns(false);
        $this->files->expects('put')->with($path, Argument::type('string'), true)->returns(false);

        $session = new Store('name', $this->sessionHandler, $sessionId);
        $session->start();
        $session->flash('status', 'saved');

        try {
            $session->save();

            $this->fail('Expected the failed file write to reject the session save.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to write the session data.', $exception->getMessage());
        }

        $this->assertTrue($session->isStarted());
        $this->assertSame(['status'], $session->get('_flash.new'));
    }

    public function testDestroyDeletesSessionFile(): void
    {
        $sessionId = 'session_id';

        $this->files->expects('delete')->with('/path/to/sessions/' . $sessionId)->returns(true);

        $result = $this->sessionHandler->destroy($sessionId);

        $this->assertTrue($result);
    }

    public function testGcDeletesOldSessionFiles(): void
    {
        $tempDir = ParallelTesting::tempDir('FileSessionHandlerTest');
        (new Filesystem)->deleteDirectory($tempDir);
        mkdir($tempDir, 0777, true);

        try {
            $session = new FileSessionHandler($this->files, $tempDir, 30);

            $this->files->expects('delete')->with(join_paths($tempDir, 'a2'))->returns(false);
            $this->files->expects('delete')->with(join_paths($tempDir, 'a3'))->returns(true);

            touch(join_paths($tempDir, 'a1'), time() - 3); // last modified: 3 sec ago
            touch(join_paths($tempDir, 'a2'), time() - 5); // last modified: 5 sec ago
            touch(join_paths($tempDir, 'a3'), time() - 7); // last modified: 7 sec ago

            $this->assertSame(1, $session->gc(5));
        } finally {
            (new Filesystem)->deleteDirectory($tempDir);
        }
    }

    public function testGcSkipsDotFilesAndDirectories(): void
    {
        $tempDir = ParallelTesting::tempDir('FileSessionHandlerTest');
        (new Filesystem)->deleteDirectory($tempDir);
        mkdir($tempDir, 0777, true);

        try {
            $session = new FileSessionHandler($this->files, $tempDir, 30);
            $this->files->expects('delete')->with(join_paths($tempDir, 'a1'))->returns(true);

            mkdir(join_paths($tempDir, 'dir'));
            touch(join_paths($tempDir, 'a1'), time() - 10);
            touch(join_paths($tempDir, '.gitignore'), time() - 10);
            touch(join_paths($tempDir, 'dir'), time() - 10);

            $this->assertSame(1, $session->gc(5));
        } finally {
            (new Filesystem)->deleteDirectory($tempDir);
        }
    }

    public function testGcSkipsFilesDeletedByAnotherProcess(): void
    {
        $tempDir = ParallelTesting::tempDir('FileSessionHandlerTest');
        (new Filesystem)->deleteDirectory($tempDir);
        mkdir($tempDir, 0777, true);

        try {
            $session = new FileSessionHandler($this->files, $tempDir, 30);
            $this->files->expects('delete')->resolves(function () use ($tempDir): bool {
                array_map(unlink(...), glob(join_paths($tempDir, '*')));

                return true;
            });

            touch(join_paths($tempDir, 'a1'), time() - 10);
            touch(join_paths($tempDir, 'a2'), time() - 10);

            $this->assertSame(1, $session->gc(5));
        } finally {
            (new Filesystem)->deleteDirectory($tempDir);
        }
    }
}
