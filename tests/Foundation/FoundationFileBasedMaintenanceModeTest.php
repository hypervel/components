<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\FileBasedMaintenanceMode;
use Hypervel\Foundation\WorkerCachedMaintenanceMode;
use Hypervel\Support\Json;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use RuntimeException;

use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function unlink;

class FoundationFileBasedMaintenanceModeTest extends TestCase
{
    use VerifiesDoubles;

    protected function tearDown(): void
    {
        @unlink(storage_path('framework/down'));

        parent::tearDown();
    }

    public function testActiveReturnsFalseWhenFileDoesNotExist(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $this->assertFalse($mode->active());
    }

    public function testActivateWritesJsonToCorrectPath(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $mode->activate(['status' => 503, 'retry' => 60]);

        $this->assertFileExists(storage_path('framework/down'));

        $data = json_decode(file_get_contents(storage_path('framework/down')), true);
        $this->assertSame(503, $data['status']);
        $this->assertSame(60, $data['retry']);
    }

    public function testActiveReturnsTrueWhenFileExists(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $mode->activate(['status' => 503]);

        $this->assertTrue($mode->active());
    }

    public function testDataReturnsDecodedPayload(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $mode->activate(['status' => 503, 'secret' => 'abc123', 'retry' => null]);

        $data = $mode->data();

        $this->assertSame(503, $data['status']);
        $this->assertSame('abc123', $data['secret']);
        $this->assertNull($data['retry']);
    }

    public function testDataReturnsEmptyPayloadWhenFileDoesNotExist(): void
    {
        $this->assertSame([], (new FileBasedMaintenanceMode)->data());
    }

    public function testCachedActivityReturnsFalseWhenFileDisappearsDuringRead(): void
    {
        $path = storage_path('framework/down');
        $files = Double::for(Filesystem::class)->strict();
        $files->allows('exists')->with($path)->returns(true, false);
        $files->expects('get')->with($path)
            ->throws(new FileNotFoundException('removed'));

        $mode = new WorkerCachedMaintenanceMode(new FileBasedMaintenanceMode($files));

        $this->assertFalse($mode->active());
        $this->assertSame([], $mode->data());
    }

    public function testDataRethrowsReadFailureWhenFileStillExists(): void
    {
        $path = storage_path('framework/down');
        $exception = new FileNotFoundException('unreadable');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->with($path)->returns(true);
        $files->expects('get')->with($path)->throws($exception);

        try {
            (new FileBasedMaintenanceMode($files))->data();

            $this->fail('Expected the read failure to be rethrown.');
        } catch (FileNotFoundException $throwable) {
            $this->assertSame($exception, $throwable);
        }
    }

    public function testDeactivateDeletesFile(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $mode->activate(['status' => 503]);
        $this->assertTrue($mode->active());

        $mode->deactivate();
        $this->assertFalse($mode->active());
        $this->assertFileDoesNotExist(storage_path('framework/down'));
    }

    public function testDeactivateDoesNothingWhenNotActive(): void
    {
        $mode = new FileBasedMaintenanceMode;

        $mode->deactivate();

        $this->assertFalse($mode->active());
    }

    public function testActivatePreservesPreviousPayloadWhenPublicationFails(): void
    {
        $path = storage_path('framework/down');
        file_put_contents($path, '{"status":503}');

        $files = Double::for(new Filesystem)->passthru();
        $files->expects('replace')
            ->with($path, "{\n    \"status\": 418\n}")
            ->throws($exception = new RuntimeException('publication failed'));

        try {
            (new FileBasedMaintenanceMode($files))->activate(['status' => 418]);

            self::fail('Expected the publication failure to be rethrown.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertSame('{"status":503}', file_get_contents($path));
    }

    public function testActivateRejectsPayloadThatCannotBeEncodedWithoutReplacingExistingState(): void
    {
        $mode = new FileBasedMaintenanceMode;
        $mode->activate(['status' => 503]);

        $this->expectException(JsonException::class);

        try {
            $mode->activate(['retry' => INF]);
        } finally {
            $this->assertSame(['status' => 503], $mode->data());
        }
    }

    public function testDataRejectsMalformedJson(): void
    {
        file_put_contents(storage_path('framework/down'), '{');

        $this->expectException(JsonException::class);

        (new FileBasedMaintenanceMode)->data();
    }

    public function testDataRejectsNonArrayJson(): void
    {
        file_put_contents(storage_path('framework/down'), 'null');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The maintenance mode file does not contain a valid payload.');

        (new FileBasedMaintenanceMode)->data();
    }

    public function testPayloadRoundTripsAtTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 1; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $mode = new FileBasedMaintenanceMode;
        $mode->activate(['nested' => $value]);

        $this->assertSame(['nested' => $value], $mode->data());
    }

    public function testActivateRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $this->expectException(JsonException::class);

        (new FileBasedMaintenanceMode)->activate(['nested' => $value]);
    }

    public function testDeactivateFailsWhenDeleteReturnsFalseAndFileRemains(): void
    {
        $path = storage_path('framework/down');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->times(2)->with($path)->returns(true);
        $files->expects('delete')->with($path)->returns(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to remove the maintenance mode file [{$path}].");

        (new FileBasedMaintenanceMode($files))->deactivate();
    }

    public function testDeactivateSucceedsWhenAnotherOwnerRemovesTheFile(): void
    {
        $path = storage_path('framework/down');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->times(2)->with($path)->returns(true, false);
        $files->expects('delete')->with($path)->returns(false);

        (new FileBasedMaintenanceMode($files))->deactivate();
    }
}
