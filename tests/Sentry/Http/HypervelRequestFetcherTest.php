<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Http;

use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Routing\Router;
use Hypervel\Sentry\Http\HypervelRequestFetcher;
use Hypervel\Tests\Sentry\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ServerRequestInterface;

use function fwrite;
use function json_encode;
use function str_pad;
use function str_repeat;
use function strlen;

class HypervelRequestFetcherTest extends TestCase
{
    /**
     * Define the test routes.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->get('/', function (): string {
            return 'Hello!';
        });
    }

    public function testPsr7InstanceCanBeResolved(): void
    {
        // Make a request so RequestContext is populated
        $this->get('/');

        $fetcher = new HypervelRequestFetcher;
        $request = $fetcher->fetchRequest();

        $this->assertInstanceOf(ServerRequestInterface::class, $request);
    }

    public function testEmptyParsedBodyIsDroppedForRequestsThatAreNotForms(): void
    {
        $request = Request::create('http://localhost/', 'POST', server: ['CONTENT_TYPE' => 'text/plain', 'CONTENT_LENGTH' => '5'], content: 'hello');

        $this->assertNull($this->fetchRequest($request)->getParsedBody());
    }

    public function testEmptyParsedBodyIsKeptForForms(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['http_bodies' => ['incomingRequest']]]);
        $request = Request::create('http://localhost/', 'POST', server: ['CONTENT_TYPE' => 'Multipart/Form-Data; boundary=foo']);

        $this->assertSame([], $this->fetchRequest($request)->getParsedBody());
    }

    public function testJsonIsProtectedBeforeItReachesTheSdk(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = Request::create('http://localhost/', 'POST', server: ['CONTENT_TYPE' => 'application/problem+json'], content: '{"token":"secret","id":1}');
        $request->request->set('id', 2);

        $fetched = $this->fetchRequest($request);
        $this->assertSame(['token' => 'REDACTED', 'id' => 1], $fetched->getParsedBody());
        $this->assertSame('', (string) $fetched->getBody());
    }

    public function testParsedBodyIsKeptForFormsWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = Request::create('http://localhost/', 'POST', ['foo' => 'bar'], server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $this->assertSame(['foo' => 'bar'], $this->fetchRequest($request)->getParsedBody());
    }

    public function testRawQueryStringIsUsedWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['url_query_params' => ['mode' => 'denyList']],
        ]);

        $request = Request::create('http://localhost/?q=a+b&page=5');

        $this->assertSame('q=a+b&page=5', $this->fetchRequest($request)->getUri()->getQuery());
    }

    public function testCookiesWithNumericNamesAreFetched(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['cookies' => ['mode' => 'denyList']]]);
        $request = Request::create('http://localhost/', cookies: ['123' => 'value']);

        $this->assertSame([123 => 'value'], $this->fetchRequest($request)->getCookieParams());
    }

    public function testParsedBodyIsKeptForMultipartFormsWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = Request::create('http://localhost/', 'POST', ['foo' => 'bar'], server: ['CONTENT_TYPE' => 'Multipart/Form-Data; boundary=foo']);

        $this->assertSame(['foo' => 'bar'], $this->fetchRequest($request)->getParsedBody());
    }

    public function testBodyOverTheLimitIsNotDecoded(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['http_bodies' => ['incomingRequest']]]);
        $content = json_encode(['foo' => str_repeat('a', 10_000)]);
        $request = Request::create('http://localhost/', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($content)], content: $content);

        $fetchedRequest = $this->fetchRequest($request);

        $this->assertNull($fetchedRequest->getParsedBody());
        $this->assertSame('', (string) $fetchedRequest->getBody());
    }

    #[TestWith([[], 'medium', 13, true, false])]
    #[TestWith([['incomingRequest'], 'never', 13, true, false])]
    #[TestWith([['incomingRequest'], 'small', 1000, true, true])]
    #[TestWith([['incomingRequest'], 'small', 1001, true, false])]
    #[TestWith([['incomingRequest'], 'medium', 13, false, true])]
    public function testBodyIsReadOnceOnlyWhenCollectionPermitsIt(
        array $bodies,
        string $limit,
        int $size,
        bool $knownLength,
        bool $eligible,
    ): void {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => $bodies],
            'sentry.max_request_body_size' => $limit,
        ]);
        $content = str_pad('{"foo":"bar"}', $size);
        $stream = fopen('php://memory', 'w+');

        try {
            fwrite($stream, $content);
            $request = SentryBodyReadingRequest::create('http://localhost/', 'POST', server: [
                'CONTENT_TYPE' => 'application/json',
            ], content: $stream);

            if ($knownLength) {
                $request->headers->set('Content-Length', (string) strlen($content));
            }

            $fetchedRequest = $this->fetchRequest($request);

            $this->assertSame($eligible ? 1 : 0, $request->contentReads);
            $this->assertSame('', (string) $fetchedRequest->getBody());
            $this->assertSame($eligible ? ['foo' => 'bar'] : null, $fetchedRequest->getParsedBody());
        } finally {
            fclose($stream);
        }
    }

    public function testHeadersRejectedByPsr7AreSkipped(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['http_headers' => ['request' => ['mode' => 'denyList']]]]);
        $request = Request::create('http://localhost/', server: ['HTTP_X_VALID' => 'value']);
        $request->headers->set('X-Null', null);
        $request->headers->set('123', 'numeric');

        $fetchedRequest = $this->fetchRequest($request);

        $this->assertSame('value', $fetchedRequest->getHeaderLine('X-Valid'));
        $this->assertFalse($fetchedRequest->hasHeader('X-Null'));
        $this->assertSame('numeric', $fetchedRequest->getHeaderLine('123'));
    }

    public function testHeaderValuesAndNumericNamesArePreserved(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['http_headers' => ['request' => ['mode' => 'denyList']]]]);
        $request = Request::create('http://localhost/');
        $request->headers->set('X-Multiple', [' first ', 'second']);
        $request->headers->set('123', 'numeric');

        $fetchedRequest = $this->fetchRequest($request);

        $this->assertSame(['first', 'second'], $fetchedRequest->getHeader('X-Multiple'));
        $this->assertSame('numeric', $fetchedRequest->getHeaderLine('123'));
    }

    /**
     * Fetch the given request as the current request.
     */
    private function fetchRequest(Request $request): ServerRequestInterface
    {
        RequestContext::set($request);

        $fetchedRequest = (new HypervelRequestFetcher)->fetchRequest();

        $this->assertNotNull($fetchedRequest);

        return $fetchedRequest;
    }
}

class SentryBodyReadingRequest extends Request
{
    public int $contentReads = 0;

    /**
     * Count reads of the request's resource-backed content.
     *
     * @return resource|string
     */
    public function getContent(bool $asResource = false): mixed
    {
        ++$this->contentReads;

        return parent::getContent($asResource);
    }
}
