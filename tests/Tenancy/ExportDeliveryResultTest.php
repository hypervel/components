<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Export\ExportDeliveryResult;
use Hypervel\Tests\TestCase;
use LogicException;

class ExportDeliveryResultTest extends TestCase
{
    /**
     * Assert an unfinished delivery may have no candidate manifest yet.
     */
    public function testAllowsUnfinishedDeliveryWithoutManifest(): void
    {
        $result = new ExportDeliveryResult(completed: false);

        $this->assertFalse($result->completed);
        $this->assertNull($result->manifest);
    }

    /**
     * Assert a completed delivery always identifies its published manifest.
     */
    public function testRejectsCompletedDeliveryWithoutManifest(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must carry its published manifest');

        new ExportDeliveryResult(completed: true);
    }
}
