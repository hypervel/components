<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Tenancy;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Saloon\Cache\Contracts\Cacheable;
use Hypervel\Saloon\Cache\Traits\HasCaching;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connectors\NullConnector;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Integrations\Tenancy\Models\OAuthAccount;
use Hypervel\Saloon\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Saloon\Traits\HasOAuthAccounts;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[WithConfig('database.default', 'testing')]
class SaloonConfigurationTest extends TestCase
{
    /**
     * Register Saloon in either order relative to tenancy alongside an intermediate provider that resolves Saloon early.
     */
    protected function getPackageProviders(Application $app): array
    {
        $saloonFirst = (bool) ($this->providedData()[0] ?? false);

        return $saloonFirst
            ? [SaloonServiceProvider::class, EarlySaloonConsumerProvider::class, ...parent::getPackageProviders($app)]
            : [...parent::getPackageProviders($app), SaloonServiceProvider::class, EarlySaloonConsumerProvider::class];
    }

    /**
     * Configure in-memory cache for early Saloon manager tests.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
            'saloon.cache.store' => 'array',
        ]);
    }

    /**
     * Select an application model after tenancy has registered its default.
     */
    protected function customizeAccountModel(Application $app): void
    {
        $app->booting(static fn () => OAuthAccounts::useAccountModel(CustomSaloonAccount::class));
    }

    #[DataProvider('providerOrderProvider')]
    public function testDefaultModelEarlyResolutionCacheIsolationAndOptionalPolicyRequireNoAccountTable(bool $saloonFirst): void
    {
        $this->assertSame(OAuthAccount::class, OAuthAccounts::accountModel());
        $this->assertSame(OAuthAccount::class, $this->app->make('early.saloon.consumer.related_model'));

        $policy = $this->app->make(TenantTablePolicyRegistrar::class)->policies()['oauth_accounts'];
        $this->assertTrue($policy->optional);
        $this->assertTrue($policy->exportExcluded);
        $this->assertFalse($policy->rlsExempt);
        $this->assertSame(PurgeStrategy::ViaModel, $policy->purge);
        $this->assertSame(OAuthAccount::class, $policy->purgeModel);

        $this->assertSame([], $this->app->make(ProviderRegistrations::class)->pathsToPublish(group: 'tenancy-saloon-migrations'));

        // Even when an intermediate provider resolves Saloon and installs an app cache scope before
        // TenancyServiceProvider registers, identical custom keys stay isolated across tenants while preserving the app scope.
        $tenancy = $this->app->make(TenancyManager::class);
        $first = (new Tenant)->forceFill(['id' => (string) Str::uuid7(), 'status' => TenantStatus::Active]);
        $second = (new Tenant)->forceFill(['id' => (string) Str::uuid7(), 'status' => TenantStatus::Active]);
        $connector = new NullConnector;
        $calls = 0;
        $mockClient = new MockClient([
            '*' => static function () use (&$calls): MockResponse {
                ++$calls;

                return MockResponse::make(['call' => $calls]);
            },
        ]);

        $this->app->instance('early.saloon.app_scope', 'v1');

        $firstV1 = $tenancy->forTenant($first, static fn () => $connector->send(new EarlyConsumerCustomKeyRequest, $mockClient));
        $firstV1Hit = $tenancy->forTenant($first, static fn () => $connector->send(new EarlyConsumerCustomKeyRequest, $mockClient));
        $secondV1 = $tenancy->forTenant($second, static fn () => $connector->send(new EarlyConsumerCustomKeyRequest, $mockClient));

        $this->assertFalse($firstV1->isCached());
        $this->assertTrue($firstV1Hit->isCached());
        $this->assertSame($firstV1->json('call'), $firstV1Hit->json('call'));
        $this->assertFalse($secondV1->isCached());
        $this->assertNotSame($firstV1->json('call'), $secondV1->json('call'));

        $this->app->instance('early.saloon.app_scope', 'v2');
        $firstV2 = $tenancy->forTenant($first, static fn () => $connector->send(new EarlyConsumerCustomKeyRequest, $mockClient));

        $this->assertFalse($firstV2->isCached());
        $this->assertNotSame($firstV1->json('call'), $firstV2->json('call'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providerOrderProvider(): iterable
    {
        yield 'saloon after tenancy' => [false];
        yield 'saloon before tenancy' => [true];
    }

    #[DefineEnvironment('customizeAccountModel')]
    public function testLaterApplicationModelSelectionRemainsOpen(): void
    {
        $this->assertSame(CustomSaloonAccount::class, OAuthAccounts::accountModel());
        $policy = $this->app->make(TenantTablePolicyRegistrar::class)->policies()['custom_oauth_accounts'];
        $this->assertSame(CustomSaloonAccount::class, $policy->purgeModel);
    }

    public function testUnscopedApplicationModelIsRejected(): void
    {
        OAuthAccounts::useAccountModel(BaseOAuthAccount::class);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must use');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testConflictingPartitionRegistrationNamesTheCorrection(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Remove competing OAuthAccounts::resolvePartitionUsing()');
        $this->app->make(TenancyIntegration::class)->register();
    }
}

class EarlySaloonConsumerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('early.saloon.app_scope', 'v1');

        // Resolve Saloon during register() (before TenancyServiceProvider registers when Saloon loads first)
        // and install an application cache scope callback.
        $this->app->make('saloon')->resolveCacheScopeUsing(
            fn (): string => $this->app->make('early.saloon.app_scope'),
        );
    }

    public function boot(): void
    {
        $owner = new EarlySaloonOwner;
        $this->app->instance(
            'early.saloon.consumer.related_model',
            $owner->oauthAccounts()->getRelated()::class,
        );
    }
}

class EarlyConsumerCustomKeyRequest extends Request implements Cacheable
{
    use HasCaching;

    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return 'https://provider.test/early-consumer';
    }

    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return 300;
    }

    protected function cacheKey(PendingRequest $pendingRequest): ?string
    {
        return 'identical-custom-key';
    }
}

class EarlySaloonOwner extends Model
{
    use HasOAuthAccounts;
}

class CustomSaloonAccount extends OAuthAccount
{
    protected ?string $table = 'custom_oauth_accounts';
}
