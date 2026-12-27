<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http;

use Closure;
use ErrorException;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Events\ConnectionFailed as ConnectionFailedEvent;
use Hypervel\Http\Client\Events\RequestSending;
use Hypervel\Http\Client\Events\ResponseReceived;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\RequestException;
use Hypervel\Http\Client\Response;
use Hypervel\Http\Client\ResponseSequence;
use Hypervel\Http\Client\StrayRequestException;
use Hypervel\Http\Response as HttpResponse;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Fluent;
use Hypervel\Support\Json;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Support\Uri;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use JsonException;
use JsonSerializable;
use OutOfBoundsException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Socket;
use Symfony\Component\VarDumper\VarDumper;
use Throwable;
use WeakReference;

use function array_key_exists;
use function count;
use function explode;
use function fclose;
use function file_get_contents;
use function fread;
use function ftell;
use function fwrite;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function Hypervel\Coroutine\parallel;
use function Hypervel\Coroutine\run;
use function is_resource;
use function json_decode;
use function json_encode;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_wrapper_unregister;
use function strlen;
use function strtolower;
use function substr;
use function substr_count;
use function usleep;

class HttpClientTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    protected Factory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new Factory;

        RequestException::truncate();
    }

    public function testStubbedResponsesAreReturnedAfterFaking(): void
    {
        $this->factory->fake();

        $response = $this->factory->post('http://laravel.com/test-missing-page');

        $this->assertTrue($response->ok());
    }

    public function testCreatedRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_CREATED),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->created());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->created());
    }

    public function testStatusCodeShorthand(): void
    {
        $this->factory->fake([
            'forge.laravel.com' => 204,
            'vapor.laravel.com' => HttpResponse::HTTP_CREATED,
        ]);

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertTrue($response->noContent());

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->created());
    }

    public function testStatusCodeShorthandRejectsInvalidHttpStatusCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP status code must be between 100 and 599.');

        $this->factory->fake([
            'forge.laravel.com' => 999,
        ]);

        $this->factory->post('http://forge.laravel.com');
    }

    public function testFakeResponseHeaderValuesAreSerialized(): void
    {
        $response = $this->factory::response('OK', 200, [
            'X-Int' => 123,
            'X-Null' => null,
            'X-False' => false,
            'X-Empty' => [],
            'X-Hypervel-Stringable' => new Stringable('hypervel stringable'),
            'X-Multiple' => ['first', 123, true, false, null],
        ])->wait();

        $this->assertSame(['123'], $response->getHeader('X-Int'));
        $this->assertSame([''], $response->getHeader('X-Null'));
        $this->assertSame([''], $response->getHeader('X-False'));
        $this->assertSame([''], $response->getHeader('X-Empty'));
        $this->assertSame(['hypervel stringable'], $response->getHeader('X-Hypervel-Stringable'));
        $this->assertSame(['first', '123', '1', '', ''], $response->getHeader('X-Multiple'));
    }

    public function testFakeResponseHeaderValuesNormalizeNonFiniteFloats(): void
    {
        $response = $this->factory::response('OK', 200, [
            'X-Nan' => NAN,
            'X-Inf' => INF,
            'X-Negative-Inf' => -INF,
            'X-Multiple' => [NAN, INF, -INF],
        ])->wait();

        $this->assertSame(['NAN'], $response->getHeader('X-Nan'));
        $this->assertSame(['INF'], $response->getHeader('X-Inf'));
        $this->assertSame(['-INF'], $response->getHeader('X-Negative-Inf'));
        $this->assertSame(['NAN', 'INF', '-INF'], $response->getHeader('X-Multiple'));
    }

    public function testFakeResponseHeaderNormalizationLeavesReferencedCallerValuesUnchanged(): void
    {
        $header = new Stringable('single');
        $item = new Stringable('item');

        $response = $this->factory::response('OK', 200, [
            'X-Single' => &$header,
            'X-Multiple' => ['first', &$item],
        ])->wait();

        $this->assertInstanceOf(Stringable::class, $header);
        $this->assertInstanceOf(Stringable::class, $item);
        $this->assertSame(['single'], $response->getHeader('X-Single'));
        $this->assertSame(['first', 'item'], $response->getHeader('X-Multiple'));
    }

    #[DataProvider('invalidFakeResponseHeaderValuesProvider')]
    public function testInvalidFakeResponseHeaderValuesAreRejected(mixed $value): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('HTTP fake response header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'));

        $this->factory::response('OK', 200, ['X-Test' => $value]);
    }

    public static function invalidFakeResponseHeaderValuesProvider(): array
    {
        return [
            'object' => [new stdClass],
            'resource' => [fopen('php://temp', 'r')],
            'array with object' => [['valid', new stdClass]],
            'array with resource' => [['valid', fopen('php://temp', 'r')]],
            'array with nested array' => [['valid', ['nested']]],
        ];
    }

    public function testInvalidJsonFakeResponseBodyValuesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP fake response body could not be JSON encoded.');

        $this->factory::response(['value' => NAN]);
    }

    public function testBodyShorthands(): void
    {
        $this->factory->fake([
            'google.com' => 'Hello World',
            'github.com' => ['foo' => 'bar'],
        ]);

        $response = $this->factory->get('http://google.com');
        $this->assertTrue($response->ok());
        $this->assertSame('Hello World', $response->body());

        $response = $this->factory->post('http://github.com');
        $this->assertTrue($response->ok());
        $this->assertSame('{"foo":"bar"}', $response->body());
        $this->assertSame(['foo' => 'bar'], $response->json());
    }

    public function testFakeResponseSupportsPsr7StreamBody(): void
    {
        $stream = Utils::streamFor('Hello World');

        $response = $this->factory::response($stream)->wait();

        $this->assertSame($stream, $response->getBody());
        $this->assertSame('Hello World', (string) $response->getBody());
    }

    public function testFakeResponseSupportsResourceBody(): void
    {
        $resource = fopen('php://temp', 'w+');
        fwrite($resource, 'Hello World');
        rewind($resource);

        $response = $this->factory::response($resource)->wait();

        $this->assertSame('Hello World', (string) $response->getBody());
    }

    public function testFakeResponseRejectsUnsupportedBody(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('HTTP fake response body must be a string, array, stream resource, Psr\Http\Message\StreamInterface, or null.'));

        $this->factory::response(new stdClass);
    }

    public function testFakeResponseRejectsNonStreamResourceBody(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('HTTP fake response body must be a string, array, stream resource, Psr\Http\Message\StreamInterface, or null.'));

        $this->factory::response(stream_context_create());
    }

    public function testAcceptedRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_ACCEPTED),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->accepted());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->accepted());
    }

    public function testMovedPermanentlyRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_MOVED_PERMANENTLY),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->movedPermanently());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->movedPermanently());
    }

    public function testNoContentRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_NO_CONTENT),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->noContent());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->noContent());
    }

    public function testFoundRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_FOUND),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->found());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->found());
    }

    public function testNotModifiedRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_NOT_MODIFIED),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('https://vapor.laravel.com');
        $this->assertTrue($response->notModified());

        $response = $this->factory->post('https://forge.laravel.com');
        $this->assertFalse($response->notModified());
    }

    public function testBadRequestRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_BAD_REQUEST),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->badRequest());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->badRequest());
    }

    public function testPaymentRequiredRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_PAYMENT_REQUIRED),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->paymentRequired());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->paymentRequired());
    }

    public function testRequestTimeoutRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_REQUEST_TIMEOUT),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->requestTimeout());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->requestTimeout());
    }

    public function testConflictResponseRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_CONFLICT),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->conflict());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->conflict());
    }

    public function testUnprocessableContentRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_UNPROCESSABLE_ENTITY),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->unprocessableContent());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->unprocessableContent());
    }

    public function testUnprocessableEntityRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_UNPROCESSABLE_ENTITY),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->unprocessableEntity());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->unprocessableEntity());
    }

    public function testTooManyRequestsRequest(): void
    {
        $this->factory->fake([
            'vapor.laravel.com' => $this->factory::response('', HttpResponse::HTTP_TOO_MANY_REQUESTS),
            'forge.laravel.com' => $this->factory::response('', HttpResponse::HTTP_OK),
        ]);

        $response = $this->factory->post('http://vapor.laravel.com');
        $this->assertTrue($response->tooManyRequests());

        $response = $this->factory->post('http://forge.laravel.com');
        $this->assertFalse($response->tooManyRequests());
    }

    public function testUnauthorizedRequest(): void
    {
        $this->factory->fake([
            'laravel.com' => $this->factory::response('', 401),
        ]);

        $response = $this->factory->post('http://laravel.com');

        $this->assertTrue($response->unauthorized());
    }

    public function testForbiddenRequest(): void
    {
        $this->factory->fake([
            'laravel.com' => $this->factory::response('', 403),
        ]);

        $response = $this->factory->post('http://laravel.com');

        $this->assertTrue($response->forbidden());
    }

    public function testNotFoundResponse(): void
    {
        $this->factory->fake([
            'laravel.com' => $this->factory::response('', 404),
        ]);

        $response = $this->factory->post('http://laravel.com');

        $this->assertTrue($response->notFound());
    }

    public function testResponseBodyCasting(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
        $this->assertSame('{"result":{"foo":"bar"}}', (string) $response);
        $this->assertIsArray($response->json());
        $this->assertSame(['foo' => 'bar'], $response->json()['result']);
        $this->assertSame(['foo' => 'bar'], $response->json('result'));
        $this->assertSame('bar', $response->json('result.foo'));
        $this->assertSame('default', $response->json('missing_key', 'default'));
        $this->assertSame(['foo' => 'bar'], $response['result']);
    }

    public function testJsonCachesNullForInvalidJson(): void
    {
        $this->factory->fake([
            '*' => 'not valid json',
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertNull($response->json());
        $this->assertNull($response->json());
    }

    public function testRespectsDefaultFlags(): void
    {
        Response::$defaultJsonDecodingFlags = JSON_BIGINT_AS_STRING;

        // Create a response with a big integer that exceeds PHP_INT_MAX
        $bigInt = '9223372036854775808';
        $body = '{"value":' . $bigInt . '}';

        $response = new Response(Factory::psr7Response($body));

        // With JSON_BIGINT_AS_STRING, it should be the exact string
        $this->assertSame($bigInt, $response->json('value'));
        $this->assertSame($bigInt, $response->object()->value);
        $this->assertSame($bigInt, $response->collect('value')->first());
        $this->assertSame($bigInt, $response->fluent()->get('value'));

        // Default json_decode behavior (flags=0), big integers become floats (losing precision)
        $this->assertIsFloat($response->json('value', null, 0));
        $this->assertIsFloat($response->object(0)->value);
        $this->assertIsFloat($response->collect('value', 0)->first());
        $this->assertIsFloat($response->fluent(flags: 0)->get('value'));
    }

    public function testJsonDecodingIsCachedWhenFlagsMatch(): void
    {
        Response::$defaultJsonDecodingFlags = JSON_BIGINT_AS_STRING;

        $response = new BodyTrackingResponse(Factory::psr7Response('{"foo":"bar"}'));

        // First call decodes with default (JSON_BIGINT_AS_STRING)
        $response->json();
        $this->assertSame(1, $response->bodyCallCount);

        // Second call with same (null) flags uses cache
        $response->json();
        $this->assertSame(1, $response->bodyCallCount);

        // Explicit flags matching default still uses cache
        $response->json(flags: JSON_BIGINT_AS_STRING);
        $this->assertSame(1, $response->bodyCallCount);

        // Different flags triggers re-decode
        $response->json(flags: 0);
        $this->assertSame(2, $response->bodyCallCount);

        // Same explicit flags uses cache
        $response->json(flags: 0);
        $this->assertSame(2, $response->bodyCallCount);

        // Null flags means "use default", cached flags differ, so re-decode
        $response->json();
        $this->assertSame(3, $response->bodyCallCount);
    }

    public function testJsonDecodingIsCachedForFalsyPayloads(): void
    {
        $payloads = [
            ['[]', []],
            ['false', false],
            ['0', 0],
            ['null', null],
            ['""', ''],
        ];

        foreach ($payloads as [$body, $expected]) {
            $response = new BodyTrackingResponse(Factory::psr7Response($body));

            // First call decodes and caches
            $this->assertSame($expected, $response->json());
            $this->assertSame(1, $response->bodyCallCount, "Failed for body: {$body}");

            // Subsequent calls use cache (body() not called again)
            $this->assertSame($expected, $response->json());
            $this->assertSame(1, $response->bodyCallCount, "body() called again for falsy payload: {$body}");

            // Third call to be sure
            $this->assertSame($expected, $response->json());
            $this->assertSame(1, $response->bodyCallCount, "body() called again for falsy payload: {$body}");
        }
    }

    public function testJsonDecodingWithFalsyPayloadRespectsFlags(): void
    {
        $response = new BodyTrackingResponse(Factory::psr7Response('0'));

        // First call decodes with default flags
        $this->assertSame(0, $response->json());
        $this->assertSame(1, $response->bodyCallCount);

        // Different flags triggers re-decode
        $response->json(flags: JSON_BIGINT_AS_STRING);
        $this->assertSame(2, $response->bodyCallCount);

        // Same flags uses cache
        $response->json(flags: JSON_BIGINT_AS_STRING);
        $this->assertSame(2, $response->bodyCallCount);
    }

    public function testJsonDecodingWithEmptyArrayRespectsKeyAccess(): void
    {
        $response = new BodyTrackingResponse(Factory::psr7Response('[]'));

        // Accessing a key on an empty array returns default
        $this->assertNull($response->json('missing'));
        $this->assertSame('fallback', $response->json('missing', 'fallback'));

        // body() should only be called once
        $response->json();
        $this->assertSame(1, $response->bodyCallCount);
    }

    public function testConnectionFailureDoesNotExposeQueryCredentials(): void
    {
        $failure = null;

        run(function () use (&$failure): void {
            // Reserve a local port without listening so the connection is refused.
            $socket = new Socket(AF_INET, SOCK_STREAM, 0);

            try {
                $this->assertTrue($socket->bind('127.0.0.1', 0));
                $url = 'http://127.0.0.1:' . $socket->getsockname()['port'] . '/profile?access_token=private-token';
                $this->factory->timeout(1)->get($url);
            } catch (Throwable $exception) {
                $failure = $exception;
            } finally {
                $socket->close();
            }
        });

        $this->assertInstanceOf(ConnectionException::class, $failure);
        $this->assertStringNotContainsString('private-token', $failure->getMessage());
    }

    public function testNetworkExceptionIsConvertedToConnectionException(): void
    {
        $this->expectExceptionObject(new ConnectionException('Network error'));

        $pendingRequest = new PendingRequest;

        $pendingRequest->setHandler(function (): never {
            throw new NetworkException(
                'Network error',
                new GuzzleRequest('GET', 'https://network-error.hypervel.example')
            );
        });

        $pendingRequest->get('https://network-error.hypervel.example');
    }

    // REMOVED: testNetworkExceptionInPoolIsConsideredConnectionException uses
    // the unsupported promise-based pool. Use coroutine-native parallel().

    public function testAsyncNetworkExceptionIsConvertedAndRecordedOnce(): void
    {
        $exception = new NetworkException('Network error', new GuzzleRequest('GET', 'https://network-error.hypervel.example'));
        $this->factory->fake(['*' => Create::rejectionFor($exception)]);

        $result = $this->factory->async()->get('https://network-error.hypervel.example')->wait();

        $this->assertInstanceOf(ConnectionException::class, $result);
        $this->assertSame($exception, $result->getPrevious());
        $this->factory->assertSentCount(1);
        $this->factory->assertSent(fn (Request $request, ?Response $response): bool => $response === null);
    }

    #[DataProvider('transportResponseModes')]
    public function testIncompleteErrorResponsesRemainConnectionFailures(bool $async): void
    {
        $events = new EventFake(new EventDispatcher);
        $factory = new Factory($events);
        $request = new GuzzleRequest('GET', 'https://example.test/slow');
        $failure = new ResponseTimeoutException('Timed out', $request, new Psr7Response(500, [], 'Partial'));
        $factory->fake(['*' => Create::rejectionFor($failure)]);

        if ($async) {
            $result = $factory->async()->get((string) $request->getUri())->wait();
        } else {
            try {
                $factory->get((string) $request->getUri());
                $this->fail('Expected a connection failure.');
            } catch (ConnectionException $exception) {
                $result = $exception;
            }
        }

        $this->assertInstanceOf(ConnectionException::class, $result);
        $this->assertSame($failure, $result->getPrevious());
        $factory->assertSentCount(1);
        $factory->assertSent(fn (Request $request, ?Response $response): bool => $response === null);
        $events->assertDispatchedTimes(ConnectionFailedEvent::class, 1);
        $events->assertNotDispatched(ResponseReceived::class);
    }

    #[DataProvider('transportResponseModes')]
    public function testTransportResponseIsConvertedAndRecordedOnce(bool $async): void
    {
        $request = new GuzzleRequest('GET', 'https://response-error.hypervel.example');
        $response = new Psr7Response(500, [], 'Server error');
        $exception = new ResponseException('Response failed', $request, $response);
        $this->factory->fake(['*' => Create::rejectionFor($exception)]);

        if ($async) {
            $result = $this->factory->async()->get('https://response-error.hypervel.example')->wait();
        } else {
            try {
                $this->factory->get('https://response-error.hypervel.example');
                $this->fail('RequestException was not thrown.');
            } catch (RequestException $caught) {
                $result = $caught->response;
            }
        }

        $this->assertInstanceOf(Response::class, $result);
        $this->assertSame($response, $result->toPsrResponse());
        $this->factory->assertSentCount(1);
        $this->factory->assertSent(fn (Request $request, ?Response $recorded): bool => $recorded?->toPsrResponse() === $response);
    }

    /**
     * Provide synchronous and asynchronous request modes.
     */
    public static function transportResponseModes(): array
    {
        return [[false], [true]];
    }

    public function testUrlsWithoutTemplateExpressionsAreNotExpanded(): void
    {
        $this->factory->fake();

        $this->factory->withUrlParameters(['page' => 'docs'])->get('https://hypervel.com/docs');

        $this->factory->assertSent(function (Request $request): bool {
            return $request->url() === 'https://hypervel.com/docs';
        });
    }

    public function testUrlsWithBracesAreNotExpandedWithoutUrlParameters(): void
    {
        $this->factory->fake();

        $this->factory->get('https://api.test/posts?where={"status":"open"}');
        $this->factory->get('https://api.test/files/{draft}.txt');
        $this->factory->get('https://example.test/search?q={foo}');

        $this->factory->assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.test/posts?where=%7B%22status%22:%22open%22%7D'
                && $request['where'] === '{"status":"open"}';
        });

        $this->factory->assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.test/files/%7Bdraft%7D.txt';
        });

        $this->factory->assertSent(
            fn (Request $request): bool => $request->url() === 'https://example.test/search?q=%7Bfoo%7D'
        );
    }

    public function testUrlsWithTemplateExpressionsAreStillExpanded(): void
    {
        $this->factory->fake();

        $this->factory->withUrlParameters([
            'endpoint' => 'https://hypervel.com',
            'page' => 'docs',
        ])->get('{+endpoint}/{page}');

        $this->factory->assertSent(function (Request $request): bool {
            return $request->url() === 'https://hypervel.com/docs';
        });
    }

    public function testDecodeUsingResetsCacheAndReDecodesWithNewCallback(): void
    {
        $this->factory->fake([
            '*' => '{"key":"value"}',
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertSame(['key' => 'value'], $response->json());

        $response->decodeUsing(fn (string $body, bool $asObject) => ['custom' => 'decoded']);

        $this->assertSame(['custom' => 'decoded'], $response->json());
    }

    public function testDecodeUsingTakesPrecedenceOverJsonFlags(): void
    {
        Response::$defaultJsonDecodingFlags = JSON_BIGINT_AS_STRING;

        $response = new BodyTrackingResponse(Factory::psr7Response('{"value":9223372036854775808}'));

        $response->decodeUsing(fn (string $body, bool $asObject) => $asObject
            ? (object) ['custom' => 'decoded']
            : ['custom' => 'decoded']);

        $this->assertSame(['custom' => 'decoded'], $response->json(flags: 0));
        $this->assertSame(['custom' => 'decoded'], $response->json(flags: JSON_BIGINT_AS_STRING));
        $this->assertSame(1, $response->bodyCallCount);
        $this->assertEquals((object) ['custom' => 'decoded'], $response->object(flags: 0));
    }

    public function testResponseObjectIsTappable(): void
    {
        $bar = null;
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $this->factory->get('http://foo.com/api')
            ->tap(function (Response $response) use (&$bar) {
                $bar = $response['result']['foo'];
            });

        $this->assertSame('bar', $bar);
    }

    public function testResponseTapKeepsResponseAvailableForChaining(): void
    {
        $response = new Response($this->factory::psr7Response(['foo' => 'bar']));

        $this->assertSame(['foo' => 'bar'], $response->tap(function (Response $response) {
            $this->assertSame(['foo' => 'bar'], $response->json());
        })->json());
    }

    public function testResponseObjectIsMacroable(): void
    {
        Response::macro('movieFields', function () {
            return $this->collect()
                ->mapWithKeys(fn ($field, $key) => [strtolower($key) => $field])
                ->toArray();
        });

        $this->factory->fake([
            '*' => [
                'Title' => 'The Godfather',
                'Year' => 1972,
                'Rated' => 'R',
                'Runtime' => '175 min',
                'Director' => 'Francis Ford Coppola',
            ],
        ]);

        $response = $this->factory->get('http://www.omdbapi.com/?apikey=test_api_key&i=test_imdb_id');

        $this->assertIsArray($response->movieFields());
        $this->assertSame([
            'title' => 'The Godfather',
            'year' => 1972,
            'rated' => 'R',
            'runtime' => '175 min',
            'director' => 'Francis Ford Coppola',
        ], $response->movieFields());
    }

    public function testResponseObjectAsArray(): void
    {
        $this->factory->fake([
            '*' => [['foo' => 'bar'], ['bar' => 'foo']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertSame('[{"foo":"bar"},{"bar":"foo"}]', $response->body());
        $this->assertSame('[{"foo":"bar"},{"bar":"foo"}]', (string) $response);
        $this->assertIsArray($response->object());
        $this->assertSame('bar', $response->object()[0]->foo);
    }

    public function testResponseObjectAsObject(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertIsObject($response->object());
        $this->assertSame('bar', $response->object()->result->foo);
    }

    public function testResponseObjectAcceptsScalarJson(): void
    {
        foreach ([['5', 5], ['"value"', 'value'], ['true', true], ['null', null]] as [$body, $expected]) {
            $response = new Response(Factory::psr7Response($body));

            $this->assertSame($expected, $response->object());
        }
    }

    public function testResponseObjectAcceptsScalarCustomDecoderValues(): void
    {
        $response = new Response(Factory::psr7Response('ignored'));
        $response->decodeUsing(fn () => 'decoded');

        $this->assertSame('decoded', $response->object());
    }

    public function testResponseCanBeReturnedAsResource(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $resource = $response->resource();

        try {
            $this->assertIsResource($resource);
            $this->assertSame('{"result":{"foo":"bar"}}', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testResponseResourcePreservesProducerCancellation(): void
    {
        $failure = new RuntimeException('Read cleanup failed.', previous: new CanceledException);
        $response = new Response(new Psr7Response(body: new PumpStream(static fn () => throw $failure)));
        $resource = $response->resource();
        $caught = null;

        try {
            fread($resource, 1);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            fclose($resource);
            $response->close();
        }

        $this->assertSame($failure, $caught);
    }

    public function testResponseCanBeReturnedAsCollection(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertInstanceOf(Collection::class, $response->collect());
        $this->assertEquals(Collection::make(['result' => ['foo' => 'bar']]), $response->collect());
        $this->assertEquals(Collection::make(['foo' => 'bar']), $response->collect('result'));
        $this->assertEquals(Collection::make(['bar']), $response->collect('result.foo'));
        $this->assertEquals(Collection::make(), $response->collect('missing_key'));
    }

    public function testResponseCanBeReturnedAsFluent(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api');

        $this->assertInstanceOf(Fluent::class, $response->fluent());
        $this->assertEquals(new Fluent(['result' => ['foo' => 'bar']]), $response->fluent());
        $this->assertEquals(new Fluent(['foo' => 'bar']), $response->fluent('result'));
        $this->assertEquals(new Fluent(['bar']), $response->fluent('result.foo'));
        $this->assertEquals(new Fluent([]), $response->fluent('missing_key'));
    }

    public function testResponseDecodeUsingWithDifferentFormats(): void
    {
        $this->factory->fake([
            '*' => 'name:Taylor|framework:Laravel',
        ]);

        $response = $this->factory->get('http://foo.com/api')->decodeUsing(function ($body) {
            $parts = explode('|', $body);
            $result = [];

            foreach ($parts as $part) {
                [$key, $value] = explode(':', $part);
                $result[$key] = $value;
            }

            return $result;
        });

        $this->assertSame('Taylor', $response->json('name'));
        $this->assertSame('Laravel', $response->json('framework'));
        $this->assertIsArray($response->json());
    }

    public function testSendRequestBodyAsJsonByDefault(): void
    {
        $body = '{"test":"phpunit"}';

        $fakeRequest = function (Request $request) use ($body) {
            $this->assertSame($body, $request->body());
            $this->assertSame(['test' => 'phpunit'], $request->data());
            $this->assertContains('application/json', $request->header('Content-Type'));

            return Factory::response(['my' => 'response']);
        };

        $this->factory->fake($fakeRequest);

        $this->factory->withBody($body)->send('get', 'http://foo.com/api');
    }

    public function testRawRequestBodyDoesNotPublishStructuredDataOption(): void
    {
        $hasStructuredDataOptions = [];
        $this->factory->fake();

        $captureOptions = function (callable $handler) use (&$hasStructuredDataOptions): callable {
            return function (RequestInterface $request, array $options) use ($handler, &$hasStructuredDataOptions): PromiseInterface {
                $hasStructuredDataOptions[] = array_key_exists('hypervel_data', $options);

                return $handler($request, $options);
            };
        };

        $this->factory
            ->withMiddleware($captureOptions)
            ->withBody('{"name":"Taylor"}')
            ->post('https://example.test/raw');
        $this->factory
            ->withMiddleware($captureOptions)
            ->send('POST', 'https://example.test/raw-option', ['body' => '<name>Taylor</name>']);

        $this->assertSame([false, false], $hasStructuredDataOptions);
    }

    public function testRawRequestBodyMayOmitItsContentType(): void
    {
        $this->factory->fake();

        $this->factory
            ->withBody('raw body', null)
            ->post('https://example.test/raw');

        $this->factory->assertSent(fn (Request $request) => $request->body() === 'raw body'
            && ! $request->hasHeader('Content-Type'));
    }

    public function testSendRequestBodyWithStringable(): void
    {
        $fakeRequest = function (Request $request) {
            self::assertSame('stringable body', $request->body());
            self::assertContains('text/plain', $request->header('Content-Type'));

            return Factory::response(['my' => 'response']);
        };

        $this->factory->fake($fakeRequest);

        $this->factory->withBody(new Stringable('stringable body'), 'text/plain')->send('post', 'http://foo.com/api');
    }

    public function testSendResourceRequestBody(): void
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, 'resource body');
        rewind($resource);

        $fakeRequest = function (Request $request) {
            self::assertSame('resource body', $request->body());
            self::assertContains('text/plain', $request->header('Content-Type'));

            return Factory::response(['my' => 'response']);
        };

        $this->factory->fake($fakeRequest);

        $this->factory->withBody($resource, 'text/plain')->send('post', 'http://foo.com/api');
    }

    public function testInvalidRequestBodyValuesAreRejected(): void
    {
        $this->factory->fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP request body must be a string, resource, Psr\Http\Message\StreamInterface, or null.');

        $this->factory->withBody(new stdClass)->send('post', 'http://foo.com/api');
    }

    public function testSendRequestBodyWithManyAmpersands(): void
    {
        $body = str_repeat('A thousand &. ', 1000);

        $fakeRequest = function (Request $request) use ($body) {
            $this->assertSame($body, $request->body());
            $this->assertContains('text/plain', $request->header('Content-Type'));

            return Factory::response(['my' => 'response']);
        };

        $this->factory->fake($fakeRequest);

        $this->factory->withBody($body, 'text/plain')->send('post', 'http://foo.com/api');
    }

    public function testSendStreamRequestBody(): void
    {
        $string = 'Look at me, i am a stream!!';
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $string);
        rewind($resource);
        $body = Utils::streamFor($resource);

        $fakeRequest = function (Request $request) use ($string) {
            $this->assertSame($string, $request->body());
            $this->assertContains('text/plain', $request->header('Content-Type'));

            return Factory::response(['my' => 'response']);
        };

        $this->factory->fake($fakeRequest);

        $this->factory->withBody($body, 'text/plain')->send('post', 'http://foo.com/api');
    }

    public function testUrlsCanBeStubbedByPath(): void
    {
        $this->factory->fake([
            'foo.com/*' => ['page' => 'foo'],
            'bar.com/*' => ['page' => 'bar'],
            '*' => ['page' => 'fallback'],
        ]);

        $fooResponse = $this->factory->post('http://foo.com/test');
        $barResponse = $this->factory->post('http://bar.com/test');
        $fallbackResponse = $this->factory->post('http://fallback.com/test');

        $this->assertSame('foo', $fooResponse['page']);
        $this->assertSame('bar', $barResponse['page']);
        $this->assertSame('fallback', $fallbackResponse['page']);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/test'
                && $request->hasHeader('Content-Type', 'application/json');
        });
    }

    public function testCanSendJsonData(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json', [
            'name' => 'Taylor',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-Test-Header', 'foo')
                && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                && $request['name'] === 'Taylor';
        });
    }

    public function testCanSendFormData(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'name' => 'Taylor',
            'title' => 'Laravel Developer',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['name'] === 'Taylor';
        });
    }

    public function testCanSendJsonDataWithQueryMethod(): void
    {
        $this->factory->fake();

        $this->factory->query('http://foo.com/search', [
            'filter' => 'active',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/search'
                && $request->method() === 'QUERY'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request['filter'] === 'active';
        });
    }

    public function testCanSendFormDataWithQueryMethod(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->query('http://foo.com/search', [
            'filter' => 'active',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/search'
                && $request->method() === 'QUERY'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['filter'] === 'active';
        });
    }

    public function testQueryParametersNormalizeNonFiniteFloats(): void
    {
        $this->factory->fake();

        $this->factory->get('https://hypervel.org/search', [
            'nan' => NAN,
            'inf' => INF,
            'negative_inf' => -INF,
            'nested' => ['value' => NAN],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://hypervel.org/search?nan=NAN&inf=INF&negative_inf=-INF&nested%5Bvalue%5D=NAN';
        });
    }

    #[DataProvider('bodylessFormRequestProvider')]
    public function testBodylessFormRequestsIgnoreTheMissingFormPayload(
        string $method,
        array $arguments,
        string $expectedUrl,
        array $expectedData,
    ): void {
        $this->factory->fake();

        $this->factory->asForm()->{$method}(...$arguments);

        $this->factory->assertSent(function (Request $request) use ($expectedUrl, $expectedData) {
            return $request->url() === $expectedUrl
                && $request->data() === $expectedData;
        });
    }

    public static function bodylessFormRequestProvider(): array
    {
        return [
            'GET' => ['get', ['http://foo.com/get'], 'http://foo.com/get', []],
            'GET with query' => ['get', ['http://foo.com/get', ['foo' => 'bar']], 'http://foo.com/get?foo=bar', ['foo' => 'bar']],
            'HEAD' => ['head', ['http://foo.com/head'], 'http://foo.com/head', []],
            'DELETE' => ['delete', ['http://foo.com/delete'], 'http://foo.com/delete', []],
        ];
    }

    public function testFormParamsNormalizeNonFiniteFloats(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'nan' => NAN,
            'inf' => INF,
            'negative_inf' => -INF,
            'nested' => ['value' => NAN],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->body() === 'nan=NAN&inf=INF&negative_inf=-INF&nested%5Bvalue%5D=NAN';
        });
    }

    #[DataProvider('methodsReceivingArrayableDataProvider')]
    public function testCanSendArrayableFormData(string $method): void
    {
        $this->factory->fake();

        $this->factory->asForm()->{$method}('http://foo.com/form', new Fluent([
            'name' => 'Taylor',
            'title' => 'Laravel Developer',
        ]));

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['name'] === 'Taylor';
        });
    }

    public function testCanSendNestedArrayableFormData(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'payload' => new class implements Arrayable {
                public function toArray(): array
                {
                    return [
                        'name' => 'Taylor',
                    ];
                }
            },
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->body() === 'payload%5Bname%5D=Taylor';
        });
    }

    public function testCanSendNestedJsonSerializableFormData(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'payload' => new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return ['name' => 'Taylor'];
                }
            },
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->body() === 'payload%5Bname%5D=Taylor'
                && $request['payload']['name'] === 'Taylor';
        });
    }

    public function testCanSendTopLevelJsonSerializableFormData(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['name' => 'Taylor'];
            }
        });

        $this->factory->assertSent(function (Request $request) {
            return $request->body() === 'name=Taylor'
                && $request['name'] === 'Taylor';
        });
    }

    #[DataProvider('invalidJsonSerializableFormDataProvider')]
    public function testFormDataRejectsInvalidJsonSerializableValues(?string $serialized): void
    {
        $this->factory->fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP form data must resolve to an array.');

        $this->factory->asForm()->post('http://foo.com/form', new class($serialized) implements JsonSerializable {
            public function __construct(private ?string $serialized)
            {
            }

            public function jsonSerialize(): mixed
            {
                return $this->serialized;
            }
        });
    }

    public static function invalidJsonSerializableFormDataProvider(): array
    {
        return [
            'scalar' => ['name=Taylor'],
            'null' => [null],
        ];
    }

    #[DataProvider('methodsReceivingArrayableDataProvider')]
    public function testCanSendJsonSerializableData(string $method): void
    {
        $this->factory->fake();

        $this->factory->asJson()->{$method}(
            'http://foo.com/form',
            new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return [
                        'name' => 'Taylor',
                        'title' => 'Laravel Developer',
                    ];
                }
            }
        );

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request['name'] === 'Taylor';
        });
    }

    #[DataProvider('methodsReceivingArrayableDataProvider')]
    public function testPrefersJsonSerializableOverArrayableData(string $method): void
    {
        $this->factory->fake();

        $this->factory->asJson()->{$method}(
            'http://foo.com/form',
            new class implements JsonSerializable,
                Arrayable {
                public function jsonSerialize(): mixed
                {
                    return [
                        'attributes' => (object) [],
                    ];
                }

                public function toArray(): array
                {
                    return [
                        'attributes' => [],
                    ];
                }
            }
        );

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->body() === '{"attributes":{}}';
        });
    }

    public static function methodsReceivingArrayableDataProvider(): array
    {
        return [
            'query' => ['query'],
            'patch' => ['patch'],
            'put' => ['put'],
            'post' => ['post'],
            'delete' => ['delete'],
        ];
    }

    public function testStructuredJsonValuesMatchTheTransmittedBody(): void
    {
        $this->factory->fake();

        $this->factory->post('http://foo.com/json', [
            'serialized' => new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return 'json-value';
                }
            },
            'arrayable' => new Fluent(['name' => 'Taylor']),
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->body() === '{"serialized":"json-value","arrayable":{"name":"Taylor"}}'
                && $request['serialized'] === 'json-value'
                && $request['arrayable'] === ['name' => 'Taylor'];
        });
    }

    public function testStructuredDataNormalizationLeavesReferencedCallerDataUnchanged(): void
    {
        $this->factory->fake();

        $name = new Stringable('Alice');
        $email = 'alice@example.com';
        $data = ['user' => ['name' => &$name, 'email' => &$email]];

        $this->factory->post('http://foo.com/json', $data);

        $this->assertInstanceOf(Stringable::class, $name);

        // Changing the caller's variables afterwards must not reach the captured request data.
        $name = 'Changed';
        $email = 'changed@example.com';

        $this->factory->assertSent(function (Request $request): bool {
            return $request->body() === '{"user":{"name":"Alice","email":"alice@example.com"}}'
                && $request['user'] === ['name' => 'Alice', 'email' => 'alice@example.com'];
        });
    }

    public function testRequestDataIncludesThePayloadFromWithOptions(): void
    {
        $requests = [];

        $this->factory->fake(function (Request $request) use (&$requests): PromiseInterface {
            $requests[] = $request;

            return Factory::response();
        });

        $this->factory->asMultipart()
            ->withOptions(['multipart' => [['name' => 'file', 'filename' => 'file.txt', 'contents' => 'attachment-contents']]])
            ->post('http://foo.com/upload');

        $this->factory->withOptions(['json' => ['a' => 1]])->post('http://foo.com/json', ['b' => 2]);

        $this->assertTrue($requests[0]->hasFile('file', 'attachment-contents', 'file.txt'));
        $this->assertSame(['a' => 1, 'b' => 2], $requests[1]->data());
        $this->assertSame('{"a":1,"b":2}', $requests[1]->body());
    }

    public function testRequestDataDescribesRawBodyOptionsRatherThanTheQuery(): void
    {
        $requests = [];

        $this->factory->fake(function (Request $request) use (&$requests): PromiseInterface {
            $requests[] = $request;

            return Factory::response();
        });

        $this->factory->withOptions(['query' => ['page' => 1]])
            ->send('POST', 'http://foo.com/form', ['form_params' => ['name' => 'Taylor', 'active' => true]]);

        $this->factory->withOptions(['query' => ['page' => 1]])
            ->send('POST', 'http://foo.com/upload', ['multipart' => [['name' => 'file', 'contents' => 'file-contents', 'filename' => 'file.txt']]]);

        $this->factory->withOptions(['json' => []])->get('http://foo.com/get?page=1');

        $this->assertSame(['name' => 'Taylor', 'active' => true], $requests[0]->data());
        $this->assertTrue($requests[1]->hasFile('file', 'file-contents', 'file.txt'));
        $this->assertSame([], $requests[2]->data());
    }

    public function testCanSendJsonDataWithStringable(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json', [
            'name' => new Stringable('Taylor'),
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-Test-Header', 'foo')
                && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                && $request['name'] === 'Taylor';
        });
    }

    public function testHeaderValuesAreSerialized(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Int' => 123,
            'X-Float' => 1.5,
            'X-Null' => null,
            'X-True' => true,
            'X-False' => false,
            'X-Nan' => NAN,
            'X-Inf' => INF,
            'X-Negative-Inf' => -INF,
            'X-Hypervel-Stringable' => new Stringable('hypervel stringable'),
            'X-Multiple' => ['first', 123, true, false, null, NAN, INF, -INF],
            'X-Empty' => [],
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('X-Int', '123')
                && $request->hasHeader('X-Float', '1.5')
                && $request->hasHeader('X-Null', '')
                && $request->hasHeader('X-True', '1')
                && $request->hasHeader('X-False', '')
                && $request->hasHeader('X-Nan', 'NAN')
                && $request->hasHeader('X-Inf', 'INF')
                && $request->hasHeader('X-Negative-Inf', '-INF')
                && $request->hasHeader('X-Hypervel-Stringable', 'hypervel stringable')
                && $request->hasHeader('X-Multiple', ['first', '123', '1', '', '', 'NAN', 'INF', '-INF'])
                && $request->hasHeader('X-Empty', '');
        });
    }

    public function testHeaderNormalizationLeavesReferencedCallerValuesUnchanged(): void
    {
        $this->factory->fake();

        $header = new Stringable('single');
        $item = new Stringable('item');

        $this->factory->withHeaders([
            'X-Single' => &$header,
            'X-Multiple' => ['first', &$item],
        ])->get('http://foo.com/get');

        $this->assertInstanceOf(Stringable::class, $header);
        $this->assertInstanceOf(Stringable::class, $item);

        $this->factory->assertSent(function (Request $request): bool {
            return $request->hasHeader('X-Single', 'single')
                && $request->hasHeader('X-Multiple', ['first', 'item']);
        });
    }

    #[DataProvider('invalidHeaderValuesProvider')]
    public function testInvalidHeaderValuesAreRejected(mixed $value): void
    {
        $this->factory->fake();

        $this->expectExceptionObject(new InvalidArgumentException('HTTP header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'));

        $this->factory->withHeaders(['X-Test' => $value])->post('http://foo.com/json');
    }

    public static function invalidHeaderValuesProvider(): array
    {
        return [
            'object' => [new stdClass],
            'resource' => [fopen('php://temp', 'r')],
            'array with object' => [['valid', new stdClass]],
            'array with resource' => [['valid', fopen('php://temp', 'r')]],
            'array with nested array' => [['valid', ['nested']]],
        ];
    }

    public function testInvalidHeaderNamesAreRejected(): void
    {
        $this->factory->fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP header names must be strings.');

        $this->factory->withHeaders(['Content-Type', 'application/json'])->post('http://foo.com/json');
    }

    public function testRequestHeadersAreCheckedCaseInsensitively(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'foo' => 'Bar',
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('Foo')
                && $request->hasHeader('Foo', 'Bar')
                && $request->header('Foo') === ['Bar'];
        });
    }

    public function testRequestHeaderNamesContainingDotsAreReadLiterally(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X.App.Version' => '13',
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('x.app.version')
                && $request->hasHeader('x.app.version', '13')
                && $request->header('x.app.version') === ['13'];
        });
    }

    public function testContentTypeHeadersAreCheckedCaseInsensitively(): void
    {
        $this->factory->fake();

        $this->factory->send('POST', 'http://foo.com/json', [
            'headers' => ['content-type' => 'application/json'],
            'body' => '{"name":"Taylor"}',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('Content-Type')
                && $request->header('Content-Type') === ['application/json']
                && $request->isJson();
        });
    }

    public function testRequestMediaTypesIgnoreCaseAndParameters(): void
    {
        $json = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'Application/Problem+JSON; Charset=UTF-8'],
            '{"name":"Taylor"}',
        ));
        $form = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'Application/X-WWW-Form-Urlencoded; Charset=UTF-8'],
            'name=Taylor',
        ));

        $this->assertTrue($json->isJson());
        $this->assertSame(['name' => 'Taylor'], $json->data());
        $this->assertTrue($form->isForm());
        $this->assertSame(['name' => 'Taylor'], $form->data());
    }

    public function testRequestDataRejectsScalarJsonWithADescriptiveException(): void
    {
        $request = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'application/json'],
            '1',
        ));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The request JSON body must decode to an array.');

        $request->data();
    }

    public function testRequestDataPreservesMalformedJsonDiagnostics(): void
    {
        $request = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'application/json'],
            '{invalid',
        ));

        $this->expectException(JsonException::class);

        $request->data();
    }

    public function testRequestDataReadsTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 1; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $request = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'application/json'],
            Json::encode(['nested' => $value]),
        ));

        $this->assertSame(['nested' => $value], $request->data());
    }

    public function testRequestDataRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $request = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'application/json'],
            json_encode(['nested' => $value], JSON_THROW_ON_ERROR, Json::MAXIMUM_NESTING_DEPTH + 1),
        ));

        $this->expectException(JsonException::class);

        $request->data();
    }

    #[DataProvider('emptyJsonReadMethodProvider')]
    public function testJsonReadRequestsWithoutABodyHaveEmptyData(string $method): void
    {
        $observedData = null;
        $this->factory->fake(function (Request $request) use (&$observedData) {
            $observedData = $request->data();

            return Factory::response();
        });

        $this->factory->asJson()->{$method}('https://example.test');

        $this->assertSame([], $observedData);
    }

    public static function emptyJsonReadMethodProvider(): array
    {
        return [
            'GET' => ['get'],
            'HEAD' => ['head'],
        ];
    }

    public function testEmptyRequestDataIsDecodedOnlyOnce(): void
    {
        $body = Double::for(StreamInterface::class)->strict();
        $body->expects('__toString')->returns('[]');
        $request = new Request(new GuzzleRequest(
            'POST',
            'https://example.test',
            ['Content-Type' => 'application/json'],
            $body,
        ));

        $this->assertSame([], $request->data());
        $this->assertSame([], $request->data());
    }

    public function testRequestMutationPreservesSubtypeAndNumericQueryKeys(): void
    {
        $request = new class(new GuzzleRequest('GET', 'https://example.test?0=zero&2=two&cursor=next')) extends Request {
        };

        $this->assertSame($request, $request->withData([]));
        $this->assertSame($request, $request->withQuery([5 => 'five']));
        $this->assertSame('0=zero&2=two&cursor=next&5=five', $request->toPsrRequest()->getUri()->getQuery());
        $this->assertSame($request, $request->withoutQuery('cursor'));
        $this->assertSame('0=zero&2=two&5=five', $request->toPsrRequest()->getUri()->getQuery());
        $this->assertSame($request, $request->withoutQuery([2]));
        $this->assertSame('0=zero&5=five', $request->toPsrRequest()->getUri()->getQuery());
    }

    public function testHeaderValuesProvidedThroughOptionsAreSerialized(): void
    {
        $this->factory->fake();

        $this->factory->withOptions([
            'headers' => ['X-Test' => 123, 'X-Null' => null, 'X-Nan' => NAN],
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('X-Test', '123')
                && $request->hasHeader('X-Null', '')
                && $request->hasHeader('X-Nan', 'NAN');
        });
    }

    public function testCanSendFormDataWithStringable(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'name' => new Stringable('Taylor'),
            'title' => 'Laravel Developer',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['name'] === 'Taylor';
        });
    }

    public function testCanSendFormDataWithStringableInArrays(): void
    {
        $this->factory->fake();

        $this->factory->asForm()->post('http://foo.com/form', [
            'posts' => [['title' => new Stringable('Taylor')]],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['posts'][0]['title'] === 'Taylor';
        });
    }

    public function testRecordedCallsAreEmptiedWhenFakeIsCalled(): void
    {
        $this->factory->fake([
            'http://foo.com/*' => ['page' => 'foo'],
        ]);

        $this->factory->get('http://foo.com/test');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/test';
        });

        $this->factory->fake();

        $this->factory->assertNothingSent();
    }

    public function testSpecificRequestIsNotBeingSent(): void
    {
        $this->factory->fake();

        $this->factory->post('http://foo.com/form', [
            'name' => 'Taylor',
        ]);

        $this->factory->assertNotSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request['name'] === 'Peter';
        });
    }

    public function testNoRequestIsNotBeingSent(): void
    {
        $this->factory->fake();

        $this->factory->assertNothingSent();
    }

    public function testRequestCount(): void
    {
        $this->factory->fake();
        $this->factory->assertSentCount(0);

        $this->factory->post('http://foo.com/form', [
            'name' => 'Taylor',
        ]);

        $this->factory->assertSentCount(1);

        $this->factory->post('http://foo.com/form', [
            'name' => 'Jim',
        ]);

        $this->factory->assertSentCount(2);
    }

    public function testRealRequestsCanBeRecordedExplicitly(): void
    {
        $this->factory
            ->record()
            ->setHandler(fn () => Factory::response('Recorded'))
            ->post('https://example.com', ['name' => 'Taylor']);

        $this->factory->assertSentCount(1);
        $this->factory->assertSent(function (Request $request, ?Response $response) {
            return $request->url() === 'https://example.com'
                && $request['name'] === 'Taylor'
                && $response?->body() === 'Recorded';
        });
    }

    public function testCanSendMultipartData(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            [
                'name' => 'foo',
                'contents' => 'data',
                'headers' => ['X-Test-Header' => 'foo'],
            ],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo';
        });
    }

    public function testFilesCanBeAttached(): void
    {
        $this->factory->fake();

        $this->factory->attach('foo', 'data', 'file.txt', ['X-Test-Header' => 'foo'])
            ->post('http://foo.com/file');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/file'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request->hasFile('foo', 'data', 'file.txt');
        });
    }

    /**
     * @param Closure(Factory): PendingRequest $pendingRequest
     */
    #[DataProvider('contentTypesWithoutABoundary')]
    public function testAttachedFilesReplaceAContentTypeWithoutABoundary(Closure $pendingRequest): void
    {
        $sent = null;

        $this->factory->fake(function (Request $request) use (&$sent): PromiseInterface {
            $sent = $request;

            return Factory::response();
        });

        $pendingRequest($this->factory)->attach('file', 'data', 'file.txt')->post('http://foo.com/file');

        $contentType = $sent->header('Content-Type');

        $this->assertCount(1, $contentType);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $contentType[0]);
        $this->assertStringStartsWith(
            '--' . substr($contentType[0], strlen('multipart/form-data; boundary=')) . "\r\n",
            $sent->body(),
        );
    }

    /**
     * Get the ways a request can carry a content type without a boundary.
     *
     * @return iterable<string, array{Closure(Factory): PendingRequest}>
     */
    public static function contentTypesWithoutABoundary(): iterable
    {
        yield 'asJson' => [fn (Factory $factory): PendingRequest => $factory->asJson()];
        yield 'string header' => [fn (Factory $factory): PendingRequest => $factory->withHeaders(['Content-Type' => 'application/json'])];
        yield 'lowercase list header' => [fn (Factory $factory): PendingRequest => $factory->withHeaders(['content-type' => ['application/json']])];
        yield 'stringable header' => [fn (Factory $factory): PendingRequest => $factory->withHeaders(['Content-Type' => new Stringable('application/json')])];
        yield 'connection default' => [fn (Factory $factory): PendingRequest => $factory
            ->registerConnection('api', ['headers' => ['Content-Type' => 'application/json']])
            ->connection('api')];
    }

    #[DataProvider('contentTypesWithABoundary')]
    public function testAttachedFilesKeepAContentTypeWithABoundary(mixed $contentType): void
    {
        $this->factory->fake();

        $this->factory->withHeaders(['Content-Type' => $contentType])
            ->attach('file', 'data', 'file.txt')
            ->post('http://foo.com/file');

        $this->factory->assertSent(
            fn (Request $request): bool => $request->header('Content-Type') === ['multipart/related; boundary=custom'],
        );
    }

    /**
     * Get the supported representations of a content type that declares a boundary.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function contentTypesWithABoundary(): iterable
    {
        yield 'string' => ['multipart/related; boundary=custom'];
        yield 'list' => [['multipart/related; boundary=custom']];
        yield 'stringable' => [new Stringable('multipart/related; boundary=custom')];
    }

    public function testAttachPreservesEmptyContents(): void
    {
        $this->factory->fake();

        $this->factory->attach('file')->post('http://foo.com/file');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/file'
                && $request->isMultipart()
                && $request[0]['name'] === 'file'
                && array_key_exists('contents', $request[0])
                && $request[0]['contents'] === '';
        });
    }

    public function testAttachPreservesFalseyStringContentsAndName(): void
    {
        $this->factory->fake();

        $this->factory->attach('0', '0')->post('http://foo.com/file');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/file'
                && $request->isMultipart()
                && $request[0]['name'] === '0'
                && $request[0]['contents'] === '0';
        });
    }

    public function testHasFileComparesZeroValuesAndMissingFilenamesExactly(): void
    {
        $request = (new Request(new GuzzleRequest('POST', 'http://foo.com/file', [
            'Content-Type' => 'multipart/form-data',
        ])))->withData([
            ['name' => 'file', 'contents' => 'different', 'filename' => 'different.txt'],
        ]);

        $this->assertFalse($request->hasFile('file', '0'));
        $this->assertFalse($request->hasFile('file', null, '0'));

        $request->withData([
            ['name' => 'file', 'contents' => '0', 'filename' => '0'],
            ['name' => 'without-filename', 'contents' => '0'],
        ]);

        $this->assertTrue($request->hasFile('file', '0', '0'));
        $this->assertTrue($request->hasFile('without-filename', '0'));
        $this->assertFalse($request->hasFile('without-filename', '0', '0'));
    }

    public function testHasFileInspectsAttachedStreamsWithoutConsumingTheRequestBody(): void
    {
        $inspections = [];
        $body = null;

        $this->factory->fake(function (Request $request) use (&$inspections, &$body): PromiseInterface {
            $inspections = [
                $request->hasFile('seekable'),
                $request->hasFile('unseekable'),
                $request->hasFile('missing', 'seekable-contents'),
                $request->hasFile('unseekable', null, 'other.txt'),
                $request->hasFile('seekable', 'other-contents'),
                $request->hasFile('seekable', 'seekable-contents', 'seekable.txt'),
            ];

            $body = $request->toPsrRequest()->getBody()->getContents();

            return Factory::response();
        });

        $this->factory
            ->attach('seekable', Utils::streamFor('seekable-contents'), 'seekable.txt')
            ->attach('unseekable', new NoSeekStream(Utils::streamFor('unseekable-contents')), 'unseekable.txt')
            ->post('http://foo.com/file');

        $this->assertSame([true, true, false, false, false, true], $inspections);
        $this->assertStringContainsString('seekable-contents', $body);
        $this->assertStringContainsString('unseekable-contents', $body);
    }

    public function testAttachHeaderValuesAreSerialized(): void
    {
        $this->factory->fake();

        $this->factory->attach('file', 'data', 'file.txt', [
            'X-Part' => 123,
            'X-Null' => null,
            'X-Nan' => NAN,
        ])->post('http://foo.com/file');

        $this->factory->assertSent(function (Request $request) {
            return $request[0]['headers']['X-Part'] === '123'
                && $request[0]['headers']['X-Null'] === ''
                && $request[0]['headers']['X-Nan'] === 'NAN';
        });
    }

    public function testMultipartHeaderValuesAreSerialized(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            [
                'name' => 'file',
                'contents' => 'data',
                'headers' => [
                    'X-Part' => 123,
                    'X-Null' => null,
                    'X-Nan' => NAN,
                    'X-Inf' => INF,
                    'X-Negative-Inf' => -INF,
                    'X-Empty' => [],
                    'X-Hypervel-Stringable' => new Stringable('hypervel stringable'),
                ],
            ],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request[0]['headers']['X-Part'] === '123'
                && $request[0]['headers']['X-Null'] === ''
                && $request[0]['headers']['X-Nan'] === 'NAN'
                && $request[0]['headers']['X-Inf'] === 'INF'
                && $request[0]['headers']['X-Negative-Inf'] === '-INF'
                && $request[0]['headers']['X-Empty'] === ''
                && $request[0]['headers']['X-Hypervel-Stringable'] === 'hypervel stringable';
        });
    }

    public function testMultipartNormalizationLeavesReferencedCallerValuesUnchanged(): void
    {
        $this->factory->fake();

        $contents = new Stringable('original');
        $header = new Stringable('header');

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            ['name' => 'text', 'contents' => &$contents, 'headers' => ['X-Part' => &$header]],
        ]);

        $this->assertInstanceOf(Stringable::class, $contents);
        $this->assertInstanceOf(Stringable::class, $header);

        // Changing the caller's variables afterwards must not reach the captured request data.
        $contents = 'changed';
        $header = 'changed';

        $this->factory->assertSent(function (Request $request): bool {
            return $request[0]['contents'] === 'original'
                && $request[0]['headers']['X-Part'] === 'header';
        });
    }

    #[DataProvider('invalidMultipartHeaderValuesProvider')]
    public function testInvalidMultipartHeaderValuesAreRejected(mixed $value): void
    {
        $this->factory->fake();

        $this->expectExceptionObject(new InvalidArgumentException('Multipart header values must be scalar, null, or Hypervel Stringable.'));

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            [
                'name' => 'file',
                'contents' => 'data',
                'headers' => ['X-Part' => $value],
            ],
        ]);
    }

    public static function invalidMultipartHeaderValuesProvider(): array
    {
        return [
            'array' => [['nested']],
            'object' => [new stdClass],
            'resource' => [fopen('php://temp', 'r')],
        ];
    }

    public function testCanSendMultipartDataWithSimplifiedParameters(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            'foo' => 'bar',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request[0]['contents'] === 'bar';
        });
    }

    #[DataProvider('structuredMultipartDataProvider')]
    public function testCanSendStructuredMultipartData(Arrayable|JsonSerializable $data): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', $data);

        $this->factory->assertSent(function (Request $request) {
            return str_contains($request->body(), 'name="name"')
                && $request[0]['name'] === 'name'
                && $request[0]['contents'] === 'Taylor';
        });
    }

    public static function structuredMultipartDataProvider(): array
    {
        return [
            'Arrayable' => [new Fluent(['name' => 'Taylor'])],
            'JsonSerializable' => [new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return ['name' => 'Taylor'];
                }
            }],
        ];
    }

    public function testMultipartDataRejectsAJsonSerializableScalar(): void
    {
        $this->factory->fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP multipart data must resolve to an array.');

        $this->factory->asMultipart()->post('http://foo.com/multipart', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return 'name=Taylor';
            }
        });
    }

    public function testCanSendNestedJsonSerializableMultipartData(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            'meta' => new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return ['name' => 'Taylor'];
                }
            },
            [
                'name' => 'fields',
                'contents' => new class implements JsonSerializable {
                    public function jsonSerialize(): mixed
                    {
                        return ['role' => 'admin'];
                    }
                },
            ],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return str_contains($request->body(), 'name="meta[name]"')
                && str_contains($request->body(), 'name="fields[role]"')
                && $request[0]['contents'] === ['name' => 'Taylor']
                && $request[1]['contents'] === ['role' => 'admin'];
        });
    }

    public function testCanSendMultipartDataWithBothSimplifiedAndExtendedParameters(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            'foo' => 'bar',
            [
                'name' => 'foobar',
                'contents' => 'data',
                'headers' => ['X-Test-Header' => 'foo'],
            ],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request[0]['contents'] === 'bar'
                && $request[1]['name'] === 'foobar'
                && $request[1]['contents'] === 'data'
                && $request[1]['headers']['X-Test-Header'] === 'foo';
        });
    }

    public function testCanSendMultipartDataWithArrayValues(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            'name' => 'Steve',
            'roles' => ['Network Administrator', 'Janitor'],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'name'
                && $request[0]['contents'] === 'Steve'
                && $request[1]['name'] === 'roles'
                && $request[1]['contents'] === ['Network Administrator', 'Janitor'];
        });
    }

    public function testCanSendMultipartDataWithFileAndArrayValues(): void
    {
        $this->factory->fake();

        $this->factory
            ->attach('attachment', 'photo_content', 'photo.jpg', ['Content-Type' => 'image/jpeg'])
            ->post('http://foo.com/multipart', [
                'name' => 'Steve',
                'roles' => ['Network Administrator', 'Janitor'],
            ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'name'
                && $request[0]['contents'] === 'Steve'
                && $request[1]['name'] === 'roles'
                && $request[1]['contents'] === ['Network Administrator', 'Janitor']
                && $request[2]['name'] === 'attachment'
                && $request[2]['contents'] === 'photo_content'
                && $request[2]['filename'] === 'photo.jpg';
        });
    }

    public function testMultipartContentsNormalizeNonFiniteFloats(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->post('http://foo.com/multipart', [
            'nan' => NAN,
            'inf' => INF,
            'negative_inf' => -INF,
            'nested' => ['value' => NAN],
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && $request->isMultipart()
                && $request[0]['contents'] === 'NAN'
                && $request[1]['contents'] === 'INF'
                && $request[2]['contents'] === '-INF'
                && $request[3]['contents'] === ['value' => 'NAN'];
        });
    }

    public function testItCanSendToken(): void
    {
        $this->factory->fake();

        $this->factory->withToken('token')->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Authorization', 'Bearer token');
        });
    }

    public function testItCanSendUserAgent(): void
    {
        $this->factory->fake();

        $this->factory->withUserAgent('Laravel')->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('User-Agent', 'Laravel');
        });
    }

    #[DataProvider('booleanUserAgentProvider')]
    public function testItCanSendBooleanUserAgents(bool $userAgent, string $expected): void
    {
        $this->factory->fake();

        $this->factory->withUserAgent($userAgent)->post('http://foo.com/json');

        $this->factory->assertSent(fn (Request $request) => $request->hasHeader('User-Agent', $expected));
    }

    public static function booleanUserAgentProvider(): array
    {
        return [
            'false' => [false, ''],
            'true' => [true, '1'],
        ];
    }

    public function testItOnlySendsOneUserAgentHeader(): void
    {
        $this->factory->fake();

        $this->factory->withUserAgent('Laravel')
            ->withUserAgent('FooBar')
            ->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            $userAgent = $request->header('User-Agent');

            return $request->url() === 'http://foo.com/json'
                && count($userAgent) === 1
                && $userAgent[0] === 'FooBar';
        });
    }

    public function testSequenceBuilder(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push('Ok', 201)
                ->push(['fact' => 'Cats are great!'])
                ->pushFile(__DIR__ . '/Fixtures/test.txt')
                ->pushStatus(403),
        ]);

        $response = $this->factory->get('https://example.com');
        $this->assertSame('Ok', $response->body());
        $this->assertSame(201, $response->status());

        $response = $this->factory->get('https://example.com');
        $this->assertSame(['fact' => 'Cats are great!'], $response->json());
        $this->assertSame('application/json', $response->header('Content-Type'));
        $this->assertSame(200, $response->status());

        $response = $this->factory->get('https://example.com');
        $this->assertSame(
            "This is a story about something that happened long ago when your grandfather was a child.\n",
            str_replace("\r\n", "\n", $response->body())
        );
        $this->assertSame(200, $response->status());

        $response = $this->factory->get('https://example.com');
        $this->assertSame('', $response->body());
        $this->assertSame(403, $response->status());

        $this->expectException(OutOfBoundsException::class);

        // The sequence is empty, it should throw an exception.
        $this->factory->get('https://example.com');
    }

    public function testSequenceBuilderSupportsStreamBodies(): void
    {
        $stream = Utils::streamFor('PSR-7 stream body');
        $resource = fopen('php://temp', 'w+');

        try {
            fwrite($resource, 'resource body');
            rewind($resource);

            $this->factory->fakeSequence()
                ->push($stream)
                ->push($resource);

            $this->assertSame('PSR-7 stream body', $this->factory->get('https://example.com')->body());
            $this->assertSame('resource body', $this->factory->get('https://example.com')->body());
        } finally {
            $stream->close();

            if (is_resource($resource)) {
                fclose($resource);
            }
        }
    }

    public function testSequenceBuilderCanKeepGoingWhenEmpty(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->dontFailWhenEmpty()
                ->push('Ok'),
        ]);

        $response = $this->factory->get('https://laravel.com');
        $this->assertSame('Ok', $response->body());

        // The sequence is empty, but it should not fail.
        $this->factory->get('https://laravel.com');
    }

    public function testSequenceBuilderCanReturnAPromiseWhenEmpty(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->whenEmpty($this->factory::response('Fallback', 202)),
        ]);

        $response = $this->factory->get('https://example.com');

        $this->assertSame('Fallback', $response->body());
        $this->assertSame(202, $response->status());
    }

    public function testSequenceBuilderCanResolveAClosureWhenEmpty(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->whenEmpty(fn () => $this->factory::response('Fallback', 203)),
        ]);

        $response = $this->factory->get('https://example.com');

        $this->assertSame('Fallback', $response->body());
        $this->assertSame(203, $response->status());
    }

    public function testAssertSequencesAreEmpty(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push('1')
                ->push('2'),
        ]);

        $this->factory->get('https://example.com');
        $this->factory->get('https://example.com');

        $this->factory->assertSequencesAreEmpty();
    }

    public function testFakeSequence(): void
    {
        $this->factory->fakeSequence()
            ->pushStatus(201)
            ->pushStatus(301);

        $this->assertSame(201, $this->factory->get('https://example.com')->status());
        $this->assertSame(301, $this->factory->get('https://example.com')->status());
    }

    public function testUnpopulatedResponseHasNoCookies(): void
    {
        $response = new Response(Factory::psr7Response());

        $this->assertNull($response->cookies());
    }

    public function testRecordedResponseHasNoCookies(): void
    {
        $this->factory->fake();

        $this->factory->get('https://example.com');

        [, $response] = $this->factory->recorded()->first();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNull($response->cookies());
    }

    public function testWithCookies(): void
    {
        $this->factory->fakeSequence()->pushStatus(200);

        $response = $this->factory->withCookies(
            ['foo' => 'bar'],
            'https://laravel.com'
        )->get('https://laravel.com');

        $this->assertCount(1, $response->cookies()->toArray());

        $responseCookie = $response->cookies()->toArray()[0];

        $this->assertSame('foo', $responseCookie['Name']);
        $this->assertSame('bar', $responseCookie['Value']);
        $this->assertSame('https://laravel.com', $responseCookie['Domain']);
    }

    public function testWithCookiePreservesAttributesAndSnapshotsTheInput(): void
    {
        $this->factory->fake();
        $cookie = new SetCookie([
            'Name' => 'session', 'Value' => 'first', 'Domain' => 'api.example.com',
            'Path' => '/api', 'Secure' => true, 'HttpOnly' => true, 'HostOnly' => true,
        ]);
        $expected = $cookie->toArray();
        $request = $this->factory->withCookie($cookie);
        $cookie->setValue('second');

        $response = $request->get('https://api.example.com/api/users');

        $this->assertSame([$expected], $response->cookies()->toArray());
    }

    #[DataProvider('invalidCookies')]
    public function testWithCookieRejectsInvalidCookies(array $cookie, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->factory->withCookie(new SetCookie($cookie));
    }

    /**
     * Provide cookies that cannot be sent with a request.
     */
    public static function invalidCookies(): array
    {
        return [
            'null domain' => [
                ['Name' => 'session', 'Value' => 'secret'],
                'An outgoing cookie must have a domain.',
            ],
            'empty domain' => [
                ['Name' => 'session', 'Value' => 'secret', 'Domain' => ''],
                'Invalid cookie: The cookie domain must not be empty',
            ],
            'null value' => [
                ['Name' => 'session', 'Domain' => 'api.example.com'],
                'Invalid cookie: The cookie value must not be empty',
            ],
        ];
    }

    public function testWithQueryParameters(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters(
            ['foo' => 'bar']
        )->get('https://laravel.com');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo=bar';
        });
    }

    public function testWithArrayQueryParameters(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters(
            ['foo' => ['bar', 'baz']],
        )->get('https://laravel.com');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo%5B0%5D=bar&foo%5B1%5D=baz';
        });
    }

    public function testWithQueryParametersAllowsAddingMoreOnRequest(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters(
            ['foo' => 'bar']
        )->get('https://laravel.com', [
            'baz' => 'qux',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo=bar&baz=qux';
        });
    }

    public function testWithQueryParametersAllowsOverridingParameterOnRequest(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters([
            'foo' => 'bar',
            'baz' => 'baz',
        ])->get('https://laravel.com', [
            // Override the previously set value
            'baz' => 'qux',
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo=bar&baz=qux';
        });
    }

    public function testWithStringableQueryParameters(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters(
            ['foo' => new Stringable('bar')]
        )->get('https://laravel.com');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo=bar';
        });
    }

    public function testWithArrayStringableQueryParameters(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters(
            ['foo' => ['bar', new Stringable('baz')]],
        )->get('https://laravel.com');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?foo%5B0%5D=bar&foo%5B1%5D=baz';
        });
    }

    public function testWithQueryParametersNormalizesNestedJsonSerializableValues(): void
    {
        $this->factory->fake();

        $this->factory->withQueryParameters([
            'filter' => new class implements JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    return 'active';
                }
            },
        ])->get('https://laravel.com');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com?filter=active'
                && $request->query() === ['filter' => 'active'];
        });
    }

    public function testGetWithArrayQueryParam(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', ['foo' => 'bar']);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testGetWithArrayableQueryParam(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', new Fluent(['foo' => 'bar']));

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testGetWithNestedArrayableQueryParam(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', [
            'payload' => new class implements Arrayable {
                public function toArray(): array
                {
                    return [
                        'name' => 'Taylor',
                    ];
                }
            },
        ]);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?payload%5Bname%5D=Taylor'
                && $request['payload']['name'] === 'Taylor';
        });
    }

    public function testGetRecursivelyNormalizesJsonSerializableQueryData(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return [
                    'payload' => new class implements JsonSerializable {
                        public function jsonSerialize(): mixed
                        {
                            return ['name' => 'Taylor'];
                        }
                    },
                ];
            }
        });

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?payload%5Bname%5D=Taylor'
                && $request['payload']['name'] === 'Taylor';
        });
    }

    public function testHeadRecursivelyNormalizesJsonSerializableQueryData(): void
    {
        $this->factory->fake();

        $this->factory->head('http://foo.com/head', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return [
                    'payload' => new class implements JsonSerializable {
                        public function jsonSerialize(): mixed
                        {
                            return ['name' => 'Taylor'];
                        }
                    },
                ];
            }
        });

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/head?payload%5Bname%5D=Taylor'
                && $request['payload']['name'] === 'Taylor';
        });
    }

    public function testGetAcceptsAStringFromJsonSerializableQueryData(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return 'name=Taylor';
            }
        });

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?name=Taylor'
                && $request['name'] === 'Taylor';
        });
    }

    public function testGetRejectsInvalidJsonSerializableQueryData(): void
    {
        $this->factory->fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('HTTP query data must resolve to an array, string, or null.');

        $this->factory->get('http://foo.com/get', new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return 123;
            }
        });
    }

    public function testGetWithStringQueryParam(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', 'foo=bar');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testMultipartGetWithStringQueryParam(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->get('http://foo.com/get', 'foo=bar');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testRequestUriMethod(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get?foo=bar&page=1');

        $this->factory->assertSent(function (Request $request): bool {
            return $request->uri() instanceof Uri
                && (string) $request->uri() === 'http://foo.com/get?foo=bar&page=1';
        });
    }

    public function testGetWithQuery(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get?foo=bar&page=1');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar&page=1'
                && $request['foo'] === 'bar'
                && $request['page'] === '1';
        });
    }

    public function testMultipartGetWithUrlQuery(): void
    {
        $this->factory->fake();

        $this->factory->asMultipart()->get('http://foo.com/get?foo=bar&page=1');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar&page=1'
                && $request['foo'] === 'bar'
                && $request['page'] === '1';
        });
    }

    public function testHeadWithUrlQuery(): void
    {
        $this->factory->fake();

        $this->factory->head('http://foo.com/head?foo=bar&page=1');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/head?foo=bar&page=1'
                && $request['foo'] === 'bar'
                && $request['page'] === '1';
        });
    }

    public function testGetWithQueryWontEncode(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get?foo;bar;1;5;10&page=1');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo;bar;1;5;10&page=1'
                && ! isset($request['foo'])
                && ! isset($request['bar'])
                && $request['page'] === '1';
        });
    }

    public function testGetWithArrayQueryParamOverwrites(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get?foo=bar&page=1', ['hello' => 'world']);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?hello=world'
                && $request['hello'] === 'world';
        });
    }

    public function testGetWithArrayQueryParamEncodes(): void
    {
        $this->factory->fake();

        $this->factory->get('http://foo.com/get', ['foo;bar; space test' => 'laravel']);

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo%3Bbar%3B%20space%20test=laravel'
                && $request['foo;bar; space test'] === 'laravel';
        });
    }

    public function testWithBaseUrl(): void
    {
        $this->factory->fake();

        $this->factory->baseUrl('http://foo.com/')->get('get');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get';
        });

        $this->factory->fake();

        $this->factory->baseUrl('http://foo.com/')->get('http://bar.com/get');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://bar.com/get';
        });
    }

    public function testCanConfirmManyHeaders(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders([
                    'X-Test-Header' => 'foo',
                    'X-Test-ArrayHeader' => ['bar', 'baz'],
                ]);
        });
    }

    public function testCanConfirmManyHeadersUsingAString(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders('X-Test-Header');
        });
    }

    public function testItMergesMultipleHeaders(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
        ])->withHeaders([
            'X-Test-Header' => 'bar',
        ])->withHeaders([
            'X-Test-Header' => ['baz', 'qux'],
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders(['X-Test-Header' => ['foo', 'bar', 'baz', 'qux']]);
        });
    }

    public function testItCanReplaceHeaders(): void
    {
        $this->factory->fake();

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
        ])->replaceHeaders([
            'X-Test-Header' => 'baz',
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders(['X-Test-Header' => ['baz']]);
        });
    }

    public function testItCanReplaceHeadersWhenNoHeadersYetSet(): void
    {
        $this->factory->fake();

        $this->factory->replaceHeaders([
            'X-Test-Header' => 'baz',
        ])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders(['X-Test-Header' => ['baz']]);
        });
    }

    public function testCanConfirmSingleStringHeader(): void
    {
        $this->factory->fake();

        $this->factory->withHeader('X-Test-Header', 'foo')->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders([
                    'X-Test-Header' => 'foo',
                ]);
        });
    }

    public function testCanConfirmSingleArrayHeader(): void
    {
        $this->factory->fake();

        $this->factory->withHeader('X-Test-ArrayHeader', ['bar', 'baz'])->post('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders([
                    'X-Test-ArrayHeader' => ['bar', 'baz'],
                ]);
        });
    }

    public function testExceptionAccessorOnSuccess(): void
    {
        $resp = new Response(new Psr7Response);

        $this->assertNull($resp->toException());
    }

    public function testExceptionAccessorOnFailure(): void
    {
        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed',
            ],
        ];
        $response = new Psr7Response(403, [], json_encode($error));
        $resp = new Response($response);

        $this->assertInstanceOf(RequestException::class, $resp->toException());
    }

    public function testResponseSubclassesMaySelectTheirRequestException(): void
    {
        $response = new CustomExceptionResponse(new Psr7Response(400));

        $this->assertInstanceOf(CustomRequestException::class, $response->toException());

        foreach (
            [
                fn () => $response->throw(),
                fn () => $response->throwIfStatus(400),
                fn () => $response->throwIfStatus(fn (int $status) => $status === 400),
                fn () => $response->throwUnlessStatus(200),
                fn () => $response->throwUnlessStatus(fn (int $status) => $status === 200),
            ] as $throw
        ) {
            try {
                $throw();
                $this->fail('The custom request exception was not thrown.');
            } catch (CustomRequestException $exception) {
                $this->assertSame($response, $exception->response);
            }
        }
    }

    public function testRequestExceptionSummary(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessageIsOrContains('{"error":{"code":403,"message":"The Request can not be completed"}}');

        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed',
            ],
        ];

        $response = new Psr7Response(403, [], json_encode($error));

        throw tap(new RequestException(new Response($response)), fn ($exception) => $exception->report());
    }

    public function testRequestExceptionTruncatedSummary(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessageIsOrContains(
            '{"error":{"code":403,"message":"The Request can not be completed because quota limit was exceeded. Please, check our sup (truncated...)'
        );

        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed because quota limit was exceeded. Please, check our support team to increase your limit',
            ],
        ];
        $response = new Psr7Response(403, [], json_encode($error));

        throw tap(new RequestException(new Response($response)), fn ($exception) => $exception->report());
    }

    public function testRequestExceptionWithoutTruncatedSummary(): void
    {
        RequestException::dontTruncate();

        $this->expectException(RequestException::class);
        $this->expectExceptionMessageIsOrContains(
            '{"error":{"code":403,"message":"The Request can not be completed because quota limit was exceeded. Please, check our support team to increase your limit'
        );

        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed because quota limit was exceeded. Please, check our support team to increase your limit',
            ],
        ];
        $response = new Psr7Response(403, [], json_encode($error));

        throw tap(new RequestException(new Response($response)), fn ($exception) => $exception->report());
    }

    public function testRequestExceptionWithCustomTruncatedSummary(): void
    {
        RequestException::truncateAt(60);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessageIsOrContains('{"error":{"code":403,"message":"The Request can not be compl (truncated...)');

        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed because quota limit was exceeded. Please, check our support team to increase your limit',
            ],
        ];
        $response = new Psr7Response(403, [], json_encode($error));

        throw tap(new RequestException(new Response($response)), fn ($exception) => $exception->report());
    }

    public function testRequestLevelTruncationLevelOnRequestException(): void
    {
        RequestException::truncateAt(60);

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        try {
            $this->factory->throw()->truncateExceptionsAt(3)->get('http://foo.com/json');
            $this->fail('The request exception was not thrown.');
        } catch (RequestException $exception) {
            // Ensure the exception message is truncated according to the request level truncation setting.
            $this->assertSame("HTTP request returned status code 403:\n[\"e (truncated...)\n", $exception->getMessage());

            $exception->report();

            // Ensure that the truncation level is not changed when reporting the exception.
            $this->assertSame("HTTP request returned status code 403:\n[\"e (truncated...)\n", $exception->getMessage());
        }

        $this->assertSame(60, RequestException::$truncateAt);
    }

    public function testNoTruncationOnRequestLevel(): void
    {
        RequestException::truncateAt(60);

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        try {
            $this->factory->throw()->dontTruncateExceptions()->get('http://foo.com/json');
            $this->fail('The request exception was not thrown.');
        } catch (RequestException $exception) {
            $exception->report();

            $this->assertSame("HTTP request returned status code 403:\nHTTP/1.1 403 Forbidden\r\nContent-Type: application/json\r\n\r\n[\"error\"]\n", $exception->getMessage());
        }

        $this->assertSame(60, RequestException::$truncateAt);
    }

    public function testRequestExceptionDoesNotTruncateButRequestDoes(): void
    {
        RequestException::dontTruncate();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;
        try {
            $this->factory->throw()->truncateExceptionsAt(3)->get('http://foo.com/json');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $exception->report();

        $this->assertSame("HTTP request returned status code 403:\n[\"e (truncated...)\n", $exception->getMessage());

        $this->assertFalse(RequestException::$truncateAt);
    }

    public function testAsyncRequestExceptionsRespectRequestTruncation(): void
    {
        RequestException::dontTruncate();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = $this->factory->async()->throw()->truncateExceptionsAt(4)->get('http://foo.com/json')->wait();

        $exception->report();

        $this->assertInstanceOf(RequestException::class, $exception);
        $this->assertSame("HTTP request returned status code 403:\n[\"er (truncated...)\n", $exception->getMessage());
        $this->assertFalse(RequestException::$truncateAt);
    }

    public function testRequestExceptionFlushStateRestoresDefaultTruncation(): void
    {
        RequestException::dontTruncate();

        $this->assertFalse(RequestException::$truncateAt);

        RequestException::flushState();

        $this->assertSame(RequestException::DEFAULT_TRUNCATE_AT, RequestException::$truncateAt);
    }

    public function testRequestExceptionEmptyBody(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessageMatches('/HTTP request returned status code 403$/');

        $response = new Psr7Response(403);

        throw new RequestException(new Response($response));
    }

    public function testReportingExceptionTwiceDoesNotIncludeSummaryTwice(): void
    {
        RequestException::dontTruncate();

        $error = [
            'error' => [
                'code' => 403,
                'message' => 'The Request can not be completed',
            ],
        ];

        $response = new Psr7Response(403, [], json_encode($error));

        $exception = new RequestException(new Response($response));
        $exception->report();
        $exception->report();

        $this->assertEquals(1, substr_count($exception->getMessage(), '{"error":{"code":403,"message":"The Request can not be completed"}}'));
    }

    #[TestWith([false])]
    #[TestWith([120])]
    public function testStreamingResponseExceptionMessageIsNotSummarizedWhenBodyIsNotSeekable(int|false $truncateAt): void
    {
        RequestException::$truncateAt = $truncateAt;

        $this->factory->fake([
            '*' => Create::promiseFor(
                new Psr7Response(
                    400,
                    ['Content-Type' => 'application/json'],
                    new NoSeekStream(Utils::streamFor(json_encode(['hello' => 'world'])))
                )
            ),
        ]);

        $throwCallbackCalled = false;

        try {
            $this->factory
                ->withOptions(['stream' => true])
                ->throw(function (Response $response, RequestException $exception) use (&$throwCallbackCalled) {
                    $throwCallbackCalled = true;

                    $this->assertNotNull($response->json());
                    $this->assertSame('HTTP request returned status code 400', $exception->getMessage());
                })
                ->get('http://example.com');

            $this->fail('RequestException was not thrown.');
        } catch (RequestException $exception) {
            $this->assertSame('HTTP request returned status code 400', $exception->getMessage());
        }

        $this->assertTrue($throwCallbackCalled);
    }

    public function testOnErrorDoesntCallClosureOnInformational(): void
    {
        $status = 0;
        $client = $this->factory->fake([
            'https://laravel.com' => $this->factory::response('', 101),
        ]);

        $response = $client->get('https://laravel.com')
            ->onError(function ($response) use (&$status) {
                $status = $response->status();
            });

        $this->assertSame(0, $status);
        $this->assertSame(101, $response->status());
    }

    public function testOnErrorDoesntCallClosureOnSuccess(): void
    {
        $status = 0;
        $client = $this->factory->fake([
            'https://laravel.com' => $this->factory::response('', 201),
        ]);

        $response = $client->get('https://laravel.com')
            ->onError(function ($response) use (&$status) {
                $status = $response->status();
            });

        $this->assertSame(0, $status);
        $this->assertSame(201, $response->status());
    }

    public function testOnErrorDoesntCallClosureOnRedirection(): void
    {
        $status = 0;
        $client = $this->factory->fake([
            'https://laravel.com' => $this->factory::response('', 301),
        ]);

        $response = $client->get('https://laravel.com')
            ->onError(function ($response) use (&$status) {
                $status = $response->status();
            });

        $this->assertSame(0, $status);
        $this->assertSame(301, $response->status());
    }

    public function testOnErrorCallsClosureOnClientError(): void
    {
        $status = 0;
        $client = $this->factory->fake([
            'https://laravel.com' => $this->factory::response('', 401),
        ]);

        $response = $client->get('https://laravel.com')
            ->onError(function ($response) use (&$status) {
                $status = $response->status();
            });

        $this->assertSame(401, $status);
        $this->assertSame(401, $response->status());
    }

    public function testOnErrorCallsClosureOnServerError(): void
    {
        $status = 0;
        $client = $this->factory->fake([
            'https://laravel.com' => $this->factory::response('', 501),
        ]);

        $response = $client->get('https://laravel.com')
            ->onError(function ($response) use (&$status) {
                $status = $response->status();
            });

        $this->assertSame(501, $status);
        $this->assertSame(501, $response->status());
    }

    public function testSinkToFile(): void
    {
        $this->factory->fakeSequence()->push('abc123');

        $directory = ParallelTesting::tempDir('HttpClientSink');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $destination = $directory . '/sunk.txt';

        try {
            $this->factory->withOptions(['sink' => $destination])->get('https://example.com');

            $this->assertFileExists($destination);
            $this->assertSame('abc123', file_get_contents($destination));
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testSinkToResource(): void
    {
        $this->factory->fakeSequence()->push('abc123');

        $resource = fopen('php://temp', 'w');

        try {
            $this->factory->sink($resource)->get('https://example.com');

            $this->assertSame(0, ftell($resource));
            $this->assertSame('abc123', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testSinkWhenStubbedByPath(): void
    {
        $this->factory->fake([
            'foo.com/*' => ['page' => 'foo'],
        ]);

        $resource = fopen('php://temp', 'w');

        try {
            $this->factory->sink($resource)->get('http://foo.com/test');

            $this->assertSame(json_encode(['page' => 'foo']), stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testSinkToPsrStreamWhenFaked(): void
    {
        $body = str_repeat('abc123', 6000);
        $this->factory->fakeSequence()->push($body);

        $stream = new PrefixWriteStream(Utils::streamFor(''), 16384);

        $this->factory->sink($stream)->get('https://example.com');

        $this->assertSame(0, $stream->tell());
        $this->assertSame($body, $stream->getContents());
    }

    #[TestWith(['missing_directory'])]
    #[TestWith(['path_write'])]
    #[TestWith(['throwing_stream'])]
    #[TestWith(['short_write'])]
    #[TestWith(['resource'])]
    public function testFakeSinkFailuresMatchTheInstalledTransport(string $case): void
    {
        $directory = ParallelTesting::tempDir('HttpClientSinkParity');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $outcomes = [];

        try {
            run(function () use ($case, $directory, &$outcomes): void {
                foreach ([false, true] as $fake) {
                    $factory = new Factory;
                    $factory->record();
                    $url = 'http://127.0.0.1:1/';

                    if ($fake) {
                        $factory->fake(['*' => Factory::response('abc123')]);
                    } elseif ($case !== 'missing_directory') {
                        $server = LoopbackHttpServer::start([['body' => 'abc123']]);
                        $url = 'http://127.0.0.1:' . $server->port . '/';
                    }

                    $sink = match ($case) {
                        'missing_directory' => $directory . '/missing/body',
                        'path_write' => $directory,
                        'throwing_stream' => new ThrowingWriteStream(Utils::streamFor('')),
                        'short_write' => new PrefixWriteStream(Utils::streamFor(''), 2),
                        'resource' => fopen('php://memory', 'r'),
                    };
                    $failure = null;
                    $headersSeen = false;

                    try {
                        $factory->sink($sink)->timeout(2)->withOptions([
                            'on_headers' => function () use (&$headersSeen): void {
                                $headersSeen = true;
                            },
                        ])->get($url);
                    } catch (Throwable $exception) {
                        $failure = $exception;
                    } finally {
                        if (is_resource($sink)) {
                            fclose($sink);
                        } elseif ($sink instanceof StreamInterface) {
                            $sink->close();
                        }
                    }

                    $pair = $factory->recorded()->first();
                    $outcomes[] = [$failure, $headersSeen, $pair === null ? null : $pair[1]?->status()];
                }
            });
        } finally {
            $filesystem->deleteDirectory($directory);
        }

        foreach ($outcomes as [$failure, $headersSeen]) {
            $this->assertNotNull($failure, 'Both the real and fake sink writes must fail.');
            $this->assertSame($case !== 'missing_directory', $headersSeen);

            if ($case === 'missing_directory' && $failure instanceof ConnectionException) {
                // A refused connection also has no headers, but carries a different transport exception.
                $this->assertSame(GuzzleRequestException::class, $failure->getPrevious()::class);
            }
        }

        $this->assertSame($outcomes[0][0]::class, $outcomes[1][0]::class);
        $this->assertSame($outcomes[0][2], $outcomes[1][2]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testZeroProgressPsrSinkFailsLikeATransportAndRecordsTheResponse(bool $async): void
    {
        $this->factory->fakeSequence()->push('abc123');
        $stream = new PrefixWriteStream(Utils::streamFor(''), 0);

        try {
            $result = $this->factory->sink($stream)->async($async)->get('https://example.com');
            $exception = $async ? $result->wait() : null;
        } catch (ConnectionException $failure) {
            $exception = $failure;
        }

        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('Unable to write to stream', $exception->getMessage());
        $this->assertInstanceOf(GuzzleRequestException::class, $exception->getPrevious());
        $this->assertSame(200, $exception->getPrevious()->getResponse()?->getStatusCode());

        $this->factory->assertSentCount(1);
        $this->factory->assertSent(fn (Request $request, ?Response $response): bool => $request->url() === 'https://example.com'
            && $response?->status() === 200);
    }

    public function testStubAcceptsArrayCallable(): void
    {
        $handler = new class {
            public function handle(Request $request): PromiseInterface
            {
                return Factory::response(['url' => $request->url()]);
            }
        };

        $response = (new PendingRequest($this->factory))
            ->stub([$handler, 'handle'])
            ->get('https://example.com/test');

        $this->assertSame(['url' => 'https://example.com/test'], $response->json());
    }

    public function testDecoratedSinkCallbacksStillTakeTheResponseAlone(): void
    {
        $stream = Utils::streamFor('');

        (new DecoratingSinkPendingRequest($this->factory))
            ->stub(fn () => Factory::response('abc123'))
            ->sink($stream)
            ->get('https://example.com');

        $this->assertSame('abc123', (string) $stream);

        try {
            (new DecoratingSinkPendingRequest($this->factory))
                ->stub(fn () => Factory::response('abc123'))
                ->sink(new PrefixWriteStream(Utils::streamFor(''), 0))
                ->get('https://example.com');
            $this->fail('ConnectionException was not thrown.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Unable to write to stream', $exception->getMessage());
            $this->assertSame('https://example.com', (string) $exception->getPrevious()?->getRequest()->getUri());
        }
    }

    public function testFakedResponsesReachOnHeadersBeforeTheSink(): void
    {
        $this->factory->fakeSequence()->push('abc123', 201, ['X-Fake' => 'yes']);
        $stream = Utils::streamFor('');
        $seen = null;

        $this->factory->sink($stream)->withOptions([
            'on_headers' => function (ResponseInterface $response, RequestInterface $request) use ($stream, &$seen): void {
                $seen = [$response->getStatusCode(), $response->getHeaderLine('X-Fake'), (string) $request->getUri(), $stream->getSize()];
            },
        ])->get('https://example.com');

        $this->assertSame([201, 'yes', 'https://example.com', 0], $seen);
        $this->assertSame('abc123', (string) $stream);
    }

    #[TestWith([false, 200])]
    #[TestWith([true, 200])]
    #[TestWith([true, 302])]
    public function testOnHeadersFailuresOnFakedResponsesFailLikeATransport(bool $async, int $status): void
    {
        $this->factory->fakeSequence()->push('abc123', $status);
        $failure = new RuntimeException('Refused.');

        try {
            $result = $this->factory->async($async)->withOptions([
                'on_headers' => function () use ($failure): void {
                    throw $failure;
                },
            ])->get('https://example.com');
            $exception = $async ? $result->wait() : null;
        } catch (ConnectionException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('An error was encountered during the on_headers event', $exception->getMessage());
        $this->assertSame($failure, $exception->getPrevious()?->getPrevious());
        $this->factory->assertSent(fn (Request $request, ?Response $response): bool => $response?->status() === $status);
    }

    public function testAsyncResponseBearingFailuresCanRetryWithoutReportingAConnectionFailure(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->expects('dispatch')->with(Argument::type(RequestSending::class))->times(2);
        $events->expects('dispatch')->with(Argument::type(ResponseReceived::class));
        $events->expects('dispatch')->never()->with(Argument::type(ConnectionFailedEvent::class));
        $factory = new Factory($events);
        $factory->fakeSequence()->push('first')->push('second');
        $seen = 0;
        $failure = new RuntimeException('Refused the first response.');

        $response = $factory->async()->retry(2, 0)->withOptions([
            'on_headers' => function () use (&$seen, $failure): void {
                if (++$seen === 1) {
                    throw $failure;
                }
            },
        ])->get('https://example.com')->wait();

        $this->assertSame('second', $response->body());
        $factory->assertSentCount(2);
        $this->assertSame([200, 200], $factory->recorded()->map(fn (array $pair) => $pair[1]?->status())->all());
    }

    public function testNonseekableResourceSinkReceivesTheCompleteBody(): void
    {
        $this->factory->fakeSequence()->push('abc123');
        [$sink, $reader] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        try {
            $this->factory->sink($sink)->get('https://example.com');

            $this->assertSame('abc123', fread($reader, 6));
        } finally {
            fclose($sink);
            fclose($reader);
        }
    }

    public function testNonseekablePsrSinkReceivesTheCompleteBody(): void
    {
        $this->factory->fakeSequence()->push('abc123');
        $inner = Utils::streamFor('');
        $stream = new NoSeekStream($inner);

        $this->factory->sink($stream)->get('https://example.com');

        $inner->rewind();

        $this->assertSame('abc123', $inner->getContents());
    }

    public function testNonblockingResourceSinkFailsAfterWritingAPrefix(): void
    {
        $this->factory->fakeSequence()->push('abc123');
        $scheme = 'httpclientpartialwrite';
        $this->assertTrue(stream_wrapper_register($scheme, PartialWriteStreamWrapper::class));
        $sink = fopen($scheme . '://sink', 'w');

        try {
            $this->assertTrue(stream_set_blocking($sink, false));

            try {
                $this->factory->sink($sink)->get('https://example.com');
                $this->fail('ConnectionException was not thrown.');
            } catch (ConnectionException $exception) {
                $this->assertSame('Unable to write to stream', $exception->getMessage());
            }

            $this->assertTrue(is_resource($sink));
            $this->assertSame('abc', PartialWriteStreamWrapper::$contents);
        } finally {
            fclose($sink);
            stream_wrapper_unregister($scheme);
        }

        $this->factory->assertSentCount(1);
    }

    public function testResourceSinkRewindFailureIsPropagated(): void
    {
        $this->factory->fakeSequence()->push('abc123');
        $scheme = 'httpclientrewindfailure';
        $this->assertTrue(stream_wrapper_register($scheme, RewindFailureStreamWrapper::class));
        $sink = fopen($scheme . '://sink', 'w');

        try {
            try {
                $this->factory->sink($sink)->get('https://example.com');
                $this->fail('RuntimeException was not thrown.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Unable to rewind stream', $exception->getMessage());
            }

            $this->assertTrue(is_resource($sink));
            $this->assertSame('abc123', RewindFailureStreamWrapper::$contents);
        } finally {
            fclose($sink);
            stream_wrapper_unregister($scheme);
        }
    }

    public function testPsrSinkRewindFailureIsPropagated(): void
    {
        $this->factory->fakeSequence()->push('abc123');
        $failure = new RuntimeException('Unable to rewind PSR stream');
        $stream = Double::for(StreamInterface::class)->strict();
        $stream->expects('write')->with('abc123')->returns(6);
        $stream->expects('isSeekable')->returns(true);
        $stream->expects('rewind')->throws($failure);

        try {
            $this->factory->sink($stream)->get('https://example.com');
            $this->fail('RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testCanAssertAgainstOrderOfHttpRequestsWithUrlStrings(): void
    {
        $this->factory->fake();

        $exampleUrls = [
            'http://example.com/1',
            'http://example.com/2',
            'http://example.com/3',
        ];

        foreach ($exampleUrls as $url) {
            $this->factory->get($url);
        }

        $this->factory->assertSentInOrder($exampleUrls);
    }

    public function testAssertionsSentOutOfOrderThrowAssertionFailed(): void
    {
        $this->factory->fake();

        $exampleUrls = [
            'http://example.com/1',
            'http://example.com/2',
            'http://example.com/3',
        ];

        $this->factory->get($exampleUrls[0]);
        $this->factory->get($exampleUrls[2]);
        $this->factory->get($exampleUrls[1]);

        $this->expectException(AssertionFailedError::class);

        $this->factory->assertSentInOrder($exampleUrls);
    }

    public function testWrongNumberOfRequestsThrowAssertionFailed(): void
    {
        $this->factory->fake();

        $exampleUrls = [
            'http://example.com/1',
            'http://example.com/2',
            'http://example.com/3',
        ];

        $this->factory->get($exampleUrls[0]);
        $this->factory->get($exampleUrls[1]);

        $this->expectException(AssertionFailedError::class);

        $this->factory->assertSentInOrder($exampleUrls);
    }

    public function testCanAssertAgainstOrderOfHttpRequestsWithCallables(): void
    {
        $this->factory->fake();

        $exampleUrls = [
            function ($request) {
                return $request->url() === 'http://example.com/1';
            },
            function ($request) {
                return $request->url() === 'http://example.com/2';
            },
            function ($request) {
                return $request->url() === 'http://example.com/3';
            },
        ];

        $this->factory->get('http://example.com/1');
        $this->factory->get('http://example.com/2');
        $this->factory->get('http://example.com/3');

        $this->factory->assertSentInOrder($exampleUrls);
    }

    public function testCanAssertAgainstOrderOfHttpRequestsWithCallablesAndHeaders(): void
    {
        $this->factory->fake();

        $executionOrder = [
            function (Request $request) {
                return $request->url() === 'http://foo.com/json'
                    && $request->hasHeader('Content-Type', 'application/json')
                    && $request->hasHeader('X-Test-Header', 'foo')
                    && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                    && $request['name'] === 'Taylor';
            },
            function (Request $request) {
                return $request->url() === 'http://bar.com/json'
                    && $request->hasHeader('Content-Type', 'application/json')
                    && $request->hasHeader('X-Test-Header', 'bar')
                    && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                    && $request['name'] === 'Taylor';
            },
        ];

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json', [
            'name' => 'Taylor',
        ]);

        $this->factory->withHeaders([
            'X-Test-Header' => 'bar',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://bar.com/json', [
            'name' => 'Taylor',
        ]);

        $this->factory->assertSentInOrder($executionOrder);
    }

    public function testCanAssertAgainstOrderOfHttpRequestsWithCallablesAndHeadersFailsCorrectly(): void
    {
        $this->factory->fake();

        $executionOrder = [
            function (Request $request) {
                return $request->url() === 'http://bar.com/json'
                    && $request->hasHeader('Content-Type', 'application/json')
                    && $request->hasHeader('X-Test-Header', 'bar')
                    && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                    && $request['name'] === 'Taylor';
            },
            function (Request $request) {
                return $request->url() === 'http://foo.com/json'
                    && $request->hasHeader('Content-Type', 'application/json')
                    && $request->hasHeader('X-Test-Header', 'foo')
                    && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                    && $request['name'] === 'Taylor';
            },
        ];

        $this->factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json', [
            'name' => 'Taylor',
        ]);

        $this->factory->withHeaders([
            'X-Test-Header' => 'bar',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://bar.com/json', [
            'name' => 'Taylor',
        ]);

        $this->expectException(AssertionFailedError::class);

        $this->factory->assertSentInOrder($executionOrder);
    }

    public function testCanDump(): void
    {
        $dumped = [];

        VarDumper::setHandler(function ($value) use (&$dumped) {
            $dumped[] = $value;
        });

        $this->factory->fake()->dump(1, 2, 3)->withOptions(['delay' => 1000])->get('http://foo.com');

        $this->assertSame(1, $dumped[0]);
        $this->assertSame(2, $dumped[1]);
        $this->assertSame(3, $dumped[2]);
        $this->assertInstanceOf(Request::class, $dumped[3]);
        $this->assertSame(1000, $dumped[4]['delay']);

        VarDumper::setHandler(null);
    }

    public function testResponseCanDump(): void
    {
        $dumped = [];

        VarDumper::setHandler(function ($value) use (&$dumped) {
            $dumped[] = $value;
        });

        $this->factory->fake([
            '200.com' => $this->factory::response('hello', 200),
        ]);

        $this->factory->get('http://200.com')->dump();

        $this->assertSame('"GET http://200.com" 200', $dumped[0]);
        $this->assertSame('hello', $dumped[1]);

        VarDumper::setHandler(null);
    }

    public function testResponseCanDumpWithKey(): void
    {
        $dumped = [];

        VarDumper::setHandler(function ($value) use (&$dumped) {
            $dumped[] = $value;
        });

        $this->factory->fake([
            '200.com' => $this->factory::response(['hello' => 'world'], 200),
        ]);

        $this->factory->get('http://200.com')->dump('hello');

        $this->assertSame('"GET http://200.com" 200', $dumped[0]);
        $this->assertSame('world', $dumped[1]);

        VarDumper::setHandler(null);
    }

    public function testResponseCanDumpHeaders(): void
    {
        $dumped = [];

        VarDumper::setHandler(function ($value) use (&$dumped) {
            $dumped[] = $value;
        });

        $this->factory->fake([
            '200.com' => $this->factory::response('hello', 200, ['hello' => 'world']),
        ]);

        $this->factory->get('http://200.com')->dumpHeaders();

        $this->assertSame(['hello' => ['world']], $dumped[0]);

        VarDumper::setHandler(null);
    }

    public function testResponseSequenceIsMacroable(): void
    {
        ResponseSequence::macro('customMethod', function () {
            return 'yes!';
        });

        $this->assertSame('yes!', $this->factory->fakeSequence()->customMethod());
    }

    public function testPendingRequestHasNoPromiseBeforeAnAsyncRequest(): void
    {
        $this->assertNull((new PendingRequest($this->factory))->getPromise());
    }

    public function testHeadersAndOptionsAreHiddenFromExceptionTraces(): void
    {
        $request = new PendingRequest($this->factory);

        $this->assertTraceArgumentsHide(
            'secret-token',
            fn () => $request->withHeaders(['Authorization' => ['Bearer secret-token', new stdClass]])->get('http://example.test'),
        );
        $this->assertTraceArgumentsHide(
            'secret-password',
            fn () => $request->withOptions(['auth' => ['user', 'secret-password'], 'pool' => true]),
        );

        $this->factory->preventStrayRequests();
        $this->assertTraceArgumentsHide(
            'secret-password',
            fn () => $this->factory->withOptions(['proxy' => 'http://user:secret-password@proxy.test'])->get('http://example.test'),
        );
    }

    public function testRequestsCanBeAsync(): void
    {
        $request = $this->factory->fake()->createPendingRequest();

        $promise = $request->async()->get('http://foo.com');

        $this->assertInstanceOf(PromiseInterface::class, $promise);

        $this->assertSame($promise, $request->getPromise());
    }

    public function testFailedAsyncRequestsAreRecorded(): void
    {
        $this->factory->fake($this->factory::failedConnection('Fake'));

        $result = $this->factory->async()->post('https://example.com')->wait();

        $this->assertInstanceOf(ConnectionException::class, $result);
        $this->factory->assertSentCount(1);
        $this->factory->assertSent(fn (Request $request, ?Response $response) => $request->url() === 'https://example.com'
            && $response === null);
    }

    public function testAsyncRequestHandlesNonTransferThrowableWithoutTypeError(): void
    {
        $this->factory->fake(function () {
            throw new RuntimeException('Something unexpected');
        });

        $promise = $this->factory->async()->get('http://foo.com');

        $result = $promise->wait();

        $this->assertInstanceOf(RuntimeException::class, $result);
        $this->assertSame('Something unexpected', $result->getMessage());
    }

    #[DataProvider('redirectRetryModes')]
    public function testRetryPreservesRedirectResponses(bool $async, bool $throw): void
    {
        $exceptions = [];
        $delays = 0;

        $this->factory->fake([
            '*' => $this->factory::response('Redirect body', 302),
        ]);

        $response = $this->factory->async($async)
            ->withoutRedirecting()
            ->retry(3, function () use (&$delays): int {
                ++$delays;

                return 0;
            }, function (?Throwable $exception) use (&$exceptions): bool {
                $exceptions[] = $exception;

                return true;
            }, $throw)
            ->get('http://foo.com/get');

        if ($async) {
            $response = $response->wait();
        }

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(302, $response->status());
        $this->assertSame('Redirect body', $response->body());
        $this->factory->assertSentCount(1);
        $this->assertSame([null], $exceptions);
        $this->assertSame(0, $delays);
    }

    /**
     * Provide request execution and retry exception modes.
     */
    public static function redirectRetryModes(): array
    {
        return [
            'sync, throw' => [false, true],
            'sync, no throw' => [false, false],
            'async, throw' => [true, true],
            'async, no throw' => [true, false],
        ];
    }

    #[DataProvider('requestRewritingModes')]
    public function testAsyncRetryCallbackReceivesHttpMethod(bool $rewriteMethod): void
    {
        $method = null;

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $pendingRequest = $this->factory->async();

        if ($rewriteMethod) {
            $pendingRequest->withRequestMiddleware(static fn (RequestInterface $request): RequestInterface => $request->withMethod('PATCH'));
        }

        $response = $pendingRequest
            ->retry(2, 0, function (Throwable $exception, PendingRequest $request, string $requestMethod) use (&$method): bool {
                $method = $requestMethod;

                return true;
            }, false)
            ->get('http://foo.com/get')
            ->wait();

        $this->assertSame($rewriteMethod ? 'PATCH' : 'GET', $method);
        $this->assertTrue($response->successful());
    }

    /**
     * Provide original and middleware-rewritten request methods.
     */
    public static function requestRewritingModes(): array
    {
        return ['original' => [false], 'middleware' => [true]];
    }

    public function testRetryCallbackReceivesHttpMethod(): void
    {
        $method = null;

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $response = $this->factory
            ->withRequestMiddleware(static fn (RequestInterface $request): RequestInterface => $request->withMethod('PATCH'))
            ->retry(2, 0, function (Throwable $exception, PendingRequest $request, ?string $requestMethod) use (&$method): bool {
                $method = $requestMethod;

                return true;
            }, false)
            ->get('http://foo.com/get');

        $this->assertSame('PATCH', $method);
        $this->assertTrue($response->successful());
    }

    public function testRetryCallbackReceivesNullHttpMethodWithCustomClient(): void
    {
        $callbackCalled = false;

        $this->factory->fake();
        $pendingRequest = $this->factory->withHeaders([]);
        $pendingRequest->get('http://foo.com/get');

        $response = $pendingRequest
            ->setClient(new GuzzleClient([
                'handler' => static fn (): PromiseInterface => Factory::response('Failed', 500),
            ]))
            ->retry(1, when: function (Throwable $exception, PendingRequest $request, ?string $method) use (&$callbackCalled): bool {
                $callbackCalled = true;

                $this->assertNull($method);

                return false;
            }, throw: false)
            ->post('http://foo.com/post');

        $this->assertTrue($callbackCalled);
        $this->assertSame(500, $response->status());
    }

    #[DataProvider('requestExecutionModes')]
    public function testBeforeSendingReplacementIsUsedByRetryAndResponseCallbacks(bool $async): void
    {
        $method = null;
        $responseMethods = [];

        $this->factory->fake([
            '*' => $this->factory->sequence()->pushStatus(500)->pushStatus(200),
        ]);

        $response = $this->factory->async($async)
            ->beforeSending(static fn (Request $request): RequestInterface => $request->toPsrRequest()->withMethod('PATCH'))
            ->afterResponse(function (Response $response, Request $request) use (&$responseMethods): void {
                $responseMethods[] = $request->method();
            })
            ->retry(2, 0, function (Throwable $exception, PendingRequest $request, ?string $requestMethod) use (&$method): bool {
                $method = $requestMethod;

                return true;
            }, false)
            ->get('http://foo.com/get');

        if ($async) {
            $response = $response->wait();
        }

        $this->assertTrue($response->successful());
        $this->assertSame('PATCH', $method);
        $this->assertSame(['PATCH', 'PATCH'], $responseMethods);
        $this->factory->assertSentCount(2);
        $this->factory->assertSent(fn (Request $request): bool => $request->method() === 'PATCH');
    }

    /**
     * Provide synchronous and asynchronous request execution.
     */
    public static function requestExecutionModes(): array
    {
        return ['sync' => [false], 'async' => [true]];
    }

    public function testClientCanBeSet(): void
    {
        $client = $this->factory->buildClient();

        $request = new PendingRequest($this->factory);

        $this->assertNotSame($client, $request->buildClient());

        $request->setClient($client);

        $this->assertSame($client, $request->buildClient());
    }

    public function testCustomClientsBypassRecordingMiddleware(): void
    {
        $request = (new PendingRequest($this->factory->record()))
            ->setClient(new GuzzleClient([
                'handler' => fn () => Factory::response('Custom'),
            ]));

        $this->assertSame('Custom', $request->get('https://example.com')->body());
        $this->factory->assertNothingSent();
    }

    public function testClientCanBeCreatedFromAnExplicitHandlerStack(): void
    {
        $factory = new TrackingClientFactory;
        $request = new PendingRequest($factory);
        $handlerStack = HandlerStack::create();

        $client = $request->createClient($handlerStack);

        $this->assertInstanceOf(ClientInterface::class, $client);
        $this->assertSame($handlerStack, $factory->handlerStack);
        $this->assertInstanceOf(CookieJar::class, $factory->cookies);
    }

    public function testClientCanBeUsedExternally(): void
    {
        $this->factory->fake([
            'https://200.com' => $this->factory::response('hello', 200),
        ]);

        $apiClient = new class($this->factory->buildClient()) {
            public function __construct(
                private GuzzleClient $client,
            ) {
            }

            public function sendGetRequest(): ResponseInterface
            {
                return $this->client->sendRequest(new GuzzleRequest('GET', 'https://200.com'));
            }
        };

        $response = $apiClient->sendGetRequest();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('hello', $response->getBody()->getContents());
    }

    // REMOVED: Laravel Http::pool() and Http::batch() test groups - These APIs use
    // Guzzle promise concurrency. In Hypervel, use parallel() with coroutines instead.

    public function testRequestsCanReplaceOptions(): void
    {
        $request = new PendingRequest($this->factory);

        $request = $request->withOptions(['http_errors' => true, 'connect_timeout' => 10]);

        $this->assertSame(
            ['connect_timeout' => 10, 'crypto_method' => 33, 'http_errors' => true, 'timeout' => 30],
            $request->getOptions()
        );

        $request = $request->withOptions(['connect_timeout' => 20]);

        $this->assertSame(
            ['connect_timeout' => 20, 'crypto_method' => 33, 'http_errors' => true, 'timeout' => 30],
            $request->getOptions()
        );
    }

    public function testGlobalConfigurationCanBeDisabledForRequestsCreatedWithinCallback(): void
    {
        $this->factory->fake();
        $this->factory->globalOptions(['force_ip_resolve' => 'v4']);
        $this->factory->globalRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withHeader('X-Global', 'Foo'));

        $request = $this->factory->withoutGlobalConfiguration(fn (): PendingRequest => $this->factory->createPendingRequest());
        $request->get('http://hypervel.com/agent');

        $this->factory->createPendingRequest()->get('http://hypervel.com/global');

        $this->assertArrayNotHasKey('force_ip_resolve', $request->getOptions());
        $this->factory->assertSent(fn (Request $request): bool => $request->url() === 'http://hypervel.com/agent' && ! $request->hasHeader('X-Global'));
        $this->factory->assertSent(fn (Request $request): bool => $request->url() === 'http://hypervel.com/global' && $request->hasHeader('X-Global'));
    }

    public function testGlobalConfigurationIsRestoredAfterWithoutGlobalConfigurationCallback(): void
    {
        $middleware = fn (callable $handler): callable => $handler;

        $this->factory->globalOptions(['force_ip_resolve' => 'v4']);
        $this->factory->globalMiddleware($middleware);

        try {
            $this->factory->withoutGlobalConfiguration(function (): never {
                throw new Exception('boom');
            });
        } catch (Exception) {
        }

        $this->assertSame('v4', $this->factory->createPendingRequest()->getOptions()['force_ip_resolve']);
        $this->assertSame([$middleware], $this->factory->getGlobalMiddleware());
    }

    public function testGlobalConfigurationSuppressionIsScopedToTheFactoryAndCoroutine(): void
    {
        $middleware = fn (callable $handler): callable => $handler;
        $optionsResolved = 0;
        $this->factory->globalOptions(function () use (&$optionsResolved): array {
            ++$optionsResolved;

            return ['force_ip_resolve' => 'v4'];
        });
        $this->factory->globalMiddleware($middleware);
        $otherFactory = (new Factory)->globalOptions(['force_ip_resolve' => 'v6']);

        run(function () use ($middleware, $otherFactory, &$optionsResolved): void {
            $results = $this->factory->withoutGlobalConfiguration(fn (): array => parallel([
                fn (): array => $this->factory->withoutGlobalConfiguration(function () use ($otherFactory): array {
                    $this->factory->withoutGlobalConfiguration(fn (): PendingRequest => $this->factory->createPendingRequest());
                    usleep(5000);

                    return [
                        $this->factory->createPendingRequest()->getOptions()['force_ip_resolve'] ?? null,
                        $this->factory->getGlobalMiddleware(),
                        $otherFactory->createPendingRequest()->getOptions()['force_ip_resolve'],
                    ];
                }),
                fn (): array => [
                    $this->factory->createPendingRequest()->getOptions()['force_ip_resolve'],
                    $this->factory->getGlobalMiddleware(),
                ],
            ]));

            $this->assertSame([[null, [], 'v6'], ['v4', [$middleware]]], $results);
            $this->assertSame(1, $optionsResolved);
            $this->assertSame('v4', $this->factory->createPendingRequest()->getOptions()['force_ip_resolve']);
            $this->assertSame([$middleware], $this->factory->getGlobalMiddleware());
        });
    }

    public function testTheRequestSendingAndResponseReceivedEventsAreFiredWhenARequestIsSent(): void
    {
        $events = new EventFake(new EventDispatcher);

        $factory = new Factory($events);
        $factory->fake();

        $factory->get('https://example.com');
        $factory->head('https://example.com');
        $factory->post('https://example.com');
        $factory->patch('https://example.com');
        $factory->delete('https://example.com');
        $events->assertDispatchedTimes(RequestSending::class, 5);
        $events->assertDispatchedTimes(ResponseReceived::class, 5);
    }

    public function testTheRequestSendingAndResponseReceivedEventsAreFiredWhenARequestIsSentAsync(): void
    {
        $events = new EventFake(new EventDispatcher);

        $factory = new Factory($events);
        $factory->fake();

        $factory->async()->get('https://example.com')->wait();
        $factory->async()->head('https://example.com')->wait();
        $factory->async()->post('https://example.com')->wait();
        $factory->async()->patch('https://example.com')->wait();
        $factory->async()->delete('https://example.com')->wait();
        $events->assertDispatchedTimes(RequestSending::class, 5);
        $events->assertDispatchedTimes(ResponseReceived::class, 5);
    }

    public function testTheRequestSendingAndResponseReceivedEventsAreFiredForEveryRetry(): void
    {
        Sleep::fake();
        $events = new EventFake(new EventDispatcher);

        $factory = new Factory($events);
        $factory->fake([
            '*' => $factory::response(['error'], 403),
        ]);

        $response = $factory->retry(2, 1000, null, false)->get('http://foo.com/get');

        $this->assertTrue($response->failed());

        $factory->assertSentCount(2);
        $events->assertDispatchedTimes(RequestSending::class, 2);
        $events->assertDispatchedTimes(ResponseReceived::class, 2);
    }

    #[DataProvider('requestExecutionModes')]
    public function testReusingAPendingRequestDoesNotCopyThePreviousTransferStats(bool $async): void
    {
        $this->factory->fake(['https://example.test/first' => Factory::response()]);
        $pending = $this->factory->async($async);
        $first = $pending->get('https://example.test/first');
        if ($async) {
            $first = $first->wait();
        }

        $pending->setClient(new GuzzleClient(['handler' => static fn () => Factory::response()]));
        $second = $pending->get('https://example.test/second');
        if ($async) {
            $second = $second->wait();
        }

        $this->assertSame('https://example.test/first', (string) $first->effectiveUri());
        $this->assertNull($second->transferStats);
    }

    public function testTheTransferStatsAreCalledSafelyWhenFakingTheRequest(): void
    {
        $this->factory->fake(['https://example.com' => ['world' => 'Hello world']]);
        $stats = $this->factory->get('https://example.com')->handlerStats();
        $effectiveUri = $this->factory->get('https://example.com')->effectiveUri();

        $this->assertIsArray($stats);
        $this->assertEmpty($stats);

        $this->assertNull($effectiveUri);
    }

    public function testTransferStatsArePresentWhenFakingTheRequestUsingAPromiseResponse(): void
    {
        $this->factory->fake(['https://example.com' => $this->factory::response()]);
        $effectiveUri = $this->factory->get('https://example.com')->effectiveUri();

        $this->assertSame('https://example.com', (string) $effectiveUri);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPendingRequestIsReleasedWithoutGarbageCollectionAfterThrow(bool $withoutFactory): void
    {
        $body = str_repeat('x', 1024);
        $this->factory->fake(['https://example.com' => $this->factory::response($body)]);
        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $pendingRequest = $withoutFactory
                ? (new PendingRequest)
                    ->throwUnless(static fn (Response $response): bool => false)
                    ->stub(static fn (): PromiseInterface => Factory::response($body))
                : $this->factory->throw();
            $response = $pendingRequest->get('https://example.com');

            $this->assertSame($body, $response->body());

            $reference = WeakReference::create($pendingRequest);
            unset($pendingRequest);

            $this->assertNull($reference->get());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }
        }
    }

    public function testTransferStatsArePresentWhenFakingAnAsyncRequestUsingAPromiseResponse(): void
    {
        $this->factory->fake(['https://example.com' => $this->factory::response()]);

        $response = $this->factory->async()->get('https://example.com')->wait();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('https://example.com', (string) $response->effectiveUri());
    }

    public function testClonedClientsWorkSuccessfullyWithTheRequestObject(): void
    {
        $events = new EventFake(new EventDispatcher);

        $factory = new Factory($events);
        $factory->fake(['example.com' => $factory::response('foo', 200)]);

        $client = $factory->timeout(10);
        $clonedClient = clone $client;

        $clonedClient->get('https://example.com');
        $events->assertDispatchedTimes(RequestSending::class, 1);
        $events->assertDispatchedTimes(ResponseReceived::class, 1);
    }

    public function testRequestEventsAreNotDispatchedWithoutListeners(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(RequestSending::class)->returns(false);
        $events->expects('hasListeners')->with(ResponseReceived::class)->returns(false);
        $events->expects('dispatch')->never();

        $factory = new Factory($events);
        $factory->fake();

        $factory->get('https://example.com');
    }

    public function testTheConnectionFailedEventIsFiredWhenARequestFailsToConnect(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(RequestSending::class)->returns(true);
        $events->expects('hasListeners')->with(ConnectionFailedEvent::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(RequestSending::class));
        $events->expects('dispatch')->with(Argument::type(ConnectionFailedEvent::class));

        $factory = new Factory($events);
        $factory->fake($factory::failedConnection('Fake'));

        try {
            $factory->get('https://example.com');
            $this->fail('ConnectionException was not thrown.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Fake', $exception->getMessage());
        }
    }

    public function testRequestIsMacroable(): void
    {
        Request::macro('customMethod', function () {
            return 'yes!';
        });

        $this->factory->fake(function (Request $request) {
            $this->assertSame('yes!', $request->customMethod());

            return $this->factory::response();
        });

        $this->factory->get('https://example.com');
    }

    public function testRequestExceptionIsThrownWhenRetriesExhausted(): void
    {
        Sleep::fake();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        try {
            $this->factory
                ->retry(2, 1000, null, true)
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $this->factory->assertSentCount(2);
    }

    public function testResponseBearingTransportErrorsAreRecordedOnce(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('Failed', 500),
        ]);

        try {
            $this->factory
                ->withOptions(['http_errors' => true])
                ->get('https://example.com');
            $this->fail('RequestException was not thrown.');
        } catch (RequestException $exception) {
            $this->assertSame(500, $exception->response->status());
        }

        $this->factory->assertSentCount(1);
        $this->factory->assertSent(fn (Request $request, ?Response $response) => $request->url() === 'https://example.com'
            && $response?->status() === 500);
    }

    public function testRequestExceptionIsThrownWhenRetriesExhaustedWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        try {
            $this->factory
                ->retry([1], 0, null, true)
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $this->factory->assertSentCount(2);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSynchronousRequestCancellationIsNotRetriedOrPassedToRetryPolicy(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('request canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $attempts = 0;
        $policyCalled = false;

        $this->factory->fake(function () use (&$attempts, $failure) {
            ++$attempts;

            return Create::rejectionFor($failure);
        });

        try {
            $this->factory
                ->retry(3, when: function () use (&$policyCalled): bool {
                    $policyCalled = true;

                    return true;
                })
                ->get('http://foo.com/get');
            $this->fail('Expected the request cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $attempts);
        $this->assertFalse($policyCalled);
        $this->factory->assertSentCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAsynchronousRequestCancellationIsNotRetriedOrPassedToRetryPolicy(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('request canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $attempts = 0;
        $policyCalled = false;

        $this->factory->fake(function () use (&$attempts, $failure) {
            ++$attempts;

            return Create::rejectionFor($failure);
        });

        $promise = $this->factory
            ->async()
            ->retry(3, when: function () use (&$policyCalled): bool {
                $policyCalled = true;

                return true;
            })
            ->get('http://foo.com/get');

        try {
            $promise->wait();
            $this->fail('Expected the asynchronous request cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $attempts);
        $this->assertFalse($policyCalled);
        $this->factory->assertSentCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAsynchronousRetryCallbackCancellationRejectsPromise(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('retry callback canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $promise = $this->factory
            ->async()
            ->retry(3, when: fn () => throw $failure)
            ->get('http://foo.com/get');

        try {
            $promise->wait();
            $this->fail('Expected the retry callback cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->factory->assertSentCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAsynchronousThrowCallbackCancellationRejectsPromise(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('throw callback canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $promise = $this->factory
            ->async()
            ->throw(fn () => throw $failure)
            ->get('http://foo.com/get');

        try {
            $promise->wait();
            $this->fail('Expected the throw callback cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->factory->assertSentCount(1);
    }

    #[TestWith([false, 200])]
    #[TestWith([false, 500])]
    #[TestWith([true, 200])]
    #[TestWith([true, 500])]
    public function testResponseBearingTransportFailurePreservesChainedCancellation(bool $async, int $status): void
    {
        $failure = new RuntimeException('Sink cleanup failed.', previous: new CanceledException('Request canceled.'));
        $attempts = 0;
        $policyCalled = false;
        $sink = Double::for(StreamInterface::class)->strict();
        $sink->allows('isWritable')->returns(true);
        $sink->allows('write')->resolves(function () use (&$attempts, $failure): never {
            ++$attempts;

            throw $failure;
        });
        $this->factory->fake(['*' => $this->factory::response('Response body', $status)]);
        $request = $this->factory->withOptions(['sink' => $sink])->retry(2, 0, function () use (&$policyCalled): bool {
            $policyCalled = true;

            return true;
        });
        $caught = null;

        try {
            $async ? $request->async()->get('https://example.com')->wait() : $request->get('https://example.com');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertSame(1, $attempts);
        $this->assertFalse($policyCalled);
    }

    public function testRequestExceptionIsThrownWithoutRetriesIfRetryNotNecessary(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $exception = null;
        $whenAttempts = 0;

        try {
            $this->factory
                ->retry(2, 1000, function ($exception) use (&$whenAttempts) {
                    ++$whenAttempts;

                    return $exception->response->status() === 403;
                }, true)
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $this->assertSame(1, $whenAttempts);

        $this->factory->assertSentCount(1);
    }

    public function testRequestExceptionIsThrownWithoutRetriesIfRetryNotNecessaryWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $exception = null;
        $whenAttempts = 0;

        try {
            $this->factory
                ->retry([1000, 1000], 1000, function ($exception) use (&$whenAttempts) {
                    ++$whenAttempts;

                    return $exception->response->status() === 403;
                }, true)
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $this->assertSame(1, $whenAttempts);

        $this->factory->assertSentCount(1);
    }

    public function testRequestExceptionIsNotThrownWhenDisabledAndRetriesExhausted(): void
    {
        Sleep::fake();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->retry(2, 1000, null, false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->failed());

        $this->factory->assertSentCount(2);
    }

    public function testRequestExceptionIsNotThrownWhenDisabledAndRetriesExhaustedWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->retry([1, 2], throw: false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->failed());

        $this->factory->assertSentCount(3);
    }

    public function testAsyncRequestRetriesWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->async()
            ->retry([1, 2], throw: false)
            ->get('http://foo.com/get')
            ->wait();

        $this->assertTrue($response->failed());

        $this->factory->assertSentCount(3);
    }

    public function testAsyncRequestRetriesWithIntegerTries(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->async()
            ->retry(2, 1000, null, false)
            ->get('http://foo.com/get')
            ->wait();

        $this->assertTrue($response->failed());

        $this->factory->assertSentCount(2);
    }

    public function testRequestExceptionIsNotThrownWithoutRetriesIfRetryNotNecessary(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $whenAttempts = 0;

        $response = $this->factory
            ->retry(2, 1000, function ($exception) use (&$whenAttempts) {
                ++$whenAttempts;

                return $exception->response->status() === 403;
            }, false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->failed());

        $this->assertSame(1, $whenAttempts);

        $this->factory->assertSentCount(1);
    }

    public function testRequestExceptionIsNotThrownWithoutRetriesIfRetryNotNecessaryWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $whenAttempts = 0;

        $response = $this->factory
            ->retry([1, 2], 0, function ($exception) use (&$whenAttempts) {
                ++$whenAttempts;

                return $exception->response->status() === 403;
            }, false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->failed());

        $this->assertSame(1, $whenAttempts);

        $this->factory->assertSentCount(1);
    }

    public function testRequestCanBeModifiedInRetryCallback(): void
    {
        Sleep::fake();

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $response = $this->factory
            ->retry(2, 1000, function ($exception, $request) {
                $this->assertInstanceOf(PendingRequest::class, $request);

                $request->withHeaders(['Foo' => 'Bar']);

                return true;
            }, false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->successful());

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('Foo') && $request->header('Foo') === ['Bar'];
        });
    }

    public function testRequestCanBeModifiedInRetryCallbackWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $response = $this->factory
            ->retry([2], when: function ($exception, $request) {
                $this->assertInstanceOf(PendingRequest::class, $request);

                $request->withHeaders(['Foo' => 'Bar']);

                return true;
            }, throw: false)
            ->get('http://foo.com/get');

        $this->assertTrue($response->successful());

        $this->factory->assertSent(function (Request $request) {
            return $request->hasHeader('Foo') && $request->header('Foo') === ['Bar'];
        });
    }

    public function testRetriedMultipartRequestsResendAttachedStreamContents(): void
    {
        $bodies = [];

        $this->factory->fake(function (Request $request) use (&$bodies) {
            $bodies[] = $request->toPsrRequest()->getBody()->getContents();

            return count($bodies) < 3
                ? ($this->factory::failedConnection())($request)
                : $this->factory::response(['ok' => true]);
        });

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'attached-file-contents');
        rewind($stream);

        $response = $this->factory
            ->retry(3, 0)
            ->attach('file', $stream, 'file.txt')
            ->post('http://foo.com/upload');

        $this->assertTrue($response->successful());
        $this->assertCount(3, $bodies);

        foreach ($bodies as $body) {
            $this->assertStringContainsString('attached-file-contents', $body);
        }

        $this->factory->assertSent(function (Request $request) {
            return $request->hasFile('file', 'attached-file-contents', 'file.txt');
        });
    }

    public function testAsyncRetriedMultipartRequestsResendAttachedStreamContents(): void
    {
        $bodies = [];

        $this->factory->fake(function (Request $request) use (&$bodies) {
            $bodies[] = $request->toPsrRequest()->getBody()->getContents();

            return count($bodies) < 3
                ? ($this->factory::failedConnection())($request)
                : $this->factory::response(['ok' => true]);
        });

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'attached-file-contents');
        rewind($stream);

        $response = $this->factory
            ->async()
            ->retry(3, 0)
            ->attach('file', $stream, 'file.txt')
            ->post('http://foo.com/upload')
            ->wait();

        $this->assertTrue($response->successful());
        $this->assertCount(3, $bodies);

        foreach ($bodies as $body) {
            $this->assertStringContainsString('attached-file-contents', $body);
        }
    }

    public function testExhaustedRetriesWithAttachedStreamThrowConnectionException(): void
    {
        $bodies = [];

        $this->factory->fake(function (Request $request) use (&$bodies) {
            $bodies[] = $request->toPsrRequest()->getBody()->getContents();

            return ($this->factory::failedConnection())($request);
        });

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'attached-file-contents');
        rewind($stream);

        $exception = null;

        try {
            $this->factory
                ->retry(3, 0)
                ->attach('file', $stream, 'file.txt')
                ->post('http://foo.com/upload');
        } catch (Exception $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertCount(3, $bodies);

        foreach ($bodies as $body) {
            $this->assertStringContainsString('attached-file-contents', $body);
        }
    }

    /**
     * @param Closure(Factory, array): PendingRequest $withParts
     */
    #[DataProvider('multipartOptionLayers')]
    public function testRetriedMultipartRequestsResendStreamContentsFromOptionLayers(Closure $withParts, bool $async): void
    {
        $bodies = [];

        $this->factory->fake(function (Request $request) use (&$bodies) {
            $bodies[] = $request->toPsrRequest()->getBody()->getContents();

            return count($bodies) < 2
                ? ($this->factory::failedConnection())($request)
                : $this->factory::response(['ok' => true]);
        });

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'attached-file-contents');
        rewind($stream);

        $pendingRequest = $withParts(
            $this->factory,
            [['name' => 'file', 'contents' => $stream, 'filename' => 'file.txt']],
        );

        $response = $pendingRequest->async($async)->retry(2, 0)->asMultipart()->post('http://foo.com/upload');

        if ($async) {
            $response = $response->wait();
        }

        $this->assertTrue($response->successful());
        $this->assertCount(2, $bodies);

        foreach ($bodies as $body) {
            $this->assertStringContainsString('attached-file-contents', $body);
        }
    }

    /**
     * Get the option layers that can supply multipart parts, sent synchronously and asynchronously.
     *
     * @return iterable<string, array{Closure(Factory, array): PendingRequest, bool}>
     */
    public static function multipartOptionLayers(): iterable
    {
        $layers = [
            'global options' => fn (Factory $factory, array $parts): PendingRequest => $factory
                ->globalOptions(fn (): array => ['multipart' => $parts])
                ->createPendingRequest(),
            'registered connection preset' => fn (Factory $factory, array $parts): PendingRequest => $factory
                ->registerConnection('uploads', ['multipart' => $parts])
                ->connection('uploads'),
            'per-call connection options' => fn (Factory $factory, array $parts): PendingRequest => $factory
                ->registerConnection('uploads')
                ->connection('uploads', ['multipart' => $parts]),
            'fluent options' => fn (Factory $factory, array $parts): PendingRequest => $factory->withOptions(['multipart' => $parts]),
        ];

        foreach ($layers as $name => $withParts) {
            yield "{$name}, sync" => [$withParts, false];
            yield "{$name}, async" => [$withParts, true];
        }
    }

    public function testExceptionThrownInRetryCallbackWithoutRetrying(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $exception = null;

        try {
            $this->factory
                ->retry(2, 1000, function ($exception) use (&$whenAttempts) {
                    throw new Exception('Foo bar');
                }, false)
                ->get('http://foo.com/get');
        } catch (Exception $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('Foo bar', $exception->getMessage());

        $this->factory->assertSentCount(1);
    }

    public function testExceptionThrownInRetryCallbackWithoutRetryingWithBackoffArray(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 500),
        ]);

        $exception = null;

        try {
            $this->factory
                ->retry([1, 2, 3], when: function ($exception) use (&$whenAttempts) {
                    throw new Exception('Foo bar');
                }, throw: false)
                ->get('http://foo.com/get');
        } catch (Exception $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('Foo bar', $exception->getMessage());

        $this->factory->assertSentCount(1);
    }

    public function testRequestsWillBeWaitingSleepMillisecondsReceivedBeforeRetry(): void
    {
        Sleep::fake();

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $this->factory
            ->retry(3, function ($attempt, $exception) {
                $this->assertInstanceOf(RequestException::class, $exception);

                return $attempt * 100;
            }, null, true)
            ->get('http://foo.com/get');

        $this->factory->assertSentCount(3);

        // Make sure we waited 300ms for the first two attempts
        Sleep::assertSleptTimes(2);

        Sleep::assertSequence([
            Sleep::usleep(100_000),
            Sleep::usleep(200_000),
        ]);
    }

    public function testExceptionThrowInMiddlewareAllowsRetry(): void
    {
        $middleware = Middleware::mapRequest(function (RequestInterface $request) {
            throw new RuntimeException;
        });

        $this->expectException(RuntimeException::class);

        $this->factory->fake(function (Request $request) {
            return $this->factory::response('Fake');
        })->withMiddleware($middleware)
            ->retry(3, 1, function (Exception $exception, PendingRequest $request, ?string $method): bool {
                $this->assertNull($method);

                return true;
            })->post('https://example.com');
    }

    public function testRequestsWillBeWaitingSleepMillisecondsReceivedInBackoffArray(): void
    {
        Sleep::fake();

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push(['error'], 500)
                ->push(['error'], 500)
                ->push(['error'], 500)
                ->push(['ok'], 200),
        ]);

        $this->factory
            ->retry([50, 100, 200], 0, null, true)
            ->get('http://foo.com/get');

        $this->factory->assertSentCount(4);

        // Make sure we waited 300ms for the first two attempts
        Sleep::assertSleptTimes(3);

        Sleep::assertSequence([
            Sleep::usleep(50_000),
            Sleep::usleep(100_000),
            Sleep::usleep(200_000),
        ]);
    }

    public function testFailedRequest(): void
    {
        $requestException = $this->factory::failedRequest(['code' => 'not_found'], 404, ['X-RateLimit-Remaining' => 199]);

        $this->assertInstanceOf(RequestException::class, $requestException);
        $this->assertEqualsCanonicalizing(['code' => 'not_found'], $requestException->response->json());
        $this->assertEquals(404, $requestException->response->status());
        $this->assertEquals(199, $requestException->response->header('X-RateLimit-Remaining'));
    }

    public function testFailedRequestHeaderValuesNormalizeNonFiniteFloats(): void
    {
        $exception = $this->factory::failedRequest('error', 500, [
            'X-Nan' => NAN,
            'X-Inf' => INF,
            'X-Negative-Inf' => -INF,
        ]);

        $this->assertSame('error', $exception->response->body());
        $this->assertSame(500, $exception->response->status());
        $this->assertSame('NAN', $exception->response->header('X-Nan'));
        $this->assertSame('INF', $exception->response->header('X-Inf'));
        $this->assertSame('-INF', $exception->response->header('X-Negative-Inf'));
    }

    public function testFakeConnectionException(): void
    {
        $this->factory->fake($this->factory::failedConnection('Fake'));

        $exception = null;

        try {
            $this->factory->post('https://example.com');
        } catch (Throwable $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('Fake', $exception->getMessage());

        $this->factory->assertSentCount(1);
        $this->factory->assertSent(function (Request $request, ?Response $response) {
            return $request->url() === 'https://example.com' && $response === null;
        });
    }

    public function testFailedMultipartRequestsRetainRequestData(): void
    {
        $this->factory->fake($this->factory::failedConnection('Fake'));

        try {
            $this->factory
                ->attach('avatar', 'image', 'avatar.jpg')
                ->post('https://example.com', ['name' => 'Taylor']);
            $this->fail('ConnectionException was not thrown.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Fake', $exception->getMessage());
        }

        $this->factory->assertSentCount(1);
        $this->factory->assertSent(function (Request $request, ?Response $response) {
            return $request->url() === 'https://example.com'
                && $request->isMultipart()
                && $request->hasFile('avatar', 'image', 'avatar.jpg')
                && collect($request->data())->contains(fn ($part) => $part['name'] === 'name' && $part['contents'] === 'Taylor')
                && $response === null;
        });
    }

    public function testFakeConnectionExceptionWithinFakeClosure(): void
    {
        $this->factory->fake(fn () => $this->factory::failedConnection('Fake'));

        $exception = null;

        try {
            $this->factory->post('https://example.com');
        } catch (Throwable $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('Fake', $exception->getMessage());

        $this->factory->assertSentCount(1);
    }

    public function testFakeConnectionExceptionWithinArray(): void
    {
        $this->factory->fake(['*' => $this->factory::failedConnection('Fake')]);

        $exception = null;

        try {
            $this->factory->post('https://example.com');
        } catch (Throwable $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('Fake', $exception->getMessage());

        $this->factory->assertSentCount(1);
    }

    public function testFakeConnectionExceptionWithinSequence(): void
    {
        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->pushFailedConnection('Fake')
                ->push('Success'),
        ]);

        $exception = null;

        $response = $this->factory->retry(3, function ($attempt, $e) use (&$exception) {
            $exception = $e;

            return true;
        })->post('https://example.com');

        $this->assertSame('Success', $response->body());

        $this->assertNotNull($exception);
        $this->assertInstanceOf(ConnectionException::class, $exception);
        $this->assertSame('Fake', $exception->getMessage());

        $this->factory->assertSentCount(2);
    }

    public function testMiddlewareRunsWhenFaked(): void
    {
        $this->factory->fake(function (Request $request) {
            return $this->factory::response('Fake');
        });

        $history = [];

        $pendingRequest = $this->factory->withMiddleware(
            Middleware::history($history)
        );

        $response = $pendingRequest->post('https://example.com', ['hyped-for' => 'laravel-movie']);

        $this->assertSame('Fake', $response->body());

        $this->assertCount(1, $history);

        $this->assertSame('Fake', tap($history[0]['response']->getBody())->rewind()->getContents());

        $this->assertSame(
            ['hyped-for' => 'laravel-movie'],
            json_decode(tap($history[0]['request']->getBody())->rewind()->getContents(), true)
        );
    }

    public function testMiddlewareRunsAndCanChangeRequestOnAssertSent(): void
    {
        $this->factory->fake(function (Request $request) {
            return $this->factory::response('Fake');
        });

        $pendingRequest = $this->factory->withMiddleware(
            Middleware::mapRequest(fn (RequestInterface $request) => $request->withHeader('X-Test-Header', 'Test'))
        );

        $pendingRequest->post('https://laravel.example', [
            'laravel' => 'framework',
            'whole_number_float' => 1.0,
        ]);

        $this->factory->assertSent(function (Request $request) {
            return
                $request->url() === 'https://laravel.example'
                && $request->hasHeader('X-Test-Header', 'Test')
                && $request->data() === [
                    'laravel' => 'framework',
                    'whole_number_float' => 1.0,
                ];
        });
    }

    public function testMiddlewareCanBePrependedAheadOfGlobalAndRequestMiddleware(): void
    {
        $order = [];
        $middleware = static function (string $name) use (&$order): callable {
            return static function (callable $handler) use (&$order, $name): callable {
                return static function (RequestInterface $request, array $options) use ($handler, &$order, $name): PromiseInterface {
                    $order[] = $name;

                    return $handler($request, $options);
                };
            };
        };

        $this->factory
            ->globalMiddleware($middleware('global'))
            ->fake();

        $this->factory
            ->withMiddleware($middleware('appended'))
            ->withRequestMiddleware(static function (RequestInterface $request) use (&$order): RequestInterface {
                $order[] = 'request';

                return $request;
            })
            ->prependMiddleware($middleware('prepended'))
            ->get('https://example.test');

        $this->assertSame(['prepended', 'global', 'appended', 'request'], $order);
    }

    public function testRequestAttributesCanBeReadFromThePendingRequest(): void
    {
        $pendingRequest = (new PendingRequest)
            ->withAttributes(['trace' => 'request-1'])
            ->withAttributes(['tags' => ['api']]);

        $this->assertSame([
            'trace' => 'request-1',
            'tags' => ['api'],
        ], $pendingRequest->attributes());
    }

    public function testUnboundPendingRequestContainerResolutionsAreFresh(): void
    {
        $container = new Container;
        $first = $container->make(PendingRequest::class)->withAttributes(['trace' => 'request-1']);
        $second = $container->make(PendingRequest::class);

        $this->assertNotSame($first, $second);
        $this->assertSame([], $second->attributes());
    }

    public function testBeforeSendingBodyReplacementInvalidatesLogicalRequestData(): void
    {
        $laterCallbackData = null;
        $stubData = null;
        $replacement = ['replaced' => true];

        $this->factory->fake(function (Request $request) use (&$stubData) {
            $stubData = $request->data();

            return $this->factory::response();
        });

        $this->factory
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withBody(
                Utils::streamFor('{"replaced":true}')
            ))
            ->beforeSending(function (Request $request) use (&$laterCallbackData): void {
                $laterCallbackData = $request->data();
            })
            ->post('https://example.test', ['original' => true]);

        $this->assertSame($replacement, $laterCallbackData);
        $this->assertSame($replacement, $stubData);
        $this->factory->assertSent(fn (Request $request) => $request->data() === $replacement
            && $request->body() === '{"replaced":true}');
    }

    public function testBeforeSendingBodyReplacementPreparesHeadersFromTheFinalBody(): void
    {
        $this->factory->fake();

        $this->factory
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withBody(
                Utils::streamFor('x')
            ))
            ->post('https://example.test', ['original' => true]);

        $this->factory->assertSent(fn (Request $request) => $request->body() === 'x'
            && $request->header('Content-Length') === ['1']);
    }

    public function testPreparedBodyTrackingIsGatedAndHiddenFromBeforeSendingCallbacks(): void
    {
        $withoutMiddleware = new PreparedBodyTrackingPendingRequest($this->factory);
        $withoutMiddleware->buildHandlerStack();

        $this->assertSame(0, $withoutMiddleware->preparedBodyHandlerBuilds);

        $middlewareOptions = null;
        $callbackOptions = null;

        $withMiddleware = new PreparedBodyTrackingPendingRequest($this->factory);
        $withMiddleware
            ->stub(fn () => Factory::response())
            ->withMiddleware(function (callable $handler) use (&$middlewareOptions): callable {
                return function (RequestInterface $request, array $options) use ($handler, &$middlewareOptions): PromiseInterface {
                    $middlewareOptions = $options;

                    return $handler($request, $options);
                };
            })
            ->beforeSending(function (Request $request, array $options) use (&$callbackOptions): void {
                $callbackOptions = $options;
            })
            ->post('https://example.test', ['original' => true]);

        $this->assertSame(1, $withMiddleware->preparedBodyHandlerBuilds);
        $this->assertArrayHasKey('hypervel_prepared_body', $middlewareOptions);
        $this->assertArrayNotHasKey('hypervel_prepared_body', $callbackOptions);
    }

    public function testBeforeSendingHeaderChangePreservesExactLogicalRequestData(): void
    {
        $payload = [
            'whole_number_float' => 1.0,
            'enabled' => true,
        ];

        $this->factory->fake();

        $this->factory
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withHeader('X-Test', 'yes'))
            ->post('https://example.test', $payload);

        $this->factory->assertSent(fn (Request $request) => $request->data() === $payload
            && $request->hasHeader('X-Test', 'yes'));
    }

    public function testBeforeSendingHeaderChangePreservesExactLogicalFormData(): void
    {
        $payload = [
            'count' => 1,
            'enabled' => true,
        ];

        $this->factory->fake();

        $this->factory
            ->asForm()
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withHeader('X-Test', 'yes'))
            ->post('https://example.test', $payload);

        $this->factory->assertSent(fn (Request $request) => $request->data() === $payload);
    }

    public function testRequestMiddlewareBodyReplacementInvalidatesLogicalRequestData(): void
    {
        $laterCallbackData = null;
        $stubData = null;
        $replacement = ['middleware' => true];

        $this->factory->fake(function (Request $request) use (&$stubData) {
            $stubData = $request->data();

            return $this->factory::response();
        });

        $this->factory
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withBody(
                Utils::streamFor('{"middleware":true}')
            ))
            ->beforeSending(function (Request $request) use (&$laterCallbackData): void {
                $laterCallbackData = $request->data();
            })
            ->post('https://example.test', ['original' => true]);

        $this->assertSame($replacement, $laterCallbackData);
        $this->assertSame($replacement, $stubData);
        $this->factory->assertSent(fn (Request $request) => $request->data() === $replacement
            && $request->body() === '{"middleware":true}');
    }

    public function testRequestMiddlewareBodyReplacementPreparesHeadersFromTheFinalBody(): void
    {
        $this->factory->fake();

        $this->factory
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withBody(
                Utils::streamFor('x')
            ))
            ->post('https://example.test', ['original' => true]);

        $this->factory->assertSent(fn (Request $request) => $request->body() === 'x'
            && $request->header('Content-Length') === ['1']);
    }

    public function testBodyPreparationPreservesCallerSuppliedContentLength(): void
    {
        $this->factory->fake();

        $this->factory
            ->withHeader('Content-Length', '17')
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withBody(
                Utils::streamFor('x')
            ))
            ->post('https://example.test', ['original' => true]);

        $this->factory->assertSent(fn (Request $request) => $request->body() === 'x'
            && $request->header('Content-Length') === ['17']);
    }

    public function testBodyPreparationRunsAgainForRedirectedRequests(): void
    {
        $requests = [];

        $response = $this->factory
            ->setHandler(function (RequestInterface $request) use (&$requests): PromiseInterface {
                $requests[] = $request;

                return Create::promiseFor(count($requests) === 1
                    ? new Psr7Response(307, ['Location' => '/redirected'])
                    : new Psr7Response(200));
            })
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withBody(
                Utils::streamFor('x')
            ))
            ->post('https://example.test/original', ['original' => true]);

        $this->assertTrue($response->successful());
        $this->assertCount(2, $requests);

        foreach ($requests as $request) {
            $this->assertSame('x', (string) $request->getBody());
            $this->assertSame('1', $request->getHeaderLine('Content-Length'));
        }
    }

    public function testPriorSendsOptionTracksMixedRedirectsAndSynchronousRetries(): void
    {
        $attempt = 0;
        $observedCounts = [];

        $response = $this->factory
            ->withMiddleware(function (callable $handler) use (&$observedCounts): callable {
                return function (RequestInterface $request, array $options) use ($handler, &$observedCounts): PromiseInterface {
                    $observedCounts[] = [
                        'prior_sends' => $options[PendingRequest::PRIOR_SENDS_OPTION],
                        'redirect_count' => $options['__redirect_count'] ?? null,
                    ];

                    return $handler($request, $options);
                };
            })
            ->setHandler(function () use (&$attempt): PromiseInterface {
                ++$attempt;

                return Create::promiseFor(match ($attempt) {
                    1 => new Psr7Response(307, ['Location' => '/redirected']),
                    2 => new Psr7Response(500),
                    default => new Psr7Response(200),
                });
            })
            ->retry(2, 0)
            ->get('https://example.test/original');

        $this->assertTrue($response->successful());
        $this->assertSame([
            ['prior_sends' => 0, 'redirect_count' => null],
            ['prior_sends' => 0, 'redirect_count' => 1],
            ['prior_sends' => 2, 'redirect_count' => null],
        ], $observedCounts);
    }

    public function testPriorSendsOptionTracksMixedRedirectsAndAsynchronousRetries(): void
    {
        $attempt = 0;
        $observedCounts = [];

        $response = $this->factory
            ->withMiddleware(function (callable $handler) use (&$observedCounts): callable {
                return function (RequestInterface $request, array $options) use ($handler, &$observedCounts): PromiseInterface {
                    $observedCounts[] = [
                        'prior_sends' => $options[PendingRequest::PRIOR_SENDS_OPTION],
                        'redirect_count' => $options['__redirect_count'] ?? null,
                    ];

                    return $handler($request, $options);
                };
            })
            ->setHandler(function () use (&$attempt): PromiseInterface {
                ++$attempt;

                return Create::promiseFor(match ($attempt) {
                    1 => new Psr7Response(307, ['Location' => '/redirected']),
                    2 => new Psr7Response(500),
                    default => new Psr7Response(200),
                });
            })
            ->async()
            ->retry(2, 0)
            ->get('https://example.test/original')
            ->wait();

        $this->assertTrue($response->successful());
        $this->assertSame([
            ['prior_sends' => 0, 'redirect_count' => null],
            ['prior_sends' => 0, 'redirect_count' => 1],
            ['prior_sends' => 2, 'redirect_count' => null],
        ], $observedCounts);
    }

    public function testPriorSendsOptionResetsWhenPendingRequestIsReused(): void
    {
        $observedPriorSends = [];

        $pendingRequest = $this->factory
            ->withMiddleware(function (callable $handler) use (&$observedPriorSends): callable {
                return function (RequestInterface $request, array $options) use ($handler, &$observedPriorSends): PromiseInterface {
                    $observedPriorSends[] = $options[PendingRequest::PRIOR_SENDS_OPTION];

                    return $handler($request, $options);
                };
            })
            ->setHandler(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200)));

        $pendingRequest->get('https://example.test/first');
        $pendingRequest->get('https://example.test/second');

        $this->assertSame([0, 0], $observedPriorSends);
    }

    public function testReusedPendingRequestReleasesEarlierUploadStreams(): void
    {
        $pendingRequest = $this->factory->setHandler(fn (): PromiseInterface => Create::promiseFor(new Psr7Response(200)));

        $first = fopen('php://temp', 'r+');
        $pendingRequest->attach('file', $first, 'first.txt')->post('https://example.test/upload');

        $second = fopen('php://temp', 'r+');
        $pendingRequest->attach('file', $second, 'second.txt')->post('https://example.test/upload');

        $this->assertFalse(is_resource($first));
        $this->assertTrue(is_resource($second));

        $pendingRequest->asJson()->post('https://example.test/json', ['ok' => true]);

        $this->assertFalse(is_resource($second));
    }

    public function testWrappingAttachedResourcesLeavesReferencedCallerPartsUnchanged(): void
    {
        $this->factory->fake();

        $resource = fopen('php://temp', 'r+');
        fwrite($resource, 'attachment-contents');
        $parts = [['name' => 'file', 'contents' => &$resource, 'filename' => 'file.txt']];

        $this->factory->asMultipart()->post('http://foo.com/upload', $parts);

        $this->assertTrue(is_resource($resource));
        $this->factory->assertSent(fn (Request $request): bool => $request->hasFile('file', 'attachment-contents', 'file.txt'));
    }

    public function testGlobalRequestMiddlewareBodyReplacementInvalidatesLogicalRequestData(): void
    {
        $stubData = null;

        $this->factory->fake(function (Request $request) use (&$stubData) {
            $stubData = $request->data();

            return $this->factory::response();
        });
        $this->factory->globalRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withBody(
            Utils::streamFor('{"global":true}')
        ));

        $this->factory->post('https://example.test', ['original' => true]);

        $this->assertSame(['global' => true], $stubData);
        $this->factory->assertSent(fn (Request $request) => $request->data() === ['global' => true]);
    }

    public function testRequestMiddlewareBodyReplacementInvalidatesMultipartMetadata(): void
    {
        $this->factory->fake();

        $this->factory
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->withBody(
                Utils::streamFor('replacement')
            ))
            ->attach('photo', 'contents', 'photo.jpg')
            ->post('https://example.test');

        $this->factory->assertSent(fn (Request $request) => ! $request->hasFile('photo')
            && $request->body() === 'replacement');
    }

    public function testRequestDataRejectsScalarJsonAfterBodyReplacement(): void
    {
        $this->factory->fake();

        $this->factory
            ->beforeSending(fn (Request $request): RequestInterface => $request->toPsrRequest()->withBody(
                Utils::streamFor('1')
            ))
            ->post('https://example.test', ['original' => true]);

        /** @var Request $request */
        $request = $this->factory->recorded()->first()[0];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The request JSON body must decode to an array.');

        $request->data();
    }

    public function testBodyReplacementInvalidationDoesNotLeakAcrossRetries(): void
    {
        $attempt = 0;
        $payload = ['whole_number_float' => 1.0];

        $this->factory->fake([
            '*' => $this->factory->sequence()
                ->push([], 500)
                ->push([], 200),
        ]);

        $this->factory
            ->beforeSending(function (Request $request) use (&$attempt): RequestInterface {
                ++$attempt;

                return $attempt === 1
                    ? $request->toPsrRequest()->withBody(Utils::streamFor('{"first":true}'))
                    : $request->toPsrRequest();
            })
            ->retry(2, 0)
            ->post('https://example.test', $payload);

        $recorded = $this->factory->recorded()->values();

        $this->assertSame(['first' => true], $recorded[0][0]->data());
        $this->assertSame($payload, $recorded[1][0]->data());
    }

    public function testSslCertificateErrorsConvertedToConnectionException(): void
    {
        $this->factory->fake(function (): never {
            $request = new GuzzleRequest('HEAD', 'https://ssl-error.hypervel.example');

            throw new GuzzleRequestException(
                'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
                $request
            );
        });

        $this->expectExceptionObject(new ConnectionException('cURL error 60: SSL certificate problem: unable to get local issuer certificate'));

        $this->factory->head('https://ssl-error.hypervel.example');
    }

    public function testConnectExceptionIsConvertedToConnectionExceptionEvenWhenWithoutFactory(): void
    {
        $this->expectExceptionObject(new ConnectionException('cURL error 60: SSL certificate problem'));

        $pendingRequest = new PendingRequest;

        $pendingRequest->setHandler(function (): never {
            throw new ConnectException(
                'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
                new GuzzleRequest('HEAD', 'https://ssl-error.hypervel.example')
            );
        });

        $pendingRequest->head('https://ssl-error.hypervel.example');
    }

    public function testRequestExceptionWithoutResponseIsConvertedToConnectionExceptionEvenWhenWithoutFactory(): void
    {
        $this->expectExceptionObject(new ConnectionException('cURL error 28: Operation timed out'));

        $pendingRequest = new PendingRequest;

        $pendingRequest->setHandler(function (): never {
            throw new GuzzleRequestException(
                'cURL error 28: Operation timed out',
                new GuzzleRequest('GET', 'https://timeout.hypervel.example')
            );
        });

        $pendingRequest->get('https://timeout.hypervel.example');
    }

    public function testRequestExceptionWithResponseIsConvertedToConnectionExceptionEvenWhenWithoutFactory(): void
    {
        $this->expectExceptionObject(new ConnectionException('cURL error 28: Operation timed out'));

        $pendingRequest = new PendingRequest;

        $pendingRequest->setHandler(function (): never {
            $message = 'cURL error 28: Operation timed out';
            $request = new GuzzleRequest('GET', 'https://timeout.hypervel.example');
            $response = new Psr7Response(301);

            throw new ResponseException($message, $request, $response);
        });

        $pendingRequest->get('https://timeout.hypervel.example');
    }

    public function testTooManyRedirectsExceptionIsConvertedToConnectionExceptionEvenWhenWithoutFactory(): void
    {
        $this->expectExceptionObject(new ConnectionException('Maximum number of redirects (5) exceeded'));

        $pendingRequest = new PendingRequest;

        $pendingRequest->setHandler(function (): never {
            throw new TooManyRedirectsException(
                'Maximum number of redirects (5) exceeded',
                new GuzzleRequest('GET', 'https://redirect.hypervel.example'),
                new Psr7Response(301)
            );
        });

        $pendingRequest->maxRedirects(5)->get('https://redirect.hypervel.example');
    }

    public function testTooManyRedirectsExceptionConvertedToConnectionException(): void
    {
        $this->factory->fake(function (): never {
            $request = new GuzzleRequest('GET', 'https://redirect.hypervel.example');
            $response = new Psr7Response(301, ['Location' => 'https://redirect2.hypervel.example']);

            throw new TooManyRedirectsException(
                'Maximum number of redirects (5) exceeded',
                $request,
                $response
            );
        });

        $this->expectExceptionObject(new ConnectionException('Maximum number of redirects (5) exceeded'));

        $this->factory->maxRedirects(5)->get('https://redirect.hypervel.example');
    }

    public function testTooManyRedirectsWithFakedRedirectChain(): void
    {
        $this->factory->fake([
            '1.example.com' => $this->factory::response(null, 301, ['Location' => 'https://2.example.com']),
            '2.example.com' => $this->factory::response(null, 301, ['Location' => 'https://3.example.com']),
            '3.example.com' => $this->factory::response('', 200),
        ]);

        $this->expectException(ConnectionException::class);

        $this->factory->maxRedirects(1)->get('https://1.example.com');
    }

    public function testRequestExceptionIsNotThrownIfThePendingRequestIsSetToThrowOnFailureButTheResponseIsSuccessful(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['success'], 200),
        ]);

        $response = $this->factory
            ->throw()
            ->get('http://foo.com/get');

        $this->assertSame(200, $response->status());
    }

    public function testRequestExceptionIsThrownIfThePendingRequestIsSetToThrowOnFailure(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        try {
            $this->factory
                ->throw()
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsThrownIfTheThrowIfOnThePendingRequestIsSetToTrueOnFailure(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        try {
            $this->factory
                ->throwIf(true)
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownIfTheThrowIfOnThePendingRequestIsSetToFalseOnFailure(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->throwIf(false)
            ->get('http://foo.com/get');

        $this->assertSame(403, $response->status());
    }

    public function testPendingRequestExceptionIsThrownWhenUnlessConditionIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $this->expectException(RequestException::class);

        $this->factory->throwUnless(false)->get('http://foo.com/api');
    }

    public function testPendingRequestExceptionIsNotThrownWhenUnlessConditionIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['result' => ['foo' => 'bar']], 400),
        ]);

        $response = $this->factory->throwUnless(true)->get('http://foo.com/api');

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testRequestExceptionIsThrownIfTheThrowIfClosureOnThePendingRequestReturnsTrue(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        $hitThrowCallback = false;

        try {
            $this->factory
                ->throwIf(function ($response) {
                    $this->assertInstanceOf(Response::class, $response);
                    $this->assertSame(403, $response->status());

                    return true;
                }, function ($response, $e) use (&$hitThrowCallback) {
                    $this->assertInstanceOf(Response::class, $response);
                    $this->assertSame(403, $response->status());

                    $this->assertInstanceOf(RequestException::class, $e);
                    $hitThrowCallback = true;
                })
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
        $this->assertTrue($hitThrowCallback);
    }

    public function testRequestExceptionIsNotThrownIfTheThrowIfClosureOnThePendingRequestReturnsFalse(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $hitThrowCallback = false;

        $response = $this->factory
            ->throwIf(function ($response) {
                $this->assertInstanceOf(Response::class, $response);
                $this->assertSame(403, $response->status());

                return false;
            }, function ($response, $e) use (&$hitThrowCallback) {
                $hitThrowCallback = true;
            })
            ->get('http://foo.com/get');

        $this->assertSame(403, $response->status());
        $this->assertFalse($hitThrowCallback);
    }

    #[DataProvider('throwCallbackProvider')]
    public function testPendingRequestAcceptsSupportedThrowCallables(callable $callback): void
    {
        HttpClientCallableStub::reset();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        try {
            $this->factory->throw($callback)->get('http://foo.com/get');
            $this->fail('The request exception was not thrown.');
        } catch (RequestException) {
            $this->assertSame(1, HttpClientCallableStub::$throwCalls);
        }
    }

    public static function throwCallbackProvider(): array
    {
        return [
            'string' => [HttpClientCallableStub::class . '::handleThrow'],
            'array' => [[HttpClientCallableStub::class, 'handleThrow']],
        ];
    }

    #[DataProvider('throwConditionProvider')]
    public function testPendingRequestAcceptsSupportedThrowConditionCallables(callable $condition): void
    {
        HttpClientCallableStub::reset();

        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $this->expectException(RequestException::class);

        $this->factory->throwIf($condition)->get('http://foo.com/get');
    }

    public static function throwConditionProvider(): array
    {
        return [
            'string' => [HttpClientCallableStub::class . '::shouldThrow'],
            'array' => [[HttpClientCallableStub::class, 'shouldThrow']],
        ];
    }

    public function testPendingRequestThrowUnlessEvaluatesCallableConditionAndForwardsCallback(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $callbackCalled = false;

        try {
            $this->factory->throwUnless(
                condition: fn (Response $response) => $response->status() === 200,
                callback: function () use (&$callbackCalled): void {
                    $callbackCalled = true;
                },
            )->get('http://foo.com/get');
            $this->fail('The request exception was not thrown.');
        } catch (RequestException) {
            $this->assertTrue($callbackCalled);
        }

        $response = $this->factory->throwUnless(
            fn (Response $response) => $response->status() === 403,
        )->get('http://foo.com/get');

        $this->assertSame(403, $response->status());
    }

    public function testRequestExceptionIsThrownIfTheThrowUnlessClosureOnThePendingRequestReturnsFalse(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        try {
            $this->factory
                ->throwUnless(function (Response $response): bool {
                    $this->assertInstanceOf(Response::class, $response);
                    $this->assertSame(403, $response->status());

                    return false;
                })
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownIfTheThrowUnlessClosureOnThePendingRequestReturnsTrue(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $response = $this->factory
            ->throwUnless(function (Response $response): bool {
                $this->assertInstanceOf(Response::class, $response);
                $this->assertSame(403, $response->status());

                return true;
            })
            ->get('http://foo.com/get');

        $this->assertSame(403, $response->status());
    }

    public function testRequestExceptionIsThrownWithCallbackIfThePendingRequestIsSetToThrowOnFailure(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['error'], 403),
        ]);

        $exception = null;

        $flag = false;

        try {
            $this->factory
                ->throw(function ($exception) use (&$flag) {
                    $flag = true;
                })
                ->get('http://foo.com/get');
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertTrue($flag);

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsThrownIfTheRequestFails(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throw();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsThrownWithCallbackIfTheRequestFails(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        $flag = false;

        try {
            $this->factory->get('http://foo.com/api')->throw(function () use (&$flag) {
                $flag = true;
            });
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertTrue($flag);

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownIfTheRequestDoesNotFail(): void
    {
        $this->factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $this->factory->get('http://foo.com/api')->throw();

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testRequestExceptionIsThrowIfConditionIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwIf(true);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownIfConditionIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['result' => ['foo' => 'bar']], 400),
        ]);

        $response = $this->factory->get('http://foo.com/api')->throwIf(false);

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testRequestExceptionIsThrownWhenUnlessConditionIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwUnless(false);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownWhenUnlessConditionIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['result' => ['foo' => 'bar']], 400),
        ]);

        $response = $this->factory->get('http://foo.com/api')->throwUnless(true);

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testRequestExceptionIsThrowIfConditionClosureIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        $hitThrowCallback = false;

        try {
            $this->factory->get('http://foo.com/api')->throwIf(function ($response) {
                $this->assertSame(400, $response->status());

                return true;
            }, function ($response, $e) use (&$hitThrowCallback) {
                $this->assertSame(400, $response->status());
                $this->assertInstanceOf(RequestException::class, $e);

                $hitThrowCallback = true;
            });
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
        $this->assertTrue($hitThrowCallback);
    }

    public function testRequestExceptionIsNotThrownIfConditionClosureIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['result' => ['foo' => 'bar']], 400),
        ]);

        $hitThrowCallback = false;

        $response = $this->factory->get('http://foo.com/api')->throwIf(function ($response) {
            $this->assertSame(400, $response->status());

            return false;
        }, function ($response, $e) use (&$hitThrowCallback) {
            $hitThrowCallback = true;
        });

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
        $this->assertFalse($hitThrowCallback);
    }

    public function testResponseThrowConditionsForwardNamedCallbacks(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $response = $this->factory->get('http://foo.com/api');
        $throwIfCallbackCalled = false;

        try {
            $response->throwIf(
                condition: true,
                callback: function () use (&$throwIfCallbackCalled): void {
                    $throwIfCallbackCalled = true;
                },
            );
            $this->fail('The request exception was not thrown.');
        } catch (RequestException) {
            $this->assertTrue($throwIfCallbackCalled);
        }

        $throwUnlessCallbackCalled = false;

        try {
            $response->throwUnless(
                condition: false,
                callback: function () use (&$throwUnlessCallbackCalled): void {
                    $throwUnlessCallbackCalled = true;
                },
            );
            $this->fail('The request exception was not thrown.');
        } catch (RequestException) {
            $this->assertTrue($throwUnlessCallbackCalled);
        }
    }

    public function testRequestExceptionIsThrownWhenUnlessConditionClosureIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwUnless(function (Response $response): bool {
                $this->assertSame(400, $response->status());

                return false;
            });
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownWhenUnlessConditionClosureIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response(['result' => ['foo' => 'bar']], 400),
        ]);

        $response = $this->factory->get('http://foo.com/api')->throwUnless(function (Response $response): bool {
            $this->assertSame(400, $response->status());

            return true;
        });

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
    }

    public function testRequestExceptionIsThrownIfStatusCodeIsSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwIfStatus(400);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsThrownIfStatusCodeIsSatisfiedWithClosure(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwIfStatus(fn ($status) => $status === 400);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsNotThrownIfStatusCodeIsNotSatisfied(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 400),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwIfStatus(500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);
    }

    public function testThrowIfStatusWorksWithNonErrorStatusCodes(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 201),
        ]);

        try {
            $this->factory->get('http://foo.com/api')->throwIfStatus(201);
            $this->fail('The request exception was not thrown.');
        } catch (RequestException $exception) {
            $this->assertSame(201, $exception->response->status());
        }

        $this->expectException(RequestException::class);

        $this->factory->get('http://foo.com/api')->throwIfStatus(fn ($status) => $status === 201);
    }

    public function testRequestExceptionIsThrownUnlessStatusCodeIsSatisfied(): void
    {
        $this->factory->fake([
            'http://foo.com/api/400' => $this->factory::response('', 400),
            'http://foo.com/api/408' => $this->factory::response('', 408),
            'http://foo.com/api/500' => $this->factory::response('', 500),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/400')->throwUnlessStatus(500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        $this->factory->fake([
            'http://foo.com/api/400' => $this->factory::response('', 400),
            'http://foo.com/api/408' => $this->factory::response('', 408),
            'http://foo.com/api/500' => $this->factory::response('', 500),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/400')->throwUnlessStatus(fn ($status) => $status === 500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/408')->throwUnlessStatus(500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/500')->throwUnlessStatus(500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/500')->throwUnlessStatus(fn ($status) => $status === 500);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);
    }

    public function testThrowUnlessStatusWorksWithNonErrorStatusCodes(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('', 201),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwUnlessStatus(200);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwUnlessStatus(201);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api')->throwUnlessStatus(fn ($status) => $status === 200);
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testRequestExceptionIsThrownIfIsClientError(): void
    {
        $this->factory->fake([
            'http://foo.com/api/400' => $this->factory::response('', 400),
            'http://foo.com/api/408' => $this->factory::response('', 408),
            'http://foo.com/api/500' => $this->factory::response('', 500),
            'http://foo.com/api/504' => $this->factory::response('', 504),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/400')->throwIfClientError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/408')->throwIfClientError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/500')->throwIfClientError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/504')->throwIfClientError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);
    }

    public function testRequestExceptionIsThrownIfIsServerError(): void
    {
        $this->factory->fake([
            'http://foo.com/api/400' => $this->factory::response('', 400),
            'http://foo.com/api/408' => $this->factory::response('', 408),
            'http://foo.com/api/500' => $this->factory::response('', 500),
            'http://foo.com/api/504' => $this->factory::response('', 504),
        ]);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/400')->throwIfServerError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/408')->throwIfServerError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNull($exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/500')->throwIfServerError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);

        $exception = null;

        try {
            $this->factory->get('http://foo.com/api/504')->throwIfServerError();
        } catch (RequestException $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception);
        $this->assertInstanceOf(RequestException::class, $exception);
    }

    public function testItCanEnforceFaking(): void
    {
        $this->factory->preventStrayRequests();
        $this->factory->fake(['https://vapor.laravel.com' => Factory::response('ok', 200)]);
        $this->factory->fake(['https://forge.laravel.com' => Factory::response('ok', 200)]);

        $responses = [];
        $responses[] = $this->factory->get('https://vapor.laravel.com')->body();
        $responses[] = $this->factory->get('https://forge.laravel.com')->body();
        $this->assertSame(['ok', 'ok'], $responses);

        $this->expectExceptionObject(new StrayRequestException('https://laravel.com'));

        $this->factory->get('https://laravel.com');
    }

    public function testSynchronousStrayRequestsAreNotRecorded(): void
    {
        $this->factory->record()->preventStrayRequests();

        try {
            $this->factory->get('https://example.com');
            $this->fail('StrayRequestException was not thrown.');
        } catch (StrayRequestException) {
            $this->factory->assertNothingSent();
        }
    }

    public function testPreventingStrayRequests(): void
    {
        $this->assertFalse($this->factory->preventingStrayRequests());

        $this->factory->preventStrayRequests();

        $this->assertTrue($this->factory->preventingStrayRequests());
    }

    public function testAllowingStrayRequestUrls(): void
    {
        $this->assertFalse($this->factory->preventingStrayRequests());
        $this->assertTrue($this->factory->isAllowedRequestUrl('127.0.0.1'));

        $this->factory->preventStrayRequests();
        $this->assertFalse($this->factory->isAllowedRequestUrl('127.0.0.1'));
        $this->factory->allowStrayRequests([
            '127.0.0.1',
        ]);

        $this->assertTrue($this->factory->preventingStrayRequests());
        $this->assertTrue($this->factory->isAllowedRequestUrl('127.0.0.1'));
    }

    public function testItCanAddAuthorizationHeaderIntoRequestUsingBeforeSendingCallback(): void
    {
        $this->factory->fake();

        $this->factory->beforeSending(function (Request $request) {
            $requestLine = sprintf(
                '%s %s HTTP/%s',
                $request->toPsrRequest()->getMethod(),
                $request->toPsrRequest()->getUri()->withScheme('')->withHost(''),
                $request->toPsrRequest()->getProtocolVersion()
            );

            return $request->toPsrRequest()->withHeader('Authorization', 'Bearer ' . $requestLine);
        })->get('http://foo.com/json');

        $this->factory->assertSent(function (Request $request) {
            return
                $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Authorization', 'Bearer GET /json HTTP/1.1');
        });
    }

    public function testItCanSetAllowMaxRedirects(): void
    {
        $request = new PendingRequest($this->factory);

        $request = $request->withOptions(['allow_redirects' => ['max' => 5, 'strict' => true]]);

        $this->assertSame(
            [
                'connect_timeout' => 10,
                'crypto_method' => 33,
                'http_errors' => false,
                'timeout' => 30,
                'allow_redirects' => ['max' => 5, 'strict' => true],
            ],
            $request->getOptions()
        );

        $request = $request->maxRedirects(10);

        $this->assertSame(
            [
                'connect_timeout' => 10,
                'crypto_method' => 33,
                'http_errors' => false,
                'timeout' => 30,
                'allow_redirects' => ['max' => 10, 'strict' => true],
            ],
            $request->getOptions()
        );
    }

    public function testMaxRedirectsReenablesRedirectsWithoutDeprecation(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }, E_DEPRECATED);

        try {
            $request = (new PendingRequest($this->factory))
                ->withoutRedirecting()
                ->maxRedirects(3);

            $this->assertSame(['max' => 3], $request->getOptions()['allow_redirects']);
        } finally {
            restore_error_handler();
        }
    }

    public function testWithoutRedirectingDisablesAConfiguredRedirectLimit(): void
    {
        $request = (new PendingRequest($this->factory))
            ->maxRedirects(3)
            ->withoutRedirecting();

        $this->assertFalse($request->getOptions()['allow_redirects']);
    }

    public function testMaxRedirectsReplacesTheBooleanEnabledForm(): void
    {
        $request = (new PendingRequest($this->factory))
            ->withOptions(['allow_redirects' => true])
            ->maxRedirects(3);

        $this->assertSame(['max' => 3], $request->getOptions()['allow_redirects']);
    }

    public function testPreventDuplicatedContentType(): void
    {
        $client = $this->factory->asJson();

        $this->assertSame('application/json', Arr::get($client->getOptions(), 'headers.Content-Type'));

        $client->asJson();
        $client->asJson();

        $this->assertSame('application/json', Arr::get($client->getOptions(), 'headers.Content-Type'));

        $client->contentType('foo');

        $this->assertSame('foo', Arr::get($client->getOptions(), 'headers.Content-Type'));
    }

    public function testItCanSubstituteUrlParams(): void
    {
        $this->factory->fake();

        $this->factory->withUrlParameters([
            'endpoint' => 'https://laravel.com',
            'page' => 'docs',
            'version' => '9.x',
            'thing' => 'validation',
        ])->get('{+endpoint}/{page}/{version}/{thing}');

        $this->factory->assertSent(function (Request $request) {
            return $request->url() === 'https://laravel.com/docs/9.x/validation';
        });
    }

    public function testUrlParametersAreMergedAcrossCalls(): void
    {
        $this->factory->fake();

        $this->factory
            ->withUrlParameters(['endpoint' => 'https://hypervel.org', 'page' => 'docs', 1 => 'v1'])
            ->withUrlParameters(['page' => 'blog', 'post' => 'release'])
            ->get('{+endpoint}/{1}/{page}/{post}');

        $this->factory->assertSent(
            fn (Request $request): bool => $request->url() === 'https://hypervel.org/v1/blog/release'
        );
    }

    public function testEncodedLiteralBracesArePreservedAlongsideUrlParameters(): void
    {
        $this->factory->fake();

        $this->factory
            ->withUrlParameters(['resource' => 'users'])
            ->get('https://example.test/{resource}?q=%7Bfoo%7D');

        $this->factory->assertSent(
            fn (Request $request) => $request->url() === 'https://example.test/users?q=%7Bfoo%7D'
        );
    }

    public function testTheTransferStatsAreCustomizable(): void
    {
        $onStatsFunctionCalled = false;

        $client = Double::for(ClientInterface::class)->strict();
        $client->expects('request')
            ->with('GET', 'https://example.com', Argument::type('array'))
            ->resolves(function ($method, $url, $options) {
                $options['on_stats'](new TransferStats(
                    new GuzzleRequest($method, $url),
                    new Psr7Response(200, [], 'ok'),
                    0.123,
                    null,
                    ['original' => 'value'],
                ));

                return new Psr7Response(200, [], 'ok');
            });

        $stats = (new PendingRequest($this->factory))
            ->setClient($client)
            ->withOptions([
                'on_stats' => function (TransferStats $stats) use (&$onStatsFunctionCalled) {
                    $onStatsFunctionCalled = true;

                    return new TransferStats(
                        $stats->getRequest(),
                        $stats->getResponse(),
                        $stats->getTransferTime(),
                        $stats->getHandlerErrorData(),
                        ['customized' => true],
                    );
                },
            ])
            ->get('https://example.com')
            ->handlerStats();

        $this->assertSame(['customized' => true], $stats);
        $this->assertTrue($onStatsFunctionCalled);
    }

    public function testStatsCallablesFollowOptionPrecedenceAndPreserveTheCollector(): void
    {
        $collector = new class {
            public array $requests = [];

            /**
             * Record the call without replacing the transfer statistics.
             */
            public function __invoke(TransferStats $stats): bool
            {
                $this->requests[] = $stats->getRequest()->getUri()->getPath();

                return true;
            }
        };
        $override = clone $collector;
        $this->factory->fake();
        $request = $this->factory->withOptions(['on_stats' => $collector]);
        $first = $request->get('https://example.test/first');
        $second = $request->send('GET', 'https://example.test/second', [
            'on_stats' => [$override, '__invoke'],
        ]);

        $this->assertSame(['/first'], $collector->requests);
        $this->assertSame(['/second'], $override->requests);
        $this->assertSame('/first', $first->effectiveUri()->getPath());
        $this->assertSame('/second', $second->effectiveUri()->getPath());
    }

    public function testTheTransferStatsAreCustomizableOnFake(): void
    {
        $onStatsFunctionCalled = false;

        $this->factory
            ->fake()
            ->withOptions([
                'on_stats' => function (TransferStats $stats) use (&$onStatsFunctionCalled) {
                    $onStatsFunctionCalled = true;
                },
            ])
            ->get('https://foo.bar')
            ->handlerStats();

        $this->assertTrue($onStatsFunctionCalled);
    }

    public function testItCanAddGlobalMiddleware(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::today());
        $requests = [];
        $responses = [];
        $this->factory->fake(function ($r) use (&$requests) {
            $requests[] = $r;

            CarbonImmutable::setTestNow(now()->addSeconds(6 * count($requests)));

            return $this->factory::response('expected content');
        });

        $this->factory->globalMiddleware(Middleware::mapRequest(function ($request) {
            // Test manipulating headers on outgoing request...
            return $request->withHeader('User-Agent', 'Hypervel Framework/1.0')
                ->withAddedHeader('shared', 'global')
                ->withHeader('list', ['item-1', 'item-2'])
                ->withAddedHeader('list', ['item-3']);
        }))->globalMiddleware(
            Middleware::mapResponse(function ($response) use (&$requests) {
                // Test adding headers in incoming response..
                return $response->withHeader('X-Count', (string) count($requests));
            })
        )->globalMiddleware(function ($handler) {
            // Test wrapping request in timing function...
            return function ($request, $options) use ($handler) {
                $startedAt = now();

                return $handler($request, $options)->then(function (ResponseInterface $response) use ($startedAt) {
                    return $response->withHeader('X-Duration', "{$startedAt->diffInSeconds(now())} seconds");
                });
            };
        });
        $responses[] = $this->factory->post('http://forge.hypervel.com');
        $responses[] = $this->factory->withHeader('shared', 'local')->post('http://vapor.hypervel.com');

        $this->assertCount(2, $requests);
        $this->assertCount(2, $responses);

        $this->assertSame(['Hypervel Framework/1.0'], $requests[0]->header('User-Agent'));
        $this->assertSame(['item-1', 'item-2', 'item-3'], $requests[0]->header('list'));
        $this->assertSame(['global'], $requests[0]->header('shared'));
        $this->assertSame('1', $responses[0]->header('X-Count'));
        $this->assertSame('6 seconds', $responses[0]->header('X-Duration'));

        $this->assertSame(['Hypervel Framework/1.0'], $requests[1]->header('User-Agent'));
        $this->assertSame(['item-1', 'item-2', 'item-3'], $requests[1]->header('list'));
        $this->assertSame(['local', 'global'], $requests[1]->header('shared'));
        $this->assertSame('2', $responses[1]->header('X-Count'));
        $this->assertSame('12 seconds', $responses[1]->header('X-Duration'));
    }

    public function testItCanAddGlobalRequestMiddleware(): void
    {
        $requests = [];
        $this->factory->fake(function ($r) use (&$requests) {
            $requests[] = $r;

            return Factory::response('expected content');
        });

        $this->factory->globalRequestMiddleware(function ($request) {
            return $request->withHeader('User-Agent', 'Laravel Framework/1.0');
        });
        $this->factory->post('http://forge.laravel.com');
        $this->factory->post('http://laravel.com');

        $this->assertSame(['Laravel Framework/1.0'], $requests[0]->header('User-Agent'));
        $this->assertSame(['Laravel Framework/1.0'], $requests[1]->header('User-Agent'));
    }

    public function testItCanAddGlobalResponseMiddleware(): void
    {
        $responses = [];
        $this->factory->fake(function ($r) use (&$request) {
            return Factory::response('expected content');
        });

        $this->factory->globalResponseMiddleware(function ($response) {
            return $response->withHeader('X-Foo', 'Bar');
        });
        $responses[] = $this->factory->post('http://forge.laravel.com');
        $responses[] = $this->factory->post('http://laravel.com');

        $this->assertSame('Bar', $responses[0]->header('X-Foo'));
        $this->assertSame('Bar', $responses[1]->header('X-Foo'));
    }

    public function testItCanGetTheGlobalMiddleware(): void
    {
        $this->factory->globalMiddleware($middleware = fn () => null);

        $this->assertEquals([$middleware], $this->factory->getGlobalMiddleware());
    }

    public function testItCanAddRequestMiddleware(): void
    {
        $requests = [];
        $this->factory->fake(function ($r) use (&$requests) {
            $requests[] = $r;

            return Factory::response('expected content');
        });

        $this->factory->withRequestMiddleware(function ($request) {
            return $request->withHeader('User-Agent', 'Laravel Framework/1.0');
        })->post('http://forge.laravel.com');
        $this->factory->post('http://laravel.com');

        $this->assertSame(['Laravel Framework/1.0'], $requests[0]->header('User-Agent'));
        $this->assertStringStartsWith('GuzzleHttp/', $requests[1]->header('User-Agent')[0]);
    }

    public function testItCanAddResponseMiddleware(): void
    {
        $responses = [];
        $this->factory->fake(function ($r) use (&$request) {
            return Factory::response('expected content');
        });

        $responses[] = $this->factory->withResponseMiddleware(function ($response) {
            return $response->withHeader('X-Foo', 'Bar');
        })->post('http://forge.laravel.com');
        $responses[] = $this->factory->post('http://laravel.com');

        $this->assertSame('Bar', $responses[0]->header('X-Foo'));
        $this->assertSame('', $responses[1]->header('X-Foo'));
    }

    public function testItReturnsResponse(): void
    {
        $this->factory->fake([
            '*' => $this->factory::response('expected content'),
        ]);

        $response = $this->factory->get('http://laravel.com');

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('expected content', $response->body());
    }

    public function testItCanReturnCustomResponseClass(): void
    {
        $factory = new CustomFactory;

        $factory->fake([
            '*' => $factory::response('expected content'),
        ]);

        $response = $factory->get('http://laravel.fake');

        $this->assertInstanceOf(TestResponse::class, $response);
        $this->assertSame('expected content', $response->body());
    }

    public function testItCanHaveGlobalDefaultValues(): void
    {
        $timeout = null;
        $allowRedirects = null;
        $headers = null;
        $this->factory->fake(function ($request, $options) use (&$timeout, &$allowRedirects, &$headers) {
            $timeout = $options['timeout'];
            $allowRedirects = $options['allow_redirects'];
            $headers = $request->headers();

            return $this->factory::response('');
        });

        $this->factory->get('https://laravel.com');
        $this->assertSame(30, $timeout);
        $this->assertSame(
            [
                'max' => 5,
                'protocols' => ['http', 'https'],
                'strict' => false,
                'referer' => false,
                'track_redirects' => false,
            ],
            $allowRedirects
        );
        $this->assertNull($headers['X-Foo'] ?? null);

        $this->factory->globalOptions([
            'timeout' => 5,
            'allow_redirects' => false,
            'headers' => [
                'X-Foo' => 'true',
            ],
        ]);

        $this->factory->get('https://laravel.com');
        $this->assertSame(5, $timeout);
        $this->assertFalse($allowRedirects);
        $this->assertSame(['true'], $headers['X-Foo']);

        $this->factory->globalOptions(fn () => [
            'timeout' => 10,
            'headers' => [
                'X-Foo' => 'false',
                'X-Bar' => 'true',
            ],
        ]);

        $this->factory->get('https://laravel.com');
        $this->assertSame(10, $timeout);
        $this->assertSame(
            [
                'max' => 5,
                'protocols' => ['http', 'https'],
                'strict' => false,
                'referer' => false,
                'track_redirects' => false,
            ],
            $allowRedirects
        );
        $this->assertSame(['false'], $headers['X-Foo']);
        $this->assertSame(['true'], $headers['X-Bar']);
    }

    public function testItCanCreatePendingRequest(): void
    {
        $this->assertInstanceOf(PendingRequest::class, $this->factory->createPendingRequest());
    }

    public function testRunConcurrentInCoroutine(): void
    {
        $this->factory->fake([
            'https://vapor.laravel.com' => $this->factory::response('foo', HttpResponse::HTTP_OK),
            'https://forge.laravel.com' => $this->factory::response('bar', HttpResponse::HTTP_OK),
        ]);

        $response = null;
        run(function () use (&$response) {
            $response = parallel([
                fn () => $this->factory->get('https://vapor.laravel.com'),
                fn () => $this->factory->get('https://forge.laravel.com'),
            ]);
        });

        $this->assertTrue($response[0]->body() === 'foo');
        $this->assertTrue($response[1]->body() === 'bar');
    }

    public function testRegisteredConnectionBuildsClient(): void
    {
        $this->factory->registerConnection('vapor');

        $client = $this->factory->connection('vapor')->buildClient();

        $this->assertInstanceOf(ClientInterface::class, $client);
    }

    public function testGetConnectionConfigReturnsConfigForRegisteredConnection(): void
    {
        $factory = new Factory;
        $factory->registerConnection('connection1');
        $factory->setConnectionConfig('connection1', ['key' => 'value']);

        $this->assertEquals(['key' => 'value'], $factory->getConnectionConfig('connection1'));
    }

    public function testGetEmptyConfigWhenConfigNotSet(): void
    {
        $factory = new Factory;

        $this->assertEquals([], $factory->getConnectionConfig('connection2'));
    }

    public function testAfterResponse(): void
    {
        $this->factory->fake([
            'http://200.com*' => $this->factory::response('OK'),
        ]);

        $response = $this->factory
            ->afterResponse(fn (Response $response): TestResponse => new TestResponse($response->toPsrResponse()))
            ->afterResponse(fn () => 'abc')
            ->afterResponse(function ($response, $request) {
                $this->assertInstanceOf(TestResponse::class, $response);
                $this->assertInstanceOf(Request::class, $request);
                $this->assertSame('http://200.com', (string) $request->url());
            })
            ->afterResponse(fn (Response $r) => new Response($r->toPsrResponse()->withBody(Utils::streamFor(strtolower($r->body())))))
            ->get('http://200.com');

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('ok', $response->body());
    }

    public function testAfterResponseWithThrows(): void
    {
        $this->factory->fake([
            'http://500.com*' => $this->factory::response('oh no', 500),
        ]);

        try {
            $this->factory->throw()
                ->afterResponse(fn ($response) => new TestResponse($response->toPsrResponse()))
                ->post('http://500.com');
        } catch (RequestException $e) {
            $this->assertInstanceOf(TestResponse::class, $e->response);
        }
    }

    public function testAfterResponseWithAsync(): void
    {
        $this->factory->fake([
            'http://200.com*' => $this->factory::response('OK', 200),
            'http://401.com*' => $this->factory::response('Unauthorized.', 401),
        ]);

        $requestReceived = null;

        $successful = $this->factory
            ->async()
            ->afterResponse(function (Response $response, Request $request) use (&$requestReceived) {
                $requestReceived = $request;

                return new TestResponse($response->toPsrResponse());
            })
            ->get('http://200.com')
            ->wait();

        $throwing = $this->factory
            ->async()
            ->throw()
            ->afterResponse(fn (Response $response) => new TestResponse($response->toPsrResponse()))
            ->get('http://401.com')
            ->wait();

        $failed = $this->factory
            ->async()
            ->afterResponse(fn (Response $response) => new TestResponse(
                $response->toPsrResponse()->withBody(Utils::streamFor('different'))
            ))
            ->get('http://401.com')
            ->wait();

        $this->assertInstanceOf(TestResponse::class, $successful);
        $this->assertInstanceOf(Request::class, $requestReceived);
        $this->assertSame('http://200.com', (string) $requestReceived->url());
        $this->assertInstanceOf(TestResponse::class, $failed);
        $this->assertSame('different', $failed->body());
        $this->assertInstanceOf(RequestException::class, $throwing);
        $this->assertInstanceOf(TestResponse::class, $throwing->response);
    }

    public function testWithoutTelescopeSetsOption(): void
    {
        $this->factory->fake();

        $request = $this->factory->withoutTelescope();

        $options = (fn () => $this->options)->call($request);

        $this->assertFalse($options['telescope_enabled']);
    }

    public function testTelescopeTagsAccumulateAcrossRequestOptions(): void
    {
        $this->factory->globalOptions(['telescope_tags' => [1 => 'global']]);
        $this->factory->registerConnection('billing', ['telescope_tags' => ['billing']]);
        $this->factory->fake(function (Request $request, array $options): PromiseInterface {
            $this->assertSame(['global', 'billing', 'stripe', 'charges', 'attempt'], $options['telescope_tags']);

            return Factory::response();
        });

        $this->factory->connection('billing')
            ->withTelescopeTags(['stripe'])
            ->withTelescopeTags([3 => 'charges'])
            ->withTelescopeTags([])
            ->send('GET', 'https://billing.test', ['telescope_tags' => [5 => 'attempt']]);
    }

    protected function getContainer(array $config = []): ContainerContract
    {
        $container = new \Hypervel\Container\Container;
        $container->instance(ContainerContract::class, $container);
        $container->instance('config', new ConfigRepository(['http_client' => $config]));

        return $container;
    }
}

class CustomFactory extends Factory
{
    protected function newPendingRequest(): PendingRequest
    {
        return new TestPendingRequest($this);
    }
}

class TrackingClientFactory extends Factory
{
    public ?HandlerStack $handlerStack = null;

    public ?CookieJar $cookies = null;

    public function createClient(HandlerStack $handlerStack, CookieJar $cookies): ClientInterface
    {
        $this->handlerStack = $handlerStack;
        $this->cookies = $cookies;

        return parent::createClient($handlerStack, $cookies);
    }
}

class HttpClientCallableStub
{
    public static int $throwCalls = 0;

    public static function handleThrow(Response $response, RequestException $exception): void
    {
        ++self::$throwCalls;
    }

    public static function shouldThrow(Response $response): bool
    {
        return $response->status() === 403;
    }

    public static function reset(): void
    {
        self::$throwCalls = 0;
    }
}

class TestPendingRequest extends PendingRequest
{
    protected function newResponse(ResponseInterface $response): Response
    {
        return new TestResponse($response);
    }
}

class TestResponse extends Response
{
}

class CustomExceptionResponse extends Response
{
    protected function newRequestException(): RequestException
    {
        return new CustomRequestException($this);
    }
}

class CustomRequestException extends RequestException
{
}

class BodyTrackingResponse extends Response
{
    public int $bodyCallCount = 0;

    public function body(): string
    {
        ++$this->bodyCallCount;

        return parent::body();
    }
}

class PreparedBodyTrackingPendingRequest extends PendingRequest
{
    public int $preparedBodyHandlerBuilds = 0;

    protected function buildPreparedBodyHandler(): Closure
    {
        ++$this->preparedBodyHandlerBuilds;

        return parent::buildPreparedBodyHandler();
    }
}

class DecoratingSinkPendingRequest extends PendingRequest
{
    protected function sinkStubHandler(mixed $sink): Closure
    {
        $handler = parent::sinkStubHandler($sink);

        return static fn (ResponseInterface $response): ResponseInterface => $handler($response);
    }
}

class PrefixWriteStream implements StreamInterface
{
    use StreamDecoratorTrait;

    protected StreamInterface $stream;

    public int $writeCount = 0;

    public function __construct(StreamInterface $stream, protected int $prefixLength)
    {
        $this->stream = $stream;
    }

    public function write($string): int
    {
        ++$this->writeCount;

        return $this->stream->write(substr($string, 0, $this->prefixLength));
    }
}

class ThrowingWriteStream implements StreamInterface
{
    use StreamDecoratorTrait;

    protected StreamInterface $stream;

    public function write($string): int
    {
        throw new RuntimeException('Sink write failed.');
    }
}

class PartialWriteStreamWrapper
{
    public mixed $context;

    public static string $contents = '';

    public static int $writeCount = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        static::$contents = '';
        static::$writeCount = 0;

        return true;
    }

    public function stream_write(string $data): int
    {
        ++static::$writeCount;

        if (static::$writeCount > 1) {
            return 0;
        }

        static::$contents = substr($data, 0, 3);

        return strlen(static::$contents);
    }

    public function stream_set_option(int $option, int $argumentOne, ?int $argumentTwo): bool
    {
        return true;
    }
}

class RewindFailureStreamWrapper
{
    public mixed $context;

    public static string $contents = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        static::$contents = '';

        return true;
    }

    public function stream_write(string $data): int
    {
        static::$contents .= $data;

        return strlen($data);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return false;
    }
}
