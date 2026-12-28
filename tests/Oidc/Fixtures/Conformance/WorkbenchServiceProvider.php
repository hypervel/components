<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Fixtures\Conformance;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Request;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\Http\HttpsDestinationPolicy;
use Hypervel\Passport\Passport;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\ServiceProvider;
use ReflectionClass;

use function dirname;
use function file_get_contents;
use function getenv;
use function sys_get_temp_dir;

class WorkbenchServiceProvider extends ServiceProvider
{
    /**
     * Configure an isolated test issuer with persistent local state.
     */
    public function register(): void
    {
        $directory = getenv('OIDC_WORKBENCH_STATE') ?: sys_get_temp_dir() . '/hypervel-oidc-conformance';
        $issuer = getenv('OIDC_WORKBENCH_ISSUER') ?: 'https://host.docker.internal:9443';
        $this->app->make(Repository::class)->set([
            'app.key' => file_get_contents($directory . '/app.key'),
            'app.debug' => false,
            'app.url' => $issuer,
            'app.force_https' => true,
            'auth.providers.users.model' => User::class,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $directory . '/database.sqlite',
            'session.driver' => 'file',
            'session.files' => $directory . '/sessions',
            'session.secure' => true,
            'session.block_store' => 'file',
            'cache.default' => 'file',
            'cache.stores.file.path' => $directory . '/cache',
            'queue.default' => 'sync',
            'passport.issuer' => $issuer,
            'passport.replay.store' => 'database',
            'passport.private_key' => 'file://' . $directory . '/signing.key',
            'passport.public_key' => 'file://' . $directory . '/signing.pub',
            'passport.registration.scopes' => ['openid', 'profile', 'email', 'address', 'phone', 'offline_access'],
            'oidc.pairwise_secret' => file_get_contents($directory . '/pairwise.key'),
            'server.servers.0.host' => getenv('OIDC_WORKBENCH_HOST') ?: '127.0.0.1',
            'server.servers.0.port' => (int) (getenv('OIDC_WORKBENCH_PORT') ?: 9443),
            'server.servers.0.sock_type' => SWOOLE_SOCK_TCP | SWOOLE_SSL,
            'server.settings.ssl_cert_file' => $directory . '/tls.crt',
            'server.settings.ssl_key_file' => $directory . '/tls.key',
            'server.settings.worker_num' => 1,
        ]);
        Passport::enableDynamicClientRegistration();
        Passport::authorizationView('conformance::consent');
        Passport::accountSelectionView('conformance::account');
        Oidc::logoutView('conformance::logout');

        // The local suite uses loopback HTTPS; production keeps the public-destination policy.
        $this->app->singleton(HttpsDestinationPolicy::class, static fn () => new HttpsDestinationPolicy(['127.0.0.1', '::1']));
        $this->app->afterResolving(Factory::class, static function (Factory $http) use ($directory): void {
            $http->globalOptions(['verify' => $directory . '/suite-ca.crt']);
        });
    }

    /**
     * Load the normal protocol schema and small browser interaction views.
     */
    public function boot(): void
    {
        // The suite registers and exercises many clients in a single burst from one address.
        $this->app->make(RateLimiter::class)->for('passport', static fn (Request $request): Limit => Limit::perMinute(6000)->by($request->ip()));
        $this->loadMigrationsFrom([
            dirname((new ReflectionClass(Passport::class))->getFileName(), 2) . '/database/migrations',
            dirname((new ReflectionClass(Oidc::class))->getFileName(), 2) . '/database/migrations',
        ]);
        $this->loadViewsFrom(__DIR__ . '/views', 'conformance');
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
        $this->commands([SeedCommand::class]);
    }
}
