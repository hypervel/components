<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Unit;

use Hypervel\Tests\Saloon\Fixtures\Connectors\TestConnector;
use Hypervel\Tests\Saloon\Fixtures\Requests\SubRequest;
use Hypervel\Tests\Saloon\Fixtures\Requests\UserRequestWithBootPlugin;
use Hypervel\Tests\Saloon\TestCase;

class PluginTest extends TestCase
{
    public function testAPluginBootMethodHasAccessToTheRequest(): void
    {
        $request = new UserRequestWithBootPlugin(1, 2);

        $pendingRequest = (new TestConnector)->createPendingRequest($request);
        $headers = $pendingRequest->headers();

        $this->assertSame(1, $headers['X-Plugin-User-Id']);
        $this->assertSame(2, $headers['X-Plugin-Group-Id']);
    }

    public function testSubRequestDoesNotNeedToUsePlugins(): void
    {
        $request = new SubRequest(1, 2);

        $pendingRequest = (new TestConnector)->createPendingRequest($request);
        $headers = $pendingRequest->headers();

        $this->assertSame(1, $headers['X-Plugin-User-Id']);
        $this->assertSame(2, $headers['X-Plugin-Group-Id']);
    }
}
