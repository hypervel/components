<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Filesystem;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Facades\Storage;
use Hypervel\Support\Facades\URL;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

#[WithConfig('filesystems.disks.local.serve', true)]
class ReceiveFileTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            Storage::delete([
                'receive-file-test.txt',
                'receive-file-test.txt?pad=x',
                'receive-file-test%2F.txt',
                'nested/folder/receive-file-test.txt',
            ]);
            Storage::disk('scoped-upload')->delete('receive-file-test.txt');
        });

        parent::setUp();
    }

    /**
     * Set up the application environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'filesystems.disks.served-upload' => [
                'driver' => 'local',
                'root' => $app->storagePath('app/served-upload'),
                'url' => '/served-upload',
                'serve' => true,
            ],
            'filesystems.disks.scoped-upload' => [
                'driver' => 'scoped',
                'disk' => 'served-upload',
                'prefix' => 'tenant',
            ],
        ]);
    }

    public function testItCanReceiveAFile(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt', now()->addMinute());

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello World');

        $response->assertNoContent();
        Storage::assertExists('receive-file-test.txt', 'Hello World');
    }

    public function testUploadUsesTheQueryFlagInsteadOfFileContents(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt', now()->addMinute());

        $response = $this->putJson($result['url'], ['upload' => false]);

        $response->assertNoContent();
        Storage::assertExists('receive-file-test.txt', '{"upload":false}');
    }

    public function testScopedDiskUploadsThroughItsServedParentRoute(): void
    {
        $result = Storage::disk('scoped-upload')
            ->temporaryUploadUrl('receive-file-test.txt', now()->addMinute());

        $this->assertStringContainsString(
            '/served-upload/tenant/receive-file-test.txt',
            $result['url'],
        );

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello Scoped Upload');

        $response->assertNoContent();
        Storage::disk('scoped-upload')->assertExists('receive-file-test.txt', 'Hello Scoped Upload');
        Storage::disk('served-upload')->assertExists(
            'tenant/receive-file-test.txt',
            'Hello Scoped Upload',
        );
    }

    public function testStorageFailureReturnsServerError(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt', now()->addMinute());
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('put')->with('receive-file-test.txt', 'Hello World')->returns(false);
        $manager = Storage::getFacadeRoot();

        try {
            Storage::shouldReceive('disk')->once()->with('local')->andReturn($disk);
            $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello World');
        } finally {
            Storage::swap($manager);
        }

        $response->assertInternalServerError();
    }

    public function testItWill403OnWrongSignature(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt', now()->addMinute());

        $url = $result['url'] . 'c';

        $response = $this->call('PUT', $url, [], [], [], [], 'Hello World');

        $response->assertForbidden();
        Storage::assertMissing('receive-file-test.txt');
    }

    public function testItWill404OnAControlCharacterInThePath(): void
    {
        $url = URL::to(URL::temporarySignedRoute(
            'storage.local.upload',
            now()->addMinute(),
            ['path' => "receive-\0file-test.txt", 'upload' => true],
            absolute: false,
        ));

        $response = $this->call('PUT', $url, [], [], [], [], 'Hello World');

        $response->assertNotFound();
    }

    public function testItWill403OnExpiredUrl(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt', now()->subMinute());

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello World');

        $response->assertForbidden();
        Storage::assertMissing('receive-file-test.txt');
    }

    public function testDownloadUrlCannotBeUsedForUpload(): void
    {
        Storage::put('receive-file-test.txt', 'Original Content');

        $downloadUrl = Storage::temporaryUrl('receive-file-test.txt', now()->addMinute());

        $response = $this->call('PUT', $downloadUrl, [], [], [], [], 'Malicious Content');

        $response->assertForbidden();
        $this->assertSame('Original Content', Storage::get('receive-file-test.txt'));
    }

    public function testUploadUrlCannotBeUsedForDownload(): void
    {
        Storage::put('receive-file-test.txt', 'Secret Content');

        $uploadUrl = Storage::temporaryUploadUrl('receive-file-test.txt', now()->addMinute());

        $response = $this->get($uploadUrl['url']);

        $response->assertForbidden();
    }

    public function testItCanReceiveAFileWithUriDelimitersInThePath(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt?pad=x', now()->addMinute());

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello Question');

        $response->assertNoContent();
        Storage::assertExists('receive-file-test.txt?pad=x', 'Hello Question');
        Storage::assertMissing('receive-file-test.txt');
    }

    public function testItCanReceiveAFileWithAnEncodedSeparatorInItsName(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test%2F.txt', now()->addMinute());

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello Percent Escape');

        $response->assertNoContent();
        Storage::assertExists('receive-file-test%2F.txt', 'Hello Percent Escape');
        Storage::assertMissing('receive-file-test.txt');
    }

    public function testTemporaryUploadUrlPreservesPathSeparatorsInNestedPaths(): void
    {
        $result = Storage::temporaryUploadUrl('nested/folder/receive-file-test.txt', now()->addMinute());

        $this->assertStringContainsString('nested/folder/receive-file-test.txt', $result['url']);
    }

    public function testUriDelimitersInThePathCannotHideAnExpiredUploadUrl(): void
    {
        $result = Storage::temporaryUploadUrl('receive-file-test.txt?pad=x', now()->subMinute());

        $response = $this->call('PUT', $result['url'], [], [], [], [], 'Hello Question');

        $response->assertForbidden();
        Storage::assertMissing('receive-file-test.txt');
        Storage::assertMissing('receive-file-test.txt?pad=x');
    }
}
