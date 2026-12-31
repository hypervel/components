<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Json;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\ClientRequestWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_merge;
use function http_build_query;
use function json_encode;
use function str_repeat;
use function strtolower;

enum ClientRequestWatcherTestIntTag: int
{
    case Zero = 0;
}

#[WithConfig('telescope.watchers', [
    ClientRequestWatcher::class => true,
])]
class ClientRequestWatcherTest extends FeatureTestCase
{
    public function testClientRequestWatcherRegistersSuccessfulClientRequestAndResponse(): void
    {
        Http::fake([
            '*' => Http::response(['foo' => 'bar'], 201, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache,private']),
        ]);

        Http::withHeaders(['Accept-Language' => 'nl_BE'])->get('https://hypervel.org/foo/bar');

        $entry = $this->loadTelescopeEntries()->first();
        $tags = $this->entryTags($entry->uuid);

        $this->assertNotNull($entry);
        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame('https://hypervel.org/foo/bar', $entry->content['uri']);
        $this->assertNotNull($entry->content['headers']);
        $this->assertSame('nl_BE', $entry->content['headers']['accept-language']);
        $this->assertSame(201, $entry->content['response_status']);
        $this->assertSame(['content-type' => 'application/json', 'cache-control' => 'no-cache,private'], $entry->content['response_headers']);
        $this->assertSame(['foo' => 'bar'], $entry->content['response']);
        $this->assertContains('hypervel.org', $tags);
    }

    #[WithConfig('app.sensitive_fields', ['X-Zero', 'zero', 'false', 'empty', 'null'])]
    public function testClientRequestWatcherHidesNestedFalseySecrets(): void
    {
        $payload = ['profile.zero' => 0, 'profile' => [
            'zero' => 0,
            'false' => false,
            'empty' => '',
            'null' => null,
        ]];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode($payload)),
        ]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org', ['X-Zero' => '0'], json_encode($payload)),
            ['hypervel_data' => $payload],
        );

        $entry = $this->loadTelescopeEntries()->first();
        $masked = [
            'zero' => 'REDACTED',
            'false' => 'REDACTED',
            'empty' => 'REDACTED',
            'null' => 'REDACTED',
        ];

        $this->assertSame('REDACTED', $entry->content['headers']['x-zero']);
        $this->assertSame('REDACTED', $entry->content['payload']['profile.zero']);
        $this->assertSame('REDACTED', $entry->content['response']['profile.zero']);
        $this->assertSame($masked, $entry->content['payload']['profile']);
        $this->assertSame($masked, $entry->content['response']['profile']);
    }

    #[DataProvider('credentialHeaders')]
    public function testClientRequestWatcherHidesCredentialHeaders(string $header): void
    {
        $client = $this->makeClient([new Response(204)]);
        $this->executeTransfer($client, new Request('POST', 'https://api.example.com', [
            $header => 'secret-key',
            'Content-Type' => 'application/json',
        ]));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('REDACTED', $entry->content['headers'][strtolower($header)]);
        $this->assertSame('application/json', $entry->content['headers']['content-type']);
    }

    /**
     * Provide credential headers used by the framework's service clients.
     */
    public static function credentialHeaders(): array
    {
        return [
            'Anthropic' => ['x-api-key'],
            'Gemini' => ['x-goog-api-key'],
            'Azure' => ['api-key'],
            'ElevenLabs' => ['xi-api-key'],
            'Algolia' => ['x-algolia-api-key'],
            'Typesense' => ['X-TYPESENSE-API-KEY'],
            'AWS signing' => ['X-Amz-Security-Token'],
            'AWS SSO' => ['x-amz-sso_bearer_token'],
            'proxy' => ['Proxy-Authorization'],
            'proof' => ['DPoP'],
        ];
    }

    #[DataProvider('credentialRequests')]
    public function testClientRequestWatcherHidesCredentialRequestFields(string $contentType, array $payload, array $masked): void
    {
        $client = $this->makeClient([new Response(204)]);
        $body = $contentType === 'application/json' ? json_encode($payload) : http_build_query($payload);
        $this->executeTransfer($client, new Request('POST', 'https://auth.example.com/token', ['Content-Type' => $contentType], $body));

        $this->assertSame($masked, $this->loadTelescopeEntries()->first()->content['payload']);
    }

    /**
     * Provide token exchange requests with their expected recorded payloads.
     */
    public static function credentialRequests(): array
    {
        return [
            'web identity' => [
                'application/x-www-form-urlencoded',
                ['Action' => 'AssumeRoleWithWebIdentity', 'WebIdentityToken' => 'jwt'],
                ['Action' => 'AssumeRoleWithWebIdentity', 'WebIdentityToken' => 'REDACTED'],
            ],
            'OAuth refresh' => [
                'application/x-www-form-urlencoded',
                ['grant_type' => 'refresh_token', 'client_secret' => 'secret', 'refresh_token' => 'refresh'],
                ['grant_type' => 'refresh_token', 'client_secret' => 'REDACTED', 'refresh_token' => 'REDACTED'],
            ],
            'SSO refresh' => [
                'application/json',
                ['clientId' => 'client', 'clientSecret' => 'secret', 'refreshToken' => 'refresh'],
                ['clientId' => 'client', 'clientSecret' => 'REDACTED', 'refreshToken' => 'REDACTED'],
            ],
        ];
    }

    #[DataProvider('credentialResponses')]
    public function testClientRequestWatcherHidesCredentialResponseFields(string $contentType, array $payload, array $masked): void
    {
        $body = json_encode($payload);
        $client = $this->makeClient([new Response(200, ['Content-Type' => $contentType], $body)]);
        $response = $client->get('https://auth.example.com/credentials');

        $this->assertSame($body, (string) $response->getBody());
        $this->assertSame($masked, $this->loadTelescopeEntries()->first()->content['response']);
    }

    /**
     * Provide credential responses with their expected recorded payloads.
     */
    public static function credentialResponses(): array
    {
        return [
            'instance metadata' => [
                'text/plain',
                ['AccessKeyId' => 'key', 'SecretAccessKey' => 'secret', 'Token' => 'session', 'Expiration' => '2026-10-15T00:00:00Z'],
                ['AccessKeyId' => 'REDACTED', 'SecretAccessKey' => 'REDACTED', 'Token' => 'REDACTED', 'Expiration' => '2026-10-15T00:00:00Z'],
            ],
            'SSO credentials' => [
                'application/json',
                ['roleCredentials' => ['accessKeyId' => 'key', 'secretAccessKey' => 'secret', 'sessionToken' => 'session', 'expiration' => 1792022400000]],
                ['roleCredentials' => 'REDACTED'],
            ],
            'SSO refresh' => [
                'application/json',
                ['accessToken' => 'access', 'refreshToken' => 'refresh', 'tokenType' => 'Bearer'],
                ['accessToken' => 'REDACTED', 'refreshToken' => 'REDACTED', 'tokenType' => 'Bearer'],
            ],
            'OAuth token' => [
                'application/json',
                ['access_token' => 'access', 'refresh_token' => 'refresh', 'id_token' => 'identity', 'token_type' => 'Bearer'],
                ['access_token' => 'REDACTED', 'refresh_token' => 'REDACTED', 'id_token' => 'REDACTED', 'token_type' => 'Bearer'],
            ],
        ];
    }

    #[WithConfig('app.sensitive_fields', ['zero'])]
    public function testClientRequestWatcherHidesQueryCredentialsWithoutChangingOtherParameters(): void
    {
        $uri = 'https://graph.facebook.com/me?access%5Ftoken=secret&access_token[]=first&access_token%5B0%5D=second&custom_secret%5Bvalue%5D=third&profile[zero]=fourth&profile%5Bzero%5D%5Bchild%5D=fifth&credentials%5Btoken%5D=sixth&profile[one]=public&fields=name,email&user.fields=id&tag=x&tag=y#fragment';
        $client = $this->makeClient([new Response(200, [], '{}')]);
        $this->executeTransfer($client, new Request('GET', $uri, ['Referer' => $uri]));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('https://graph.facebook.com/me?access%5Ftoken=REDACTED&access_token%5B%5D=REDACTED&access_token%5B0%5D=REDACTED&custom_secret%5Bvalue%5D=REDACTED&profile%5Bzero%5D=REDACTED&profile%5Bzero%5D%5Bchild%5D=REDACTED&credentials%5Btoken%5D=REDACTED&profile%5Bone%5D=public&fields=name,email&user.fields=id&tag=x&tag=y#fragment', $entry->content['uri']);
        $this->assertSame('https://graph.facebook.com/me?access%5Ftoken=REDACTED&access_token[]=REDACTED&access_token%5B0%5D=REDACTED&custom_secret%5Bvalue%5D=REDACTED&profile[zero]=REDACTED&profile%5Bzero%5D%5Bchild%5D=REDACTED&credentials%5Btoken%5D=REDACTED&profile[one]=public&fields=name,email&user.fields=id&tag=x&tag=y#fragment', $entry->content['headers']['referer']);
    }

    public function testCredentialsAreMaskedOnlyInAuthoritiesAndSensitiveQueryFields(): void
    {
        $url = '//name:private@example.com/@user?items[][token]=private&contact=x@y#@end';
        $client = $this->makeClient([new Response(200, ['Set-Cookie' => 'key=private', 'Location' => '/done#access_token=private&ok=1'])]);
        $this->executeTransfer($client, new Request('GET', 'https:' . $url, ['Referer' => $url]));

        $entry = $this->loadTelescopeEntries()->sole();
        $this->assertSame('/done#access_token=REDACTED&ok=1', $entry->content['response_headers']['location']);
        $this->assertSame('//REDACTED@example.com/@user?items[][token]=REDACTED&contact=x@y#@end', $entry->content['headers']['referer']);
        $this->assertStringNotContainsString('private', Json::encode($entry->content));
    }

    public function testStructuredRequestAndResponseRetainAndMaskAtTheEntryContentChildLimit(): void
    {
        $payload = [
            'password' => 'secret',
            'nested' => $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 2),
        ];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], Json::encode($payload)),
        ]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org', ['Content-Type' => 'application/json'], Json::encode($payload)),
            ['hypervel_data' => $payload],
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('REDACTED', $entry->content['payload']['password']);
        $this->assertSame($payload['nested'], $entry->content['payload']['nested']);
        $this->assertSame('REDACTED', $entry->content['response']['password']);
        $this->assertSame($payload['nested'], $entry->content['response']['nested']);
    }

    public function testStructuredRequestAndMislabeledResponsePurgeOverTheEntryContentChildLimit(): void
    {
        $payload = [
            'password' => 'secret',
            'nested' => $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 1),
        ];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'text/html'], Json::encode($payload)),
        ]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org', ['Content-Type' => 'application/json'], Json::encode($payload)),
            ['hypervel_data' => $payload],
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Purged By Telescope', $entry->content['payload']);
        $this->assertSame('Purged By Telescope', $entry->content['response']);
    }

    public function testRawBodyUsesThePsrPayloadFallback(): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request(
                'POST',
                'https://hypervel.org/raw',
                ['Content-Type' => 'application/json'],
                '{"password":"secret","name":"Taylor"}',
            ),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame([
            'password' => 'REDACTED',
            'name' => 'Taylor',
        ], $entry->content['payload']);
    }

    #[TestWith([false], 'request body')]
    #[TestWith([true], 'cached response body')]
    public function testBodyProducerCancellationEscapesRecording(bool $response): void
    {
        $failure = new RuntimeException('Body cleanup failed.', previous: new CanceledException);
        $body = new CachingStream(new PumpStream(static fn () => throw $failure));
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'text/plain'], $response ? $body : 'ok'),
        ]);
        $request = new Request('POST', 'https://example.com', [], $response ? '' : $body);
        $caught = null;

        try {
            $this->executeTransfer($client, $request);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            $body->close();
        }

        $this->assertSame($failure, $caught);
    }

    public function testRecordingRestoresBothStreamPositions(): void
    {
        $request = new Request('POST', 'https://example.com', [], 'request');
        $response = new Response(200, ['Content-Type' => 'text/plain'], 'response');
        $request->getBody()->seek(2);
        $response->getBody()->seek(3);

        $this->executeTransfer($this->makeClient([$response]), $request);

        $content = $this->loadTelescopeEntries()->sole()->content;
        $this->assertSame('request', $content['payload']);
        $this->assertSame('response', $content['response']);
        $this->assertSame(2, $request->getBody()->tell());
        $this->assertSame(3, $response->getBody()->tell());
    }

    public function testRecordingNeverReadsAStreamingRequestOrNoStoreResponse(): void
    {
        $reads = 0;
        $producer = static function () use (&$reads): false {
            ++$reads;
            return false;
        };
        $request = new Request('POST', 'https://example.com', [], new PumpStream($producer));
        $response = new Response(200, ['Cache-Control' => 'private, no-store'], new CachingStream(new PumpStream($producer)));

        $this->executeTransfer($this->makeClient([$response]), $request);

        $content = $this->loadTelescopeEntries()->sole()->content;
        $this->assertSame(0, $reads);
        $this->assertSame(Telescope::PURGED_VALUE, $content['payload']);
        $this->assertSame(Telescope::PURGED_VALUE, $content['response']);
    }

    public function testRawJsonRequestRetainsAndMasksAtTheEntryContentChildLimit(): void
    {
        $payload = [
            'password' => 'secret',
            'nested' => $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 2),
        ];
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/raw', ['Content-Type' => 'application/json'], Json::encode($payload)),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('REDACTED', $entry->content['payload']['password']);
        $this->assertSame($payload['nested'], $entry->content['payload']['nested']);
    }

    #[DataProvider('jsonContentTypeProvider')]
    public function testMalformedDeclaredJsonRequestIsPurged(string $contentType): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/raw', ['Content-Type' => $contentType], '{"password":"secret"'),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Purged By Telescope', $entry->content['payload']);
    }

    /**
     * Provide JSON content types.
     */
    public static function jsonContentTypeProvider(): array
    {
        return [
            ['application/json'],
            ['application/problem+json'],
        ];
    }

    #[DataProvider('jsonMediaTypeRequestProvider')]
    public function testValidJsonMediaTypeRequestIsDecoded(string $contentType, string $body, array $payload): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/raw', ['Content-Type' => $contentType], $body),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame($payload, $entry->content['payload']);
    }

    /**
     * Provide JSON media types and payloads.
     */
    public static function jsonMediaTypeRequestProvider(): array
    {
        return [
            'hal+json' => [
                'application/hal+json',
                '{"_links":{"self":{"href":"/api/users/1"}},"name":"Test"}',
                ['_links' => ['self' => ['href' => '/api/users/1']], 'name' => 'Test'],
            ],
            'hal+json with charset' => ['application/hal+json; charset=utf-8', '{"id":1}', ['id' => 1]],
            'vnd.api+json' => [
                'application/vnd.api+json',
                '{"data":{"type":"users","id":"1"}}',
                ['data' => ['type' => 'users', 'id' => '1']],
            ],
        ];
    }

    public function testHeaderlessJsonRequestIsMaskedAndDeepHeaderlessJsonIsPurged(): void
    {
        $client = $this->makeClient([
            new Response(204),
            new Response(204),
        ]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/shallow', body: '{"password":"secret"}'),
        );
        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/deep', body: "\t\n" . Json::encode([
                'password' => 'secret',
                'nested' => $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 1),
            ])),
        );

        $entries = $this->loadTelescopeEntries()->keyBy(fn ($entry) => $entry->content['uri']);

        $this->assertSame('REDACTED', $entries['https://hypervel.org/shallow']->content['payload']['password']);
        $this->assertSame('Purged By Telescope', $entries['https://hypervel.org/deep']->content['payload']);
    }

    public function testRawUrlEncodedRequestMasksNestedFields(): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request(
                'POST',
                'https://hypervel.org/form',
                ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
                'password=secret&account[password]=nested-secret&name=Taylor',
            ),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('REDACTED', $entry->content['payload']['password']);
        $this->assertSame('REDACTED', $entry->content['payload']['account']['password']);
        $this->assertSame('Taylor', $entry->content['payload']['name']);
    }

    public function testExplicitPlainTextRequestRetainsItsRawBody(): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/text', ['Content-Type' => 'text/plain'], 'password=secret'),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('password=secret', $entry->content['payload']);
    }

    public function testValidScalarJsonRequestRetainsItsRawRepresentation(): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/scalar', ['Content-Type' => 'application/json'], '42'),
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('42', $entry->content['payload']);
    }

    public function testNonFiniteRequestValuesPreserveTheRestOfThePayload(): void
    {
        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/invalid'),
            ['hypervel_data' => ['invalid' => INF, 'count' => 2]],
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(['invalid' => 'INF', 'count' => 2], $entry->content['payload']);
    }

    #[DataProvider('redirectLocations')]
    public function testClientRequestWatcherRegistersRedirectResponse(string $location, string $recorded): void
    {
        Http::fake([
            '*' => Http::response(null, 301, ['Location' => $location]),
        ]);

        Http::withoutRedirecting()->get('https://hypervel.org');

        $entry = $this->loadTelescopeEntries()->first();
        $tags = $this->entryTags($entry->uuid);

        $this->assertNotNull($entry);
        $this->assertSame('Redirected to ' . $recorded, $entry->content['response']);
        $this->assertSame($recorded, $entry->content['response_headers']['location']);
        $this->assertContains('hypervel.org', $tags);
    }

    /**
     * Provide redirect URLs with query parameters and client-side fragments.
     */
    public static function redirectLocations(): array
    {
        return [
            'signed query' => ['https://foo.bar?expires=123&signature=secret', 'https://foo.bar?expires=123&signature=REDACTED'],
            'fragment-only question mark' => ['https://foo.bar/#/reset?access_token=client-state', 'https://foo.bar/#/reset?access_token=REDACTED'],
        ];
    }

    public function testFollowedRedirectIsRecordedOnceWithTheFinalResponse(): void
    {
        $hops = [];
        $client = $this->makeClient([
            new Response(302, ['Location' => 'https://hypervel.org/final']),
            new Response(200, ['Content-Type' => 'text/plain'], 'final response'),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/start'), [
            'on_stats' => static function (TransferStats $stats) use (&$hops): void {
                $hops[] = (string) $stats->getRequest()->getUri();
            },
        ]);

        $this->assertSame(['https://hypervel.org/start', 'https://hypervel.org/final'], $hops);

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(1, $entries);
        $this->assertSame('https://hypervel.org/final', $entries->first()->content['uri']);
        $this->assertSame(200, $entries->first()->content['response_status']);
        $this->assertSame('final response', $entries->first()->content['response']);
    }

    public function testClientRequestWatcherPlainTextResponse(): void
    {
        Http::fake([
            '*' => Http::response('plain telescope response', 200, ['Content-Type' => 'text/plain']),
        ]);

        Http::get('https://hypervel.org/fake-plain-text');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame(200, $entry->content['response_status']);
        $this->assertSame('plain telescope response', $entry->content['response']);
    }

    #[DataProvider('scalarResponseProvider')]
    public function testScalarResponseIsRecordedAsSentUnderAJsonMediaType(string $contentType, string $body, string $recorded): void
    {
        $client = $this->makeClient([new Response(200, ['Content-Type' => $contentType], $body)]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/scalar'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame($recorded, $entry->content['response']);
    }

    /**
     * Provide scalar response bodies and their recorded values.
     */
    public static function scalarResponseProvider(): array
    {
        return [
            'zero' => ['application/json', '0', '0'],
            'false' => ['application/json', 'false', 'false'],
            'null' => ['application/json', 'null', 'null'],
            'string' => ['application/json', '"ok"', '"ok"'],
            '+json with charset' => ['application/problem+json; charset=utf-8', '42', '42'],
            'malformed json' => ['application/json', '{"id":', 'HTML Response'],
            'html' => ['text/html', '0', 'HTML Response'],
        ];
    }

    public function testHalJsonResponseIsDecodedAndMasked(): void
    {
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/hal+json'], json_encode([
                '_links' => ['self' => ['href' => '/api/users/1']],
                'name' => 'Test',
                'access_token' => 'secret-token-value',
                'expires_in' => 3600,
            ])),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/hal'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame([
            '_links' => ['self' => ['href' => '/api/users/1']],
            'name' => 'Test',
            'access_token' => 'REDACTED',
            'expires_in' => 3600,
        ], $entry->content['response']);
    }

    public function testClientRequestWatcherRegistersServerErrorResponse(): void
    {
        Http::fake([
            '*' => Http::response(['error' => 'Something went wrong!'], 500),
        ]);

        Http::get('https://hypervel.org');

        $entry = $this->loadTelescopeEntries()->first();
        $tags = $this->entryTags($entry->uuid);

        $this->assertNotNull($entry);
        $this->assertEquals(['error' => 'Something went wrong!'], $entry->content['response']);
        $this->assertContains('hypervel.org', $tags);
    }

    public function testErrorResponseRejectedByGuzzleIsRecordedWithItsResponse(): void
    {
        $client = $this->makeClient([
            new Response(404, ['Content-Type' => 'application/json'], json_encode(['error' => 'Not found'])),
        ]);

        try {
            $client->send(new Request('GET', 'https://hypervel.org/missing'));
            $this->fail('Expected Guzzle to reject the error response.');
        } catch (ClientException) {
        }

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $this->assertSame(404, $entry->content['response_status']);
        $this->assertSame(['error' => 'Not found'], $entry->content['response']);
    }

    public function testClientRequestWatcherHidesPassword(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        Http::post('https://hypervel.org/auth', [
            'email' => 'telescope@hypervel.org',
            'password' => 'secret',
            'password_confirmation' => 'secret',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('telescope@hypervel.org', $entry->content['payload']['email']);
        $this->assertSame('REDACTED', $entry->content['payload']['password']);
        $this->assertSame('REDACTED', $entry->content['payload']['password_confirmation']);
    }

    public function testClientRequestWatcherHidesAuthorization(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        Http::withHeaders([
            'Authorization' => 'Basic YWxhZGRpbjpvcGVuc2VzYW1l',
            'Content-Type' => 'application/json',
        ])->post('https://hypervel.org/dashboard');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('application/json', $entry->content['headers']['content-type']);
        $this->assertSame('REDACTED', $entry->content['headers']['authorization']);
    }

    public function testClientRequestWatcherHidesPhpAuthPw(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        Http::withHeaders([
            'php-auth-pw' => 'secret',
        ])->post('https://hypervel.org/dashboard');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('REDACTED', $entry->content['headers']['php-auth-pw']);
    }

    public function testClientRequestWatcherHandlesFormRequest(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        Http::asForm()->post('https://hypervel.org/form-route', ['firstname' => 'Taylor', 'lastname' => 'Otwell']);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame(['firstname' => 'Taylor', 'lastname' => 'Otwell'], $entry->content['payload']);
    }

    public function testMultipartKeepsRepeatedFieldsAndMasksCredentialsInParts(): void
    {
        $client = $this->makeClient([new Response(204)]);
        $request = new Request('POST', 'https://example.com', ['Content-Type' => 'multipart/form-data']);
        $this->executeTransfer($client, $request, ['hypervel_data' => [
            ['name' => 'tag', 'contents' => 'a'],
            ['name' => 'tag', 'contents' => 'b'],
            ['name' => 'profile[password]', 'contents' => 'private'],
            ['name' => 'file', 'contents' => "\xFF", 'headers' => ['Cookie' => 'private']],
        ]]);

        $payload = $this->loadTelescopeEntries()->sole()->content['payload'];
        $this->assertSame(['a', 'b'], $payload['tag']);
        $this->assertSame('REDACTED', $payload['profile[password]']);
        $this->assertSame(['cookie' => 'REDACTED'], $payload['file']['headers']);
    }

    public function testRawMultipartAndOversizedResponseAreNotRead(): void
    {
        $body = new FnStream([
            'isSeekable' => static fn () => true,
            'rewind' => static fn () => null,
            'getSize' => static fn () => 100000,
            'getContents' => static fn () => throw new RuntimeException('unexpected read'),
        ]);
        $client = $this->makeClient([new Response(200, [], $body)]);
        $this->executeTransfer($client, new Request('POST', 'https://example.com', ['Content-Type' => 'multipart/form-data'], 'private'));

        $content = $this->loadTelescopeEntries()->sole()->content;
        $this->assertSame(Telescope::PURGED_VALUE, $content['response']);
        $this->assertSame(Telescope::PURGED_VALUE, $content['payload']);
    }

    public function testClientRequestWatcherHandlesMultipartRequest(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        Http::asMultipart()->post('https://hypervel.org/multipart-route', ['firstname' => 'Taylor', 'lastname' => 'Otwell']);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame(['firstname' => 'Taylor', 'lastname' => 'Otwell'], $entry->content['payload']);
    }

    public function testClientRequestWatcherHandlesFileContentsUpload(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        $image = UploadedFile::fake()->image('avatar.jpg');

        Http::attach('image', file_get_contents($image->getPathname()), 'photo.jpg', ['foo' => 'bar'])->post('https://hypervel.org/fake-upload-file-route');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('photo.jpg', $entry->content['payload']['image']['name']);
        $this->assertSame(($image->getSize() / 1000) . 'KB', $entry->content['payload']['image']['size']);
        $this->assertSame(['foo' => 'bar'], $entry->content['payload']['image']['headers']);
    }

    public function testClientRequestWatcherHandlesFileContentsUploadWithoutExplicitFilenameOrHeaders(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        $image = UploadedFile::fake()->image('avatar.jpg');

        Http::attach('image', file_get_contents($image->getPathname()))->post('https://hypervel.org/fake-upload-file-route');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertNull($entry->content['payload']['image']['name']);
        $this->assertSame(($image->getSize() / 1000) . 'KB', $entry->content['payload']['image']['size']);
        $this->assertSame([], $entry->content['payload']['image']['headers']);
    }

    public function testClientRequestWatcherHandlesResourceFileUpload(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        $image = UploadedFile::fake()->image('avatar.jpg');

        Http::attach('image', $image->tempFile)->post('https://hypervel.org/fake-upload-file-route');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertNull($entry->content['payload']['image']['name']);
        $this->assertSame(($image->getSize() / 1000) . 'KB', $entry->content['payload']['image']['size']);
        $this->assertSame([], $entry->content['payload']['image']['headers']);
    }

    public function testClientRequestWatcherHandlesResourceFileUploadWithFilenameAndHeaders(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        $image = UploadedFile::fake()->image('avatar.jpg');

        Http::attach('image', $image->tempFile, 'photo.jpg', ['foo' => 'bar'])->post('https://hypervel.org/fake-upload-file-route');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('photo.jpg', $entry->content['payload']['image']['name']);
        $this->assertSame(($image->getSize() / 1000) . 'KB', $entry->content['payload']['image']['size']);
        $this->assertSame(['foo' => 'bar'], $entry->content['payload']['image']['headers']);
    }

    public function testClientRequestWatcherReportsTheSizeOfAnEmptyResourceFileUpload(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        $file = UploadedFile::fake()->create('empty.txt', 0);

        Http::attach('file', $file->tempFile)->post('https://hypervel.org/fake-upload-file-route');

        $this->assertSame('0KB', $this->loadTelescopeEntries()->first()->content['payload']['file']['size']);
    }

    public function testItStoresAndDisplaysArrayOfRequestHeaders(): void
    {
        Http::fake(['*' => '']);

        Http::withHeaders(['X-Foo' => 'first'])
            ->withHeaders(['X-Foo' => 'second'])
            ->withHeaders(['X-Bar' => 'single'])
            ->get('https://hypervel.org');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('first, second', $entry->content['headers']['x-foo']);
        $this->assertSame('single', $entry->content['headers']['x-bar']);
    }

    public function testClientRequestWatcherRespectsWithoutTelescope(): void
    {
        $client = $this->makeClient([
            new Response(200, [], json_encode(['ok' => true])),
            new Response(200, [], json_encode(['ok' => true])),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/health'), ['telescope_enabled' => false]);
        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/api/data'));

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(1, $entries);
        $this->assertSame('https://hypervel.org/api/data', $entries->first()->content['uri']);
    }

    public function testClientRequestWatcherRecordsEmptyResponse(): void
    {
        $client = $this->makeClient([new Response(204, [], '')]);

        $this->executeTransfer($client, new Request('DELETE', 'https://hypervel.org/api/resource/1'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('DELETE', $entry->content['method']);
        $this->assertSame(204, $entry->content['response_status']);
        $this->assertSame('Empty Response', $entry->content['response']);
    }

    public function testClientRequestWatcherRecordsConnectionFailed(): void
    {
        $client = $this->makeClient([
            new ConnectException('Connection refused', new Request('GET', 'https://unreachable.example.com/api')),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://unreachable.example.com/api?access_token=secret&fields=id'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame('https://unreachable.example.com/api?access_token=REDACTED&fields=id', $entry->content['uri']);
        $this->assertArrayNotHasKey('response_status', $entry->content);
    }

    #[TestWith([200, ResponseTransferException::class])]
    #[TestWith([500, ResponseTimeoutException::class])]
    public function testIncompleteResponsesAreNotRecordedAsHttpResponses(int $status, string $exceptionClass): void
    {
        $request = new Request('GET', 'https://example.com');
        $failure = new $exceptionClass('Incomplete response', $request, new Response($status, [], 'Partial'));

        try {
            $this->makeClient([$failure])->send($request);
            $this->fail('Expected a transfer failure.');
        } catch (ResponseTransferException $exception) {
            $this->assertSame($failure, $exception);
        }

        $entry = $this->loadTelescopeEntries()->sole();
        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertArrayNotHasKey('response_status', $entry->content);
        $this->assertArrayNotHasKey('response', $entry->content);
    }

    public function testRecordingFailuresSurfaceFromTheTransfer(): void
    {
        $exception = new RuntimeException('Recording failed.');
        Telescope::tag(static function () use ($exception): array {
            throw $exception;
        });
        $client = $this->makeClient([new Response(200, [], 'OK')]);

        try {
            $client->send(new Request('GET', 'https://hypervel.org'));
            $this->fail('Expected the recording failure to surface.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }
    }

    public function testClientRequestWatcherRespectsWithoutTelescopeOnConnectionFailed(): void
    {
        $client = $this->makeClient([
            new ConnectException('Connection refused', new Request('GET', 'https://unreachable.example.com/api')),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://unreachable.example.com/api'), ['telescope_enabled' => false]);

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(0, $entries);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'ignore_hosts' => ['ignored.example.com'],
        ],
    ])]
    public function testClientRequestWatcherIgnoresHostsInIgnoreList(): void
    {
        $client = $this->makeClient([
            new Response(200, [], json_encode(['ok' => true])),
            new Response(200, [], json_encode(['ok' => true])),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://ignored.example.com/api/health'));
        $this->executeTransfer($client, new Request('GET', 'https://recorded.example.com/api/data'));

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(1, $entries);
        $this->assertSame('https://recorded.example.com/api/data', $entries->first()->content['uri']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testClientRequestWatcherPurgesLargeResponses(): void
    {
        $largeBody = json_encode(['data' => str_repeat('x', 2000)]);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $largeBody),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/large-response'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertStringEndsWith('(truncated...)', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testClientRequestWatcherPurgesLargeRequestPayloads(): void
    {
        $client = $this->makeClient([new Response(204)]);
        $payload = ['data' => str_repeat('x', 2000)];

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/large-payload', ['Content-Type' => 'application/json'], json_encode($payload)),
            ['hypervel_data' => $payload]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertStringEndsWith('(truncated...)', $entry->content['payload']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testOversizedRequestPayloadMasksSensitiveFieldsBeforeTruncating(): void
    {
        $client = $this->makeClient([new Response(204)]);
        $payload = ['password' => 'secret', 'data' => str_repeat('x', 2000)];

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/api', ['Content-Type' => 'application/json'], json_encode($payload)),
            ['hypervel_data' => $payload]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertStringEndsWith('(truncated...)', $entry->content['payload']);
        $this->assertStringContainsString('REDACTED', $entry->content['payload']);
        $this->assertStringNotContainsString('secret', $entry->content['payload']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testOversizedRawGuzzleRequestPayloadMasksSensitiveFieldsBeforeTruncating(): void
    {
        $payload = ['password' => 'secret', 'data' => str_repeat('x', 2000)];

        $client = $this->makeClient([new Response(204)]);

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://example.com/api', ['Content-Type' => 'application/json'], json_encode($payload))
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertStringEndsWith('(truncated...)', $entry->content['payload']);
        $this->assertStringContainsString('REDACTED', $entry->content['payload']);
        $this->assertStringNotContainsString('secret', $entry->content['payload']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testOversizedResponseMasksSensitiveFieldsBeforeTruncating(): void
    {
        $responseBody = json_encode(['password' => 'secret', 'data' => str_repeat('x', 2000)]);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $responseBody),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/api'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertStringEndsWith('(truncated...)', $entry->content['response']);
        $this->assertStringContainsString('REDACTED', $entry->content['response']);
        $this->assertStringNotContainsString('secret', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
        ],
    ])]
    public function testOversizedRequestPayloadIsPurgedByDefault(): void
    {
        $client = $this->makeClient([new Response(204)]);
        $payload = ['password' => 'secret', 'data' => str_repeat('x', 2000)];

        $this->executeTransfer(
            $client,
            new Request('POST', 'https://hypervel.org/api', ['Content-Type' => 'application/json'], json_encode($payload)),
            ['hypervel_data' => $payload]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Purged By Telescope', $entry->content['payload']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'request_size_limit' => 1,
            'response_size_limit' => 1,
        ],
    ])]
    public function testOversizedResponseIsPurgedByDefault(): void
    {
        $responseBody = json_encode(['password' => 'secret', 'data' => str_repeat('x', 2000)]);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $responseBody),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/api'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Purged By Telescope', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'response_size_limit' => 1,
        ],
    ])]
    public function testOversizedScalarJsonResponseIsPurgedByDefault(): void
    {
        $body = '"' . str_repeat('x', 2000) . '"';
        $client = $this->makeClient([new Response(200, ['Content-Type' => 'application/json'], $body)]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/raw'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Purged By Telescope', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'response_size_limit' => 1,
            'truncate_oversized' => true,
        ],
    ])]
    public function testOversizedPlainTextResponseIsTruncated(): void
    {
        $body = str_repeat('x', 1023) . 'é';
        $client = $this->makeClient([new Response(200, ['Content-Type' => 'text/plain'], $body)]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org/raw'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(str_repeat('x', 1023) . ' (truncated...)', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'response_size_limit' => 1,
        ],
    ])]
    public function testOversizedRedirectResponseIsNotPurged(): void
    {
        $client = $this->makeClient([
            new Response(301, ['Location' => 'https://foo.bar'], str_repeat('x', 2000)),
        ], ['allow_redirects' => false, 'http_errors' => false]);

        $this->executeTransfer(
            $client,
            new Request('GET', 'https://hypervel.org'),
            ['allow_redirects' => false, 'http_errors' => false]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Redirected to https://foo.bar', $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [
        ClientRequestWatcher::class => [
            'enabled' => true,
            'response_size_limit' => 1,
        ],
    ])]
    public function testOversizedHtmlResponseIsNotPurged(): void
    {
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'text/html'], str_repeat('<p>content</p>', 200)),
        ]);

        $this->executeTransfer($client, new Request('GET', 'https://hypervel.org'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('HTML Response', $entry->content['response']);
    }

    public function testTelescopeEnabledFalsePerRequestOptOut(): void
    {
        $client = $this->makeClient([new Response(200, [], 'OK')]);

        $this->executeTransfer($client, new Request('GET', 'https://example.com'), ['telescope_enabled' => false]);

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(0, $entries);
    }

    public function testTelescopeEnabledFalsePerClientOptOut(): void
    {
        $client = $this->makeClient([new Response(200, [], 'OK')], ['telescope_enabled' => false]);

        $this->executeTransfer($client, new Request('GET', 'https://example.com'));

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(0, $entries);
    }

    public function testRequestOptInOverridesTheClientOptOut(): void
    {
        $client = $this->makeClient([new Response(200, [], 'OK')], ['telescope_enabled' => false]);

        $this->executeTransfer($client, new Request('GET', 'https://example.com'), ['telescope_enabled' => true]);

        $entry = $this->loadTelescopeEntries()->sole();

        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('https://example.com', $entry->content['uri']);
    }

    public function testTelescopeTagsViaGuzzleOption(): void
    {
        $client = $this->makeClient([new Response(200, [], 'OK')]);

        $this->executeTransfer(
            $client,
            new Request('GET', 'https://example.com/api'),
            ['telescope_tags' => ['stripe', 'charges']]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $tags = $this->entryTags($entry->uuid);
        $this->assertContains('stripe', $tags);
        $this->assertContains('charges', $tags);
        $this->assertContains('example.com', $tags);
    }

    public function testWithTelescopeTagsViaHttpClient(): void
    {
        Http::fake();

        Http::withTelescopeTags(['billing', 'invoice'])->get('https://hypervel.org/api');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $tags = $this->entryTags($entry->uuid);
        $this->assertContains('billing', $tags);
        $this->assertContains('invoice', $tags);
        $this->assertContains('hypervel.org', $tags);
    }

    public function testTelescopeTagsViaGuzzleConstructorConfig(): void
    {
        // Guzzle merges client defaults into the options passed to global middleware.
        $client = $this->makeClient(
            [new Response(200, [], 'OK')],
            ['telescope_tags' => ['scout', 'meilisearch']],
        );

        $this->executeTransfer($client, new Request('GET', 'https://example.com/api'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $tags = $this->entryTags($entry->uuid);
        $this->assertContains('scout', $tags);
        $this->assertContains('meilisearch', $tags);
    }

    public function testBackedEnumTelescopeTagsAreNormalizedToStrings(): void
    {
        // The watcher normalizes enum cases via enum_value() so
        // tags reach storage as strings. Uses the real TelescopeTag enum —
        // proves the end-to-end path the framework itself relies on.
        $client = $this->makeClient([new Response(200, [], 'OK')]);

        $this->executeTransfer(
            $client,
            new Request('GET', 'https://example.com/api'),
            ['telescope_tags' => [TelescopeTag::Scout, TelescopeTag::Meilisearch]],
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $tags = $this->entryTags($entry->uuid);
        $this->assertContains('scout', $tags);
        $this->assertContains('meilisearch', $tags);
    }

    public function testIntegerBackedEnumTelescopeTagsAreNormalizedToStrings(): void
    {
        $client = $this->makeClient([new Response(200, [], 'OK')]);

        $this->executeTransfer(
            $client,
            new Request('GET', 'https://example.com/api'),
            ['telescope_tags' => [ClientRequestWatcherTestIntTag::Zero]],
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $tags = $this->entryTags($entry->uuid);
        $this->assertContains('0', $tags);
    }

    public function testDirectGuzzleFailedConnectionIsCaptured(): void
    {
        // A custom handler can reject without invoking the transfer-statistics callback.
        $client = new Client(['handler' => static fn (RequestInterface $request): PromiseInterface => Create::rejectionFor(
            new ConnectException('Connection refused', $request),
        )]);

        $this->executeTransfer($client, new Request('GET', 'https://unreachable.example.com/api?access_token=secret&fields=id'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNotNull($entry);
        $this->assertSame(EntryType::CLIENT_REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame('https://unreachable.example.com/api?access_token=REDACTED&fields=id', $entry->content['uri']);
        $this->assertArrayNotHasKey('response_status', $entry->content);
    }

    /**
     * Create a Guzzle client with a MockHandler queuing the given responses.
     */
    private function makeClient(array $responses, array $config = []): Client
    {
        return new Client(array_merge($config, [
            'handler' => HandlerStack::create(new MockHandler($responses)),
        ]));
    }

    /**
     * Build a value nested to the given depth.
     */
    private function nestedValue(int $depth): array
    {
        $value = 'leaf';

        for ($index = 0; $index < $depth; ++$index) {
            $value = ['value' => $value];
        }

        return $value;
    }

    /**
     * Send the request, including failed connections.
     */
    private function executeTransfer(
        Client $client,
        RequestInterface $request,
        array $options = [],
    ): void {
        try {
            $client->send($request, $options);
        } catch (ConnectException) {
            // Expected for failed connection tests.
        }
    }
}
