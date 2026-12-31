<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia\DevTools;

use Hypervel\Http\Request;
use Hypervel\Inertia\DevTools\DevToolsServiceProvider;
use Hypervel\Inertia\DevTools\IncomingEntryBuilder;
use Hypervel\Inertia\DevTools\RequestAttribute;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Inertia\TestCase;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function range;

class EntryRedactionTest extends TestCase
{
    public function testNestedBodyKeysAreRedactedCaseInsensitively(): void
    {
        $redacted = $this->captureInput([
            'Password' => 'secret',
            'profile' => [
                'name' => 'John',
                'AUTH' => [
                    'Api_Key' => 'key-1',
                ],
            ],
        ]);

        $this->assertSame('REDACTED', $redacted['Password']);
        $this->assertSame('John', $redacted['profile']['name']);
        $this->assertSame('REDACTED', $redacted['profile']['AUTH']['Api_Key']);
    }

    public function testQueryStringSecretsAreRedactedCaseInsensitively(): void
    {
        $redacted = $this->captureInput([
            '__meta' => [
                'url' => 'https://app.test/users?Token=abc&safe=1&filter[CLIENT_SECRET]=xyz#section',
                'redirectLocation' => '/next#access_token=secret&api_key=key-1',
            ],
        ]);

        $this->assertSame(
            'https://app.test/users?Token=REDACTED&safe=1&filter[CLIENT_SECRET]=REDACTED#section',
            $redacted['__meta']['url'],
        );
        $this->assertSame('/next#access_token=REDACTED&api_key=REDACTED', $redacted['__meta']['redirectLocation']);
    }

    public function testRelativeAndMalformedUrlsAreRedacted(): void
    {
        $redacted = $this->captureInput([
            '__meta' => [
                'url' => '/search?password=secret&q=hi',
                'redirectLocation' => 'http://[invalid/?token=abc',
            ],
        ]);

        $links = $this->captureInput([
            'url' => '//user:pass@host/path@name',
            'redirectLocation' => '/callback?code=secret&address[code]=1',
        ]);
        $this->assertSame('//REDACTED@host/path@name', $links['url']);
        $this->assertSame('/callback?code=REDACTED&address[code]=1', $links['redirectLocation']);

        $this->assertSame('/search?password=REDACTED&q=hi', $redacted['__meta']['url']);
        $this->assertSame('http://[invalid/?token=REDACTED', $redacted['__meta']['redirectLocation']);
    }

    public function testUrlRedactionKeepsEveryOtherParameterAsRecorded(): void
    {
        $redacted = $this->captureInput([
            'unchanged' => ['url' => '/search?q=a+b&filter.name=x&tags[]=1&tags[]=2&encoded=%ZZ&flag'],
            'redacted' => ['url' => '/search?q=a+b&token=abc&filter.name=x&token=def&tags[]=1#results?token=kept'],
            'fragment' => ['url' => '/page#section?token=kept'],
        ]);

        $this->assertSame('/search?q=a+b&filter.name=x&tags[]=1&tags[]=2&encoded=%ZZ&flag', $redacted['unchanged']['url']);
        $this->assertSame(
            '/search?q=a+b&token=REDACTED&filter.name=x&token=REDACTED&tags[]=1#results?token=REDACTED',
            $redacted['redacted']['url'],
        );
        $this->assertSame('/page#section?token=REDACTED', $redacted['fragment']['url']);
    }

    public function testHeaderBagsRedactCookiesAndAuthHeadersCaseInsensitively(): void
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer secret');
        $request->headers->set('Cookie', 'session=abc');
        $request->headers->set('Accept', 'application/json');
        $response = new Response('', 200, ['Set-Cookie' => 'session=abc', 'Content-Type' => 'application/json']);
        $http = $this->capture($request, $response)['http'];

        $this->assertSame('REDACTED', $http['requestHeaders']['authorization']);
        $this->assertSame('REDACTED', $http['requestHeaders']['cookie']);
        $this->assertSame('application/json', $http['requestHeaders']['accept']);
        $this->assertSame('REDACTED', $http['responseHeaders']['set-cookie']);
        $this->assertSame('application/json', $http['responseHeaders']['content-type']);
    }

    #[WithConfig('app.sensitive_fields', ['x-inertia-location'])]
    public function testUrlHeadersRedactSensitiveQueryParameters(): void
    {
        $request = Request::create('/');
        $request->headers->set('Referer', 'https://app.test/reset?token=abc&step=2');
        $response = new Response('', 302, [
            'Location' => '/reset?token=abc',
            'X-Inertia-Redirect' => '/reset?token=abc',
            'X-Inertia-Location' => '/elsewhere',
            'Content-Location' => '/reset?token=abc',
        ]);
        $http = $this->capture($request, $response)['http'];

        $this->assertSame('https://app.test/reset?token=REDACTED&step=2', $http['requestHeaders']['referer']);
        $this->assertSame('/reset?token=REDACTED', $http['responseHeaders']['location']);
        $this->assertSame('/reset?token=REDACTED', $http['responseHeaders']['x-inertia-redirect']);
        $this->assertSame('REDACTED', $http['responseHeaders']['x-inertia-location']);
        $this->assertSame('/reset?token=REDACTED', $http['responseHeaders']['content-location']);

        $redirect = $this->capture($request, new Response('', 409, ['X-Inertia-Location' => '/elsewhere']));
        $this->assertSame('REDACTED', $redirect['__meta']['redirectLocation']);
    }

    public function testPropMetadataAndValuesNamedLikeHeaderBagsStayIntact(): void
    {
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
        $this->assertSame('REDACTED', $entry['propValues']['token']);
        $this->assertSame(['enabled' => false, 'limit' => 5], $entry['propValues']['requestHeaders']);
    }

    #[WithConfig('app.sensitive_fields', ['url'])]
    public function testEntryUrlsAreRedactedWholeUnderAConfiguredKey(): void
    {
        $request = Request::create('/reset-password/secret-token');
        $entry = $this->capture($request, new Response('', 302, ['Location' => '/login?token=abc']));

        $this->assertSame('REDACTED', $entry['__meta']['url']);
        $this->assertSame('/login?token=REDACTED', $entry['__meta']['redirectLocation']);
    }

    #[WithConfig('app.sensitive_fields', ['internal_flag'])]
    public function testCustomKeysAreMaskedInLargeResponseBodies(): void
    {
        $items = array_map(fn (int $i): array => [
            'name' => 'John ' . $i,
            'Internal_Flag' => 'flag-' . $i,
        ], range(1, 1200));

        $request = Request::create('https://app.test/users?name=Jane&token=abc', 'POST', ['Password' => 'secret']);
        $request->headers->set('X-Inertia', 'true');
        $entry = $this->capture($request, new JsonResponse(['CLIENT_SECRET' => 'secret', 'items' => $items]));

        $this->assertSame('https://app.test/users?name=Jane&token=REDACTED', $entry['__meta']['url']);
        $this->assertSame('REDACTED', $entry['http']['requestBody']['value']['Password']);
        $body = $entry['http']['responseBody']['value'];
        $this->assertSame('REDACTED', $body['CLIENT_SECRET']);
        $this->assertCount(1200, $body['items']);
        $this->assertSame('John 1', $body['items'][0]['name']);
        $this->assertSame('REDACTED', $body['items'][1199]['Internal_Flag']);
    }

    public function testRejectsIgnoredRedactionOptions(): void
    {
        config()->set('inertia.devtools.redact.keys', ['pin']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('app.sensitive_fields');

        (new DevToolsServiceProvider($this->app))->register();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function captureInput(array $input): array
    {
        $request = Request::create('/', 'POST', $input);
        $request->headers->set('X-Inertia', 'true');

        return $this->capture($request, new Response)['http']['requestBody']['value'];
    }

    /** @return array<string, mixed> */
    private function capture(Request $request, Response $response): array
    {
        return $this->app->make(IncomingEntryBuilder::class)->build($request, $response, 'id', null, false)->toArray();
    }
}
