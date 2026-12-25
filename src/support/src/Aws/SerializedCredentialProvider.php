<?php

declare(strict_types=1);

namespace Hypervel\Support\Aws;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Locker;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function explode;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function ltrim;
use function spl_object_id;
use function str_contains;
use function strtolower;
use function swoole_clear_error;
use function swoole_last_error;

/**
 * Keep a shared credential provider's pending work in the coroutine invoking it.
 */
class SerializedCredentialProvider
{
    protected readonly Closure $provider;

    protected readonly string $lockKey;

    /** @var array<string, int> Lock key => owning coroutine ID */
    protected static array $owners = [];

    /**
     * Create a serialized credential provider.
     */
    public function __construct(callable $provider)
    {
        $this->provider = $provider(...);
        $this->lockKey = 'aws-credential-provider.' . $this->identity($provider);
    }

    /**
     * Identify the state behind a callable: one lock per bound object, whichever method is called on it.
     */
    protected function identity(callable $provider): string
    {
        if (is_string($provider) && str_contains($provider, '::')) {
            $provider = explode('::', $provider, 2);
        }

        return match (true) {
            is_object($provider) => 'object:' . spl_object_id($provider),
            is_array($provider) && is_object($provider[0]) => 'object:' . spl_object_id($provider[0]),
            is_array($provider) => 'static:' . strtolower(ltrim($provider[0], '\\')),
            // @phpstan-ignore argument.type (only function names remain after handling objects, arrays and static method strings)
            default => 'function:' . strtolower(ltrim($provider, '\\')),
        };
    }

    /**
     * Resolve this caller's credentials before releasing the shared provider.
     */
    public function __invoke(mixed ...$arguments): PromiseInterface
    {
        // Waiting drains Guzzle callbacks, which may request credentials again.
        $coroutine = EngineCoroutine::id();
        $acquiresLock = (static::$owners[$this->lockKey] ?? null) !== $coroutine;

        if ($acquiresLock) {
            while (! Locker::lock($this->lockKey)) {
                // The previous caller finished; compete to run the provider next.
            }

            static::$owners[$this->lockKey] = $coroutine;
        }

        // An earlier, handled cancellation must not make this provider's failure look canceled.
        swoole_clear_error();

        try {
            $credentials = ($this->provider)(...$arguments)->wait();

            // AWS SDK 3.414+ memoize() falls back to cached credentials on refresh errors,
            // including a refresh interrupted by coroutine cancellation.
            if ($this->interruptedByCancellation()) {
                throw new CanceledException('Resolving AWS credentials was canceled.');
            }

            return Create::promiseFor($credentials);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // SDK providers can rethrow an interrupted fetch without its cause.
            if ($this->interruptedByCancellation()) {
                throw new CanceledException('Resolving AWS credentials was canceled.', previous: $exception);
            }

            return Create::rejectionFor($exception);
        } finally {
            if ($acquiresLock) {
                unset(static::$owners[$this->lockKey]);
                Locker::unlock($this->lockKey);
            }
        }
    }

    /**
     * Determine whether the current invocation was interrupted by coroutine cancellation.
     */
    protected function interruptedByCancellation(): bool
    {
        return EngineCoroutine::isCanceled()
            && in_array(swoole_last_error(), [SWOOLE_ERROR_CO_CANCELED, SOCKET_ECANCELED], true);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$owners = [];
    }
}
