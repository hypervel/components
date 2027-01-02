<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon;

use __PHP_Incomplete_Class;
use GuzzleHttp\TransportSharing;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Client\Factory;
use Hypervel\Saloon\Facades\Saloon;
use Hypervel\Saloon\OAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonManager;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Support\ProviderRegistrations;

use function dirname;

class SaloonServiceProviderTest extends TestCase
{
    public function testProviderRegistersTheManagerAndFacadeAlias(): void
    {
        $manager = $this->app->make('saloon');

        $this->assertInstanceOf(SaloonManager::class, $manager);
        $this->assertSame($manager, $this->app->make(SaloonManager::class));
        $this->assertSame($manager, Saloon::getFacadeRoot());
    }

    public function testProviderMergesConfigurationAndRegistersTheNamedConnection(): void
    {
        $this->assertSame('saloon', config('saloon.connection.name'));
        $this->assertTrue($this->app->make(Factory::class)->hasConnection('saloon'));
        $this->assertSame([
            'connect_timeout' => 10,
            'timeout' => 30,
            'transport_sharing' => TransportSharing::HANDLER_PREFER,
        ], $this->app->make(Factory::class)->getConnectionConfig('saloon'));
        $this->assertSame(OAuthAccounts::DEFAULT_CACHE_TTL, config('saloon.oauth_accounts.cache.ttl'));
        $this->assertSame(OAuthAccounts::DEFAULT_CACHE_PREFIX, config('saloon.oauth_accounts.cache.prefix'));
    }

    public function testAccountModelIsExcludedFromCacheDeserializationByDefault(): void
    {
        $cache = $this->app->make('cache')->build(['driver' => 'array', 'serialize' => true]);
        $cache->put('account', new OAuthAccount, ttl: null);

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $cache->get('account'));
    }

    public function testOmittedFixtureSettingsUsePackageDefaults(): void
    {
        $fixturePath = base_path('tests/Fixtures/Saloon');
        $this->assertSame($fixturePath, config()->string('saloon.fixtures.path'));

        config()->set('saloon.fixtures', []);

        $manager = $this->app->make(SaloonManager::class);

        $this->assertSame($fixturePath, $manager->getFixturePath());
        $this->assertFalse($manager->throwsOnMissingFixtures());
    }

    public function testProviderPublishesConfigurationAndGeneratorStubs(): void
    {
        $packageSource = dirname(__DIR__, 2) . '/src/saloon/src/../';

        $this->assertSame([
            $packageSource . 'config/saloon.php' => config_path('saloon.php'),
        ], $this->app->make(ProviderRegistrations::class)->pathsToPublish(SaloonServiceProvider::class, 'saloon-config'));

        $source = $packageSource . 'stubs/';
        $target = base_path('stubs/');

        try {
            $this->artisan('stub:publish')->assertSuccessful();
            foreach (['authenticator', 'connector', 'oauth-connector', 'plugin', 'request', 'response'] as $type) {
                $stub = "saloon.{$type}.stub";
                $this->assertFileEquals($source . $stub, $target . $stub);
            }
        } finally {
            (new Filesystem)->deleteDirectory($target);
        }
    }
}
