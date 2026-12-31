<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Tracing;

use Closure;
use Hypervel\Http\JsonResponse;
use Hypervel\Tests\Sentry\TestCase;
use Sentry\EventType;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function array_filter;
use function array_keys;
use function array_values;
use function str_starts_with;

class ResponseDataCollectionTest extends TestCase
{
    public function testResponseHeadersCookiesAndBodyAreFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => ['http_bodies' => ['outgoingResponse'], 'cookies' => ['mode' => 'denyList'], 'http_headers' => ['response' => ['mode' => 'denyList']]],
        ]);

        $sessionCookie = config()->string('session.cookie');

        $data = $this->getTransactionDataForResponse(static function () use ($sessionCookie): JsonResponse {
            $response = new JsonResponse(['username' => 'jane', 'password' => 'secret', 'code_verifier' => 'secret'], 200, [
                'Location' => '/callback?code=123',
                'X-Request-Id' => 'bar',
                'X-Api-Key' => 'secret',
                'X-Served-By' => ['web-1', 'web-2'],
            ]);

            $response->headers->setCookie(Cookie::create('theme', 'dark'));
            $response->headers->setCookie(Cookie::create($sessionCookie, 'foo'));
            $response->headers->setCookie(Cookie::create('remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 'bar'));

            return $response;
        });

        $this->assertSame('application/json', $data['http.response.header.content-type']);
        $this->assertSame('/callback', $data['http.response.header.location']);
        $this->assertSame('bar', $data['http.response.header.x-request-id']);
        $this->assertSame('[Filtered]', $data['http.response.header.x-api-key']);
        $this->assertSame('web-1, web-2', $data['http.response.header.x-served-by']);
        $this->assertSame([
            'theme=dark',
            "{$sessionCookie}=[Filtered]",
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d=[Filtered]',
        ], $data['http.response.header.set-cookie']);
        $this->assertSame('{"username":"jane","password":"REDACTED","code_verifier":"REDACTED"}', $data['http.response.body.data']);
    }

    public function testNoStoreResponseBodyIsOmitted(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => ['http_bodies' => ['outgoingResponse']],
        ]);

        $data = $this->getTransactionDataForResponse(static fn () => new JsonResponse(['value' => 'secret'], headers: ['Cache-Control' => 'private, no-store']));

        $this->assertArrayNotHasKey('http.response.body.data', $data);
    }

    public function testRawResponseBodyIsReplaced(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => ['http_bodies' => ['outgoingResponse']],
        ]);

        $data = $this->getTransactionDataForResponse(static function (): string {
            return 'Hello World';
        });

        $this->assertSame('[Filtered]', $data['http.response.body.data']);
    }

    public function testStreamedResponseBodyIsNotCollected(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => ['http_bodies' => ['outgoingResponse']],
        ]);

        $data = $this->getTransactionDataForResponse(static function (): StreamedResponse {
            return new StreamedResponse(static function (): void {
            });
        });

        $this->assertArrayNotHasKey('http.response.body.data', $data);
    }

    public function testResponseDataIsNotCollectedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.data_collection' => [
                'cookies' => ['mode' => 'off'],
                'http_headers' => [
                    'response' => ['mode' => 'off'],
                ],
                'http_bodies' => ['incomingRequest', 'outgoingRequest', 'incomingResponse'],
            ],
        ]);

        $data = $this->getTransactionDataForResponse(static function (): JsonResponse {
            $response = new JsonResponse(['username' => 'jane']);

            $response->headers->setCookie(Cookie::create('theme', 'dark'));

            return $response;
        });

        $this->assertSame([], $this->getResponseDataKeys($data));
    }

    public function testResponseDataIsNotCollectedByDefault(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
        ]);

        $data = $this->getTransactionDataForResponse(static function (): JsonResponse {
            $response = new JsonResponse(['username' => 'jane']);

            $response->headers->setCookie(Cookie::create('theme', 'dark'));

            return $response;
        });

        $this->assertSame([], $this->getResponseDataKeys($data));
    }

    /**
     * Get the transaction data recorded for a request handled by the given action.
     */
    private function getTransactionDataForResponse(Closure $action): array
    {
        $this->app->make('router')->get('/response', $action);

        $this->get('/response')->assertOk();

        $transaction = $this->getLastSentryEvent();

        $this->assertNotNull($transaction);
        $this->assertSame(EventType::transaction(), $transaction->getType());

        return $transaction->getContexts()['trace']['data'];
    }

    /**
     * Get the response header and body keys from the given transaction data.
     *
     * @return string[]
     */
    private function getResponseDataKeys(array $data): array
    {
        return array_values(array_filter(array_keys($data), static function (string $key): bool {
            return str_starts_with($key, 'http.response.header.') || $key === 'http.response.body.data';
        }));
    }
}
