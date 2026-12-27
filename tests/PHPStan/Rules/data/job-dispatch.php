<?php

namespace Hypervel\Tests\PHPStan\Rules\Data;

HypervelJob::dispatch();
HypervelJob::dispatchSync();
HypervelJob::dispatchAfterResponse();

HypervelJob::dispatch('foo');
HypervelJob::dispatch(1, 'foo');
HypervelJob::dispatch(true, false);

HypervelJob::dispatchSync('foo');
HypervelJob::dispatchSync(1, 'foo');
HypervelJob::dispatchSync(true, false);

HypervelJob::dispatchAfterResponse('foo');
HypervelJob::dispatchAfterResponse(1, 'foo');
HypervelJob::dispatchAfterResponse(true, false);

HypervelJob::dispatchIf(true, 1, 'foo');
HypervelJob::dispatchUnless(true, 1, 1);

HypervelJobWithoutConstructor::dispatch();
HypervelJobWithoutConstructor::dispatch('foo');
HypervelJobWithoutConstructor::dispatchSync();
HypervelJobWithoutConstructor::dispatchSync('foo');
HypervelJobWithoutConstructor::dispatchAfterResponse();
HypervelJobWithoutConstructor::dispatchAfterResponse('foo');

HypervelJobWithoutConstructor::dispatchIf(true);
HypervelJobWithoutConstructor::dispatchUnless(true, 'foo');

HypervelJob::dispatchIf(foo: 1, bar: 'foo', boolean: true);
HypervelJob::dispatch(foo: 'foo', bar: 1);
HypervelJob::dispatch(bar: 'foo', foo: 1);
HypervelJob::dispatch(...['foo', 1]);
HypervelJob::dispatch(...[1, 'foo']);
HypervelJob::dispatchIf(true, ...['foo', 1]);
HypervelJob::dispatchUnless(true, ...[1, 'foo']);
HypervelJob::dispatch(...);
UnknownJob::dispatch();

HypervelJobWithPrivateConstructor::dispatch('foo');
HypervelJobWithPrivateConstructor::dispatch(1);

// The constructor runs before a closure condition. A custom dispatch method
// can define a different signature.
HypervelJob::dispatchIf(static fn (HypervelJob $job): bool => true, 1, 'foo');
HypervelJob::dispatchUnless(foo: 'foo', boolean: false);
HypervelJob::dispatchIf(...[true, 'foo', 1]);
HypervelJobWithOwnDispatch::dispatch(1);

// dispatchAfterResponse() forwards its arguments to dispatch().
HypervelJobWithOwnDispatch::dispatchAfterResponse(1);
HypervelJobWithOwnDispatch::dispatchAfterResponse('foo');
HypervelJobWithProtectedDispatch::dispatchAfterResponse('foo');
HypervelJobWithProtectedDispatch::dispatchAfterResponse(1);
HypervelJobWithReferenceDispatch::dispatchAfterResponse(1);
HypervelJobWithReferenceDispatch::dispatchAfterResponse('foo');

// Method names are case-insensitive.
HypervelJob::DISPATCH(1, 'foo');

// self, static and parent forward the called class. A subclass can change
// the constructor, but calls from a final class always use its own constructor,
// even through parent::dispatch().
class HypervelParentJob
{
    use \Hypervel\Foundation\Bus\Dispatchable;

    public function __construct(public string $foo)
    {
    }

    public static function dispatchDefault(): \Hypervel\Foundation\Bus\PendingDispatch
    {
        return static::dispatch(1);
    }
}

final class HypervelChildJob extends HypervelParentJob
{
    public function __construct(public int $bar)
    {
        parent::__construct((string) $bar);
    }

    public static function dispatch(mixed ...$arguments): \Hypervel\Foundation\Bus\PendingDispatch
    {
        return parent::dispatch('foo');
    }
}
