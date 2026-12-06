<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Saloon\Models\OAuthAccount;
use Hypervel\Tenancy\Integrations\Saloon\SaloonIntegration;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;

use function dirname;

#[WithConfig('database.default', 'testing')]
class SaloonConfigurationTest extends TestCase
{
    /**
     * Register Saloon after tenancy to exercise optional provider ordering.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), SaloonServiceProvider::class];
    }

    /**
     * Select an application model after tenancy has registered its default.
     */
    protected function customizeAccountModel(Application $app): void
    {
        $app->booting(static fn () => OAuthAccounts::useAccountModel(CustomSaloonAccount::class));
    }

    public function testDefaultModelAndOptionalPolicyRequireNoAccountTable(): void
    {
        $this->assertSame(OAuthAccount::class, OAuthAccounts::accountModel());
        $policy = $this->app->make(TenantTablePolicyRegistrar::class)->policies()['oauth_accounts'];
        $this->assertTrue($policy->optional);
        $this->assertTrue($policy->exportExcluded);
        $this->assertFalse($policy->rlsExempt);
        $this->assertSame(PurgeStrategy::ViaModel, $policy->purge);
        $this->assertSame(OAuthAccount::class, $policy->purgeModel);

        $this->assertSame([
            dirname(__DIR__, 2) . '/src/tenancy/database/saloon/2026_10_25_000000_create_oauth_accounts_table.php' => database_path('migrations/2026_10_25_000000_create_oauth_accounts_table.php'),
        ], ServiceProvider::pathsToPublish(group: 'tenancy-saloon-migrations'));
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
        $this->app->make(SaloonIntegration::class)->initialize();
    }

    public function testConflictingPartitionRegistrationNamesTheCorrection(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Remove competing OAuthAccounts::resolvePartitionUsing()');
        $this->app->make(SaloonIntegration::class)->register();
    }
}

class CustomSaloonAccount extends OAuthAccount
{
    protected ?string $table = 'custom_oauth_accounts';
}
