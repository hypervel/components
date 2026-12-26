<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Faker\Factory as FakerFactory;
use Faker\Generator as FakerGenerator;
use Hypervel\Broadcasting\FakePendingBroadcast;
use Hypervel\Broadcasting\PendingBroadcast;
use Hypervel\Cache\CacheManager;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Access\Gate;
use Hypervel\Contracts\Auth\Factory as AuthFactoryContract;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastFactory;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Hypervel\Contracts\Cookie\Factory as CookieFactory;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Contracts\Routing\UrlGenerator as UrlGeneratorContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Contracts\Validation\Factory as ValidatorFactoryContract;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Cookie\CookieJar;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bus\PendingClosureDispatch;
use Hypervel\Foundation\Bus\PendingDispatch;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response as HypervelResponse;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Log\LogManager;
use Hypervel\Queue\CallQueuedClosure;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\Router;
use Hypervel\Session\SessionManager;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\Env;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Str;
use Hypervel\Support\Uri;
use Hypervel\Translation\Translator;
use League\Uri\Contracts\UriInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Hypervel\Filesystem\join_paths;
use function Hypervel\Support\enum_value;

if (! function_exists('abort')) {
    /**
     * Throw an HttpException with the given data.
     *
     * @param int|Responsable|Response $code
     * @param array<string, mixed> $headers
     *
     * @throws HttpException
     * @throws NotFoundHttpException
     * @throws HttpResponseException
     */
    function abort(mixed $code, string $message = '', array $headers = []): never
    {
        if ($code instanceof Response) {
            throw new HttpResponseException($code);
        }
        if ($code instanceof Responsable) {
            throw new HttpResponseException($code->toResponse(request()));
        }

        app()->abort($code, $message, $headers);
    }
}

if (! function_exists('abort_if')) {
    /**
     * Throw an HttpException with the given data if the given condition is true.
     *
     * @param int|Responsable|Response $code
     * @param array<string, mixed> $headers
     *
     * @throws HttpException
     * @throws NotFoundHttpException
     */
    function abort_if(bool $boolean, mixed $code, string $message = '', array $headers = []): void
    {
        if (! $boolean) {
            return;
        }

        abort($code, $message, $headers);
    }
}

if (! function_exists('abort_unless')) {
    /**
     * Throw an HttpException with the given data unless the given condition is true.
     *
     * @param int|Responsable|Response $code
     * @param array<string, mixed> $headers
     *
     * @throws HttpException
     * @throws NotFoundHttpException
     */
    function abort_unless(bool $boolean, mixed $code, string $message = '', array $headers = []): void
    {
        if ($boolean) {
            return;
        }

        abort($code, $message, $headers);
    }
}

if (! function_exists('action')) {
    /**
     * Generate the URL to a controller action.
     *
     * @param array<int, string>|string $name
     */
    function action(array|string $name, mixed $parameters = [], bool $absolute = true): string
    {
        return app('url')->action($name, $parameters, $absolute);
    }
}

if (! function_exists('app')) {
    /**
     * Get the available container instance.
     *
     * @template TClass of object
     *
     * @param null|class-string<TClass>|string $abstract
     * @param array<array-key, mixed> $parameters
     *
     * @return ($abstract is class-string<TClass> ? TClass : ($abstract is null ? Application : mixed))
     */
    function app(?string $abstract = null, array $parameters = []): mixed
    {
        if (is_null($abstract)) {
            return Container::getInstance();
        }

        return Container::getInstance()->make($abstract, $parameters);
    }
}

if (! function_exists('app_id')) {
    /**
     * Get the configured application identifier for config defaults.
     *
     * Use this helper only in config files. Runtime code should read
     * config('app.id') / $config->string('app.id') so the identifier is
     * read from cached config instead of re-validating or re-normalizing env.
     */
    function app_id(): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (app_id() supplies configuration defaults while configuration loads)
        $id = Env::get('APP_ID');

        if ($id !== null && $id !== '') {
            $id = (string) $id;

            if (! preg_match('/^[a-z0-9_]+$/', $id)) {
                throw new \InvalidArgumentException(
                    'APP_ID must contain only lowercase letters, numbers, and underscores.'
                );
            }

            return $id;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (app_id() supplies configuration defaults while configuration loads)
        return Str::slug(Str::snake((string) Env::get('APP_NAME', 'hypervel')), '_') ?: 'hypervel';
    }
}

if (! function_exists('app_path')) {
    /**
     * Get the path to the application folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function app_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'app', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->path($path);
    }
}

if (! function_exists('asset')) {
    /**
     * Generate an asset path for the application.
     */
    function asset(string $path, ?bool $secure = null): string
    {
        return app('url')->asset($path, $secure);
    }
}

if (! function_exists('auth')) {
    /**
     * Get the auth manager or a specific guard instance.
     *
     * @return ($guard is null ? AuthFactoryContract : Guard)
     */
    function auth(?string $guard = null): AuthFactoryContract|Guard
    {
        if (is_null($guard)) {
            return app(AuthFactoryContract::class);
        }

        return app(AuthFactoryContract::class)->guard($guard);
    }
}

if (! function_exists('back')) {
    /**
     * Create a new redirect response to the previous location.
     *
     * @param array<string, mixed> $headers
     */
    function back(int $status = 302, array $headers = [], false|string $fallback = false, bool $enforceSameOrigin = true): RedirectResponse
    {
        return app('redirect')->back($status, $headers, $fallback, $enforceSameOrigin);
    }
}

if (! function_exists('base_path')) {
    /**
     * Get the path to the base of the install.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function base_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->basePath($path);
    }
}

if (! function_exists('bcrypt')) {
    /**
     * Hash the given value against the bcrypt algorithm.
     *
     * @param array<string, mixed> $options
     */
    function bcrypt(#[\SensitiveParameter] string $value, array $options = []): string
    {
        return app('hash')->driver('bcrypt')->make($value, $options);
    }
}

if (! function_exists('broadcast')) {
    /**
     * Begin broadcasting an event.
     */
    function broadcast(mixed $event = null): PendingBroadcast
    {
        return app(BroadcastFactory::class)->event($event);
    }
}

if (! function_exists('broadcast_if')) {
    /**
     * Begin broadcasting an event if the given condition is true.
     */
    function broadcast_if(bool $boolean, mixed $event = null): PendingBroadcast
    {
        if ($boolean) {
            return app(BroadcastFactory::class)->event(value($event));
        }

        return new FakePendingBroadcast;
    }
}

if (! function_exists('broadcast_unless')) {
    /**
     * Begin broadcasting an event unless the given condition is true.
     */
    function broadcast_unless(bool $boolean, mixed $event = null): PendingBroadcast
    {
        return broadcast_if(! $boolean, $event);
    }
}

if (! function_exists('cache')) {
    /**
     * Get / set the specified cache value.
     *
     * If an array is passed, we'll assume you want to put to the cache.
     *
     * @param null|non-empty-array<string, mixed>|string $key key|data
     * @param mixed $default default|expiration|null
     * @return ($key is null ? CacheManager : ($key is string ? mixed : bool))
     *
     * @throws InvalidArgumentException
     */
    function cache(mixed $key = null, mixed $default = null): mixed
    {
        $manager = Container::getInstance()->make('cache');

        if (is_null($key)) {
            return $manager;
        }

        if (is_string($key)) {
            return $manager->get($key, $default);
        }

        if (! is_array($key)) {
            throw new InvalidArgumentException(
                'When setting a value in the cache, you must pass an array of key / value pairs.'
            );
        }

        return $manager->put(key($key), array_first($key), ttl: $default);
    }
}

if (! function_exists('config')) {
    /**
     * Get / set the specified configuration value.
     *
     * If an array is passed as the key, we will assume you want to set an array of values.
     *
     * @param null|array<string, mixed>|string $key
     * @return ($key is null ? ConfigRepository : ($key is string ? mixed : null))
     */
    function config(mixed $key = null, mixed $default = null): mixed
    {
        $config = Container::getInstance()->make('config');

        if (is_null($key)) {
            return $config;
        }

        if (is_array($key)) {
            $config->set($key);

            return null;
        }

        // @phpstan-ignore hypervel.untypedConfigRead (The keyed helper forwards reads of arbitrary configuration values.)
        return $config->get($key, $default);
    }
}

if (! function_exists('config_path')) {
    /**
     * Get the configuration path.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function config_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'config', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->configPath($path);
    }
}

if (! function_exists('context')) {
    /**
     * Get / set the specified context value.
     *
     * @param null|array<array-key, mixed>|string $key
     * @return ($key is string ? mixed : ContextRepository)
     */
    function context(array|string|null $key = null, mixed $default = null): mixed
    {
        $context = app(ContextRepository::class);

        return match (true) {
            is_null($key) => $context,
            is_array($key) => $context->add($key),
            default => $context->get($key, $default),
        };
    }
}

if (! function_exists('cookie')) {
    /**
     * Create a new cookie instance.
     *
     * @param null|''|'lax'|'none'|'strict' $sameSite
     * @return ($name is null ? CookieJar : Cookie)
     */
    function cookie(UnitEnum|string|null $name = null, ?string $value = null, int $minutes = 0, ?string $path = null, ?string $domain = null, ?bool $secure = null, bool $httpOnly = true, bool $raw = false, ?string $sameSite = null): CookieJar|Cookie
    {
        /** @var CookieJar $cookieManager */
        $cookieManager = app(CookieFactory::class);

        if (is_null($name)) {
            return $cookieManager;
        }

        return $cookieManager->make($name, $value, $minutes, $path, $domain, $secure, $httpOnly, $raw, $sameSite);
    }
}

if (! function_exists('csrf_field')) {
    /**
     * Generate a CSRF token form field.
     */
    function csrf_field(): HtmlString
    {
        return new HtmlString('<input type="hidden" name="_token" value="' . csrf_token() . '" autocomplete="off">');
    }
}

if (! function_exists('csrf_token')) {
    /**
     * Get the CSRF token value.
     *
     * @throws RuntimeException
     */
    function csrf_token(): ?string
    {
        $session = app('session');

        if (! isset($session)) {
            throw new RuntimeException('Application session store not set.');
        }

        return $session->token();
    }
}

if (! function_exists('database_path')) {
    /**
     * Get the path to the database folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function database_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'database', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->databasePath($path);
    }
}

if (! function_exists('decrypt')) {
    /**
     * Decrypt the given value.
     *
     * @return ($unserialize is false ? string : mixed)
     */
    function decrypt(string $value, bool $unserialize = true): mixed
    {
        return app('encrypter')->decrypt($value, $unserialize);
    }
}

if (! function_exists('dispatch')) {
    /**
     * Dispatch a job to its appropriate handler.
     *
     * @return ($job is Closure ? PendingClosureDispatch : PendingDispatch)
     */
    function dispatch(mixed $job): PendingClosureDispatch|PendingDispatch
    {
        return $job instanceof Closure
            ? new PendingClosureDispatch(CallQueuedClosure::create($job))
            : new PendingDispatch($job);
    }
}

if (! function_exists('dispatch_sync')) {
    /**
     * Dispatch a command to its appropriate handler in the current process.
     *
     * Queueable jobs will be dispatched to the "sync" queue.
     */
    function dispatch_sync(mixed $job, mixed $handler = null): mixed
    {
        return Container::getInstance()
            ->make(BusDispatcherContract::class)
            ->dispatchSync($job, $handler);
    }
}

if (! function_exists('encrypt')) {
    /**
     * Encrypt the given value.
     */
    function encrypt(#[\SensitiveParameter] mixed $value, bool $serialize = true): string
    {
        return app('encrypter')->encrypt($value, $serialize);
    }
}

if (! function_exists('event')) {
    /**
     * Dispatch an event and call the listeners.
     */
    function event(mixed ...$args): mixed
    {
        return app('events')->dispatch(...$args);
    }
}

if (! function_exists('fake') && class_exists(FakerFactory::class)) {
    /**
     * Get a faker instance.
     */
    function fake(?string $locale = null): FakerGenerator
    {
        if (app()->bound('config')) {
            $locale ??= app('config')->string('app.faker_locale');
        }

        $locale ??= 'en_US';

        $abstract = FakerGenerator::class . ':' . $locale;

        if (! app()->bound($abstract)) {
            app()->singleton($abstract, fn () => FakerFactory::create($locale));
        }

        return app()->make($abstract);
    }
}

if (! function_exists('info')) {
    /**
     * Write some information to the log.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     * @param array<array-key, mixed> $context
     * @param bool $callerLocation Whether to add the calling file and line to the context as "caller_location"
     */
    function info(Arrayable|Jsonable|Stringable|array|string $message, array $context = [], bool $callerLocation = false): void
    {
        if ($callerLocation) {
            $traces = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
            // @phpstan-ignore offsetAccess.notFound (info() is called from a source file), offsetAccess.notFound (info() is called from a source file)
            $context['caller_location'] = sprintf('%s:%s', $traces[0]['file'], $traces[0]['line']);
        }

        logger()->info($message, $context);
    }
}

if (! function_exists('lang_path')) {
    /**
     * Get the path to the language folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function lang_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'lang', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->langPath($path);
    }
}

if (! function_exists('logger')) {
    /**
     * Log a debug message to the logs.
     *
     * @param null|array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     * @param array<array-key, mixed> $context
     * @return ($message is null ? LoggerInterface : null)
     */
    function logger(Arrayable|Jsonable|Stringable|array|string|null $message = null, array $context = []): ?LoggerInterface
    {
        $logger = app(LoggerInterface::class);
        if (is_null($message)) {
            return $logger;
        }

        $logger->debug($message, $context);

        return null;
    }
}

if (! function_exists('logs')) {
    /**
     * Get a log driver instance.
     *
     * @return ($driver is null ? LogManager : LoggerInterface)
     */
    function logs(?string $driver = null): LoggerInterface|LogManager
    {
        return $driver !== null ? app('log')->driver($driver) : app('log');
    }
}

if (! function_exists('method_field')) {
    /**
     * Generate a form field to spoof the HTTP verb used by forms.
     */
    function method_field(string $method): HtmlString
    {
        return new HtmlString('<input type="hidden" name="_method" value="' . e($method, false) . '">');
    }
}

// REMOVED: mix(); Hypervel uses Vite instead of Laravel Mix.

if (! function_exists('now')) {
    /**
     * Create a new configured Carbon instance for the current time.
     */
    function now(\UnitEnum|\DateTimeZone|string|null $tz = null): CarbonImmutable
    {
        return Date::now(enum_value($tz));
    }
}

if (! function_exists('old')) {
    /**
     * Retrieve an old input item.
     */
    function old(?string $key = null, mixed $default = null): mixed
    {
        return app('request')->old($key, $default);
    }
}

if (! function_exists('policy')) {
    /**
     * Get a policy instance for a given class.
     */
    function policy(object|string $class): mixed
    {
        return app(Gate::class)->getPolicyFor($class);
    }
}

if (! function_exists('precognitive')) {
    /**
     * Handle a Precognition controller hook.
     */
    function precognitive(?callable $callable = null): mixed
    {
        $callable ??= function () {
        };

        $payload = $callable(function ($default, $precognition = null) {
            $response = request()->isPrecognitive()
                ? ($precognition ?? $default)
                : $default;

            abort(Router::toResponse(request(), value($response)));
        });

        if (request()->isPrecognitive()) {
            abort(204, headers: ['Precognition-Success' => 'true']);
        }

        return $payload;
    }
}

if (! function_exists('public_path')) {
    /**
     * Get the path to the public folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function public_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'public', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->publicPath($path);
    }
}

if (! function_exists('redirect')) {
    /**
     * Get an instance of the redirector or create a redirect response.
     *
     * @param array<string, mixed> $headers
     * @return ($to is null ? Redirector : RedirectResponse)
     */
    function redirect(Uri|string|null $to = null, int $status = 302, array $headers = [], ?bool $secure = null): Redirector|RedirectResponse
    {
        if (is_null($to)) {
            return app('redirect');
        }

        return app('redirect')->to($to, $status, $headers, $secure);
    }
}

if (! function_exists('report')) {
    /**
     * Report an exception.
     *
     * @param array<array-key, mixed> $context
     * @param null|LogLevel::* $level
     */
    function report(string|Throwable $exception, array $context = [], ?string $level = null): void
    {
        if (is_string($exception)) {
            $exception = new Exception($exception);
        }

        if (is_null($level)) {
            app(ExceptionHandlerContract::class)->report($exception, $context);

            return;
        }

        app(ExceptionHandlerContract::class)->report($exception, $context, $level);
    }
}

if (! function_exists('report_if')) {
    /**
     * Report an exception if the given condition is true.
     *
     * @param array<array-key, mixed> $context
     * @param null|LogLevel::* $level
     */
    function report_if(bool $boolean, string|Throwable $exception, array $context = [], ?string $level = null): void
    {
        if ($boolean) {
            report($exception, $context, $level);
        }
    }
}

if (! function_exists('report_unless')) {
    /**
     * Report an exception unless the given condition is true.
     *
     * @param array<array-key, mixed> $context
     * @param null|LogLevel::* $level
     */
    function report_unless(bool $boolean, string|Throwable $exception, array $context = [], ?string $level = null): void
    {
        if (! $boolean) {
            report($exception, $context, $level);
        }
    }
}

if (! function_exists('request')) {
    /**
     * Get an instance of the current request or an input item from the request.
     *
     * @param null|list<string>|string $key
     *
     * @return ($key is null ? Request : ($key is string ? mixed : array<string, mixed>))
     */
    function request(array|string|null $key = null, mixed $default = null): mixed
    {
        if (is_null($key)) {
            return app('request');
        }

        if (is_array($key)) {
            return app('request')->only($key);
        }

        $value = app('request')->__get($key);

        return $value ?? value($default);
    }
}

if (! function_exists('rescue')) {
    /**
     * Catch a potential exception and return a default value.
     *
     * @template TValue
     * @template TFallback
     *
     * @param callable(): TValue $callback
     * @param (Closure(Throwable): TFallback)|TFallback $rescue
     * @param bool|callable(Throwable): bool $report
     * @return TFallback|TValue
     */
    function rescue(callable $callback, mixed $rescue = null, bool|callable $report = true): mixed
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            if (is_bool($report) ? $report : $report($e)) {
                report($e);
            }

            return value($rescue, $e);
        }
    }
}

if (! function_exists('resolve')) {
    /**
     * Resolve a service from the container.
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $name
     * @param array<array-key, mixed> $parameters
     *
     * @return ($name is class-string<TClass> ? TClass : mixed)
     */
    function resolve(string $name, array $parameters = []): mixed
    {
        return app($name, $parameters);
    }
}

if (! function_exists('resource_path')) {
    /**
     * Get the path to the resources folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function resource_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'resources', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->resourcePath($path);
    }
}

if (! function_exists('response')) {
    /**
     * Return a new response from the application.
     *
     * With no arguments, return the factory. Any argument, including null, creates a response.
     *
     * @param array<string, mixed> $headers
     * @return ($content is null ? HypervelResponse|ResponseFactory : HypervelResponse)
     */
    function response(mixed $content = null, int $status = 200, array $headers = []): ResponseFactory|HypervelResponse
    {
        $factory = app(ResponseFactory::class);

        if (func_num_args() === 0) {
            return $factory;
        }

        return $factory->make($content ?? '', $status, $headers);
    }
}

if (! function_exists('route')) {
    /**
     * Generate the URL to a named route.
     *
     * @throws InvalidArgumentException
     * @throws UrlGenerationException
     */
    function route(BackedEnum|string $name, mixed $parameters = [], bool $absolute = true): string
    {
        return app('url')->route($name, $parameters, $absolute);
    }
}

if (! function_exists('secure_asset')) {
    /**
     * Generate an asset path for the application.
     */
    function secure_asset(string $path): string
    {
        return asset($path, true);
    }
}

if (! function_exists('secure_url')) {
    /**
     * Generate a HTTPS URL for the application.
     */
    function secure_url(string $path, mixed $parameters = []): string
    {
        return url($path, $parameters, true);
    }
}

if (! function_exists('session')) {
    /**
     * Get / set the specified session value.
     *
     * If an array is passed as the key, we will assume you want to set an array of values.
     *
     * @param null|array<array-key, mixed>|string|UnitEnum $key
     * @return ($key is null ? SessionManager : ($key is array ? null : mixed))
     */
    function session(array|UnitEnum|string|null $key = null, mixed $default = null): mixed
    {
        $session = app('session');

        if (is_null($key)) {
            return $session;
        }

        if (is_array($key)) {
            $session->put($key);

            return null;
        }

        return $session->get($key, $default);
    }
}

if (! function_exists('storage_path')) {
    /**
     * Get the path to the storage folder.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    function storage_path(string $path = ''): string
    {
        if (! Container::getInstance()->has(Application::class)) {
            return defined('BASE_PATH')
                ? join_paths(BASE_PATH, 'storage', $path)
                : throw new RuntimeException('BASE_PATH constant is not defined.');
        }

        return app()->storagePath($path);
    }
}

if (! function_exists('to_action')) {
    /**
     * Create a new redirect response to a controller action.
     *
     * @param array<int, string>|string $action
     * @param array<string, mixed> $headers
     */
    function to_action(array|string $action, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return redirect()->action($action, $parameters, $status, $headers);
    }
}

if (! function_exists('to_route')) {
    /**
     * Create a new redirect response to a named route.
     *
     * @param array<string, mixed> $headers
     */
    function to_route(string $route, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return redirect()->route($route, $parameters, $status, $headers);
    }
}

if (! function_exists('today')) {
    /**
     * Create a new configured Carbon instance for the current date.
     */
    function today(\UnitEnum|\DateTimeZone|string|null $tz = null): CarbonImmutable
    {
        return Date::today(enum_value($tz));
    }
}

if (! function_exists('trans')) {
    /**
     * Translate the given message.
     *
     * @param array<array-key, mixed> $replace
     * @return ($key is null ? Translator : array<array-key, mixed>|string)
     */
    function trans(?string $key = null, array $replace = [], ?string $locale = null): array|string|Translator
    {
        if (is_null($key)) {
            return Container::getInstance()
                ->make('translator');
        }

        return Container::getInstance()
            ->make('translator')
            ->get($key, $replace, $locale);
    }
}

if (! function_exists('trans_choice')) {
    /**
     * Translates the given message based on a count.
     *
     * @param array<array-key, mixed>|Countable|float|int $number
     * @param array<array-key, mixed> $replace
     */
    function trans_choice(string $key, Countable|array|float|int $number, array $replace = [], ?string $locale = null): string
    {
        return Container::getInstance()
            ->make('translator')
            ->choice($key, $number, $replace, $locale);
    }
}

if (! function_exists('__')) {
    /**
     * Translate the given message.
     *
     * @param array<array-key, mixed> $replace
     * @return ($key is null ? null : array<array-key, mixed>|string)
     */
    function __(?string $key = null, array $replace = [], ?string $locale = null): array|string|null
    {
        if (is_null($key)) {
            return $key;
        }

        return trans($key, $replace, $locale);
    }
}

if (! function_exists('uri')) {
    /**
     * Generate a URI for the application.
     *
     * @param array<int, string>|string|Stringable|UriInterface $uri
     */
    function uri(UriInterface|Stringable|array|string $uri, mixed $parameters = [], bool $absolute = true): Uri
    {
        if (! is_array($uri)) {
            $uri = (string) $uri;
        }

        return match (true) {
            is_array($uri) || str_contains($uri, '\\') => Uri::action($uri, $parameters, $absolute),
            str_contains($uri, '.') && Route::has($uri) => Uri::route($uri, $parameters, $absolute),
            default => Uri::of($uri),
        };
    }
}

if (! function_exists('url')) {
    /**
     * Generate a URL for the application.
     *
     * @return ($path is null ? UrlGeneratorContract : string)
     */
    function url(?string $path = null, mixed $parameters = [], ?bool $secure = null): string|UrlGeneratorContract
    {
        if (is_null($path)) {
            return app(UrlGeneratorContract::class);
        }

        return app(UrlGeneratorContract::class)->to($path, $parameters, $secure);
    }
}

if (! function_exists('validator')) {
    /**
     * Create a new Validator instance.
     *
     * With no arguments, return the factory. Any argument, including null, creates a validator.
     *
     * @param null|array<array-key, mixed> $data
     * @param array<array-key, mixed> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     * @return ($data is null ? ValidatorContract|ValidatorFactoryContract : ValidatorContract)
     */
    function validator(?array $data = null, array $rules = [], array $messages = [], array $attributes = []): ValidatorContract|ValidatorFactoryContract
    {
        $factory = app(ValidatorFactoryContract::class);

        if (func_num_args() === 0) {
            return $factory;
        }

        return $factory->make($data ?? [], $rules, $messages, $attributes);
    }
}

if (! function_exists('view')) {
    /**
     * Get the evaluated view contents for the given view.
     *
     * With no arguments, return the factory. Any argument makes a view, so an explicit
     * null view name fails in make() rather than returning the factory.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     * @return ($view is null ? ViewFactory : ViewContract)
     */
    function view(?string $view = null, array|Arrayable $data = [], array $mergeData = []): ViewFactory|ViewContract
    {
        $factory = app(ViewFactory::class);

        if (func_num_args() === 0) {
            return $factory;
        }

        // @phpstan-ignore argument.type (a view name is given whenever arguments are passed)
        return $factory->make($view, $data, $mergeData);
    }
}

if (! function_exists('defer')) {
    /**
     * Defer execution of the given callback.
     *
     * @return ($callback is null ? DeferredCallbackCollection : DeferredCallback)
     */
    function defer(?callable $callback = null, ?string $name = null, bool $always = false): DeferredCallback|DeferredCallbackCollection
    {
        return \Hypervel\Support\defer($callback, $name, $always);
    }
}
