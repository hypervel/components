<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

use Closure;
use Exception;
use Hypervel\Contracts\Broadcasting\Broadcaster as BroadcasterContract;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\BindingRegistrar;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Reflector;
use ReflectionClass;
use ReflectionFunction;
use ReflectionParameter;
use Stringable;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function array_map;
use function array_values;
use function call_user_func;
use function class_exists;
use function is_a;
use function is_callable;
use function is_null;
use function is_numeric;
use function preg_match;
use function preg_replace;
use function str_replace;

abstract class Broadcaster implements BroadcasterContract
{
    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The callback to resolve the authenticated user information.
     */
    protected ?Closure $authenticatedUserCallback = null;

    /**
     * The registered channel authenticators.
     *
     * @var array<string, callable|string>
     */
    protected static array $channels = [];

    /**
     * The registered channel options.
     *
     * @var array<string, array<string, mixed>>
     */
    protected static array $channelOptions = [];

    /**
     * The registered global channel authenticators.
     *
     * @var array<string, callable|string>
     */
    protected static array $globalChannels = [];

    /**
     * The registered global channel options.
     *
     * @var array<string, array<string, mixed>>
     */
    protected static array $globalChannelOptions = [];

    /**
     * The callback used to format outgoing channel values.
     */
    protected static ?Closure $channelFormatter = null;

    /**
     * The callback used to authorize incoming channel names.
     *
     * @var null|Closure(Request, string): (null|AuthorizedChannel|string)
     */
    protected static ?Closure $channelAuthorizer = null;

    /**
     * The binding registrar instance.
     */
    protected ?BindingRegistrar $bindingRegistrar = null;

    /**
     * Resolve the authenticated user payload for the incoming connection request.
     *
     * See: https://pusher.com/docs/channels/library_auth_reference/auth-signatures/#user-authentication.
     *
     * @return null|array<string, mixed>
     */
    public function resolveAuthenticatedUser(Request $request): ?array
    {
        if ($this->authenticatedUserCallback) {
            return $this->authenticatedUserCallback->__invoke($request);
        }

        return null;
    }

    /**
     * Register the user retrieval callback used to authenticate connections.
     *
     * The callback persists in instance state on the cached broadcaster
     * for the worker lifetime; per-request use races across coroutines.
     *
     * See: https://pusher.com/docs/channels/library_auth_reference/auth-signatures/#user-authentication.
     */
    #[BootOnly(whenShared: true)]
    public function resolveAuthenticatedUserUsing(?Closure $callback): void
    {
        $this->authenticatedUserCallback = $callback;
    }

    /**
     * Register a channel authenticator.
     *
     * The channel authorizer and options persist in shared static state on
     * the Broadcaster class for the worker lifetime and apply to every
     * subsequent connection authentication.
     *
     * @return $this
     */
    #[BootOnly]
    public function channel(HasBroadcastChannel|string $channel, callable|string $callback, array $options = []): static
    {
        if ($channel instanceof HasBroadcastChannel) {
            $channel = $channel->broadcastChannelRoute();
        } elseif (class_exists($channel) && is_a($channel, HasBroadcastChannel::class, true)) {
            $channel = (new $channel)->broadcastChannelRoute();
        }

        if (($options['global'] ?? false) === true) {
            static::$globalChannels[$channel] = $callback;

            static::$globalChannelOptions[$channel] = $options;
        } else {
            static::$channels[$channel] = $callback;

            static::$channelOptions[$channel] = $options;
        }

        return $this;
    }

    /**
     * Register the outgoing channel formatter.
     *
     * The callback persists in shared static state for the worker lifetime
     * and applies to every broadcaster across all coroutines.
     */
    #[BootOrTestsOnly]
    public static function formatChannelsUsing(?Closure $callback): void
    {
        static::$channelFormatter = $callback;
    }

    /**
     * Get the registered outgoing channel formatter.
     */
    public static function channelFormatter(): ?Closure
    {
        return static::$channelFormatter;
    }

    /**
     * Register the incoming channel authorizer.
     *
     * The callback persists in shared static state for the worker lifetime
     * and applies to every broadcaster across all coroutines.
     */
    #[BootOrTestsOnly]
    public static function authorizeChannelsUsing(?Closure $callback): void
    {
        static::$channelAuthorizer = $callback;
    }

    /**
     * Authenticate the incoming request for a given channel.
     *
     * @throws AccessDeniedHttpException
     */
    protected function verifyUserCanAccessChannel(
        Request $request,
        string $channel,
        bool $guarded = false,
    ): mixed {
        $global = null;
        $authorizeUser = null;

        if (static::$channelAuthorizer !== null) {
            $authorized = (static::$channelAuthorizer)($request, $channel)
                ?? throw new AccessDeniedHttpException;

            if ($authorized instanceof AuthorizedChannel) {
                $channel = $authorized->channel;
                $global = $authorized->global;
                $authorizeUser = $authorized->authorizeUser;
            } else {
                $channel = $authorized;
            }
        }

        $scopes = match ($global) {
            false => [[static::$channels, static::$channelOptions]],
            true => [[static::$globalChannels, static::$globalChannelOptions]],
            null => [
                [static::$channels, static::$channelOptions],
                [static::$globalChannels, static::$globalChannelOptions],
            ],
        };

        foreach ($scopes as [$channels, $optionsByPattern]) {
            foreach ($channels as $pattern => $callback) {
                if (! $this->channelNameMatchesPattern($channel, $pattern)) {
                    continue;
                }

                $user = $this->retrieveUser($request, $channel, $optionsByPattern[$pattern]);

                if ($guarded && ! $user) {
                    throw new AccessDeniedHttpException;
                }

                if ($user !== null && $authorizeUser !== null && ! $authorizeUser($user)) {
                    throw new AccessDeniedHttpException;
                }

                $parameters = $this->extractAuthParameters($pattern, $channel, $callback);

                $handler = $this->normalizeChannelHandlerToCallable($callback);

                $result = $handler($user, ...$parameters);

                if ($result === false) {
                    throw new AccessDeniedHttpException;
                }
                if ($result) {
                    return $this->validAuthenticationResponseForChannel($request, $result, $channel, $user);
                }
            }
        }

        throw new AccessDeniedHttpException;
    }

    /**
     * Return the valid authentication response for the authorized channel.
     */
    protected function validAuthenticationResponseForChannel(
        Request $request,
        mixed $result,
        string $channel,
        mixed $user = null,
    ): mixed {
        return $this->validAuthenticationResponse($request, $result);
    }

    /**
     * Extract the parameters from the given pattern and channel.
     *
     * @return list<mixed>
     */
    protected function extractAuthParameters(string $pattern, string $channel, callable|string $callback): array
    {
        $callbackParameters = $this->extractParameters($callback);

        return (new Collection($this->extractChannelKeys($pattern, $channel)))
            ->reject(fn ($value, $key) => is_numeric($key))
            ->map(fn ($value, $key) => $this->resolveBinding($key, $value, $callbackParameters))
            ->values()
            ->all();
    }

    /**
     * Extract the parameters out of what the user passed to handle the channel authentication.
     *
     * @return list<ReflectionParameter>
     *
     * @throws Exception
     */
    protected function extractParameters(callable|string $callback): array
    {
        if (is_callable($callback)) {
            return (new ReflectionFunction(Closure::fromCallable($callback)))->getParameters();
        }

        return $this->extractParametersFromClass($callback);
    }

    /**
     * Extract the parameters out of a class channel's "join" method.
     *
     * @return list<ReflectionParameter>
     *
     * @throws Exception
     */
    protected function extractParametersFromClass(string $callback): array
    {
        // @phpstan-ignore argument.type (reflection checks the channel class name)
        $reflection = new ReflectionClass($callback);

        if (! $reflection->hasMethod('join')) {
            throw new Exception('Class based channel must define a "join" method.');
        }

        return $reflection->getMethod('join')->getParameters();
    }

    /**
     * Extract the channel keys from the incoming channel name.
     *
     * @return array<array-key, string>
     */
    protected function extractChannelKeys(string $pattern, string $channel): array
    {
        preg_match('/^' . preg_replace('/\{(.*?)\}/', '(?<$1>[^\.]+)', $pattern) . '/', $channel, $keys);

        return $keys;
    }

    /**
     * Resolve the given parameter binding.
     *
     * @param array<int, ReflectionParameter> $callbackParameters
     */
    protected function resolveBinding(string $key, string $value, array $callbackParameters): mixed
    {
        $newValue = $this->resolveExplicitBindingIfPossible($key, $value);

        return $newValue === $value ? $this->resolveImplicitBindingIfPossible(
            $key,
            $value,
            $callbackParameters
        ) : $newValue;
    }

    /**
     * Resolve an explicit parameter binding if applicable.
     */
    protected function resolveExplicitBindingIfPossible(string $key, mixed $value): mixed
    {
        $binder = $this->binder();

        if ($binder && $binder->getBindingCallback($key)) {
            return call_user_func($binder->getBindingCallback($key), $value);
        }

        return $value;
    }

    /**
     * Resolve an implicit parameter binding if applicable.
     *
     * @param array<int, ReflectionParameter> $callbackParameters
     *
     * @throws AccessDeniedHttpException
     */
    protected function resolveImplicitBindingIfPossible(string $key, string $value, array $callbackParameters): mixed
    {
        foreach ($callbackParameters as $parameter) {
            if (! $this->isImplicitlyBindable($key, $parameter)) {
                continue;
            }

            $className = Reflector::getParameterClassName($parameter);

            if (is_null($model = (new $className)->resolveRouteBinding($value))) {
                throw new AccessDeniedHttpException;
            }

            return $model;
        }

        return $value;
    }

    /**
     * Determine if a given key and parameter is implicitly bindable.
     */
    protected function isImplicitlyBindable(string $key, ReflectionParameter $parameter): bool
    {
        return $parameter->getName() === $key
            && Reflector::isParameterSubclassOf($parameter, UrlRoutable::class);
    }

    /**
     * Format the channel array into an array of strings.
     *
     * @param array<array-key, string|Stringable> $channels
     * @return list<string>
     */
    protected function formatChannels(array $channels): array
    {
        if (static::$channelFormatter !== null) {
            $channels = (static::$channelFormatter)($channels);
        }

        return array_values(array_map(
            static fn (mixed $channel): string => (string) $channel,
            $channels,
        ));
    }

    /**
     * Get the model binding registrar instance.
     */
    protected function binder(): ?BindingRegistrar
    {
        if (! $this->bindingRegistrar) {
            $this->bindingRegistrar = $this->container->bound(BindingRegistrar::class)
                ? $this->container->make(BindingRegistrar::class)
                : null;
        }

        return $this->bindingRegistrar;
    }

    /**
     * Normalize the given callback into a callable.
     */
    protected function normalizeChannelHandlerToCallable(callable|string $callback): callable
    {
        return is_callable($callback) ? $callback : function (...$args) use ($callback) {
            return $this->container->make($callback)->join(...$args);
        };
    }

    /**
     * Retrieve the authenticated user using the configured guard (if any).
     *
     * Accepts explicit pattern options so callers matching scoped and global
     * registrations of the same pattern can preserve per-pattern guards.
     *
     * @param null|array<string, mixed> $options
     */
    protected function retrieveUser(Request $request, string $channel, ?array $options = null): mixed
    {
        $options ??= $this->retrieveChannelOptions($channel);

        $guards = $options['guards'] ?? null;

        if (is_null($guards)) {
            return $request->user();
        }

        foreach (Arr::wrap($guards) as $guard) {
            if ($user = $request->user($guard)) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Retrieve options for a certain channel.
     *
     * @return array<string, mixed>
     */
    protected function retrieveChannelOptions(string $channel): array
    {
        foreach ([static::$channelOptions, static::$globalChannelOptions] as $channelOptions) {
            foreach ($channelOptions as $pattern => $options) {
                if (! $this->channelNameMatchesPattern($channel, $pattern)) {
                    continue;
                }

                return $options;
            }
        }

        return [];
    }

    /**
     * Check if the channel name from the request matches a pattern from registered channels.
     */
    protected function channelNameMatchesPattern(string $channel, string $pattern): bool
    {
        $pattern = str_replace('.', '\.', $pattern);

        return (bool) preg_match('/^' . preg_replace('/\{(.*?)\}/', '([^\.]+)', $pattern) . '$/', $channel);
    }

    /**
     * Get all of the registered channels.
     */
    public function getChannels(): Collection
    {
        return new Collection(static::$channels + static::$globalChannels);
    }

    /**
     * Get the channels registered without the global option.
     *
     * @return array<string, callable|string>
     */
    public static function scopedChannels(): array
    {
        return static::$channels;
    }

    /**
     * Get the channels registered with the global option.
     *
     * @return array<string, callable|string>
     */
    public static function globalChannels(): array
    {
        return static::$globalChannels;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$channels = [];
        static::$channelOptions = [];
        static::$globalChannels = [];
        static::$globalChannelOptions = [];
        static::$channelFormatter = null;
        static::$channelAuthorizer = null;
    }
}
