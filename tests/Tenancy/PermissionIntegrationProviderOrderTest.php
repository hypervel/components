<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\Gate;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_values;
use function dirname;
use function file_put_contents;
use function in_array;
use function str_replace;
use function var_export;

#[WithConfig('database.default', 'testing')]
class PermissionIntegrationProviderOrderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var null|list<class-string>
     */
    protected ?array $overridePackageProviders = null;

    /**
     * Get package providers in the order supplied by the data provider.
     */
    protected function getPackageProviders(Application $app): array
    {
        if ($this->overridePackageProviders !== null) {
            return $this->overridePackageProviders;
        }

        $permissionFirst = (bool) ($this->providedData()[0] ?? true);

        return $permissionFirst
            ? [
                EarlyPermissionConsumerProvider::class,
                DomainParserServiceProvider::class,
                PermissionServiceProvider::class,
                TenancyServiceProvider::class,
                LateRegisterPermissionConsumerProvider::class,
            ]
            : [
                EarlyPermissionConsumerProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                PermissionServiceProvider::class,
                LateRegisterPermissionConsumerProvider::class,
            ];
    }

    /**
     * Define the provider-order test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.schema.global_tables' => ['provider_order_permission_users'],
        ]);
    }

    /**
     * Prepare the stock conditional Permission schema and subject table.
     */
    protected function setUpInCoroutine(): void
    {
        (require dirname(__DIR__, 2) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php')->up();

        Schema::create('provider_order_permission_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    #[DataProvider('providerOrderProvider')]
    public function testProviderOrderSupportsEarlyKernelCustomRegistrarGateAndThirdPartyAdapter(bool $permissionFirst): void
    {
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame('tenant_id', PermissionRegistrar::partitionColumn());
        $this->assertTrue(PermissionRegistrar::usesTenantIntegration());

        // Early consumers in register() and boot() both receive the custom registrar with partitioning active.
        $this->assertInstanceOf(CustomProviderOrderPermissionRegistrar::class, $this->app->make(PermissionRegistrar::class));
        $this->assertSame(
            $this->app->make(PermissionRegistrar::class),
            $this->app->make('late.register.permission.consumer.registrar'),
        );
        $this->assertSame(
            $this->app->make(PermissionRegistrar::class),
            $this->app->make('early.permission.consumer.registrar'),
        );
        $this->assertSame(ProviderOrderPermissionTeam::class, $this->app->make(PermissionRegistrar::class)->getTeamClass());
        $this->assertTrue(
            $this->app->make(TenantTablePolicyRegistrar::class)->declaresGlobal('third_party_global_catalog'),
        );

        $first = Tenant::factory()->withDomain('alpha.example.test')->create(['slug' => 'alpha']);
        $second = Tenant::factory()->withDomain('beta.example.test')->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);
        $user = ProviderOrderPermissionUser::query()->create(['name' => 'Alice']);
        $thirdPartyService = $this->app->make(ThirdPartyDocumentService::class);
        $this->assertInstanceOf(TenantThirdPartyDocumentService::class, $thirdPartyService);

        $tenancy->forTenant($first, function () use ($user, $thirdPartyService, $first): void {
            $role = Role::create(['name' => 'editor']);
            $permission = Permission::create(['name' => 'docs.edit']);
            $role->givePermissionTo($permission);
            $user->assignRole($role);

            $this->assertTrue(Str::isUuid((string) $role->getKey()));
            $this->assertTrue($user->hasRole('editor'));
            $this->assertTrue(Gate::forUser($user)->allows('docs.edit'));
            $this->assertSame("tenant:{$first->id}", $thirdPartyService->currentScope());
        });

        $tenancy->forTenant($second, function () use ($user, $thirdPartyService, $second): void {
            $this->assertFalse($user->hasRole('editor'));
            $this->assertFalse(Gate::forUser($user)->allows('docs.edit'));
            $this->assertSame("tenant:{$second->id}", $thirdPartyService->currentScope());
        });

        // The HTTP kernel resolved early during boot still receives Tenancy's middleware groups and enforces Gate checks.
        $this->withoutExceptionHandling();
        Route::middleware(['web', 'tenant.app'])->get('/early-kernel-check', static fn (): string => Gate::forUser($user)->allows('docs.edit') ? 'allowed' : 'denied');
        /** @var HttpKernelContract $earlyKernel */
        $earlyKernel = $this->app->make('early.permission.consumer.kernel');

        $this->assertSame('allowed', $earlyKernel->handle(Request::create('https://alpha.example.test/early-kernel-check'))->getContent());
        $this->assertSame('denied', $earlyKernel->handle(Request::create('https://beta.example.test/early-kernel-check'))->getContent());

        Artisan::call('about');
        $output = str_replace("\r\n", "\n", Artisan::output());
        $this->assertStringContainsString('Row Partitioning', $output);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providerOrderProvider(): iterable
    {
        yield 'permission before tenancy' => [true];
        yield 'tenancy before permission' => [false];
    }

    public function testCachedConfigAndIndependentApplicationInstancesRespectProviderPresence(): void
    {
        $tempDir = ParallelTesting::tempDir('PermissionProviderOrderCachedConfig-' . Str::uuid7());
        $this->app->make('files')->ensureDirectoryExists($tempDir);
        $cachedConfigPath = $tempDir . '/config.php';
        $cachedConfig = $this->app->make('config')->all();
        $cachedConfig['app']['providers'] = array_values(array_filter(
            $cachedConfig['app']['providers'],
            static fn (string $provider): bool => ! in_array($provider, [
                EarlyPermissionConsumerProvider::class,
                LateRegisterPermissionConsumerProvider::class,
                DomainParserServiceProvider::class,
                PermissionServiceProvider::class,
                TenancyServiceProvider::class,
            ], true),
        ));
        $cachedConfig['permission'] = require dirname(__DIR__, 2) . '/src/permission/config/permission.php';
        $cachedConfig['tenancy'] = require dirname(__DIR__, 2) . '/src/tenancy/config/tenancy.php';
        $cachedConfig['app']['force_https'] = true;
        $cachedConfig['cache']['default'] = 'array';
        file_put_contents($cachedConfigPath, '<?php return ' . var_export($cachedConfig, true) . ';');

        $hadCachedConfigEnv = array_key_exists('APP_CONFIG_CACHE', $_SERVER);
        $previousCachedConfigEnv = $_SERVER['APP_CONFIG_CACHE'] ?? null;

        $bootIndependent = function (array $providers, bool $useCachedConfig) use ($cachedConfigPath): Application {
            PermissionRegistrar::flushState();
            $this->overridePackageProviders = $providers;

            if ($useCachedConfig) {
                $_SERVER['APP_CONFIG_CACHE'] = $cachedConfigPath;
            } else {
                unset($_SERVER['APP_CONFIG_CACHE']);
            }

            return $this->createApplication();
        };

        $previousConnectionResolver = Model::getConnectionResolver();
        $previousEventDispatcher = Model::getEventDispatcher();
        $independentApps = [];
        $failure = null;

        try {
            // Cached config with Permission registered before Tenancy enables partitioning and tenant UUIDs.
            $firstApp = $bootIndependent(
                [DomainParserServiceProvider::class, PermissionServiceProvider::class, TenancyServiceProvider::class],
                useCachedConfig: true,
            );
            $independentApps[] = $firstApp;
            $this->assertTrue($firstApp->configurationIsCached());
            $this->assertNotNull($firstApp->getProvider(PermissionServiceProvider::class));
            $this->assertNotNull($firstApp->getProvider(TenancyServiceProvider::class));
            $this->assertTrue(PermissionRegistrar::partitioningEnabled());
            $this->assertTrue(PermissionRegistrar::usesTenantIntegration());
            $this->assertFalse((new Role)->getIncrementing());

            // Independent app with Tenancy alone (Permission installed but undiscovered) leaves Permission untouched.
            $secondApp = $bootIndependent(
                [DomainParserServiceProvider::class, TenancyServiceProvider::class],
                useCachedConfig: true,
            );
            $independentApps[] = $secondApp;
            $this->assertTrue($secondApp->configurationIsCached());
            $this->assertNotNull($secondApp->getProvider(TenancyServiceProvider::class));
            $this->assertNull($secondApp->getProvider(PermissionServiceProvider::class));
            $this->assertFalse(PermissionRegistrar::partitioningEnabled());
            $this->assertFalse(PermissionRegistrar::usesTenantIntegration());
            $this->assertTrue((new Role)->getIncrementing());

            // Independent app with Permission alone (Tenancy absent) keeps stock integer behavior.
            $thirdApp = $bootIndependent(
                [PermissionServiceProvider::class],
                useCachedConfig: true,
            );
            $independentApps[] = $thirdApp;
            $this->assertTrue($thirdApp->configurationIsCached());
            $this->assertNotNull($thirdApp->getProvider(PermissionServiceProvider::class));
            $this->assertNull($thirdApp->getProvider(TenancyServiceProvider::class));
            $this->assertFalse(PermissionRegistrar::partitioningEnabled());
            $this->assertFalse(PermissionRegistrar::usesTenantIntegration());
            $this->assertTrue((new Role)->getIncrementing());
        } catch (Throwable $throwable) {
            $failure = $throwable;
        } finally {
            $this->overridePackageProviders = null;
            if ($hadCachedConfigEnv) {
                $_SERVER['APP_CONFIG_CACHE'] = $previousCachedConfigEnv;
            } else {
                unset($_SERVER['APP_CONFIG_CACHE']);
            }
            foreach ($independentApps as $independent) {
                $cleanupFailure = static::terminateAndFlushApplication($independent);

                if ($cleanupFailure !== null) {
                    $failure = Coroutine::preferCancellation($failure, $cleanupFailure);
                }
            }
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
            Model::setConnectionResolver($previousConnectionResolver);
            Model::setEventDispatcher($previousEventDispatcher);
            $this->app->make('files')->deleteDirectory($tempDir);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}

class CustomProviderOrderPermissionRegistrar extends PermissionRegistrar
{
}

class LateRegisterPermissionConsumerProvider extends ServiceProvider
{
    public function register(): void
    {
        // Resolves PermissionRegistrar during register() (before registered() callbacks run)
        // to configure a custom team model class without blocking tenancy partition registration.
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setTeamClass(ProviderOrderPermissionTeam::class);
        $this->app->instance('late.register.permission.consumer.registrar', $registrar);
    }
}

class ProviderOrderPermissionTeam extends Model
{
}

class EarlyPermissionConsumerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            PermissionRegistrar::class,
            static fn ($app): CustomProviderOrderPermissionRegistrar => $app->build(CustomProviderOrderPermissionRegistrar::class),
        );

        // Third-party adapter following the documented lazy binding + boot() policy convention.
        $this->app->singletonIf(
            ThirdPartyDocumentService::class,
            static fn ($app): ThirdPartyDocumentService => $app->build(
                $app->bound(TenancyManager::class)
                    ? TenantThirdPartyDocumentService::class
                    : ThirdPartyDocumentService::class,
            ),
        );
    }

    public function boot(): void
    {
        $this->app->instance(
            'early.permission.consumer.kernel',
            $this->app->make(HttpKernelContract::class),
        );
        $this->app->instance(
            'early.permission.consumer.registrar',
            $this->app->make(PermissionRegistrar::class),
        );

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal(
                self::class,
                'third_party_global_catalog',
            );
        }
    }
}

class ThirdPartyDocumentService
{
    public function currentScope(): string
    {
        return 'central';
    }
}

class TenantThirdPartyDocumentService extends ThirdPartyDocumentService
{
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    public function currentScope(): string
    {
        $tenantKey = $this->tenancy->tenantKey();

        return $tenantKey !== null ? "tenant:{$tenantKey}" : 'central';
    }
}

class ProviderOrderPermissionUser extends Model implements AuthorizableContract
{
    use Authorizable;
    use HasRoles;

    public bool $timestamps = false;

    protected ?string $table = 'provider_order_permission_users';

    protected array $guarded = [];

    protected string $guard_name = 'web';
}
