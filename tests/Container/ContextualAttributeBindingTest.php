<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use ArrayObject;
use Attribute;
use Hypervel\Auth\AuthManager;
use Hypervel\Auth\GenericUser;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Config\Repository;
use Hypervel\Container\Attributes\Auth;
use Hypervel\Container\Attributes\Authenticated;
use Hypervel\Container\Attributes\Cache;
use Hypervel\Container\Attributes\Config;
use Hypervel\Container\Attributes\Context;
use Hypervel\Container\Attributes\CurrentUser;
use Hypervel\Container\Attributes\Database;
use Hypervel\Container\Attributes\Give;
use Hypervel\Container\Attributes\Log;
use Hypervel\Container\Attributes\RequestAttribute;
use Hypervel\Container\Attributes\RouteParameter;
use Hypervel\Container\Attributes\Storage;
use Hypervel\Container\Attributes\Tag;
use Hypervel\Container\Container;
use Hypervel\Container\RewindableGenerator;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Guard as GuardContract;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\ContextualAttribute;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\PdoConnection;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Http\Request;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Log\Logger as HypervelLogger;
use Hypervel\Log\LogManager;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use Psr\Log\LoggerInterface;
use ReflectionParameter;
use RuntimeException;
use TypeError;
use UnitEnum;

use function array_keys;
use function Hypervel\Coroutine\parallel;
use function iterator_to_array;
use function usleep;

class ContextualAttributeBindingTest extends TestCase
{
    use VerifiesDoubles;

    public function testDependencyCanBeResolvedFromAttributeBinding(): void
    {
        $container = new Container;

        $container->bind(ContainerTestContract::class, fn (): ContainerTestImplB => new ContainerTestImplB);
        $container->whenHasAttribute(ContainerTestAttributeThatResolvesContractImpl::class, function (ContainerTestAttributeThatResolvesContractImpl $attribute): ContainerTestContract {
            return match ($attribute->name) {
                'A' => new ContainerTestImplA,
                'B' => new ContainerTestImplB,
            };
        });

        $classA = $container->make(ContainerTestHasAttributeThatResolvesToImplA::class);

        $this->assertInstanceOf(ContainerTestHasAttributeThatResolvesToImplA::class, $classA);
        $this->assertInstanceOf(ContainerTestImplA::class, $classA->property);

        $classB = $container->make(ContainerTestHasAttributeThatResolvesToImplB::class);

        $this->assertInstanceOf(ContainerTestHasAttributeThatResolvesToImplB::class, $classB);
        $this->assertInstanceOf(ContainerTestImplB::class, $classB->property);
    }

    public function testSimpleDependencyCanBeResolvedCorrectlyFromGiveAttributeBinding(): void
    {
        $container = new Container;

        $container->bind(ContainerTestContract::class, concrete: ContainerTestImplA::class);

        $resolution = $container->make(GiveTestSimple::class);

        $this->assertInstanceOf(SimpleDependency::class, $resolution->dependency);
    }

    public function testComplexDependencyCanBeResolvedCorrectlyFromGiveAttributeBinding(): void
    {
        $container = new Container;

        $container->bind(ContainerTestContract::class, concrete: ContainerTestImplA::class);

        $resolution = $container->make(GiveTestComplex::class);

        $this->assertInstanceOf(ComplexDependency::class, $resolution->dependency);
        $this->assertTrue($resolution->dependency->param);
    }

    public function testGiveAttributeCanExtractAPropertyPath(): void
    {
        $container = new Container;

        $resolution = $container->make(GivePropertyTest::class);

        $this->assertTrue($resolution->param);
        $this->assertNull($resolution->missing);
        $this->assertFalse($container->isScoped(GivePropertyTest::class));
    }

    public function testGivePropertyRejectsScalarValues(): void
    {
        $container = new Container;
        $container->bind(GiveScalarSource::class, fn (): int => 123);

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessageIs('Cannot extract property path [id] from scalar [int] resolved by [Hypervel\Container\Attributes\Give].');

        $container->make(ScalarGivePropertyTest::class);
    }

    public function testScalarDependencyCanBeResolvedFromAttributeBinding(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository([
            'app' => [
                'timezone' => 'Europe/Paris',
            ],
        ]));

        $container->whenHasAttribute(ContainerTestConfigValue::class, function (ContainerTestConfigValue $attribute, Container $container): string {
            return $container->make('config')->string($attribute->key);
        });

        $class = $container->make(ContainerTestHasConfigValueProperty::class);

        $this->assertInstanceOf(ContainerTestHasConfigValueProperty::class, $class);
        $this->assertSame('Europe/Paris', $class->timezone);
    }

    public function testScalarDependencyCanBeResolvedFromAttributeResolveMethod(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository([
            'app' => [
                'env' => 'production',
            ],
        ]));

        $class = $container->make(ContainerTestHasConfigValueWithResolveProperty::class);

        $this->assertInstanceOf(ContainerTestHasConfigValueWithResolveProperty::class, $class);
        $this->assertSame('production', $class->env);
    }

    public function testDependencyWithAfterCallbackAttributeCanBeResolved(): void
    {
        $container = new Container;

        $class = $container->make(ContainerTestHasConfigValueWithResolvePropertyAndAfterCallback::class);

        $this->assertSame('Developer', $class->person->role);
    }

    public function testContextualParametersResolveInTheClassBuildContext(): void
    {
        $container = new Container;
        $container->bind(ContainerTestContract::class, ContainerTestImplB::class);
        $container->when(ContainerTestHasContextualDependencies::class)
            ->needs(ContainerTestContract::class)
            ->give(ContainerTestImplA::class);
        $callbacks = 0;
        $container->afterResolvingAttribute(
            ContainerTestResolvesContractThroughContainer::class,
            function () use (&$callbacks): void {
                ++$callbacks;
            },
        );

        $values = $container->resolveContextualParameters(ContainerTestHasContextualDependencies::class);

        $this->assertSame(['dependency', 'person'], array_keys($values));
        $this->assertInstanceOf(ContainerTestImplA::class, $values['dependency']);
        $this->assertSame('Developer', $values['person']->role);
        $this->assertSame(1, $callbacks);

        // The class's build context ends with the call.
        $this->assertInstanceOf(ContainerTestImplB::class, $container->make(ContainerTestContract::class));

        $selected = $container->resolveContextualParameters(ContainerTestHasContextualDependencies::class, ['person']);

        $this->assertSame(['person'], array_keys($selected));
        $this->assertSame(1, $callbacks);
    }

    public function testContextualParametersLeaveVariadicParametersToTheBuild(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository(['names' => ['a', 'b']]));

        $values = $container->resolveContextualParameters(ContainerTestHasVariadicContextualDependency::class);

        $this->assertSame([], $values);
        $this->assertSame(['a', 'b'], $container->buildWith(ContainerTestHasVariadicContextualDependency::class, $values)->names);
    }

    public function testAuthedAttribute(): void
    {
        $container = new Container;
        $container->singleton('auth', function (): AuthManager {
            $manager = Double::for(AuthManager::class)->strict();
            $manager->expects('userResolver')->times(4)->returns(fn (UnitEnum|string|null $guard = null): ?AuthenticatableContract => $manager->guard($guard)->user());
            $manager->expects('guard')->with('foo')->resolves(function (): GuardContract {
                $guard = Double::for(GuardContract::class)->strict();
                $guard->expects('user')->returns(Double::for(AuthenticatableContract::class)->strict());

                return $guard;
            });
            $manager->expects('guard')->with('bar')->resolves(function (): GuardContract {
                $guard = Double::for(GuardContract::class)->strict();
                $guard->expects('user')->returns(Double::for(AuthenticatableContract::class)->strict());

                return $guard;
            });
            $manager->expects('guard')->with(AuthGuardUnitEnum::unit)->resolves(function (): GuardContract {
                $guard = Double::for(GuardContract::class)->strict();
                $guard->expects('user')->returns(Double::for(AuthenticatableContract::class)->strict());

                return $guard;
            });
            $manager->expects('guard')->with(AuthGuardBackedEnum::Backed)->resolves(function (): GuardContract {
                $guard = Double::for(GuardContract::class)->strict();
                $guard->expects('user')->returns(Double::for(AuthenticatableContract::class)->strict());

                return $guard;
            });

            return $manager;
        });

        $this->assertTrue($container->isScoped(AuthedTest::class));

        $container->make(AuthedTest::class);
    }

    public function testAuthenticatedAttributesCanExtractPropertyPaths(): void
    {
        $container = new Container;
        $user = new GenericUser([
            'id' => 10,
            'profile' => ['id' => 20],
        ]);

        $manager = Double::for(AuthManager::class)->strict();
        $manager->expects('userResolver')->times(2)->returns(fn (): GenericUser => $user);
        $container->singleton('auth', fn (): AuthManager => $manager);

        $resolved = $container->make(AuthenticatedPropertyTest::class);

        $this->assertTrue($container->isScoped(AuthenticatedPropertyTest::class));
        $this->assertSame(10, $resolved->userId);
        $this->assertSame(20, $resolved->profileId);
    }

    public function testAuthenticatedNullIsAuthoritativeForMakeAndCall(): void
    {
        $container = new Container;
        $manager = Double::for(AuthManager::class)->strict();
        $manager->expects('userResolver')->times(3)->returns(fn (): null => null);
        $container->singleton('auth', fn (): AuthManager => $manager);

        $withoutDefault = $container->make(NullableAuthenticatedWithoutDefault::class);
        $withDefault = $container->make(NullableAuthenticatedWithDefault::class);
        $called = $container->call(
            fn (#[Authenticated] ?AuthenticatableContract $user): ?AuthenticatableContract => $user,
        );

        $this->assertNull($withoutDefault->user);
        $this->assertNull($withDefault->user);
        $this->assertNull($called);
    }

    public function testCacheAttribute(): void
    {
        $container = new Container;
        $container->singleton('cache', function (): CacheManager {
            $manager = Double::for(CacheManager::class)->strict();
            $manager->expects('store')->with('foo')->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('store')->with('bar')->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('store')->with(CacheStoreUnitEnum::unit)->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('store')->with(CacheStoreBackedEnum::Backed)->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('store')->with(CacheStoreIntegerBackedEnum::Zero)->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('memo')->with('foo')->returns(Double::for(CacheRepository::class)->strict());
            $manager->expects('memo')->with('bar')->returns(Double::for(CacheRepository::class)->strict());

            return $manager;
        });

        $this->assertTrue($container->isScoped(CacheTest::class));
        $this->assertFalse($container->isScoped(OrdinaryCacheTest::class));

        $container->make(CacheTest::class);
    }

    public function testConfigAttribute(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository(['foo' => 'foo', 'bar' => 'bar']));

        $resolved = $container->make(ConfigTest::class);

        $this->assertSame('foo', $resolved->foo);
        $this->assertSame('bar', $resolved->bar);
    }

    public function testDatabaseAttribute(): void
    {
        $container = new Container;
        $container->singleton('db', function (): DatabaseManager {
            $manager = Double::for(DatabaseManager::class)->strict();
            $manager->expects('connection')->with('foo')->returns(new PdoConnection(new PDO('sqlite::memory:')));
            $manager->expects('connection')->with('bar')->returns(new PdoConnection(new PDO('sqlite::memory:')));
            $manager->expects('connection')->with(DatabaseConnectionIntegerBackedEnum::Zero)->returns(new PdoConnection(new PDO('sqlite::memory:')));

            return $manager;
        });

        $this->assertTrue($container->isScoped(DatabaseTest::class));

        $container->make(DatabaseTest::class);
    }

    public function testAuthAttribute(): void
    {
        $container = new Container;
        $container->singleton('auth', function (): AuthManager {
            $manager = Double::for(AuthManager::class)->strict();
            $manager->expects('guard')->with('foo')->returns(Double::for(GuardContract::class)->strict());
            $manager->expects('guard')->with('bar')->returns(Double::for(GuardContract::class)->strict());
            $manager->expects('guard')->with(AuthGuardUnitEnum::unit)->returns(Double::for(GuardContract::class)->strict());
            $manager->expects('guard')->with(AuthGuardBackedEnum::Backed)->returns(Double::for(GuardContract::class)->strict());
            $manager->expects('guard')->with(AuthGuardIntegerBackedEnum::Zero)->returns(Double::for(GuardContract::class)->strict());

            return $manager;
        });

        $container->make(GuardTest::class);
    }

    public function testLogAttribute(): void
    {
        $container = new Container;
        $container->singleton('log', function (): LogManager {
            $manager = Double::for(LogManager::class)->strict();
            $manager->expects('channel')->with('foo')->returns(Double::for(LoggerInterface::class)->strict());
            $manager->expects('channel')->with('bar')->returns(Double::for(LoggerInterface::class)->strict());
            $manager->expects('channel')->with('unit_channel')->returns(Double::for(LoggerInterface::class)->strict());
            $manager->expects('channel')->with('7')->returns(Double::for(LoggerInterface::class)->strict());

            $named = Double::for(HypervelLogger::class)->strict();
            $named->expects('withName')->with('tenant')->returns(Double::for(HypervelLogger::class)->strict());
            $manager->expects('channel')->with('named')->returns($named);

            $integerNamed = Double::for(HypervelLogger::class)->strict();
            $integerNamed->expects('withName')->with('9')->returns(Double::for(HypervelLogger::class)->strict());
            $manager->expects('channel')->with('integer-named')->returns($integerNamed);

            return $manager;
        });

        $container->make(LogTest::class);
    }

    public function testNamedLogAttributeRejectsCustomNonMonologDriver(): void
    {
        $container = $this->app;
        $container->make('config')->set('logging.channels.custom', ['driver' => 'custom']);

        $manager = new LogManager($container);
        $manager->extend('custom', fn (): LoggerInterface => Double::for(LoggerInterface::class)->strict());
        $container->instance('log', $manager);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Named loggers are only supported by Monolog drivers.');

        $container->make(CustomNamedLogTest::class);
    }

    public function testRouteParameterAttribute(): void
    {
        $container = new Container;
        $container->singleton('request', function (): Request {
            $request = Double::for(Request::class, override: true)->strict();
            $request->expects('route')->with('foo')->returns(Double::for(Model::class)->strict());
            $request->expects('route')->with('bar')->returns('bar');

            return $request->instance();
        });

        $this->assertTrue($container->isScoped(RouteParameterTest::class));

        $container->make(RouteParameterTest::class);
    }

    public function testRouteParameterAttributeWithouthParameterName(): void
    {
        $container = new Container;
        $container->singleton('request', function (): Request {
            $request = Double::for(Request::class, override: true)->strict();
            $request->expects('route')->with('foo')->returns(Double::for(Model::class)->strict());
            $request->expects('route')->with('bar')->returns('bar');

            return $request->instance();
        });

        $container->make(RouteParameterTestWithoutParameterName::class);
    }

    public function testRouteParameterCanExtractSupportedPropertyPaths(): void
    {
        $container = new Container;
        $model = new ContextualRouteModel;
        $model->setAttribute('id', 40);

        $request = Double::for(Request::class, override: true)->strict();
        $request->allows('route')->with('array')->returns(['nested' => ['id' => 10]]);
        $request->allows('route')->with('array-access')->returns(new ArrayObject(['id' => 20]));
        $request->allows('route')->with('object')->returns((object) ['nested' => (object) ['id' => 30]]);
        $request->allows('route')->with('model')->returns($model);
        $request->expects('route')->with('missing')->returns(['other' => 50]);
        $request->expects('route')->with('null')->returns(null);
        $container->singleton('request', fn (): Request => $request->instance());

        $resolved = $container->make(RouteParameterPropertyTest::class);

        $this->assertTrue($container->isScoped(RouteParameterPropertyTest::class));
        $this->assertSame(10, $resolved->arrayId);
        $this->assertSame(20, $resolved->arrayAccessId);
        $this->assertSame(30, $resolved->objectId);
        $this->assertSame(40, $resolved->modelId);
        $this->assertNull($resolved->missingId);
        $this->assertNull($resolved->nullId);
    }

    public function testRouteParameterPropertyRejectsScalarValues(): void
    {
        $container = new Container;
        $request = Double::for(Request::class, override: true)->strict();
        $request->allows('route')->with('post')->returns(123);
        $container->singleton('request', fn (): Request => $request->instance());

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessageIs('Cannot extract property path [id] from scalar [int] resolved by [Hypervel\Container\Attributes\RouteParameter].');

        $container->make(ScalarRouteParameterPropertyTest::class);
    }

    public function testMissingRouteParameterDoesNotConstructAnEmptyModel(): void
    {
        $container = new Container;
        $request = Double::for(Request::class, override: true)->strict();
        $request->allows('route')->with('post')->returns(null);
        $container->singleton('request', fn (): Request => $request->instance());

        $this->expectException(TypeError::class);

        $container->make(MissingRouteModelTest::class);
    }

    public function testRequestAttributeResolvesSelectedBagValue(): void
    {
        $container = new Container;
        $request = Request::create('/');
        $request->attributes->set('tenant', 'acme');
        $container->singleton('request', fn (): Request => $request);

        $this->assertTrue($container->isScoped(RequestAttributeTest::class));
        $this->assertSame('acme', $container->make(RequestAttributeTest::class)->tenant);
    }

    public function testRouteAndAuthenticatedPropertyExtractionIsIsolatedBetweenExecutions(): void
    {
        $auth = $this->app->make('auth');

        $resolve = function (string $routeId, int $userId) use ($auth): array {
            $request = Request::create('/');
            $request->setRouteResolver(fn (): ContextualAttributeTestRoute => new ContextualAttributeTestRoute([
                'team' => (object) ['id' => $routeId],
            ]));
            RequestContext::set($request);
            $auth->resolveUsersUsing(fn (): GenericUser => new GenericUser(['id' => $userId]));

            usleep(5000);

            $resolved = $this->app->make(InterleavedContextualPropertyTest::class);

            return [$resolved->routeId, $resolved->userId];
        };

        $results = parallel([
            fn (): array => $resolve('route-a', 10),
            fn (): array => $resolve('route-b', 20),
        ]);

        $this->assertSame([
            ['route-a', 10],
            ['route-b', 20],
        ], $results);
    }

    public function testContextAttribute(): void
    {
        $container = new Container;

        ContextRepository::getInstance()->add('foo', 'foo');

        $this->assertTrue($container->isScoped(ContextTest::class));

        $instance = $container->make(ContextTest::class);

        $this->assertSame('foo', $instance->foo);
    }

    public function testContextAttributeInteractingWithHidden(): void
    {
        $container = new Container;

        ContextRepository::getInstance()->addHidden('bar', 'bar');

        $instance = $container->make(ContextHiddenTest::class);

        $this->assertSame('bar', $instance->foo);
    }

    public function testStorageAttribute(): void
    {
        $container = new Container;
        $container->singleton('filesystem', function (): FilesystemManager {
            $manager = Double::for(FilesystemManager::class)->strict();
            $manager->expects('disk')->with('foo')->returns(Double::for(Filesystem::class)->strict());
            $manager->expects('disk')->with('bar')->returns(Double::for(Filesystem::class)->strict());
            $manager->expects('disk')->with(StorageDiskUnitEnum::unit)->returns(Double::for(Filesystem::class)->strict());
            $manager->expects('disk')->with(StorageDiskBackedEnum::Backed)->returns(Double::for(Filesystem::class)->strict());
            $manager->expects('disk')->with(StorageDiskIntegerBackedEnum::Zero)->returns(Double::for(Filesystem::class)->strict());

            return $manager;
        });

        $container->make(StorageTest::class);
    }

    public function testInjectionWithAttributeOnAppCall(): void
    {
        $container = new Container;

        $person = $container->call(function (ContainerTestHasConfigValueWithResolvePropertyAndAfterCallback $hasAttribute): object {
            return $hasAttribute->person;
        });

        $this->assertSame('Taylor', $person->name);
    }

    public function testAttributeOnAppCall(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository([
            'app' => [
                'timezone' => 'Europe/Paris',
                'locale' => null,
            ],
        ]));

        $value = $container->call(function (#[Config('app.timezone')] string $value): string {
            return $value;
        });

        $this->assertSame('Europe/Paris', $value);

        $value = $container->call(function (#[Config('app.locale')] ?string $value): ?string {
            return $value;
        });

        $this->assertNull($value);
    }

    public function testNestedAttributeOnAppCall(): void
    {
        $container = new Container;
        $container->singleton('config', fn (): Repository => new Repository([
            'app' => [
                'timezone' => 'Europe/Paris',
                'locale' => null,
            ],
        ]));

        $value = $container->call(function (TimezoneObject $object): TimezoneObject {
            return $object;
        });

        $this->assertSame('Europe/Paris', $value->timezone);

        $value = $container->call(function (LocaleObject $object): LocaleObject {
            return $object;
        });

        $this->assertNull($value->locale);
    }

    public function testTagAttribute(): void
    {
        $container = new Container;
        $container->bind('one', fn (): int => 1);
        $container->bind('two', fn (): int => 2);
        $container->tag(['one', 'two'], 'numbers');

        $value = $container->call(function (#[Tag('numbers')] RewindableGenerator $integers): RewindableGenerator {
            return $integers;
        });

        $this->assertEquals([1, 2], iterator_to_array($value));
    }

    public function testParameterIsPassedToContextualAttributeResolver(): void
    {
        $container = new Container;

        $value = $container->make(HasParameterAwareAttribute::class);

        $this->assertSame('name', $value->name);
    }

    public function testParameterIsPassedToContextualAttributeResolverOnAppCall(): void
    {
        $container = new Container;

        $value = $container->call(function (
            #[ContainerTestParameterAwareAttribute]
            ?string $name
        ): ?string {
            return $name;
        });

        $this->assertSame('name', $value);
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ContainerTestAttributeThatResolvesContractImpl implements ContextualAttribute
{
    /**
     * Create a new attribute instance.
     */
    public function __construct(
        public readonly string $name
    ) {
    }
}

enum StorageDiskUnitEnum
{
    case unit;
}

enum StorageDiskBackedEnum: string
{
    case Backed = 'backed';
}

enum StorageDiskIntegerBackedEnum: int
{
    case Zero = 0;
}

enum AuthGuardUnitEnum
{
    case unit;
}

enum AuthGuardBackedEnum: string
{
    case Backed = 'backed';
}

enum AuthGuardIntegerBackedEnum: int
{
    case Zero = 0;
}

enum CacheStoreUnitEnum
{
    case unit;
}

enum CacheStoreBackedEnum: string
{
    case Backed = 'backed';
}

enum CacheStoreIntegerBackedEnum: int
{
    case Zero = 0;
}

enum DatabaseConnectionIntegerBackedEnum: int
{
    case Zero = 0;
}

enum LogChannelUnitEnum
{
    case unit_channel;
}

enum LogChannelBackedEnum: int
{
    case Backed = 7;
}

enum LogNameUnitEnum
{
    case tenant;
}

enum LogNameBackedEnum: int
{
    case Backed = 9;
}

interface ContainerTestContract
{
}

final class ContainerTestImplA implements ContainerTestContract
{
}

final class ContainerTestImplB implements ContainerTestContract
{
}

final readonly class ContainerTestHasAttributeThatResolvesToImplA
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestAttributeThatResolvesContractImpl('A')]
        public ContainerTestContract $property
    ) {
    }
}

final readonly class ContainerTestHasAttributeThatResolvesToImplB
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestAttributeThatResolvesContractImpl('B')]
        public ContainerTestContract $property
    ) {
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class ContainerTestConfigValue implements ContextualAttribute
{
    /**
     * Create a new attribute instance.
     */
    public function __construct(
        public string $key
    ) {
    }
}

final class ContainerTestHasConfigValueProperty
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestConfigValue('app.timezone')]
        public string $timezone
    ) {
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class ContainerTestConfigValueWithResolve implements ContextualAttribute
{
    /**
     * Create a new attribute instance.
     */
    public function __construct(
        public string $key
    ) {
    }

    /**
     * Resolve the configured value.
     */
    public function resolve(self $attribute, Container $container): string
    {
        return $container->make('config')->string($attribute->key);
    }
}

final class ContainerTestHasConfigValueWithResolveProperty
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestConfigValueWithResolve('app.env')]
        public string $env
    ) {
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ContainerTestConfigValueWithResolveAndAfter implements ContextualAttribute
{
    /**
     * Resolve a person.
     */
    public function resolve(self $attribute, Container $container): object
    {
        return (object) ['name' => 'Taylor'];
    }

    /**
     * Assign the resolved person's role.
     */
    public function after(self $attribute, object $value, Container $container): void
    {
        $value->role = 'Developer';
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ContainerTestParameterAwareAttribute implements ContextualAttribute
{
    /**
     * Resolve the parameter name.
     */
    public function resolve(self $attribute, Container $container, ReflectionParameter $parameter): string
    {
        return $parameter->getName();
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ContainerTestResolvesContractThroughContainer implements ContextualAttribute
{
    /**
     * Resolve the contract through the container.
     */
    public static function resolve(self $attribute, Container $container): ContainerTestContract
    {
        return $container->make(ContainerTestContract::class);
    }
}

final class ContainerTestHasContextualDependencies
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestResolvesContractThroughContainer]
        public ContainerTestContract $dependency,
        public string $plain,
        #[ContainerTestConfigValueWithResolveAndAfter]
        public object $person,
    ) {
    }
}

class ContainerTestHasVariadicContextualDependency
{
    public array $names;

    /**
     * Create a new test fixture.
     */
    public function __construct(#[Config('names')] string ...$names)
    {
        $this->names = $names;
    }
}

final class ContainerTestHasConfigValueWithResolvePropertyAndAfterCallback
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestConfigValueWithResolveAndAfter]
        public object $person
    ) {
    }
}

final class SimpleDependency implements ContainerTestContract
{
}

final class ComplexDependency implements ContainerTestContract
{
    /**
     * Create a new test dependency.
     */
    public function __construct(public bool $param)
    {
    }
}

final readonly class AuthedTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Authenticated('foo')]
        AuthenticatableContract $foo,
        #[CurrentUser('bar')]
        AuthenticatableContract $bar,
        #[Authenticated(AuthGuardUnitEnum::unit)]
        AuthenticatableContract $unit,
        #[CurrentUser(AuthGuardBackedEnum::Backed)]
        AuthenticatableContract $backed,
    ) {
    }
}

final class AuthenticatedPropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Authenticated(property: 'id')]
        public int $userId,
        #[CurrentUser(property: 'profile.id')]
        public int $profileId,
    ) {
    }
}

final class NullableAuthenticatedWithoutDefault
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Authenticated] public ?AuthenticatableContract $user)
    {
    }
}

final class NullableAuthenticatedWithDefault
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Authenticated] public ?AuthenticatableContract $user = null)
    {
    }
}

final readonly class CacheTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Cache('foo')]
        CacheRepository $foo,
        #[Cache('bar')]
        CacheRepository $bar,
        #[Cache(CacheStoreUnitEnum::unit)]
        CacheRepository $unit,
        #[Cache(CacheStoreBackedEnum::Backed)]
        CacheRepository $backed,
        #[Cache(CacheStoreIntegerBackedEnum::Zero)]
        CacheRepository $integerBacked,
        #[Cache('foo', memo: true)]
        CacheRepository $fooMemoized,
        #[Cache('bar', memo: true)]
        CacheRepository $barMemoized,
    ) {
    }
}

final class OrdinaryCacheTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Cache('foo')] CacheRepository $cache)
    {
    }
}

final readonly class ConfigTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Config('foo')] public string $foo, #[Config('bar')] public string $bar)
    {
    }
}

final readonly class ContextTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Context('foo')] public string $foo)
    {
    }
}

final readonly class ContextHiddenTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Context('bar', hidden: true)] public string $foo)
    {
    }
}

final readonly class DatabaseTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Database('foo')]
        ConnectionInterface $foo,
        #[Database('bar')]
        ConnectionInterface $bar,
        #[Database(DatabaseConnectionIntegerBackedEnum::Zero)]
        ConnectionInterface $integerBacked,
    ) {
    }
}

final readonly class GuardTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Auth('foo')]
        GuardContract $foo,
        #[Auth('bar')]
        GuardContract $bar,
        #[Auth(AuthGuardUnitEnum::unit)]
        GuardContract $unit,
        #[Auth(AuthGuardBackedEnum::Backed)]
        GuardContract $backed,
        #[Auth(AuthGuardIntegerBackedEnum::Zero)]
        GuardContract $integerBacked,
    ) {
    }
}

final readonly class LogTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Log('foo')]
        LoggerInterface $foo,
        #[Log('bar')]
        LoggerInterface $bar,
        #[Log(LogChannelUnitEnum::unit_channel)]
        LoggerInterface $unit,
        #[Log(LogChannelBackedEnum::Backed)]
        LoggerInterface $backed,
        #[Log('named', LogNameUnitEnum::tenant)]
        LoggerInterface $named,
        #[Log('integer-named', LogNameBackedEnum::Backed)]
        LoggerInterface $integerNamed,
    ) {
    }
}

final class CustomNamedLogTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[Log('custom', 'tenant')] LoggerInterface $logger)
    {
    }
}

final readonly class RouteParameterTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[RouteParameter('foo')] Model $foo, #[RouteParameter('bar')] string $bar)
    {
    }
}

final readonly class RouteParameterTestWithoutParameterName
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[RouteParameter] Model $foo, #[RouteParameter] string $bar)
    {
    }
}

final class RouteParameterPropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[RouteParameter('array', 'nested.id')]
        public int $arrayId,
        #[RouteParameter('array-access', 'id')]
        public int $arrayAccessId,
        #[RouteParameter('object', 'nested.id')]
        public int $objectId,
        #[RouteParameter('model', 'id')]
        public int $modelId,
        #[RouteParameter('missing', 'id')]
        public ?int $missingId,
        #[RouteParameter('null', 'id')]
        public ?int $nullId,
    ) {
    }
}

final class ScalarRouteParameterPropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[RouteParameter('post', 'id')] public ?int $postId)
    {
    }
}

final class ContextualRouteModel extends Model
{
}

final class MissingRouteModelTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[RouteParameter('post')] public ContextualRouteModel $post)
    {
    }
}

final class RequestAttributeTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(#[RequestAttribute('tenant')] public string $tenant)
    {
    }
}

final class InterleavedContextualPropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[RouteParameter('team', 'id')]
        public string $routeId,
        #[CurrentUser(property: 'id')]
        public int $userId,
    ) {
    }
}

final class ContextualAttributeTestRoute
{
    /**
     * Create a new test route.
     */
    public function __construct(private array $parameters)
    {
    }

    /**
     * Determine whether route parameters have been bound.
     */
    public function hasParameters(): bool
    {
        return true;
    }

    /**
     * Get a route parameter.
     */
    public function parameter(string $name, mixed $default = null): mixed
    {
        return $this->parameters[$name] ?? $default;
    }
}

final readonly class StorageTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Storage('foo')]
        Filesystem $foo,
        #[Storage('bar')]
        Filesystem $bar,
        #[Storage(StorageDiskUnitEnum::unit)]
        Filesystem $unit,
        #[Storage(StorageDiskBackedEnum::Backed)]
        Filesystem $backed,
        #[Storage(StorageDiskIntegerBackedEnum::Zero)]
        Filesystem $integerBacked,
    ) {
    }
}

final readonly class GiveTestSimple
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Give(SimpleDependency::class)]
        public ContainerTestContract $dependency
    ) {
    }
}

final readonly class GiveTestComplex
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Give(ComplexDependency::class, ['param' => true])]
        public ContainerTestContract $dependency
    ) {
    }
}

final readonly class GivePropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Give(ComplexDependency::class, ['param' => true], property: 'param')]
        public bool $param,
        #[Give(ComplexDependency::class, ['param' => true], property: 'missing')]
        public ?string $missing,
    ) {
    }
}

interface GiveScalarSource
{
}

final readonly class ScalarGivePropertyTest
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Give(GiveScalarSource::class, property: 'id')]
        public ?int $id,
    ) {
    }
}

final readonly class TimezoneObject
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Config('app.timezone')]
        public ?string $timezone
    ) {
    }
}

final readonly class LocaleObject
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[Config('app.locale')]
        public ?string $locale
    ) {
    }
}

final readonly class HasParameterAwareAttribute
{
    /**
     * Create a new test fixture.
     */
    public function __construct(
        #[ContainerTestParameterAwareAttribute]
        public ?string $name,
    ) {
    }
}
