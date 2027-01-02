<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\ApiClient\PendingRequest as ApiPendingRequest;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Cache\Events\CacheEvent;
use Hypervel\Cache\Events\CacheFlushed;
use Hypervel\Cache\Events\CacheFlushFailed;
use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\RedisStore;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Console\MigrationGeneratorCommand;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\Scheduling\SchedulingMutex;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Cache\Store as CacheStore;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Pipeline\Pipeline as PipelineContract;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Contracts\Session\Session;
use Hypervel\Contracts\View\Factory as ViewFactoryContract;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\DiagnosticSource;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticFixOutcome;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Auth\EmailVerificationRequest;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\Configuration\Exceptions;
use Hypervel\Foundation\Console\EventListCommand;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Console\MailMakeCommand;
use Hypervel\Foundation\Console\ModuleMakeCommand;
use Hypervel\Foundation\Console\NotificationMakeCommand;
use Hypervel\Foundation\Console\ProviderMakeCommand;
use Hypervel\Foundation\Console\VendorPublishCommand;
use Hypervel\Foundation\Console\ViewMakeCommand;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Foundation\Support\Providers\EventServiceProvider;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider;
use Hypervel\Foundation\Testing\Concerns\InteractsWithConsole;
use Hypervel\Foundation\Testing\Concerns\InteractsWithContainer;
use Hypervel\Foundation\Testing\Concerns\InteractsWithExceptionHandling;
use Hypervel\Foundation\Testing\Concerns\MakesHttpRequests;
use Hypervel\Foundation\Testing\TestCase as FoundationTestCase;
use Hypervel\Foundation\Testing\Wormhole;
use Hypervel\Horizon\Supervisor;
use Hypervel\Http\Client\Factory as HttpFactory;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\Client\RequestException;
use Hypervel\Http\Client\Response;
use Hypervel\Jwt\Blacklist;
use Hypervel\Mail\Mailable;
use Hypervel\Mcp\Console\Commands\MakeAppResourceCommand;
use Hypervel\Mcp\Console\Commands\MakeSkillCommand;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Passport;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\Worker;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Redis\RedisSentinelFactory;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Saloon\Console\Commands\MakeRequest;
use Hypervel\Session\DatabaseSessionHandler;
use Hypervel\Session\SessionManager;
use Hypervel\Support\Facades\App;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Exceptions as ExceptionsFacade;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Facades\Pipeline as PipelineFacade;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Schedule as ScheduleFacade;
use Hypervel\Support\Facades\Session as SessionFacade;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Facades\View as ViewFacade;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Telescope\Telescope;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;
use Hypervel\Testbench\Contracts\TestCase;
use Hypervel\Testing\CommandResult;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponse;
use Hypervel\Testing\TestView;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Compilers\Compiler;
use Hypervel\View\Compilers\ComponentTagCompiler;
use Hypervel\View\Component;
use Hypervel\View\DynamicComponent;
use Hypervel\View\Engines\CompilerEngine;
use Hypervel\View\Factory as ViewFactory;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function array_any;
use function in_array;

/** @implements Rule<CallLike> */
#[RegisteredRule(level: 0)]
class RemovedMethodRule implements Rule
{
    private const string ARTISAN = 'Use $this->artisan() on the test case. It runs immediately and returns a CommandResult.';

    private const array CACHE = [Repository::class, CacheManager::class, Cache::class];

    private const array TEST_CASES = [TestCase::class, InteractsWithConsole::class];

    private const array CACHE_AND_STORES = [...self::CACHE, CacheStore::class];

    private const array CACHE_CONNECTIONS = [DatabaseStore::class, RedisStore::class];

    private const array WEBHOOK_ACKNOWLEDGEMENT = [[WebhookBatchBuffer::class], 'Use acknowledgeAndCheckRemaining() when the batch has been sent.'];

    private const array CACHE_MANAGERS = [CacheManager::class, Cache::class];

    private const array QUEUE_MANAGERS = [QueueManager::class, Queue::class];

    private const string CACHE_RESET = 'Configure cache stores during boot before first use or call build() for a separate repository.';

    private const string COORDINATION = 'Set cache.coordination_store to a shared cache store for locks and signals.';

    private const array DATABASE_CLIENT = [[DbCommand::class], 'Register a client resolver with DatabaseCliManager::extend() during boot.'];

    private const array HTTP_CLIENTS = [Http::class, HttpFactory::class, PendingRequest::class, ApiPendingRequest::class, Response::class];

    private const string HTTP_ERROR = 'Inspect the response on the request exception. HTTP error messages omit response bodies.';

    private const string SENSITIVE_FIELDS = 'Configure app.sensitive_fields in config/app.php.';

    private const array BLADE = [BladeCompiler::class, Blade::class];

    private const array HTTP_TESTS = [TestCase::class, MakesHttpRequests::class];

    private const array FUNCTIONS = [
        'cache' => 'Inject the cache repository or use store() on the cache factory.',
        'hypervel\testbench\artisan' => self::ARTISAN,
        'object_get' => 'Read the property directly and use ?? for a default.',
        'optional' => 'Use ?-> for nullable objects, ?? for array keys or an explicit null check for callbacks.',
        'throw_if' => 'Use an if statement and throw the exception directly.',
        'throw_unless' => 'Negate the condition in an if statement and throw the exception directly.',
    ];

    /** @var array<string, array{list<class-string>, string}> */
    private const array METHODS = [
        'before' => [self::QUEUE_MANAGERS, 'Listen for JobProcessing on the event dispatcher.'],
        'after' => [self::QUEUE_MANAGERS, 'Listen for JobProcessed on the event dispatcher.'],
        'exceptionoccurred' => [self::QUEUE_MANAGERS, 'Listen for JobExceptionOccurred on the event dispatcher.'],
        'looping' => [self::QUEUE_MANAGERS, 'Listen for Looping on the event dispatcher.'],
        'failing' => [self::QUEUE_MANAGERS, 'Listen for JobFailed on the event dispatcher.'],
        'starting' => [self::QUEUE_MANAGERS, 'Listen for WorkerStarting on the event dispatcher.'],
        'stopping' => [self::QUEUE_MANAGERS, 'Listen for WorkerStopping on the event dispatcher.'],
        'setdirectory' => [[FileStore::class], 'Pass directory to the FileStore constructor.'],
        'setcontainer' => [[DatabaseSessionHandler::class], 'Pass container to the DatabaseSessionHandler constructor.'],
        'setmodel' => [[EloquentUserProvider::class], 'Pass model to the EloquentUserProvider constructor.'],
        'sethasher' => [[EloquentUserProvider::class], 'Pass hasher to the EloquentUserProvider constructor.'],
        'setkey' => [[Blacklist::class], 'Pass key to the Blacklist constructor.'],
        'setgraceperiod' => [[Blacklist::class], 'Pass gracePeriod to the Blacklist constructor.'],
        'setrefreshttl' => [[Blacklist::class], 'Pass refreshTTL to the Blacklist constructor.'],
        'resolvemigrationconnectionname' => [[Migrator::class], 'Inject MigrationTarget and call resolve() to get the migration connection name.'],
        'explicitapplicationbasepath' => [[Bootstrapper::class], 'Testbench reads APP_BASE_PATH at startup. Use $app->basePath() for the active directory.'],
        'afterloadingenvironment' => [[Application::class, App::class], 'Use afterBootstrapping(LoadEnvironmentVariables::class, $callback).'],
        'forgetbootstrappers' => [[ConsoleApplication::class], 'Create a fresh application. Each provider owns its commands.'],
        'alwaysuse' => [[LoadConfiguration::class], 'Load the configuration cache from the application cache path.'],
        'alwaysusediscoveredcommands' => [[Kernel::class, Artisan::class], 'Register commands with withCommands() on the application builder.'],
        'discoveredcommands' => [[Kernel::class, Artisan::class], 'Read the registered commands with all().'],
        'guessclassnamesusing' => [[DiscoverEvents::class], 'Map listener directories in Composer PSR-4 autoloading.'],
        'pathstopublish' => [[ServiceProvider::class], 'Inject ProviderRegistrations and call pathsToPublish().'],
        'publishableproviders' => [[ServiceProvider::class], 'Inject ProviderRegistrations and call publishableProviders().'],
        'publishablegroups' => [[ServiceProvider::class], 'Inject ProviderRegistrations and call publishableGroups().'],
        'publishablemigrationpaths' => [[ServiceProvider::class, ProviderRegistrations::class], 'Use ProviderRegistrations::updatesMigrationDates($source).'],
        'dontupdatemigrationdates' => [[VendorPublishCommand::class], 'Set database.migrations.update_date_on_publish to false before providers boot.'],
        'geteventsdispatcher' => [[EventListCommand::class], 'Inject the application event dispatcher.'],
        'resolveeventsusing' => [[EventListCommand::class], 'Bind the events dispatcher on the test application.'],
        'lastdiscoveredevents' => [[EventServiceProvider::class], 'Use getEvents() on the event provider.'],
        'alwaysusediscoveredevents' => [[EventServiceProvider::class], 'Use the application event cache file.'],
        'addeventdiscoverypaths' => [[EventServiceProvider::class], 'Inject DiscoverEvents and call addPaths().'],
        'seteventdiscoverypaths' => [[EventServiceProvider::class], 'Pass the listener directories to withEvents().'],
        'disableeventdiscovery' => [[EventServiceProvider::class], 'Call withEvents(false) on the application builder.'],
        'loadroutesusing' => [[RouteServiceProvider::class], 'Pass the route loader to withRouting(using: ...).'],
        'loadcachedroutesusing' => [[RouteServiceProvider::class], 'Use the application route cache file.'],
        'beforeloadingroutes' => [[RouteServiceProvider::class], 'Inject Routing and call beforeLoadingRoutes().'],
        'setapiprefix' => [[RouteServiceProvider::class], 'Set apiPrefix in withRouting().'],
        'apiprefix' => [[RouteServiceProvider::class], 'Inject Routing and read $routing->apiPrefix.'],
        'getrootcontrollernamespace' => [[UrlGenerator::class, URL::class], 'Use a fully qualified controller class in action().'],
        'setrootcontrollernamespace' => [[UrlGenerator::class, URL::class], 'Use a fully qualified controller class in action().'],
        'addpathandnamespaceoptions' => [[GeneratorCommand::class], 'Pass a mapped class name or --module.'],
        'alreadyexists' => [[GeneratorCommand::class], 'Use queueFile() to check for collisions before writing.'],
        'databasepath' => [[GeneratorCommand::class], 'Use $this->paths()->migrationDirectory($this->localModule()) for migrations.'],
        'testspath' => [[GeneratorCommand::class], 'Resolve the test class with $this->paths()->classPath().'],
        'userprovidermodel' => [[GeneratorCommand::class], 'Use the Hypervel\Foundation\Console\Concerns\ResolvesUserProviderModel trait in your generator.'],
        'isreservedname' => [[GeneratorCommand::class], 'Use queueFile() to check the generated PHP before writing.'],
        'replaceclass' => [[GeneratorCommand::class], 'Call parent::buildClass($name) to fill the class and namespace.'],
        'replacenamespace' => [[GeneratorCommand::class], 'Call parent::buildClass($name) to fill the class and namespace.'],
        'replacemethod' => [[MakeRequest::class], 'Use buildClass() to fill the request method.'],
        'listenforevents' => [[PennantServiceProvider::class], 'Register stubs with ProviderRegistrations during boot.'],
        'resolvestubpath' => [[GeneratorCommand::class, ModuleMakeCommand::class], 'Pass the shipped file to $paths->stub().'],
        'resolvestub' => [[MakeAppResourceCommand::class, MakeSkillCommand::class], 'Pass the shipped file to $paths->stub().'],
        'registermoduleprovider' => [[ProviderMakeCommand::class], 'Run make:provider with --module.'],
        'writemarkdowntemplate' => [[MailMakeCommand::class, NotificationMakeCommand::class], 'Use queueFile() in generate().'],
        'writeview' => [[MailMakeCommand::class], 'Use queueFile() in generate().'],
        'createbladeview' => [[MakeAppResourceCommand::class], 'Use queueFile() in generate().'],
        'getviewstub' => [[MakeAppResourceCommand::class], 'Pass the shipped file to $paths->stub().'],
        'getviewpath' => [[MakeAppResourceCommand::class], 'Call viewPath() with the view name.'],
        'gettestpath' => [[ViewMakeCommand::class], 'Resolve the test class with $this->paths()->classPath().'],
        'testnamespace' => [[ViewMakeCommand::class], 'Use testNamespacePrefix() and the view name.'],
        'testclassname' => [[ViewMakeCommand::class], 'Use make:view with --test.'],
        'testclassfullyqualifiedname' => [[ViewMakeCommand::class], 'Use make:view with --test.'],
        'getteststub' => [[ViewMakeCommand::class], 'Pass the shipped file to $paths->stub().'],
        'testviewname' => [[ViewMakeCommand::class], 'Call qualifyView() with the view name.'],
        'matchingmigrationfiles' => [[MigrationGeneratorCommand::class], 'Use $this->files->glob($pattern).'],
        'matchingfiles' => [[MigrationCreator::class], 'Use $this->files->glob($pattern).'],
        'setpath' => [self::BLADE, 'Pass the source path to compile().'],
        'newcomponenthash' => [self::BLADE, 'Compile the complete component tag with compileString().'],
        'compileclasscomponentopening' => [self::BLADE, 'Compile the complete component tag with compileString().'],
        'compileendcomponentclass' => [[Blade::class], 'Compile the complete component tag with compileString().'],
        'compileendonce' => [[Blade::class], 'Compile the complete @once block with compileString().'],
        'sanitizecomponentattribute' => [self::BLADE, 'Pass raw values. The attribute bag escapes them on output.'],
        'withboundattributes' => [[DynamicComponent::class], 'Pass raw values to withAttributes().'],
        'ignoredparameternames' => [[Component::class], 'Component tags separate constructor arguments from HTML attributes.'],
        'partitiondataandattributes' => [[ComponentTagCompiler::class], 'Use BladeCompiler::compileString() to compile the complete template.'],
        'compiletags' => [[ComponentTagCompiler::class], 'Use BladeCompiler::compileString() to compile the complete template.'],
        'compileslots' => [[ComponentTagCompiler::class], 'Use BladeCompiler::compileString() to compile the complete template.'],
        'resolveview' => [[Component::class], 'Use render() for the view or Blade::renderComponent() for the HTML.'],
        'factory' => [[Component::class], 'Inject Hypervel\Contracts\View\Factory into the component.'],
        'forgetfactory' => [[Component::class], 'Resolve the view factory from the current application.'],
        'flushcache' => [[Component::class], 'Use view:clear to clear compiled views.'],
        'flushstate' => [[LoadConfiguration::class, RegisterProviders::class, PackageManifest::class, Kernel::class, Artisan::class, DiscoverEvents::class, ServiceProvider::class, CompilerEngine::class], 'Create a fresh application. Bootstrap settings belong to the application.'],
        'forgetcompiledpath' => [[Compiler::class, Blade::class], 'Use Blade::renderUncached() for one-off templates.'],
        'withtemporaryview' => [[ViewFactory::class, ViewFacade::class], 'Use Blade::renderUncached() for one-off templates.'],
        'hasrenderedonce' => [[ViewFactory::class, ViewFacade::class], 'Use markAsRenderedOnce() to check and mark in one call.'],
        'getfragment' => [[ViewFactory::class, ViewFacade::class], 'Read getFragments()[$name] ?? $default for captured content.'],
        'flushfindercache' => [[ViewFactory::class, ViewFactoryContract::class, ViewFacade::class], 'Use getFinder()->flush() on the concrete view factory.'],
        'withvalidator' => [[EmailVerificationRequest::class], 'Define withValidator() on your form request only when you need to configure the validator.'],
        'withintransaction' => [[PipelineContract::class, Pipeline::class, PipelineFacade::class], 'Wrap the operation in DB::transaction() or DB::connection($name)->transaction().'],
        'hiderequestheaders' => [[Telescope::class], self::SENSITIVE_FIELDS],
        'hiderequestparameters' => [[Telescope::class], self::SENSITIVE_FIELDS],
        'hideresponseparameters' => [[Telescope::class], self::SENSITIVE_FIELDS],
        'dontflash' => [[Exceptions::class, Handler::class, ExceptionsFacade::class], self::SENSITIVE_FIELDS],
        'truncate' => [[RequestException::class], self::HTTP_ERROR],
        'truncateat' => [[RequestException::class], self::HTTP_ERROR],
        'donttruncate' => [[RequestException::class], self::HTTP_ERROR],
        'truncaterequestexceptionsat' => [[Exceptions::class], self::HTTP_ERROR],
        'donttruncaterequestexceptions' => [[Exceptions::class], self::HTTP_ERROR],
        'truncateexceptionsat' => [self::HTTP_CLIENTS, self::HTTP_ERROR],
        'donttruncateexceptions' => [self::HTTP_CLIENTS, self::HTTP_ERROR],
        'cache' => [[Session::class, SessionManager::class, SessionFacade::class], "Use store('session') on the cache factory."],
        'acknowledge' => self::WEBHOOK_ACKNOWLEDGEMENT,
        'hasremaining' => self::WEBHOOK_ACKNOWLEDGEMENT,
        'getmany' => [[ConfigRepository::class, Config::class], 'Read each configuration key with its typed getter.'],
        'clear' => [self::CACHE, 'Use flush().'],
        'decrement' => [self::CACHE_AND_STORES, 'Pass a negative amount to increment().'],
        'tags' => [self::CACHE_AND_STORES, 'Pass tags: [...] when writing, read by key and use invalidateTags([...]) to invalidate.'],
        'gettagmode' => [self::CACHE_AND_STORES, 'Use supportsTags().'],
        'anytagops' => [[RedisStore::class], 'Use invalidateTags() or flushStaleTags() on the indexed store.'],
        'alltagops' => [[RedisStore::class], 'Use invalidateTags() or flushStaleTags() on the indexed store.'],
        'getdefaultstorenamesfordriver' => [self::CACHE_MANAGERS, 'Use getStoreNamesForDriver() for exact driver names or pruningStoreNames() for maintenance.'],
        'settagmode' => [[RedisStore::class], 'Set tags to true in the Redis cache store configuration.'],
        'settags' => [[CacheEvent::class, CacheFlushing::class, CacheFlushed::class, CacheFlushFailed::class], 'Pass tags to the event constructor.'],
        'setstore' => [self::CACHE, 'Create a repository for the new store with CacheManager::repository().'],
        'setconnection' => [self::CACHE_CONNECTIONS, 'Configure connection when creating the cache store.'],
        'setlockconnection' => [self::CACHE_CONNECTIONS, 'Configure lock_connection when creating the cache store.'],
        'setprefix' => [self::CACHE_CONNECTIONS, 'Configure prefix when creating the cache store.'],
        'delete' => [self::CACHE, 'Use forget().'],
        'deletemultiple' => [self::CACHE, 'Use forgetMany().'],
        'driver' => [[CacheFactory::class, Cache::class], 'Use store().'],
        'forever' => [self::CACHE, 'Use put() with ttl: null.'],
        'getdefaultcachetime' => [self::CACHE, 'Use an explicit lifetime on each write.'],
        'getmultiple' => [self::CACHE, 'Use getMany().'],
        'getprefix' => [self::CACHE, 'Use getStore()->getPrefix().'],
        'offsetexists' => [self::CACHE, 'Use has().'],
        'offsetget' => [self::CACHE, 'Use get().'],
        'offsetset' => [self::CACHE, 'Use put() with an explicit lifetime.'],
        'offsetunset' => [self::CACHE, 'Use forget().'],
        'rememberforever' => [self::CACHE, 'Use remember() with a null lifetime.'],
        'rememberforevernullable' => [self::CACHE, 'Use rememberNullable() with a null lifetime.'],
        'sear' => [self::CACHE, 'Use remember() with a null lifetime.'],
        'searnullable' => [self::CACHE, 'Use rememberNullable() with a null lifetime.'],
        'set' => [self::CACHE, 'Use put() with an explicit lifetime.'],
        'setdefaultcachetime' => [self::CACHE, 'Use an explicit lifetime on each write.'],
        'setmultiple' => [self::CACHE, 'Use putMany() with an array and an explicit lifetime.'],
        'commandarguments' => self::DATABASE_CLIENT,
        'commandenvironment' => self::DATABASE_CLIENT,
        'getcommand' => self::DATABASE_CLIENT,
        'create' => [[CommandMutex::class, EventMutex::class], 'Use acquire() and release the returned lock.'],
        'expireafter' => [[WithoutOverlapping::class], 'Pass lockSeconds to the WithoutOverlapping constructor.'],
        'flexible' => [self::CACHE, 'Use staleWhileRevalidate() with freshFor, expireAfter and lockFor in seconds.'],
        'flexiblenullable' => [self::CACHE, 'Use staleWhileRevalidateNullable() with freshFor, expireAfter and lockFor in seconds.'],
        'flushproxies' => [[ClearCommand::class], 'Keep AOP proxies with the release. Bootstrap regenerates changed proxies.'],
        'forget' => [[CommandMutex::class, EventMutex::class], 'Call release() on the acquired lock. Reserve forceRelease() for administrative cleanup.'],
        'hashfieldexpirationclienterror' => [[RedisRequirements::class], 'Use RedisRequirements::clientError($version) for every Redis feature.'],
        'hashfieldexpirationservererror' => [[RedisRequirements::class], 'Use RedisRequirements::serverError($info, hashFieldExpiration: true).'],
        'resolvemaster' => [[RedisSentinelFactory::class], 'Use RedisManager::connection() or its subscriber() to verify the primary after connecting.'],
        'forgetdriver' => [self::CACHE_MANAGERS, self::CACHE_RESET],
        'getdefaultdriver' => [self::CACHE_MANAGERS, 'Use store() for the default repository or read cache.default for the store name.'],
        'purge' => [self::CACHE_MANAGERS, self::CACHE_RESET],
        'resolve' => [self::CACHE_MANAGERS, 'Use store() for a named cache store.'],
        'setcache' => [[Worker::class], self::COORDINATION],
        'usecache' => [[Schedule::class, ScheduleFacade::class], self::COORDINATION],
        'usestore' => [[CommandMutex::class, EventMutex::class, SchedulingMutex::class], self::COORDINATION],
        'preventoverlapsusing' => [[Event::class], self::COORDINATION],
        'fixoptions' => [[DiagnosticResult::class], 'Offer one fix for confirmation or provide manual remediation steps.'],
        'fixrequiresoption' => [[DiagnosticOutcome::class], 'Use fixable() to check whether Doctor can offer a fix.'],
        'source' => [[DiagnosticOutcome::class, DiagnosticFixOutcome::class], 'Call source() on the outcome\'s diagnostic property.'],
        'for' => [[DiagnosticSource::class], 'Use DiagnosticSource::resolve($diagnostic::class).'],
        'package' => [[Diagnostic::class], 'Use DiagnosticSource::resolve($diagnostic::class)->package.'],
        'setdefaultdriver' => [self::CACHE_MANAGERS, 'Set cache.default during boot before first use. Use store($name) to select a store for one operation.'],
        'selectors' => [[RedisConnections::class], 'Inject Hypervel\Doctor\Support\RedisConnections and call resolve() for active Redis connections and configuration errors.'],
        'redisconnections' => [[ActiveDrivers::class], 'Inject Hypervel\Doctor\Support\RedisConnections and call names().'],
        'current' => [[EnvironmentMode::class], 'Inject Hypervel\Doctor\EnvironmentMode.'],
        'fromhypervelenvironment' => [[EnvironmentMode::class], 'Use EnvironmentMode::forEnvironment() with the doctor.environments settings.'],
        'hasseparatelockstore' => [[CanFlushLocks::class], 'Use supportsFlushingLocks().'],
        'shouldskipduetooverlapping' => [[Event::class], 'Call run() and check wasSkippedDueToOverlapping().'],
        'totalsystemprocesscount' => [[Supervisor::class], 'Use totalProcessCount() to count only workers owned by this supervisor.'],
        'serialized' => [[EncryptCookies::class, PreventRequestForgery::class, TokenGuard::class], 'Cookies always contain strings.'],
        'withcookieserialization' => [[Passport::class], 'Remove this call. Cookies always contain strings.'],
        'withoutcookieserialization' => [[Passport::class], 'Remove this call. Cookies always contain strings.'],
        'withcredentials' => [self::HTTP_TESTS, 'Remove this call. JSON requests send configured cookies.'],
        'disablecookieencryption' => [self::HTTP_TESTS, 'Set plain values with withUnencryptedCookie() or withUnencryptedCookies().'],
        'followingredirects' => [self::HTTP_TESTS, 'Check the destination with assertRedirect() or redirectTarget(), then make the next request explicitly.'],
        'followredirects' => [self::HTTP_TESTS, 'Read redirectTarget() and make the next request explicitly.'],
        'assertsessionhasall' => [[TestResponse::class], 'Pass the array to assertSessionHas().'],
        'assertsessionhaserrorsin' => [[TestResponse::class], 'Use assertSessionHasErrors($errors, errorBag: $errorBag).'],
        'assertjsonvalidationerrorfor' => [[TestResponse::class], 'Use assertJsonValidationErrors($key).'],
        'assertvalid' => [[TestResponse::class], 'Use assertJsonMissingValidationErrors() or assertSessionDoesntHaveErrors().'],
        'assertinvalid' => [[TestResponse::class], 'Use assertJsonValidationErrors() or assertSessionHasErrors().'],
        'assertonlyinvalid' => [[TestResponse::class], 'Use assertOnlyJsonValidationErrors() or assertSessionHasOnlyErrors().'],
        'assertredirectbackwitherrors' => [[TestResponse::class], 'Use assertRedirectBack()->assertSessionHasErrors().'],
        'assertredirectbackwithouterrors' => [[TestResponse::class], 'Use assertRedirectBack()->assertSessionHasNoErrors().'],
        'assertviewhasall' => [[TestResponse::class, TestView::class], 'Pass the array to assertViewHas().'],
        'hasall' => [[AssertableJson::class], 'Call has() for each property.'],
        'missingall' => [[AssertableJson::class], 'Call missing() for each property.'],
        'whereall' => [[AssertableJson::class], 'Call where() for each property.'],
        'wherealltype' => [[AssertableJson::class], 'Call whereType() for each property.'],
        'asserthasto' => [[Mailable::class], 'Use assertTo() for one recipient.'],
        'collect' => [[TestResponse::class], 'Read the value with json().'],
        'decoderesponsejson' => [[TestResponse::class], 'Use json() or the JSON assertions on the response.'],
        'swap' => [[InteractsWithContainer::class], 'Use instance() on the test case.'],
        'prepareapplicationforcachedstate' => [[FoundationTestCase::class], 'Use prepareTestApplication($app).'],
        'handlecallback' => [[Wormhole::class], 'Pass the callback to the time unit method.'],
        'handleexceptions' => [[InteractsWithExceptionHandling::class], 'Use withoutExceptionHandling($exceptions).'],
        'handlevalidationexceptions' => [[InteractsWithExceptionHandling::class], 'Use withoutExceptionHandling([ValidationException::class]).'],
        'assertdoesntthrow' => [[InteractsWithExceptionHandling::class], 'Run the code directly. PHPUnit reports any uncaught exception.'],
        'assertfiledoesnotcontains' => [[InteractsWithPublishedFiles::class], 'Use assertFileNotContains().'],
        'assertfilenamedoesnotexists' => [[InteractsWithPublishedFiles::class], 'Use assertFilenameNotExists().'],
        'assertmigrationfiledoesnotcontains' => [[InteractsWithPublishedFiles::class], 'Use assertMigrationFileNotContains().'],
        'assertmigrationfiledoesnotexists' => [[InteractsWithPublishedFiles::class], 'Use assertMigrationFileNotExists().'],
        'mockartisan' => [self::TEST_CASES, self::ARTISAN],
        'realartisan' => [self::TEST_CASES, self::ARTISAN],
        'withoutmockingconsoleoutput' => [self::TEST_CASES, self::ARTISAN],
        'expectsquestion' => [[CommandResult::class], 'Pass a ConsoleInput with answer() to artisan().'],
        'expectsconfirmation' => [[CommandResult::class], 'Pass a ConsoleInput with confirm() and a boolean answer to artisan().'],
        'expectschoice' => [[CommandResult::class], 'Pass a ConsoleInput with choice() to artisan().'],
        'expectssearch' => [[CommandResult::class], 'Script answer() then choice() on the same ConsoleInput.'],
        'expectsoutput' => [[CommandResult::class], 'Use assertLine(), assertLinesInOrder() or assertHasOutput().'],
        'doesntexpectoutput' => [[CommandResult::class], 'Use assertMissingLine() or assertNoOutput().'],
        'expectsoutputtocontain' => [[CommandResult::class], 'Use assertOutputContains().'],
        'doesntexpectoutputtocontain' => [[CommandResult::class], 'Use assertOutputMissing().'],
        'expectstable' => [[CommandResult::class], 'Use assertTable().'],
        'expectspromptsinfo' => [[CommandResult::class], 'Use assertPromptsInfo().'],
        'expectspromptswarning' => [[CommandResult::class], 'Use assertPromptsWarning().'],
        'expectspromptserror' => [[CommandResult::class], 'Use assertPromptsError().'],
        'expectspromptsalert' => [[CommandResult::class], 'Use assertPromptsAlert().'],
        'expectspromptsintro' => [[CommandResult::class], 'Use assertPromptsIntro().'],
        'expectspromptsoutro' => [[CommandResult::class], 'Use assertPromptsOutro().'],
        'expectspromptstable' => [[CommandResult::class], 'Use assertPromptsTable().'],
        'assertok' => [[CommandResult::class], 'Use assertSuccessful().'],
        'run' => [[CommandResult::class], 'The command has already run. Read exitCode().'],
        'execute' => [[CommandResult::class], 'The command has already run. Read exitCode().'],
        'dd' => [[CommandResult::class], 'Keep the result and inspect exitCode() and output().'],
        'tap' => [[CommandResult::class], 'Keep the result and inspect exitCode() and output().'],
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            $name = $node->name;
            $replacement = self::FUNCTIONS[$name->toLowerString()] ?? null;
            if ($replacement === null && ($qualified = $name->getAttribute('namespacedName')) instanceof Name) {
                $name = $qualified;
                $replacement = self::FUNCTIONS[$name->toLowerString()] ?? null;
            }

            if ($replacement === null || $this->reflectionProvider->hasFunction($node->name, $scope)) {
                return [];
            }

            return [RuleErrorBuilder::message("{$name}() was removed. {$replacement}")
                ->identifier('hypervel.removedMethod')->build()];
        }

        // A removed class cannot be reflected, so its name is matched first. RemovedClassRule reports
        // a class imported by name once at its import, so only a qualified name is reported here.
        if (($node instanceof StaticCall || $node instanceof New_) && $node->class instanceof Name) {
            $removal = RemovedClassRule::removalOfQualifiedName($node->class, $scope);

            if ($removal !== null) {
                return [RuleErrorBuilder::message($removal)->identifier('hypervel.removedClass')->build()];
            }
        }

        if (! ($node instanceof MethodCall || $node instanceof StaticCall) || ! $node->name instanceof Identifier) {
            return [];
        }

        $name = $node->name->toLowerString();
        $entry = self::METHODS[$name] ?? null;
        if ($entry === null) {
            return [];
        }

        [$receivers, $replacement] = $entry;
        $receiver = match (true) {
            $node instanceof MethodCall => $scope->getType($node->var),
            $node->class instanceof Name => $scope->resolveTypeByName($node->class),
            default => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
        };
        $method = $node->name->toString();
        $classes = $receiver->getObjectClassReflections();
        if ($classes === [] || $receiver->hasMethod($method)->yes()) {
            return [];
        }

        if ($name === 'starting' && $classes[0]->is(ConsoleApplication::class)) {
            $receivers = [ConsoleApplication::class];
            $replacement = 'Declare commands with $this->commands() in a service provider or listen for ArtisanStarting.';
        }

        if ($name === 'flushstate' && $classes[0]->is(CompilerEngine::class)) {
            $receivers = [CompilerEngine::class];
            $replacement = 'Use forgetCompiledOrNotExpired() on the active engine.';
        }

        if (in_array($name, ['offsetget', 'offsetexists', 'offsetset', 'offsetunset'], true) && $classes[0]->is(TestResponse::class)) {
            $receivers = [TestResponse::class];
            $replacement = 'Read the response with json() or viewData().';
        }

        foreach ($classes as $class) {
            $matches = array_any($receivers, static fn (string $receiver): bool => $class->is($receiver) || isset($class->getTraits(true)[$receiver]));

            if (! $matches || $class->hasMethod($method)) {
                return [];
            }
        }

        return [RuleErrorBuilder::message("{$method}() was removed. {$replacement}")
            ->identifier('hypervel.removedMethod')->build()];
    }
}
