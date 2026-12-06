<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Sftp;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Facades\Ssh;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Testing\FakeSftpFilesystem;
use Hypervel\Ssh\Testing\SshFake;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\Ssh\TestCase;
use PHPUnit\Framework\AssertionFailedError;

use function file_put_contents;
use function fwrite;
use function stream_get_contents;

#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
class FakeSftpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FilesystemFunctions::reset();
    }

    protected function tearDown(): void
    {
        FilesystemFunctions::reset();

        parent::tearDown();
    }

    /**
     * Assert the fake supports the complete SFTP filesystem surface.
     */
    public function testFakeSupportsSftpFilesystemOperations(): void
    {
        Ssh::fake();

        Ssh::to('node.internal')->session(function ($session): void {
            $session->sftp(function (Sftp $sftp): void {
                $this->assertSame('/tmp/app', $sftp->absolutePath('tmp/app'));
                $this->assertTrue($sftp->exists('/tmp'));

                $sftp->makeDirectory('/tmp/app/releases', recursive: true);
                $sftp->put('/tmp/app/current.txt', 'contents', 0640);

                $this->assertSame('contents', $sftp->get('/tmp/app/current.txt'));
                $this->assertSame(8, $sftp->size('/tmp/app/current.txt'));
                $this->assertGreaterThan(0, $sftp->lastModified('/tmp/app/current.txt'));
                $this->assertSame(0640, $sftp->attributes('/tmp/app/current.txt')->mode() & 0777);
                $this->assertSame(['current.txt'], $sftp->files('/tmp/app'));
                $this->assertSame(['releases'], $sftp->directories('/tmp/app'));

                $sftp->rename('/tmp/app/current.txt', '/tmp/app/renamed.txt');
                $sftp->chmod('/tmp/app/renamed.txt', 0600);

                $this->assertFalse($sftp->exists('/tmp/app/current.txt'));
                $this->assertTrue($sftp->exists('/tmp/app/renamed.txt'));
                $this->assertSame(0600, $sftp->attributes('/tmp/app/renamed.txt')->mode() & 0777);

                $sftp->delete('/tmp/app/renamed.txt');
                $sftp->removeDirectory('/tmp/app/releases');
                $sftp->removeDirectory('/tmp/app');

                $this->assertFalse($sftp->exists('/tmp/app'));
            });
        });
    }

    /**
     * Assert fake SFTP streams read and write the shared remote filesystem.
     */
    public function testFakeSftpStreamsShareRemoteContents(): void
    {
        Ssh::fake();

        Ssh::to('node.internal')->session(function ($session): void {
            $session->sftp(function (Sftp $sftp): void {
                $writeStream = $sftp->writeStream('/tmp/stream.txt');

                try {
                    $this->assertSame(6, fwrite($writeStream, 'stream'));
                } finally {
                    fclose($writeStream);
                }

                $readStream = $sftp->readStream('/tmp/stream.txt');

                try {
                    $this->assertSame('stream', stream_get_contents($readStream));
                } finally {
                    fclose($readStream);
                }
            });
        });
    }

    /**
     * Assert fake SFTP handles reject use after their callback ends.
     */
    public function testFakeSftpHandlesCloseAfterTheirCallback(): void
    {
        Ssh::fake();
        $sftp = Ssh::to('node.internal')->session(
            fn ($session): Sftp => $session->sftp(fn (Sftp $handle): Sftp => $handle),
        );

        $operations = [
            fn () => $sftp->readStream('/tmp/file.txt'),
            fn () => $sftp->writeStream('/tmp/file.txt'),
            fn () => $sftp->get('/tmp/file.txt'),
            fn () => $sftp->files('/tmp'),
            fn () => $sftp->attributes('/tmp/file.txt'),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected the closed fake SFTP handle to reject the operation.');
            } catch (SftpException $exception) {
                $this->assertSame('The SSH SFTP handle has been closed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    /**
     * Assert remote paths cannot escape the target filesystem.
     */
    public function testFakeRejectsPathsOutsideTheTargetFilesystem(): void
    {
        Ssh::fake();

        $this->expectException(SftpException::class);
        $this->expectExceptionMessage('Remote path [../../etc/passwd] escapes the fake SSH filesystem.');

        Ssh::to('node.internal')->session(
            fn ($session) => $session->sftp(fn (Sftp $sftp): bool => $sftp->exists('../../etc/passwd')),
        );
    }

    /**
     * Assert one server filesystem is shared by users and groups but not ports.
     */
    public function testFakeFilesystemIdentityUsesHostAndPort(): void
    {
        Ssh::fake();

        Ssh::to('node.internal')
            ->as('deploy')
            ->group('tenant-a')
            ->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp) => $sftp->put('/tmp/shared.txt', 'shared'),
            ));

        $this->assertSame('shared', Ssh::to('node.internal')
            ->as('application')
            ->group('tenant-b')
            ->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp): string => $sftp->get('/tmp/shared.txt'),
            )));

        $this->assertFalse(Ssh::to('node.internal')
            ->port(2222)
            ->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp): bool => $sftp->exists('/tmp/shared.txt'),
            )));
    }

    /**
     * Assert replacing the active fake starts with clean remote state.
     */
    public function testReplacingFakeClearsRemoteFilesystemState(): void
    {
        Ssh::fake();
        Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
            fn (Sftp $sftp) => $sftp->put('/tmp/stale.txt', 'stale'),
        ));

        Ssh::fake();

        $this->assertFalse(Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
            fn (Sftp $sftp): bool => $sftp->exists('/tmp/stale.txt'),
        )));
    }

    /**
     * Assert directly constructed fakes keep independent remote filesystems.
     */
    public function testDirectFakesKeepIndependentRemoteFilesystemState(): void
    {
        $manager = $this->app->make(SshManager::class);
        $connection = $manager->to('node.internal');
        $first = new SshFake;
        $first->sftp($connection, fn (Sftp $sftp) => $sftp->put('/tmp/first.txt', 'first'));
        $second = new SshFake;
        $second->sftp($connection, fn (Sftp $sftp) => $sftp->put('/tmp/second.txt', 'second'));

        $this->assertSame('first', $first->sftp(
            $connection,
            fn (Sftp $sftp): string => $sftp->get('/tmp/first.txt'),
        ));
        $this->assertFalse($first->sftp(
            $connection,
            fn (Sftp $sftp): bool => $sftp->exists('/tmp/second.txt'),
        ));
    }

    /**
     * Assert fake filesystem file-removal warnings become SFTP exceptions.
     */
    public function testFakeFilesystemNormalizesFileRemovalWarnings(): void
    {
        $filesystem = new InspectableFakeSftpFilesystem;
        $path = $filesystem->rootPath() . '/file.txt';
        file_put_contents($path, 'contents');
        $warning = new ErrorException('Unable to unlink the fake file.');
        FilesystemFunctions::failNext('unlink', $warning);

        try {
            $filesystem->deleteOwnedState();
            $this->fail('Expected the fake filesystem removal to fail.');
        } catch (SftpException $exception) {
            $this->assertSame("Unable to remove fake SSH filesystem path [{$path}].", $exception->getMessage());
            $this->assertSame($warning, $exception->getPrevious());
        }
    }

    /**
     * Assert fake filesystem directory-removal warnings become SFTP exceptions.
     */
    public function testFakeFilesystemNormalizesDirectoryRemovalWarnings(): void
    {
        $filesystem = new InspectableFakeSftpFilesystem;
        $path = $filesystem->rootPath() . '/directory';
        mkdir($path);
        $warning = new ErrorException('Unable to remove the fake directory.');
        FilesystemFunctions::failNext('rmdir', $warning);

        try {
            $filesystem->deleteOwnedState();
            $this->fail('Expected the fake filesystem removal to fail.');
        } catch (SftpException $exception) {
            $this->assertSame("Unable to remove fake SSH filesystem path [{$path}].", $exception->getMessage());
            $this->assertSame($warning, $exception->getPrevious());
        }
    }

    /**
     * Assert configured and direct fake temporary directories are available.
     */
    public function testFakeCreatesItsRemoteTemporaryDirectory(): void
    {
        $this->app->make('config')->set('ssh.transfers.remote_temp_dir', '/var/tmp/ssh');
        Ssh::fake();

        $this->assertTrue(Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
            fn (Sftp $sftp): bool => $sftp->exists('/var/tmp/ssh'),
        )));

        $fake = new SshFake;
        $connection = $this->app->make(SshManager::class)->to('direct.internal');

        $this->assertTrue($fake->sftp(
            $connection,
            fn (Sftp $sftp): bool => $sftp->exists('/tmp'),
        ));
    }

    /**
     * Assert raw SFTP scopes count as fake SSH operations.
     */
    public function testRawSftpScopeMakesAssertNothingRanFail(): void
    {
        $fake = Ssh::fake();
        Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
            fn (Sftp $sftp): bool => $sftp->exists('/tmp'),
        ));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('An unexpected SSH SFTP operation was run.');

        $fake->assertNothingRan();
    }
}

class InspectableFakeSftpFilesystem extends FakeSftpFilesystem
{
    /**
     * Get the owned filesystem root.
     */
    public function rootPath(): string
    {
        return $this->root;
    }

    /**
     * Delete the owned filesystem root.
     */
    public function deleteOwnedState(): void
    {
        $this->deleteDirectory($this->root);
    }
}
