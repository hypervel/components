<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Engines;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Scout\Engines\MeilisearchRetryPolicy;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Swoole\Coroutine\CanceledException;

use function array_fill;
use function count;

class MeilisearchRetryMiddlewareTest extends TestCase
{
    #[TestWith(['/multi-search'])]
    #[TestWith(['/indexes/books/facet-search'])]
    #[TestWith(['/indexes/books/similar'])]
    #[TestWith(['/indexes/books/documents/fetch'])]
    public function testReadOnlyPostsRetryOnTransientFailure(string $path): void
    {
        $mock = new MockHandler([
            new Response(500),
            new Response(200, [], '{"ok":true}'),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->post($path, ['body' => '{}']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), 'all queued responses consumed');
    }

    #[TestWith(['POST', '/indexes/books/documents'])]
    #[TestWith(['POST', '/indexes/books/documents/delete'])]
    #[TestWith(['PUT', '/indexes/books/documents'])]
    #[TestWith(['DELETE', '/indexes/search'])]
    public function testWritesDoNotRetryAfterTimeout(string $method, string $path): void
    {
        $failure = new NetworkTimeoutException('Timed out', new Psr7Request($method, $path));
        $mock = new MockHandler([$failure, new Response(200)]);

        try {
            $this->buildClient($mock, 1)->request($method, $path);
            $this->fail('The write timeout was swallowed.');
        } catch (NetworkTimeoutException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testCleanupFailureWrappingCancellationStopsRetries(): void
    {
        $failure = new ConnectException('Cleanup failed', new Psr7Request('GET', '/health'), new CanceledException);
        $mock = new MockHandler([$failure, new Response(200)]);

        try {
            $this->buildClient($mock, 1)->get('/health');
            $this->fail('The cancellation was swallowed.');
        } catch (ConnectException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testNonSeekableSearchBodyIsNotReplayed(): void
    {
        $mock = new MockHandler([new Response(503), new Response(200)]);
        $response = $this->buildClient($mock, 1)->post('/indexes/books/search', [
            'body' => new NoSeekStream(Utils::streamFor('{}')),
            'http_errors' => false,
        ]);

        $this->assertSame(503, $response->getStatusCode());
    }

    public function test500ThenSuccessRetriesOnce(): void
    {
        $mock = new MockHandler([
            new Response(500),
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), '2 attempts consumed');
    }

    public function test429ThenSuccessRetriesOnce(): void
    {
        $mock = new MockHandler([
            new Response(429),
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), '2 attempts consumed');
    }

    public function test400IsNotRetried(): void
    {
        $mock = new MockHandler([
            new Response(400),
            // Extra response queued so the test can detect any unexpected retry.
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health', ['http_errors' => false]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(1, $mock->count(), 'only the first response was consumed (no retry)');
    }

    public function testConnectionExceptionThenSuccessRetriesOnce(): void
    {
        $request = new Psr7Request('GET', 'https://meilisearch.test/health');
        $mock = new MockHandler([
            new ConnectException('Connection refused', $request),
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), '2 attempts consumed');
    }

    #[DataProvider('timeoutExceptions')]
    public function testTimeoutRetriesStopAtConfiguredLimit(string $exceptionClass, int $maxRetries): void
    {
        $request = new Psr7Request('GET', 'https://meilisearch.test/health');
        $exception = $exceptionClass === ResponseTimeoutException::class
            ? new ResponseTimeoutException('Transfer timed out', $request, new Response(200))
            : new NetworkTimeoutException('Transfer timed out', $request);
        $mock = new MockHandler([$exception, $exception, new Response(200)]);
        $client = $this->buildClient($mock, $maxRetries);

        try {
            $response = $client->get('/health');

            $this->assertSame(2, $maxRetries);
            $this->assertSame(200, $response->getStatusCode());
        } catch (TransferException $caught) {
            $this->assertSame(1, $maxRetries);
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(2 - $maxRetries, $mock->count());
    }

    /**
     * Provide timeout exceptions and retry limits.
     */
    public static function timeoutExceptions(): array
    {
        return [
            'network timeout then success' => [NetworkTimeoutException::class, 2],
            'network timeout exhausts retries' => [NetworkTimeoutException::class, 1],
            'response timeout then success' => [ResponseTimeoutException::class, 2],
            'response timeout exhausts retries' => [ResponseTimeoutException::class, 1],
        ];
    }

    public function testResponseExceptionIsNotRetried(): void
    {
        $request = new Psr7Request('GET', 'https://meilisearch.test/health');
        $exception = new ResponseException('Response failed', $request, new Response(200));
        $mock = new MockHandler([$exception, new Response(200)]);
        $client = $this->buildClient($mock, maxRetries: 3);

        try {
            $client->get('/health');
            $this->fail('The response failure was not propagated.');
        } catch (RequestException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(1, $mock->count());
    }

    public function testRepeated5xxStopsAtConfiguredRetries(): void
    {
        $mock = new MockHandler([
            new Response(500),
            new Response(500),
            new Response(500),
            new Response(500),
            // Extra response queued so the test can detect if retry exceeds the cap.
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $thrown = null;
        try {
            $client->get('/health');
        } catch (ServerException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertSame(500, $thrown->getResponse()->getStatusCode());
        $this->assertSame(1, $mock->count(), '4 attempts consumed (1 initial + 3 retries); 5th response untouched');
    }

    public function testRetriesZeroDisablesRetrying(): void
    {
        $mock = new MockHandler([
            new Response(500),
            // Extra response queued so the test can detect any unexpected retry.
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 0);

        $thrown = null;
        try {
            $client->get('/health');
        } catch (ServerException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertSame(1, $mock->count(), 'only the first response was consumed (retries disabled)');
    }

    public function testHappyPathDoesNotRetryWhenFirstAttemptSucceeds(): void
    {
        $mock = new MockHandler([
            new Response(200),
            // Extra response queued so the test can detect any unexpected retry.
            new Response(500),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $mock->count(), 'only the first response was consumed (no retry needed)');
    }

    public function testCombinedRetryableConditionsAcrossAttempts(): void
    {
        $request = new Psr7Request('GET', 'https://meilisearch.test/health');
        $mock = new MockHandler([
            new ConnectException('Connection refused', $request),
            new Response(500),
            new Response(429),
            new Response(200),
        ]);
        $client = $this->buildClient($mock, maxRetries: 3);

        $response = $client->get('/health');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), 'all 4 attempts consumed');
    }

    public function testRequestPreservedAcrossRetries(): void
    {
        $snapshots = [];
        $attempt = static function (RequestInterface $request) use (&$snapshots): Response {
            $snapshots[] = [
                $request->getMethod(),
                $request->getUri()->getPath(),
                $request->getHeaderLine('Authorization'),
                $request->getHeaderLine('Content-Type'),
                $request->getBody()->getContents(),
            ];
            return new Response(count($snapshots) === 3 ? 200 : 500);
        };
        $client = $this->buildClient(new MockHandler([$attempt, $attempt, $attempt]), 2);
        $client->post('/proxy/indexes/books/search', [
            'headers' => ['Authorization' => 'Bearer search-key'],
            'json' => ['q' => 'hello'],
        ]);

        $this->assertSame(array_fill(0, 3, [
            'POST', '/proxy/indexes/books/search', 'Bearer search-key', 'application/json', '{"q":"hello"}',
        ]), $snapshots);
    }

    /**
     * Build a Guzzle client whose handler stack matches the production binding,
     * but with the given MockHandler at the bottom instead of a real handler.
     */
    private function buildClient(MockHandler $mock, int $maxRetries): GuzzleClient
    {
        $stack = HandlerStack::create($mock);
        if ($maxRetries > 0) {
            $stack->push(MeilisearchRetryPolicy::middleware($maxRetries, baseDelayMs: 1));
        }
        return new GuzzleClient([
            'base_uri' => 'https://meilisearch.test',
            'handler' => $stack,
        ]);
    }
}
