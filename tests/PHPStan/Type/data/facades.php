<?php

namespace FacadeTypes;

use App\DummyFacade;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Facades\Request;
use Hypervel\Support\Facades\Storage;
use Hypervel\Tests\PHPStan\Fixtures\Facades\UndocumentedFacade;

use function PHPStan\Testing\assertType;

function test(): void
{
    Blade::directive(bind: true, name: 'custom', handler: function ($expression) {
        assertType('Hypervel\View\Compilers\BladeCompiler', $this);
        return $this->compileEchos($expression);
    });

    assertType('Hypervel\Http\Request', Request::instance());

    assertType('null', Event::assertDispatched('FooEvent'));
    assertType('null', Event::assertDispatchedTimes('FooEvent', 5));
    assertType('null', Event::assertNotDispatched('FooEvent'));

    // A pooled connection can hold a Redis Cluster client.
    $redis = Redis::connection();
    assertType('array<int, mixed>|Redis|RedisCluster|false', $redis->lrange('some-key', 0, -1));
    assertType('array<int, mixed>|Redis|RedisCluster|false', Redis::lrange('some-key', 0, -1));
    assertType('bool|Redis|RedisCluster', Redis::expire('foo', 3));

    assertType('Hypervel\Database\Query\Builder', DB::query());
    assertType('int', DB::transactionLevel());

    assertType('null', Queue::createPayloadUsing(function () {
    }));

    assertType('Psr\Log\LoggerInterface', Log::getLogger());

    assertType('Hypervel\Filesystem\LocalFilesystemAdapter', Storage::disk());
    assertType('Hypervel\Filesystem\LocalFilesystemAdapter', Storage::drive());
    assertType('bool', Storage::disk()->deleteDirectory('foo'));
    assertType('bool', Storage::drive()->deleteDirectory('foo'));
    assertType('string|false', Storage::putFile('foo', 'foo/bar'));
    // A forwarded static return refers to the facade root.
    assertType('Hypervel\Filesystem\FilesystemManager', Storage::extend('custom', static fn (): null => null));
    assertType('string', DummyFacade::foo());
    assertType('int', DummyFacade::bar());
    assertType('string', UndocumentedFacade::greet());
    // The facade can only call public methods on its root.
    assertType('*ERROR*', UndocumentedFacade::whisper());

    // The configured repository has no foo.bar, so collection() throws.
    assertType('*ERROR*', Config::collection('foo.bar'));

    assertType('Hypervel\Http\Client\Response', Http::get('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::post('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::put('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::patch('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::delete('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::head('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::send('GET', 'https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::timeout(30)->get('https://example.test'));
    assertType('Hypervel\Http\Client\Response', Http::withHeaders(['X-Foo' => 'bar'])->post('https://example.test'));

    assertType('int', Http::get('https://example.test')->getStatusCode());

    assertType('GuzzleHttp\Promise\PromiseInterface', Http::async()->get('https://example.test'));
    assertType('GuzzleHttp\Promise\PromiseInterface', Http::async()->post('https://example.test'));
    assertType('GuzzleHttp\Promise\PromiseInterface', Http::async()->send('GET', 'https://example.test'));
    assertType('GuzzleHttp\Promise\PromiseInterface', Http::timeout(30)->async()->get('https://example.test'));
    assertType('GuzzleHttp\Promise\PromiseInterface', Http::withHeaders(['X-Foo' => 'bar'])->async()->post('https://example.test'));

    assertType('Hypervel\Contracts\Cache\Repository', Cache::store());
    assertType('\'123\'', Cache::remember(
        key: 'cache-key',
        ttl: 60,
        callback: static fn (): string => '123',
    ));
    assertType('123', Cache::remember(
        key: 'cache-key',
        ttl: null,
        callback: static fn (): int => 123,
    ));
}
