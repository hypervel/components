Contracts for Hypervel
===

[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/hypervel/contracts)

Documentation: https://hypervel.org/docs/contracts

## Differences From Laravel

The `Auth\Guard` contract also requires `authenticate()`, `forgetUser()`, and `getProvider()`. Using `Hypervel\Auth\GuardHelpers` supplies `authenticate()` and `getProvider()`.

The `Auth\StatefulGuard` contract also requires `attemptWhen()`, `getRecallerName()`, `hashPasswordForCookie()`, `logoutCurrentDevice()`, and `logoutOtherDevices()`. Extending `Hypervel\Auth\SessionGuard` supplies them.

The `Auth\Factory` contract also requires `getDefaultDriver()`, `setDefaultDriver()`, `createUserProvider()`, and `getUserProviderName()`. Extending `Hypervel\Auth\AuthManager` supplies them.

The `Auth\Access\Authorizable` contract also requires `canAny()`, `cant()`, and `cannot()`. Using `Hypervel\Foundation\Auth\Access\Authorizable` supplies them.

The `Auth\Access\Gate` contract also requires `allowIf()`, `denyIf()`, `none()`, `scope()`, `select()`, `policies()`, `guessPolicyNamesUsing()`, and `defaultDenialResponse()`. Extending `Hypervel\Auth\Access\Gate` supplies them.

The `Auth\PasswordBroker` contract also requires `getUser()`, `createToken()`, `deleteToken()`, and `tokenExists()`, and `Auth\PasswordBrokerFactory` also requires `resolveBrokerNameForGuard()`, `getDefaultDriver()`, and `setDefaultDriver()`. Extending `Hypervel\Auth\Passwords\PasswordBroker` and `Hypervel\Auth\Passwords\PasswordBrokerManager` supplies them.

The `Broadcasting\Broadcaster` contract also requires `channel()` and `getChannels()`. Extending `Hypervel\Broadcasting\Broadcasters\Broadcaster` supplies them.

The `Broadcasting\Factory` contract also requires `event()`, `queue()`, `on()`, `private()`, and `presence()`. Extending `Hypervel\Broadcasting\BroadcastManager` supplies them.

The `Bus\Dispatcher` contract also requires `withDispatchingAfterResponses()` and `withoutDispatchingAfterResponses()`, and narrows `chain()` to return `Hypervel\Foundation\Bus\PendingChain`. The `Bus\QueueingDispatcher` contract also requires `bulk()`. Extending `Hypervel\Bus\Dispatcher` supplies them.

The `Cache\Factory` contract also requires `memo()`. Extending `Hypervel\Cache\CacheManager` supplies it.

The `Cache\Lock` contract also requires `acquire()`, `betweenBlockedAttemptsSleepFor()`, `isLocked()`, `isOwnedByCurrentProcess()`, and `isOwnedBy()`. Extending `Hypervel\Cache\Lock` supplies them.

The `Cache\LockProvider` contract also requires `supportsLocks()`, and `Cache\CanFlushLocks` also requires `supportsFlushingLocks()`, so composite stores report their underlying lock capabilities accurately. Using `Hypervel\Cache\HasCacheLock` or extending a framework lock-providing store supplies `supportsLocks()`.

The `Cache\Repository` contract extends `Cache\LockProvider` and also requires the typed getters (`string()`, `integer()`, `float()`, `boolean()`, `array()`), `many()`, `missing()`, `putMany()`, `rememberWithWarmth()`, `rememberNullable()`, `searNullable()`, `rememberForeverNullable()`, `flexible()`, `flexibleNullable()`, `withoutOverlapping()`, `funnel()`, `flush()`, `flushLocks()`, `tags()`, `supportsTags()`, `supportsFlushingLocks()`, and `getName()`. Extending `Hypervel\Cache\Repository` supplies them.

The `Config\Repository` contract requires `string()`, `integer()`, `float()`, `boolean()`, `array()`, `collection()`, `enum()`, `nullableString()`, `nullableInteger()`, `nullableFloat()`, `nullableBoolean()`, `nullableArray()` and `nullableEnum()`. Code that type-hints the contract can use these getters directly. Extending `Hypervel\Config\Repository` supplies them.

The `Console\Application` contract also requires `getHypervel()`, `add()`, `get()`, `has()`, `all()`, `run()`, `resolve()`, `resolveCommands()`, and `setContainerCommandLoader()`. Extending `Hypervel\Console\Application` supplies them.

The `Console\Kernel` contract also requires `resolveConsoleSchedule()`, `command()`, `addCommands()`, `addCommandPaths()`, `addCommandRoutePaths()`, `registerCommand()`, `findCommand()`, `whenCommandLifecycleIsLongerThan()`, `commandStartedAt()`, `setArtisan()`, and `getArtisan()`. Extending `Hypervel\Foundation\Console\Kernel` supplies them.

The `Container` contract also requires `getAlias()`, `isScoped()`, `isScopedInstance()`, `resolvedScoped()`, `resolvedShared()`, `forgetInstance()`, `whenHasAttribute()`, `makeWith()`, `makeTransient()`, `build()`, `buildWith()`, `resolveContextualParameters()`, `currentlyResolving()`, `rebinding()`, and `afterResolvingAttribute()`, and accepts variadic `string ...$moreTags` on `tag()`. Custom implementations must provide these methods; extending `Hypervel\Container\Container` supplies them. Lifetime inspection lets consumers cache only the instances the container shares for the worker, instead of caching scoped or fresh services across requests.

The `Cookie\Factory` and `Cookie\QueueingFactory` contracts accept `UnitEnum|string` cookie names, and `Cookie\QueueingFactory` also requires `has()`, `get()`, `getDecrypted()`, `expire()`, `hasQueued()`, and `queued()`. Extending `Hypervel\Cookie\CookieJar` supplies them.

The `Debug\ExceptionHandler` contract accepts optional `$context` and `$level` parameters on `report()` and also requires `isReporting()`, `contextForException()`, `buildContextForException()`, `afterResponse()`, and `shouldStopRetries()` (so wrapping handlers, such as the exception fake, keep `dontRetry()` and `dontRetryWhen()` rules for queued jobs). Extending `Hypervel\Foundation\Exceptions\Handler` supplies them.

The `Encryption\Encrypter` contract extends `Encryption\StringEncrypter`, so code type-hinting the encrypter contract can call `encryptString()` and `decryptString()` directly. Extending `Hypervel\Encryption\Encrypter` supplies them.

The `Events\Dispatcher` contract also requires `observe()`, `getListeners()`, and `defer()`. Extending `Hypervel\Events\Dispatcher` supplies them.

The `Filesystem\Factory` contract also requires `build()` and `purge()`. Extending `Hypervel\Filesystem\FilesystemManager` supplies them.

The `Filesystem\Filesystem` contract also requires `missing()`, `fileExists()`, `fileMissing()`, `directoryExists()`, `directoryMissing()`, `json()`, `response()`, `serve()`, `download()`, `image()`, `readStreamRange()`, `copyToDisk()`, `moveToDisk()`, `checksum()`, and `mimeType()`, and accepts an optional `$separator` on `prepend()` and `append()`. The `Filesystem\Cloud` contract also requires `providesTemporaryUrls()`, `providesTemporaryUploadUrls()`, `temporaryUrl()`, and `temporaryUploadUrl()`. Extending `Hypervel\Filesystem\FilesystemAdapter` supplies them.

The `Foundation\Application` contract extends `Foundation\CachesConfiguration` and `Foundation\CachesRoutes`, omits Laravel's deferred-provider methods (`registerDeferredProvider()` and `loadDeferredProviders()`), and also requires `setBasePath()`, `useBootstrapPath()`, `getBootstrapProvidersPath()`, `path()`, `useAppPath()`, `useConfigPath()`, `useDatabasePath()`, `useLangPath()`, `usePublicPath()`, `viewPath()`, `useStoragePath()`, `joinPaths()`, `isLocal()`, `isProduction()`, `detectEnvironment()`, `resolveEnvironmentUsing()`, `environmentPath()`, `useEnvironmentPath()`, `loadEnvironmentFrom()`, `environmentFile()`, `environmentFilePath()`, `runningConsoleCommand()`, `registered()`, `getProvider()`, `isBooted()`, `abort()`, `getLoadedProviders()`, `providerIsLoaded()`, `isLocale()`, `currentLocale()`, `getFallbackLocale()`, `setFallbackLocale()`, `eventsAreCached()`, `getCachedEventsPath()`, `getCachedPackagesPath()`, `shouldMergeFrameworkConfiguration()`, and `dontMergeFrameworkConfiguration()`. The `Foundation\CachesConfiguration` contract omits `getCachedServicesPath()`. Extending `Hypervel\Foundation\Application` supplies them.

The `Http\Kernel` contract also requires `whenRequestLifecycleIsLongerThan()`, `requestStartedAt()`, `hasMiddleware()`, `prependMiddleware()`, `pushMiddleware()`, `prependMiddlewareToGroup()`, `appendMiddlewareToGroup()`, `prependToMiddlewarePriority()`, `appendToMiddlewarePriority()`, `addToMiddlewarePriorityBefore()`, `addToMiddlewarePriorityAfter()`, `getMiddlewarePriority()`, `getGlobalMiddleware()`, `setGlobalMiddleware()`, `getMiddlewareGroups()`, `setMiddlewareGroups()`, `getMiddlewareAliases()`, `setMiddlewareAliases()`, and `setMiddlewarePriority()`. Extending `Hypervel\Foundation\Http\Kernel` supplies them.

The `Mail\Mailer` contract also requires `html()`, `plain()`, and `render()`, and accepts an optional `$name` parameter on `to()`, `cc()`, and `bcc()`. The `Mail\MailQueue` contract requires a `Mail\Mailable` instance on `queue()` and `later()`. Extending `Hypervel\Mail\Mailer` supplies them.

The `Notifications\Dispatcher` contract also requires `locale()`, and `Notifications\Factory` extends `Notifications\Dispatcher` (so `Factory::sendNow()` also accepts the optional `$channels` parameter). Extending `Hypervel\Notifications\ChannelManager` supplies them.

The `Pagination\Paginator` contract also requires `through()`, `onFirstPage()`, `onLastPage()`, `getPageName()`, `setPageName()`, `withPath()`, `getOptions()`, and `links()`, `Pagination\LengthAwarePaginator` also requires `onEachSide()`, and `Pagination\CursorPaginator` also requires `through()`, `getCursorName()`, `setCursorName()`, `onFirstPage()`, `onLastPage()`, `withPath()`, `getOptions()`, and `links()`. Extending `Hypervel\Pagination\Paginator`, `Hypervel\Pagination\LengthAwarePaginator`, or `Hypervel\Pagination\CursorPaginator` supplies them.

The `Pipeline\Pipeline` contract also requires `pipe()`, `toClosure()`, `thenReturn()`, `finally()`, and `withinTransaction()`, and `Pipeline\Hub` also requires `defaults()` and `pipeline()`. Extending `Hypervel\Pipeline\Pipeline` or `Hypervel\Pipeline\Hub` supplies them.

The `Process\InvokedProcess` contract also requires `ensureNotTimedOut()` and `stop()`. Extending `Hypervel\Process\InvokedProcess` supplies them.

The `Queue\Queue` contract accepts `UnitEnum` queue names and also requires `totalSize()`, `totalPendingSize()`, `totalDelayedSize()`, `totalReservedSize()`, `pendingJobs()`, `delayedJobs()`, `reservedJobs()`, `allPendingJobs()`, `allDelayedJobs()`, and `allReservedJobs()`. The `Queue\Factory` contract also requires `route()`, `forward()`, `pause()`, `pauseFor()`, `pauseAll()`, `resume()`, `resumeAll()`, `isPaused()`, `getPausedQueues()`, and `purge()`, and `Queue\Monitor` also requires `before()`, `after()`, `exceptionOccurred()`, and `whenJobRunsLongerThan()`. The `Queue\Job` contract also requires `shouldFailOnTimeout()` and `backoff()`. Extending `Hypervel\Queue\Queue`, `Hypervel\Queue\QueueManager`, or `Hypervel\Queue\Jobs\Job` supplies them.

The `Redis\Factory` contract returns `Hypervel\Redis\RedisProxy` from `connection()` and also requires `purge()`, `enableEvents()`, and `disableEvents()`, while `Redis\Connection` also requires `listen()` and `listenForFailures()`. Full connection operations (commands, pipelines, transactions, limiters, and pooled-connection helpers) live on `Hypervel\Redis\RedisProxy` via `Factory::connection()`. Extending `Hypervel\Redis\RedisManager` or `Hypervel\Redis\RedisProxy` supplies them.

The `Routing\BindingRegistrar` contract also requires `model()`. The `Routing\Registrar` contract accepts an optional nullable `$action` on the HTTP verb methods and also requires `query()`, `any()`, `fallback()`, `redirect()`, `permanentRedirect()`, `view()`, `resources()`, `softDeletableResources()`, `apiResources()`, `apiResource()`, `singletons()`, `singleton()`, `apiSingletons()`, `apiSingleton()`, `pattern()`, `patterns()`, `current()`, `has()`, `currentRouteName()`, `is()`, `currentRouteNamed()`, `currentRouteAction()`, `uses()`, `currentRouteUses()`, and `getRoutes()`. The `Routing\ResponseFactory` contract also requires `markdown()` and makes `$callback` optional on `stream()`. The `Routing\UrlGenerator` contract also requires `full()`, `previousPath()`, `formatScheme()`, `toRoute()`, `resolveDefaultsUsing()`, `defaults()`, `getDefaultParameters()`, `useDefaults()`, `getDefaultParameterOverrides()`, `forceScheme()`, `getForcedScheme()`, `resolveOriginUsing()`, `useOrigin()`, `getForcedOrigin()`, `useAssetOrigin()`, `getForcedAssetOrigin()`, and `formatHostUsing()`. Extending `Hypervel\Routing\Router`, `Hypervel\Routing\ResponseFactory`, or `Hypervel\Routing\UrlGenerator` supplies them.

The `Session\Session` contract accepts `UnitEnum` session keys and also requires `id()`, `missing()`, `hasAny()`, `remember()`, `push()`, `increment()`, `decrement()`, `replace()`, `now()`, `flashInput()`, `reflash()`, `keep()`, `cache()`, `only()`, `except()`, `hasOldInput()`, `getOldInput()`, `markAsReadOnly()`, `isReadOnly()`, `hasPreviousUri()`, `previousUri()`, `previousRoute()`, `setPreviousRoute()`, and `passwordConfirmed()`. Extending `Hypervel\Session\Store` supplies them.

The `Support\MessageBag` contract extends `Jsonable`, `JsonSerializable`, `MessageProvider`, and `Stringable`, requires `addIf()`, `hasAny()`, `missing()`, `unique()`, `messages()`, `any()`, and `toPrettyJson()`, and makes the `$key` parameter of `has()` optional. Extending `Hypervel\Support\MessageBag` supplies them.

The `Translation\Loader` contract also requires `addPath()`. The `Translation\Translator` contract accepts an optional `$fallback` parameter on `get()` and also requires `has()`, `hasForLocale()`, `string()`, `array()`, `locale()`, `getFallback()`, and `setFallback()`. Extending `Hypervel\Translation\FileLoader`, `Hypervel\Translation\ArrayLoader`, or `Hypervel\Translation\Translator` supplies them.

The `Validation\Factory` contract also requires `validate()` and `extendDependent()`. The `Validation\Validator` contract widens `after()` to accept `array` and also requires `validateWithBag()`, `passes()`, `whenPasses()`, `whenFails()`, `valid()`, `invalid()`, `messages()`, `getTranslator()`, `getData()`, `setData()`, `getRules()`, `getRulesWithoutPlaceholders()`, `setRules()`, `appendRules()`, `retainRules()`, `safe()`, `stopOnFirstFailure()`, `hasRule()`, and `getException()`. Extending `Hypervel\Validation\Factory` or `Hypervel\Validation\Validator` supplies them.

The `View\Factory` contract also requires `first()`, `renderWhen()`, `renderUnless()`, `renderEach()`, `shared()`, `getShared()`, `composers()`, `addLocation()`, `prependLocation()`, `prependNamespace()`, `addExtension()`, and `flushFinderCache()`. The `View\View` contract extends `Htmlable` and `Stringable` in addition to `Renderable`, and also requires `withErrors()`, `fragment()`, `fragments()`, `fragmentIf()`, `fragmentsIf()`, `gatherData()`, and `getPath()`. Extending `Hypervel\View\Factory` or `Hypervel\View\View` supplies them.

Ported from: https://github.com/laravel/framework/tree/13.x/src/Illuminate/Contracts
