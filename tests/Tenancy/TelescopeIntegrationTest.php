<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Integrations\Telescope\TelescopeIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

use function Hypervel\Coroutine\parallel;

class TelescopeIntegrationTest extends TestCase
{
    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            TelescopeServiceProvider::class,
        ];
    }

    /**
     * Define the Telescope integration environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'telescope.enabled' => false,
            'tenancy.integrations.telescope' => true,
        ]);
    }

    /**
     * Assert one tag callback reads ambient tenancy when each entry is recorded.
     */
    public function testTagsEntriesFromTheCurrentAndInheritedTenantFrames(): void
    {
        $this->assertCount(1, Telescope::$tagUsing);

        $callback = Telescope::$tagUsing[0];
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertSame(
            [],
            $callback(
                IncomingEntry::make([])->type(EntryType::REQUEST),
            ),
        );

        $tenant = (new Tenant)->forceFill([
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'status' => TenantStatus::Active,
        ]);
        $tenancy->setTenant($tenant);

        $this->assertSame(
            ['tenant:' . $tenant->id],
            $callback(IncomingEntry::make([])->type(EntryType::JOB)),
        );

        [$childTags] = parallel([
            static fn (): array => $callback(
                IncomingEntry::make([])->type(EntryType::REQUEST),
            ),
        ]);

        $this->assertSame(['tenant:' . $tenant->id], $childTags);
    }

    /**
     * Assert the convenience kill switch avoids registering a tag callback.
     */
    public function testDoesNotRegisterTagsWhenTheIntegrationIsDisabled(): void
    {
        Telescope::flushState();
        config()->set('tenancy.integrations.telescope', false);

        $this->app->make(TelescopeIntegration::class)->initialize();

        $this->assertSame([], Telescope::$tagUsing);
    }
}
