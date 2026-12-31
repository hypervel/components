<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Http;

use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Sentry\TestCase;
use Sentry\EventType;
use Sentry\Serializer\PayloadSerializer;

use function json_encode;
use function Sentry\captureMessage;
use function str_repeat;

class RequestDataCollectionTest extends TestCase
{
    public function testUrlHeadersAndCookiesAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'app.sensitive_fields' => ['pin'],
            'sentry.data_collection' => [
                'user_info' => true,
                'cookies' => ['mode' => 'denyList'],
                'url_query_params' => ['mode' => 'denyList'],
                'http_headers' => ['request' => ['mode' => 'denyList']],
            ],
        ]);

        $sessionCookie = config()->string('session.cookie');

        $request = $this->captureRequestData('GET', '/data-collection?token=secret&page=5&code=123', [], [
            $sessionCookie => 'foo',
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => 'bar',
            'remember_' => 'empty-suffix',
            'XSRF-TOKEN' => 'token',
            'theme' => 'dark',
            'pin' => '1234',
        ], [
            'REMOTE_ADDR' => '1.2.3.4',
            'HTTP_AUTHORIZATION' => 'Bearer foo',
            'HTTP_X_REQUEST_ID' => 'bar',
            'HTTP_PIN' => '1234',
            'HTTP_COOKIE' => 'theme=dark',
        ]);

        $this->assertSame('http://localhost/data-collection?token=[Filtered]&page=5&code=REDACTED', $request['url']);
        $this->assertSame('token=[Filtered]&page=5&code=REDACTED', $request['query_string']);
        $this->assertSame(['REMOTE_ADDR' => '1.2.3.4'], $request['env']);
        $this->assertSame([
            $sessionCookie => '[Filtered]',
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => '[Filtered]',
            'remember_' => '[Filtered]',
            'XSRF-TOKEN' => '[Filtered]',
            'theme' => 'dark',
            'pin' => '[Filtered]',
        ], $request['cookies']);
        $this->assertSame(['[Filtered]'], $request['headers']['authorization']);
        $this->assertSame(['bar'], $request['headers']['x-request-id']);
        $this->assertSame(['REDACTED'], $request['headers']['pin']);
        $this->assertArrayNotHasKey('cookie', $request['headers']);
        $this->assertArrayNotHasKey('data', $request);
    }

    public function testJsonBodyIsFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = $this->captureRequestData('POST', '/data-collection', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], '{"username":"jane","password":"secret","code":"123"}');

        $this->assertSame(['username' => 'jane', 'password' => '[Filtered]', 'code' => 'REDACTED'], $request['data']);
    }

    public function testMaskingDoesNotCountAgainstTheIncomingBodyLimit(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
            'sentry.max_request_body_size' => 'small',
        ]);

        $content = json_encode(['code' => 'x', 'text' => str_repeat('a', 975)]);
        $request = $this->captureRequestData('POST', '/data-collection', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $this->assertSame('REDACTED', $request['data']['code']);
    }

    public function testFormBodyIsFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = $this->captureRequestData('POST', '/data-collection', [
            'username' => 'jane',
            'password' => 'secret',
        ]);

        $this->assertSame(['username' => 'jane', 'password' => '[Filtered]'], $request['data']);
    }

    public function testNonApplicationJsonIsFiltered(): void
    {
        $this->resetApplicationWithConfig(['sentry.data_collection' => ['http_bodies' => ['incomingRequest']]]);
        $request = $this->captureRequestData('POST', '/data-collection', server: ['CONTENT_TYPE' => 'model/gltf+json'], content: '{"id":42}');

        $this->assertSame('[Filtered]', $request['data']);
    }

    public function testRawBodyIsReplaced(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['http_bodies' => ['incomingRequest']],
        ]);

        $request = $this->captureRequestData('POST', '/data-collection', [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'CONTENT_LENGTH' => '11',
        ], 'Hello World');

        $this->assertSame('[Filtered]', $request['data']);
    }

    public function testRequestDataIsNotCollectedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'user_info' => false,
                'cookies' => ['mode' => 'off'],
                'http_headers' => ['request' => ['mode' => 'off']],
                'http_bodies' => ['outgoingRequest', 'incomingResponse', 'outgoingResponse'],
                'url_query_params' => ['mode' => 'off'],
            ],
        ]);

        $request = $this->captureRequestData('POST', '/data-collection?token=secret&page=5', [], [
            'theme' => 'dark',
        ], [
            'REMOTE_ADDR' => '1.2.3.4',
            'CONTENT_TYPE' => 'application/json',
        ], '{"username":"jane"}');

        $this->assertSame('http://localhost/data-collection', $request['url']);
        $this->assertArrayNotHasKey('query_string', $request);
        $this->assertArrayNotHasKey('env', $request);
        $this->assertArrayNotHasKey('cookies', $request);
        $this->assertArrayNotHasKey('headers', $request);
        $this->assertArrayNotHasKey('data', $request);
        $this->assertNull($this->getLastSentryEvent()->getUser());
    }

    public function testDefaultEventAndSampledTransactionOmitCredentials(): void
    {
        $this->resetApplicationWithConfig(['sentry.traces_sample_rate' => 1.0]);
        Http::fake();
        $this->app->make('router')->post('/reset', static function () {
            Http::get('https://identity.example/oauth?code=private-outbound#access_token=private-fragment');
            captureMessage('reset');

            return response()->json(['token' => 'private-response']);
        });

        $this->call('POST', '/reset?token=private-token&code=private-code', [
            'password' => 'private-password',
        ], ['session' => 'private-cookie'], [], [
            'HTTP_AUTHORIZATION' => 'Bearer private-bearer',
            'HTTP_REFERER' => 'https://app.test/reset?token=private-link',
        ])->assertOk();

        $serializer = new PayloadSerializer($this->getSentryClientFromContainer()->getOptions());
        foreach ([EventType::event(), EventType::transaction()] as $type) {
            $events = $this->getCapturedSentryEventsOfType($type);
            $this->assertCount(1, $events);
            $event = $events[0][0];
            $this->assertEquals(['url' => 'http://localhost/reset', 'method' => 'POST'], $event->getRequest());
            $payload = $serializer->serialize($event);
            $this->assertStringContainsString('identity.example', $payload);
            $this->assertStringNotContainsString('private-', $payload);
        }
    }

    /**
     * Capture an event while handling the given request and return its request data.
     */
    private function captureRequestData(string $method, string $uri, array $parameters = [], array $cookies = [], array $server = [], ?string $content = null): array
    {
        $this->app->make('router')->any('/data-collection', static function (): void {
            captureMessage('data collection');
        });

        $this->call($method, $uri, $parameters, $cookies, [], $server, $content)->assertOk();

        $event = $this->getLastSentryEvent();

        $this->assertNotNull($event);

        return $event->getRequest();
    }
}
