<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransportSharing;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\Client\UnsupportedTransportException;
use Hypervel\Support\Sleep;
use Hypervel\Tests\Http\Fixtures\FakeDestinationPolicy;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RoundingMode;

use function array_fill;

class HttpTransportTest extends TestCase
{
    public function testPresetAndOverridesSelectTheTransportWithoutLeakingOptions(): void
    {
        $server = LoopbackHttpServer::start(array_fill(0, 5, []));
        $url = "http://127.0.0.1:{$server->port}/";
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole', 'base_uri' => $url]);
        $factory->registerConnection('other', ['base_uri' => $url]);

        try {
            $this->assertSame('swoole', $factory->getConnectionConfig('api')['transport']);
            $this->assertSame(['base_uri' => $url], $factory->getConnectionOptions('api'));
            $this->assertSame('swoole', $factory->connection('api')->get('first')->handlerStats()['transport']);
            $this->assertSame('swoole', $factory->connection('api', [])->get($url)->handlerStats()['transport']);
            $this->assertSame('swoole', $factory->transport(HttpTransport::Swoole)->connection('other')->get('second')->handlerStats()['transport']);
            $this->assertArrayNotHasKey('transport', $factory->connection('api')->async()->transport(HttpTransport::Curl)->get('third')->wait()->handlerStats());
            $this->assertSame('swoole', (new PendingRequest)->transport(HttpTransport::Swoole)->get($url)->handlerStats()['transport']);
            $this->assertStringStartsWith('GET /first ', $server->request());
        } finally {
            $factory->forgetConnectionHandlers();
            $server->close();
        }
    }

    public function testReplacementAndTeardownRetireOnlyTheAffectedHandlers(): void
    {
        $factory = (new Factory)->registerConnection('', ['transport' => HttpTransport::Swoole]);
        $first = $factory->getConnectionHandler('');
        $default = $factory->getTransportHandler(HttpTransport::Swoole, null);
        $curl = $factory->getDefaultHandler();
        $this->assertNotSame($first, $default);
        $this->assertSame($first, $factory->getConnectionHandler(''));

        $factory->setConnectionConfig('', []);
        $this->assertNotSame($first, $factory->getConnectionHandler(''));
        $this->assertSame($default, $factory->getTransportHandler(HttpTransport::Swoole, null));
        $factory->forgetSwooleHandlers();
        $this->assertSame($curl, $factory->getDefaultHandler());
        $this->assertNotSame($default, $factory->getTransportHandler(HttpTransport::Swoole, null));

        Sleep::fake();
        try {
            (new Client(['handler' => HandlerStack::create($first)]))->get('http://127.0.0.1:1/', ['delay' => 5000]);
            $this->fail('Expected the retired handler to reject the request.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('closed', $exception->getMessage());
            Sleep::assertNeverSlept();
        }
    }

    #[TestWith([null])]
    #[TestWith(['auto'])]
    #[TestWith([true])]
    #[TestWith([RoundingMode::HalfAwayFromZero])]
    public function testInvalidTransportCannotReplaceARegisteredConnection(mixed $value): void
    {
        $factory = (new Factory)->registerConnection('api');
        $handler = $factory->getConnectionHandler('api');
        try {
            $factory->registerConnection('api', ['transport' => $value]);
            $this->fail('Expected invalid transport to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('transport', $exception->getMessage());
            $this->assertSame($handler, $factory->getConnectionHandler('api'));
        }
    }

    #[TestWith(['max_idle_multi_handlers', 0])]
    #[TestWith(['transport_sharing', TransportSharing::HANDLER_PREFER])]
    public function testNativePresetsAndOverridesRefuseCurlOnlySettings(string $name, int|string $value): void
    {
        $factory = (new Factory)->registerConnection('api', [$name => $value]);
        try {
            $factory->registerConnection('native', ['transport' => HttpTransport::Swoole, $name => $value]);
            $this->fail('Expected incompatible connection settings to be rejected.');
        } catch (UnsupportedTransportException $exception) {
            $this->assertStringContainsString($name, $exception->getMessage());
        }

        $this->expectException(UnsupportedTransportException::class);
        $this->expectExceptionMessage($name);
        $factory->connection('api')->transport(HttpTransport::Swoole)->buildClient();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCustomTransportsOverridePresetsButConflictWithExplicitSelection(bool $client): void
    {
        $factory = (new Factory)->registerConnection('api', ['transport' => HttpTransport::Swoole]);
        $mock = new MockHandler([new Response(202)]);
        $customize = static fn (PendingRequest $pending): PendingRequest => $client
            ? $pending->setClient(new Client(['handler' => HandlerStack::create($mock)]))
            : $pending->setHandler($mock);
        $custom = $customize($factory->connection('api'));
        $this->assertSame(202, $custom->async()->get('https://example.test')->wait()->status());

        try {
            $custom->transport(HttpTransport::Curl);
            $this->fail('Expected an explicit transport conflict.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('custom', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $customize($factory->transport(HttpTransport::Swoole));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAsyncRefusalIsSynchronousInEitherOrder(bool $asyncFirst): void
    {
        $pending = new PendingRequest;
        $request = $asyncFirst
            ? $pending->async()->transport(HttpTransport::Swoole)
            : $pending->transport(HttpTransport::Swoole)->async();

        $this->expectException(UnsupportedTransportException::class);
        $this->expectExceptionMessage('async');
        $request->get('https://example.test');
    }

    public function testNativeAsyncPresetCannotBuildAStack(): void
    {
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole']);
        $this->expectException(UnsupportedTransportException::class);
        $factory->connection('api')->async()->buildHandlerStack();
    }

    public function testFakesPrecedeThePolicyGuardAndRefusalsNeverRetry(): void
    {
        $policy = new FakeDestinationPolicy;
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole']);
        $factory->fake(['*/fake' => Factory::response('fake')]);
        $response = $factory->connection('api')->withDestinationPolicy($policy)->get('http://example.test/fake');
        $this->assertSame('fake', $response->body());
        $this->assertArrayNotHasKey('transport', $response->handlerStats());
        $factory->assertSentCount(1);

        foreach ([PendingRequest::DESTINATION_POLICY_OPTION => $policy, 'curl' => [CURLOPT_RESOLVE => ['example.test:80:127.0.0.1']]] as $option => $value) {
            $pending = $factory->connection('api')->retry(2, when: fn () => $this->fail('A refusal reached the retry predicate.'));
            $pending->withMiddleware(static fn ($next) => static fn ($request, $options) => $next($request, [$option => $value] + $options));
            try {
                $pending->get('http://example.test/live');
                $this->fail('Expected a refusal before isolated cURL dispatch.');
            } catch (UnsupportedTransportException $exception) {
                $this->assertStringContainsString('HttpTransport::Curl', $exception->getMessage());
            }
        }
        $this->assertSame([], $policy->urls);
    }
}
