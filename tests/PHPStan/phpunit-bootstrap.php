<?php

declare(strict_types=1);

use App\Account;
use App\Group;
use App\Post;
use App\Role;
use App\User;
use Composer\Autoload\ClassLoader;
use Hypervel\ClickHouse\ClickHouseServiceProvider;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\Configuration\ApplicationEntry;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Foundation\Providers\ModulesServiceProvider;
use Hypervel\NestedSet\NestedSetServiceProvider;
use Hypervel\PHPStan\ApplicationResolver;
use Hypervel\PHPStan\Support\EnvironmentSnapshot;
use Hypervel\Scout\SearchableSchema;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\PackageRuntime;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\PHPStan\Fixtures\Bootstrap\Billing\BillingServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\ConfigFixtureServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\OverlappingConfigServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\Console\WithArgumentCommand;
use Hypervel\Tests\PHPStan\Fixtures\Console\WithoutArgumentCommand;

require_once __DIR__ . '/../bootstrap.php';

/** @var ClassLoader $loader */
$loader = require __DIR__ . '/../../vendor/autoload.php';
$loader->addPsr4('App\\', __DIR__ . '/application/app/');
$loader->addPsr4('Database\Factories\\', __DIR__ . '/application/database/factories/');
$loader->addPsr4('Database\Migrations\\', __DIR__ . '/application/database/migrations/');

EnvironmentSnapshot::capture();
$entry = ApplicationEntry::discover();
$app = $entry->create(PackageRuntime::temporary());
// Application examples must live outside the project's exempt tests directory.
foreach (['app/AppInternalsUsage.php', 'app/AppUsesApp.php', 'tables/AppQueriesModuleTables.php'] as $fixture) {
    copy(__DIR__ . '/Fixtures/Rules/Modules/' . $fixture, $app->path(basename($fixture)));
}

$kernel = $app->make(Kernel::class);
$kernel->addCommandPaths([__DIR__ . '/application/app/Console/Commands']);
$kernel->addCommands([WithoutArgumentCommand::class, WithArgumentCommand::class]);
$kernel->command('lookup:closure', static function (): void {});
$app->useDatabasePath(__DIR__ . '/application/database');
$app->useLangPath(__DIR__ . '/application/lang');
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
    $app->make('config')->set([
        'view.paths' => [__DIR__ . '/application/resources/views'],
        'database.default' => 'testing',
        'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:'],
    ]);
    $app->make(PackageManifest::class)->ignorePackageDiscoveriesFrom(['hypervel/components']);
});

$app->useConfigPath(__DIR__ . '/application/config');
$app->make(RegisterProviders::class)->merge([
    BillingServiceProvider::class,
    NestedSetServiceProvider::class,
    ClickHouseServiceProvider::class,
    ConfigFixtureServiceProvider::class,
    OverlappingConfigServiceProvider::class,
], null);

ApplicationResolver::boot($app, $entry);
$migrator = $app->make('migrator');
$migrator->path(dirname(__DIR__, 2) . '/src/testbench/hypervel/migrations');
$migrator->path(dirname(__DIR__, 2) . '/src/testbench/workbench/database/migrations');

// Register the shared fixture modules and their resources (views, Blade components,
// translations, and migrations) on the booted analyzer application.
$fixtureModules = ModuleFixtures::registry();
$app->instance(ModuleRegistry::class, $fixtureModules);

if (($modulesProvider = $app->getProvider(ModulesServiceProvider::class)) instanceof ModulesServiceProvider) {
    foreach ($fixtureModules->all() as $module) {
        $modulesProvider->registerResources($module);
    }
}

// Dynamic relations, registered at boot as a provider would.
User::resolveRelationUsing('dynamicAccounts', static fn (User $user): HasMany => $user->hasMany(Account::class));
User::resolveRelationUsing('untypedAccounts', static fn (User $user) => $user->hasMany(Account::class));

// Morph aliases, registered at boot as a provider would. Group's class name is also Role's alias, which
// loadMorph() reads by class first and MorphTo by alias first.
Relation::morphMap(['post' => Post::class, Group::class => Role::class]);

SearchableSchema::register();
