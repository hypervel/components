<?php

declare(strict_types=1);

namespace Macros;

use App\MacroableWithOwnCall;
use App\Post;
use App\PostBuilder;
use App\User;
use Hypervel\ActivityLog\Facades\ActivityLog;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\ClickHouse\ClickHouseManager;
use Hypervel\ClickHouse\Connection as ClickHouseConnection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Console\Scheduling\PendingEventAttributes;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Factories\Factory as EloquentFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Http\Client\Factory as HttpClientFactory;
use Hypervel\Http\Client\Response as HttpClientResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Mail\Mailable;
use Hypervel\Pennant\Feature;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Redis\RedisConnection;
use Hypervel\Routing\Router;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\File;
use Hypervel\Support\Facades\Mail;
use Hypervel\Support\Facades\Process;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Facades\Request as RequestFacade;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schedule as ScheduleFacade;
use Hypervel\Support\Facades\Session;
use Hypervel\Support\Fluent;
use Hypervel\Support\Optional;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Testing\TestComponent;
use Hypervel\Testing\TestResponse;
use Hypervel\Tests\PHPStan\Fixtures\Macros\MacroHost;
use Hypervel\Validation\ValidationException;
use Hypervel\View\View;
use PHPStan\TrinaryLogic;
use RuntimeException;
use stdClass;

use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

function test(CacheManager $cache, ClickHouseManager $clickHouse): void
{
    try {
        Request::validate([]);
    } catch (ValidationException $e) {
        $foo = 'foo';
    }

    assertType('string', Builder::globalCustomMacro(b: 99));
    assertType('string', Post::globalCustomMacro(b: 99));
    assertType('string', PostBuilder::globalCustomMacro(b: 99));
    assertType('string', User::first()->accounts()->globalCustomMacro(b: 99));

    // Builder::__call() runs a global macro before a scope of the same name.
    assertType('string', ModelWithMacroNamedScope::globalCustomMacro(b: 99));
    assertType('string', ModelWithMacroNamedScope::query()->globalCustomMacro(b: 99));

    // Unlike upstream, Eloquent discards a forwarded query macro's result and returns the builder, which a relation
    // returns as itself. Builder::__callStatic() runs only the builder's own global macros, so the query macro is
    // called on a builder instance here; upstream's static PostBuilder::globalCustomDatabaseQueryMacro() is an error.
    assertType('string', QueryBuilder::globalCustomDatabaseQueryMacro(b: 99));
    assertType('App\PostBuilder<App\Post>', Post::globalCustomDatabaseQueryMacro(b: 99));
    assertType('App\PostBuilder<App\Post>', Post::query()->globalCustomDatabaseQueryMacro(b: 99));
    assertType('Hypervel\Database\Eloquent\Relations\HasMany<App\Account, App\User>', User::first()->accounts()->globalCustomDatabaseQueryMacro(b: 99));

    assertType('string|null', Route::facadeMacro());
    // Hypervel: this app's untyped passport guard leaves the current guard unknown, so no guard macro is
    // available through Auth. auth-guards.php covers typed guards.
    assertType('*ERROR*', Auth::sessionGuardMacro());
    assertType('*ERROR*', Auth::requestGuardMacro());

    assertType('string', collect([])->customCollectionMacro());
    assertType('string', Collection::customCollectionMacro());

    assertType('string', collect([])->customCollectionMacroString());
    assertType('string', Collection::customCollectionMacroString());

    assertType('string', Str::trimMacro(''));
    assertType('string', Str::asciiAliasMacro(''));

    assertType('mixed', Cache::rememberIf(true, 'key', 60, fn () => 'value'));
    assertType('Hypervel\ClickHouse\Query\Builder', ClickHouse::eventsQuery());
    assertType('string', Feature::featureName('search'));
    assertType('Hypervel\Mail\PendingMail', Mail::toAdmin());
    assertType('string', Session::sessionName());
    assertType('Hypervel\Process\PendingProcess', Process::withTimeout());
    assertType('Hypervel\Process\PendingProcess', Process::processFactoryMacro());

    assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);

    Request::macro('foo', function () {
        assertType(Request::class, $this);
    });

    Foo::macro('foo', function () {
        assertType(Foo::class, $this);
    });

    NativeValidateRequest::macro('child', function () {
        assertType(NativeValidateRequest::class, $this);
    });

    (new Foo)->macro('instance', function () {
        assertType(Foo::class, $this);
    });

    Route::macro('routeMacro', function () {
        assertType(Router::class, $this);
    });

    CustomFile::macro('custom', function () {
        assertType(CustomFilesystem::class, $this);
    });

    Redis::macro('getMany', function () {
        assertType(RedisConnection::class, $this);
    });

    ActivityLog::macro('marked', function () {
        assertType(ActivityLogger::class, $this);
    });

    $cache->macro('cached', function () {
        assertType(CacheRepository::class, $this);
    });

    $clickHouse->macro('customQuery', function () {
        assertType(ClickHouseConnection::class, $this);
    });

    assertType('5', User::accounts()->macroOnRelation());
    assertType("'aa'", User::query()->macroOnRelation());
}

function scheduleGroups(Schedule $schedule): void
{
    assertType(PendingEventAttributes::class, $schedule->tagEvent('reports'));
    assertType(PendingEventAttributes::class, ScheduleFacade::tagEvent(tag: 'reports')->daily());
    assertType(PendingEventAttributes::class, ScheduleFacade::daily()->tagEvent('reports'));
    assertType(PendingEventAttributes::class, $schedule->daily()->after(static function (): void {}));
    assertType(PendingEventAttributes::class, ScheduleFacade::sendOutputTo('reports.log'));
    assertType('*ERROR*', $schedule->daily()->unknownEventMethod());

    // Schedule macros win before a group starts. A pending group records the event macro first.
    assertType('list<Hypervel\Console\Scheduling\Event>', ScheduleFacade::scheduleMacro());
    assertType(PendingEventAttributes::class, $schedule->daily()->scheduleMacro());
    assertType('array<int, Hypervel\Console\Scheduling\Event>', ScheduleFacade::events());
    assertType(PendingEventAttributes::class, $schedule->daily()->events());
}

/** Classes that use Macroable but define their own __call. */
function testClassesOverridingMacroableCall(
    CacheRepository $cacheRepository,
    Schedule $schedule,
    DatabaseManager $databaseManager,
    EloquentFactory $eloquentFactory,
    Relation $relation,
    QueryBuilder $queryBuilder,
    FilesystemAdapter $filesystemAdapter,
    HttpClientFactory $httpClientFactory,
    HttpClientResponse $httpClientResponse,
    RedirectResponse $redirectResponse,
    JsonResource $jsonResource,
    Mailable $mailable,
    ProcessFactory $processFactory,
    RedisConnection $redisConnection,
    Router $router,
    Fluent $fluent,
    Optional $optional,
    TestComponent $testComponent,
    TestResponse $testResponse,
    View $view,
): void {
    assertType('Hypervel\Contracts\Cache\Store', $cacheRepository->cacheRepositoryMacro());
    // Hypervel: Schedule::events() returns a list.
    assertType('list<Hypervel\Console\Scheduling\Event>', $schedule->scheduleMacro());
    assertType('string', $databaseManager->databaseManagerMacro());
    assertType('Hypervel\Database\Eloquent\Factories\Factory', $eloquentFactory->eloquentFactoryMacro());
    assertType('Hypervel\Database\Eloquent\Model', $relation->relationMacro());
    assertType('Hypervel\Database\Query\Builder', $queryBuilder->queryBuilderMacro());
    assertType('string', $filesystemAdapter->filesystemAdapterMacro());
    // Hypervel: PendingRequest is generic over whether it sends asynchronously.
    assertType('Hypervel\Http\Client\PendingRequest<false>', $httpClientFactory->httpClientFactoryMacro());
    assertType('Hypervel\Support\Collection<(int|string), mixed>', $httpClientResponse->httpClientResponseMacro());
    assertType('Hypervel\Http\RedirectResponse', $redirectResponse->redirectResponseMacro());
    assertType('Hypervel\Http\Resources\Json\JsonResource', $jsonResource->jsonResourceMacro());
    assertType('Hypervel\Mail\Mailable', $mailable->mailableMacro());
    assertType('Hypervel\Process\PendingProcess', $processFactory->processFactoryMacro());
    assertType('string|null', $redisConnection->redisConnectionMacro());
    assertType('Hypervel\Routing\RouteCollectionInterface', $router->routerMacro());
    assertType('array<mixed>', $fluent->fluentMacro());
    assertType('bool', $optional->optionalMacro());
    assertType('Hypervel\Testing\TestComponent', $testComponent->testComponentMacro());
    assertType('Hypervel\Testing\TestResponse', $testResponse->testResponseMacro());
    assertType('Hypervel\View\View', $view->viewMacro());

    assertType('5', (new MacroableWithOwnCall)->ownCallMacro());

    assertType('Database\Factories\UserFactory', User::factory()->eloquentFactoryMacro());
    assertType('App\Account', (new User)->accounts()->relationMacro());
}

class Foo
{
    use Macroable;
}

class CustomFilesystem extends Filesystem
{
}

class CustomFile extends File
{
    /**
     * Get the custom filesystem.
     */
    protected static function getFacadeAccessor(): string
    {
        return CustomFilesystem::class;
    }
}

function enumDefaultValue(): void
{
    assertType('string', Builder::macroWithEnumDefaultValue());
}

// Hypervel: Builder::__callStatic() binds a global macro to the builder and registers a mixin's methods, returning
// null. Builder::__call() calls a local macro unbound, and an instance mixin() reaches the query's, as a model's does.
function builderRegistration(Post $post): void
{
    Builder::macro('globalRegistration', function () {
        assertType('Hypervel\Database\Eloquent\Builder', $this);
    });

    PostBuilder::macro('postRegistration', function () {
        assertType('App\PostBuilder', $this);
    });

    assertType('null', Builder::mixin(new stdClass));
    assertType('App\PostBuilder<App\Post>', Post::query()->mixin(new stdClass));
    assertType('App\PostBuilder<App\Post>', Post::mixin(new stdClass));
    assertType('App\PostBuilder<App\Post>', $post->mixin(new stdClass));
}

class LocalMacroProvider
{
    /**
     * Register a local macro, which keeps this provider as its $this.
     *
     * @param Builder<User> $query
     */
    public function register(Builder $query): void
    {
        $query->macro('localRegistration', function (Builder $builder) {
            assertType('$this(Macros\LocalMacroProvider)', $this);
        });
    }
}

// Hypervel: @method tags type Request's macros, and MacroThrowTypeExtension adds the macros' exceptions.
function taggedMacros(Request $request, NativeValidateRequest $nativeRequest, CustomCallHandler $handler): void
{
    assertType('array<mixed>', $request->validate([]));
    assertType('array<mixed>', $request->validateWithBag('bag', []));
    assertType('array<mixed>', RequestFacade::validate([]));
    assertType('bool', $request->hasValidSignature());
    assertType('bool', $request->hasValidRelativeSignature());

    try {
        $request->validate([]);
    } catch (ValidationException $e) {
        $instance = 'instance';
    }

    assertVariableCertainty(TrinaryLogic::createMaybe(), $instance);

    try {
        RequestFacade::validateWithBag('bag', []);
    } catch (ValidationException $e) {
        $facade = 'facade';
    }

    assertVariableCertainty(TrinaryLogic::createMaybe(), $facade);

    // A native method overriding a macro keeps its own exceptions.
    try {
        $nativeRequest->validate([]);
    } catch (ValidationException $e) {
        $native = 'native';
    }

    assertVariableCertainty(TrinaryLogic::createNo(), $native);

    // A magic handler keeps its declared exception when no macro replaces it.
    try {
        $handler->handled();
    } catch (CustomCallException $e) {
        $handled = 'handled';
    }

    assertVariableCertainty(TrinaryLogic::createMaybe(), $handled);
}

// Hypervel: Macroable calls invokable macros directly, both ways, and passes every macro its argument values.
function callableMacros(MacroHost $host): void
{
    $value = 1;

    assertType('int', $host->invokableMacro($value));
    assertType('int', MacroHost::invokableMacro($value));
    assertType('1', $value);

    $host->referenceMacro($value);
    assertType('1', $value);
}

class NativeValidateRequest extends Request
{
    /**
     * Validate the request natively instead of through the macro.
     *
     * @throws RuntimeException
     */
    public function validate(array $rules): array
    {
        throw new RuntimeException;
    }
}

/**
 * @method int handled()
 */
class CustomCallHandler
{
    /**
     * Handle a documented magic method.
     *
     * @throws CustomCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        throw new CustomCallException;
    }
}

class CustomCallException extends RuntimeException
{
}

class ModelWithMacroNamedScope extends Model
{
    /** @param Builder<self> $query */
    public function scopeGlobalCustomMacro(Builder $query): void
    {
    }
}

/**
 * A builder that redeclares the registry keeps its own macros, without the base builder's.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class IsolatedMacroBuilder extends Builder
{
    protected static array $macros = [];
}

function isolatedMacroRegistry(): void
{
    assertType('*ERROR*', IsolatedMacroBuilder::globalCustomMacro());
}
