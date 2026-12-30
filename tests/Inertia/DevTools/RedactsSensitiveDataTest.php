<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia\DevTools;

use Hypervel\Http\Request;
use Hypervel\Inertia\DevTools\IncomingEntryBuilder;
use Hypervel\Inertia\DevTools\RedactsSensitiveData;
use Hypervel\Inertia\DevTools\RequestAttribute;
use Hypervel\Inertia\DevTools\SourceLocator;
use Hypervel\Tests\Inertia\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function range;

class RedactsSensitiveDataTest extends TestCase
{
    protected ExposedRedactsSensitiveData $redactor;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->redactor = new ExposedRedactsSensitiveData;
    }

    public function testNestedBodyKeysAreRedactedCaseInsensitively(): void
    {
        $redacted = $this->redactor->exposeRedact([
            'Password' => 'secret',
            'profile' => [
                'name' => 'John',
                'AUTH' => [
                    'Api_Key' => 'key-1',
                ],
            ],
        ], ['password', 'api_key']);

        $this->assertSame('[REDACTED]', $redacted['Password']);
        $this->assertSame('John', $redacted['profile']['name']);
        $this->assertSame('[REDACTED]', $redacted['profile']['AUTH']['Api_Key']);
    }

    public function testQueryStringSecretsAreRedactedCaseInsensitively(): void
    {
        $redacted = $this->redactor->exposeRedact([
            '__meta' => [
                'url' => 'https://app.test/users?Token=abc&safe=1&filter[CLIENT_SECRET]=xyz#section',
                'redirectLocation' => '/next#access_token=secret&api_key=key-1',
            ],
        ], ['token', 'access_token', 'client_secret', 'api_key']);

        $this->assertSame(
            'https://app.test/users?Token=%5BREDACTED%5D&safe=1&filter[CLIENT_SECRET]=%5BREDACTED%5D#section',
            $redacted['__meta']['url'],
        );
        $this->assertSame('/next#access_token=%5BREDACTED%5D&api_key=%5BREDACTED%5D', $redacted['__meta']['redirectLocation']);
    }

    public function testRelativeAndMalformedUrlsAreRedacted(): void
    {
        $redacted = $this->redactor->exposeRedact([
            '__meta' => [
                'url' => '/search?password=secret&q=hi',
                'redirectLocation' => 'http://[invalid/?token=abc',
            ],
        ], ['password', 'token']);

        $links = $this->redactor->exposeRedact([
            'url' => '//user:pass@host/path@name',
            'redirectLocation' => '/callback?code=secret&address[code]=1',
        ], []);
        $this->assertSame('//[REDACTED]@host/path@name', $links['url']);
        $this->assertSame('/callback?code=%5BREDACTED%5D&address[code]=1', $links['redirectLocation']);

        $this->assertSame('/search?password=%5BREDACTED%5D&q=hi', $redacted['__meta']['url']);
        $this->assertSame('http://[invalid/?token=%5BREDACTED%5D', $redacted['__meta']['redirectLocation']);
    }

    public function testUrlRedactionKeepsEveryOtherParameterAsRecorded(): void
    {
        $redacted = $this->redactor->exposeRedact([
            'unchanged' => ['url' => '/search?q=a+b&filter.name=x&tags[]=1&tags[]=2&encoded=%ZZ&flag'],
            'redacted' => ['url' => '/search?q=a+b&token=abc&filter.name=x&token=def&tags[]=1#results?token=kept'],
            'fragment' => ['url' => '/page#section?token=kept'],
        ], ['token']);

        $this->assertSame('/search?q=a+b&filter.name=x&tags[]=1&tags[]=2&encoded=%ZZ&flag', $redacted['unchanged']['url']);
        $this->assertSame(
            '/search?q=a+b&token=%5BREDACTED%5D&filter.name=x&token=%5BREDACTED%5D&tags[]=1#results?token=kept',
            $redacted['redacted']['url'],
        );
        $this->assertSame('/page#section?token=kept', $redacted['fragment']['url']);
    }

    public function testHeaderBagsRedactCookiesAndAuthHeadersCaseInsensitively(): void
    {
        config()->set('inertia.devtools.redact.headers', ['authorization', 'cookie', 'set-cookie']);

        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer secret');
        $request->headers->set('Cookie', 'session=abc');
        $request->headers->set('Accept', 'application/json');
        $response = new Response('', 200, ['Set-Cookie' => 'session=abc', 'Content-Type' => 'application/json']);
        $http = $this->capture($request, $response)['http'];

        $this->assertSame('[REDACTED]', $http['requestHeaders']['authorization']);
        $this->assertSame('[REDACTED]', $http['requestHeaders']['cookie']);
        $this->assertSame('application/json', $http['requestHeaders']['accept']);
        $this->assertSame('[REDACTED]', $http['responseHeaders']['set-cookie']);
        $this->assertSame('application/json', $http['responseHeaders']['content-type']);
    }

    public function testUrlHeadersRedactSensitiveQueryParameters(): void
    {
        config()->set('inertia.devtools.redact.keys', ['token']);
        config()->set('inertia.devtools.redact.headers', ['x-inertia-location']);

        $request = Request::create('/');
        $request->headers->set('Referer', 'https://app.test/reset?token=abc&step=2');
        $response = new Response('', 302, [
            'Location' => '/reset?token=abc',
            'X-Inertia-Redirect' => '/reset?token=abc',
            'X-Inertia-Location' => '/elsewhere',
            'Content-Location' => '/reset?token=abc',
        ]);
        $http = $this->capture($request, $response)['http'];

        $this->assertSame('https://app.test/reset?token=%5BREDACTED%5D&step=2', $http['requestHeaders']['referer']);
        $this->assertSame('/reset?token=%5BREDACTED%5D', $http['responseHeaders']['location']);
        $this->assertSame('/reset?token=%5BREDACTED%5D', $http['responseHeaders']['x-inertia-redirect']);
        $this->assertSame('[REDACTED]', $http['responseHeaders']['x-inertia-location']);
        $this->assertSame('/reset?token=abc', $http['responseHeaders']['content-location']);
    }

    public function testPropMetadataAndValuesNamedLikeHeaderBagsStayIntact(): void
    {
        config()->set('inertia.devtools.redact.keys', ['token']);
        $props = [
            'token' => ['shared' => false, 'inertiaType' => null],
            'requestHeaders' => ['shared' => false, 'inertiaType' => null],
        ];
        $request = Request::create('/');
        $request->attributes->set(RequestAttribute::PAYLOAD, [
            'props' => $props,
            'responseBody' => ['props' => [
                'token' => 'secret',
                'requestHeaders' => ['enabled' => false, 'limit' => 5],
            ]],
        ]);
        $entry = $this->capture($request, new Response);

        $this->assertSame($props, $entry['props']);
        $this->assertSame('[REDACTED]', $entry['propValues']['token']);
        $this->assertSame(['enabled' => false, 'limit' => 5], $entry['propValues']['requestHeaders']);
    }

    public function testEntryUrlsAreRedactedWholeUnderAConfiguredKey(): void
    {
        config()->set('inertia.devtools.redact.keys', ['url', 'token']);
        $request = Request::create('/reset-password/secret-token');
        $entry = $this->capture($request, new Response('', 302, ['Location' => '/login?token=abc']));

        $this->assertSame('[REDACTED]', $entry['__meta']['url']);
        $this->assertSame('/login?token=%5BREDACTED%5D', $entry['__meta']['redirectLocation']);
    }

    public function testCustomKeysAreMaskedInLargeResponseBodies(): void
    {
        config()->set('inertia.devtools.redact.keys', ['password', 'token', 'client_secret', 'internal_flag']);

        $items = array_map(fn (int $i): array => [
            'name' => 'John ' . $i,
            'Internal_Flag' => 'flag-' . $i,
        ], range(1, 1200));

        $request = Request::create('https://app.test/users?name=Jane&token=abc', 'POST', ['Password' => 'secret']);
        $request->headers->set('X-Inertia', 'true');
        $entry = $this->capture($request, new JsonResponse(['CLIENT_SECRET' => 'secret', 'items' => $items]));

        $this->assertSame('https://app.test/users?name=Jane&token=%5BREDACTED%5D', $entry['__meta']['url']);
        $this->assertSame('[REDACTED]', $entry['http']['requestBody']['value']['Password']);
        $body = $entry['http']['responseBody']['value'];
        $this->assertSame('[REDACTED]', $body['CLIENT_SECRET']);
        $this->assertCount(1200, $body['items']);
        $this->assertSame('John 1', $body['items'][0]['name']);
        $this->assertSame('[REDACTED]', $body['items'][1199]['Internal_Flag']);
    }

    public function testOmittedRedactListsUseTheDefaultsAndEmptyListsDisableRedaction(): void
    {
        config()->set('inertia.devtools', ['enabled' => true]);

        $request = Request::create('/', 'POST', ['password' => 'secret']);
        $request->headers->set('Authorization', 'Bearer secret');
        $request->headers->set('X-Inertia', 'true');
        $redacted = $this->capture($request, new Response)['http'];

        $this->assertSame('[REDACTED]', $redacted['requestHeaders']['authorization']);
        $this->assertSame('[REDACTED]', $redacted['requestBody']['value']['password']);

        config()->set('inertia.devtools.redact', ['keys' => [], 'headers' => []]);
        $unredacted = $this->capture($request, new Response)['http'];

        $this->assertSame('Bearer secret', $unredacted['requestHeaders']['authorization']);
        $this->assertSame('secret', $unredacted['requestBody']['value']['password']);
    }

    /** @return array<string, mixed> */
    private function capture(Request $request, Response $response): array
    {
        return (new IncomingEntryBuilder(new SourceLocator))->build($request, $response, 'id', null, false)->toArray();
    }
}

class ExposedRedactsSensitiveData
{
    use RedactsSensitiveData;

    /**
     * Redact the values of the given keys throughout the data.
     *
     * @param array<array-key, mixed> $data
     * @param array<int, string> $keys
     * @return array<array-key, mixed>
     */
    public function exposeRedact(array $data, array $keys): array
    {
        return $this->redact($data, $keys);
    }
}
