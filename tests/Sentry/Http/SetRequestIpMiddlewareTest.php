<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Http;

use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Sentry\Http\SetRequestIpMiddleware;
use Hypervel\Tests\Sentry\TestCase;

class SetRequestIpMiddlewareTest extends TestCase
{
    public function testIpAddressIsNotSetByDefault(): void
    {
        $this->handleRequest();

        $this->assertNull($this->getCurrentSentryScope()->getUser());
    }

    public function testIpAddressIsSetWithExplicitUserInfo(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['user_info' => true],
        ]);

        $this->handleRequest();

        $this->assertSame('1.2.3.4', $this->getCurrentSentryScope()->getUser()->getIpAddress());
    }

    public function testIpAddressIsNotSetWhenUserInfoIsDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'user_info' => false,
            ],
        ]);

        $this->handleRequest();

        $this->assertNull($this->getCurrentSentryScope()->getUser());
    }

    /**
     * Pass a request from a known IP address through the middleware.
     */
    private function handleRequest(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);

        (new SetRequestIpMiddleware)->handle($request, static function (): Response {
            return new Response;
        });
    }
}
