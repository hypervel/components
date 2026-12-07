<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Facades;

use Closure;
use Hypervel\Support\Facades\Facade;

/**
 * @method static void assertNothingSent()
 * @method static void assertNotSent(callable|string $value)
 * @method static void assertSent(callable|string $value)
 * @method static void assertSentCount(int $count, null|string $requestClass = null)
 * @method static void assertSentInOrder(array<int, callable|string> $callbacks)
 * @method static void clearCache(\Hypervel\Saloon\Http\Connector $connector, \Hypervel\Saloon\Http\Request $request)
 * @method static \Hypervel\Saloon\SaloonManager clearFake()
 * @method static \Hypervel\Saloon\Http\PendingRequest<TDto> createPendingRequest<TDto>(\Hypervel\Saloon\Http\Connector $connector, \Hypervel\Saloon\Http\Request<TDto> $request)
 * @method static \Hypervel\Saloon\Http\Faking\MockClient fake(array<array-key, (callable(\Hypervel\Saloon\Http\PendingRequest): (\Hypervel\Saloon\Http\Faking\Fixture|\Hypervel\Saloon\Http\Faking\MockResponse))|\Hypervel\Saloon\Http\Faking\Fixture|\Hypervel\Saloon\Http\Faking\MockResponse>|\Hypervel\Saloon\Http\Faking\MockClient $responses = [])
 * @method static \Hypervel\Saloon\SaloonManager fixturePath(string $path)
 * @method static string getFixturePath()
 * @method static ($policy is \Hypervel\RateLimiter\Cooldown ? \Hypervel\RateLimiter\CooldownResult : \Hypervel\RateLimiter\LimitResult) inspectRateLimit(\Hypervel\Saloon\Http\Connector|\Hypervel\Saloon\Http\Request $resource, \Hypervel\RateLimiter\AdmissionPolicy|\Hypervel\RateLimiter\Cooldown $policy)
 * @method static \Hypervel\Saloon\Http\MiddlewarePipeline middleware()
 * @method static \Hypervel\Saloon\Http\Faking\MockClient|null mockClient()
 * @method static string|null resolveCacheScope(\Hypervel\Saloon\Http\PendingRequest $pendingRequest)
 * @method static \Hypervel\Saloon\SaloonManager resolveCacheScopeUsing(null|(Closure(\Hypervel\Saloon\Http\PendingRequest): ?string) $resolver)
 * @method static \Hypervel\Saloon\Http\Response<TDto> send<TDto>(\Hypervel\Saloon\Http\Connector $connector, \Hypervel\Saloon\Http\Request<TDto> $request, \Hypervel\Saloon\Http\Faking\MockClient|null $mockClient = null)
 * @method static void setEventDispatcher(\Hypervel\Contracts\Events\Dispatcher $events)
 * @method static \Hypervel\Saloon\SaloonManager throwOnMissingFixtures(bool $throw = true)
 * @method static bool throwsOnMissingFixtures()
 *
 * @see \Hypervel\Saloon\SaloonManager
 */
class Saloon extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'saloon';
    }
}
