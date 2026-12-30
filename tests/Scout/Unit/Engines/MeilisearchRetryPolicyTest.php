<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Engines;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Hypervel\Scout\Engines\MeilisearchRetryPolicy;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class MeilisearchRetryPolicyTest extends TestCase
{
    public function testNextDelayMsReturnsBaseForFirstAttempt(): void
    {
        $this->assertSame(100, MeilisearchRetryPolicy::nextDelayMs(1, 100));
        $this->assertSame(50, MeilisearchRetryPolicy::nextDelayMs(1, 50));
        $this->assertSame(250, MeilisearchRetryPolicy::nextDelayMs(1, 250));
    }

    public function testNextDelayMsDoublesEachAttempt(): void
    {
        $this->assertSame(100, MeilisearchRetryPolicy::nextDelayMs(1, 100));
        $this->assertSame(200, MeilisearchRetryPolicy::nextDelayMs(2, 100));
        $this->assertSame(400, MeilisearchRetryPolicy::nextDelayMs(3, 100));
        $this->assertSame(800, MeilisearchRetryPolicy::nextDelayMs(4, 100));
    }

    public function testNextDelayMsScalesWithAlternateBase(): void
    {
        $this->assertSame(50, MeilisearchRetryPolicy::nextDelayMs(1, 50));
        $this->assertSame(100, MeilisearchRetryPolicy::nextDelayMs(2, 50));
        $this->assertSame(200, MeilisearchRetryPolicy::nextDelayMs(3, 50));
    }

    public function testShouldRetryOnConnectException(): void
    {
        $request = new Request('GET', '/health');
        $exception = new ConnectException('Connection refused', $request);

        $this->assertTrue(MeilisearchRetryPolicy::shouldRetry($request, null, $exception));
    }

    #[DataProvider('responseStatuses')]
    public function testOnlyTransientStatusesRetry(int $status, bool $retry): void
    {
        $this->assertSame($retry, MeilisearchRetryPolicy::shouldRetry(new Request('GET', '/health'), new Response($status), null));
    }

    public static function responseStatuses(): iterable
    {
        foreach ([429, 500, 502, 503, 504] as $status) {
            yield [$status, true];
        }

        foreach ([200, 201, 202, 204, 301, 302, 304, 400, 401, 403, 404, 422] as $status) {
            yield [$status, false];
        }
    }

    public function testShouldNotRetryOnUnrelatedException(): void
    {
        $this->assertFalse(MeilisearchRetryPolicy::shouldRetry(new Request('GET', '/health'), null, new RuntimeException));
    }

    public function testShouldNotRetryWhenBothResponseAndExceptionAreNull(): void
    {
        $this->assertFalse(MeilisearchRetryPolicy::shouldRetry(new Request('GET', '/health'), null, null));
    }
}
