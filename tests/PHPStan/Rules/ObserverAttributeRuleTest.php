<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules;

use Composer\Autoload\ClassLoader;
use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\PHPStan\Rules\ObserverAttributeRule;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Symfony\Component\Filesystem\Path;

use function dirname;
use function file_put_contents;
use function mkdir;

/** @extends RuleTestCase<ObserverAttributeRule> */
class ObserverAttributeRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ObserverAttributeRule::class);
    }

    public function testRule(): void
    {
        $error = static fn (string $model, int $line): array => [
            'Hypervel\Tests\PHPStan\Rules\ObserverAttributes\\' . $model . ' registers its observers with observe() in a service provider.',
            $line,
            'By convention, list them in #[ObservedBy] on the model. Subclasses inherit attribute observers, so keep observe() with an ignore when they are meant for this class only.',
        ];

        // The loader's installed packages are dependencies, whose models the application cannot change.
        $dependencies = new ClassLoader(__DIR__ . '/data/observer-vendor');
        $dependencies->register();

        try {
            $this->analyse([
                __DIR__ . '/data/observer-attributes.php',
                __DIR__ . '/data/observer-vendor/acme/AuditEntry.php',
                __DIR__ . '/data/observer-packages/ledger/LedgerEntry.php',
            ], [
                $error('Invoice', 41),
                $error('Payment', 46),
                $error('Payment', 47),
            ]);
        } finally {
            $dependencies->unregister();
        }
    }

    public function testModuleModelObserverOwnership(): void
    {
        $tempDir = ParallelTesting::tempDir('PHPStanObserverModules');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($tempDir);
        mkdir($tempDir . '/modules/local-a/src', 0777, true);
        mkdir($tempDir . '/modules/local-b/src', 0777, true);
        mkdir($tempDir . '/modules/vendor-mod/src', 0777, true);
        mkdir($tempDir . '/app', 0777, true);

        file_put_contents($tempDir . '/modules/local-a/src/LocalAModel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleLocalA;

            use Hypervel\Database\Eloquent\Model;

            class LocalAModel extends Model
            {
            }
            PHP);

        file_put_contents($tempDir . '/modules/local-a/src/LocalAObserver.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleLocalA;

            class LocalAObserver
            {
            }
            PHP);

        file_put_contents($tempDir . '/modules/local-b/src/LocalBModel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleLocalB;

            use Hypervel\Database\Eloquent\Model;

            class LocalBModel extends Model
            {
            }
            PHP);

        file_put_contents($tempDir . '/modules/vendor-mod/src/VendorModel.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleVendor;

            use Hypervel\Database\Eloquent\Model;

            class VendorModel extends Model
            {
            }
            PHP);

        $localAProvider = $tempDir . '/modules/local-a/src/LocalAServiceProvider.php';
        file_put_contents($localAProvider, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleLocalA;

            use Hypervel\Support\ServiceProvider;
            use ObserverModuleLocalB\LocalBModel;
            use ObserverModuleVendor\VendorModel;

            class LocalAServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    LocalAModel::observe(LocalAObserver::class);
                    LocalBModel::observe(LocalAObserver::class);
                    VendorModel::observe(LocalAObserver::class);
                }
            }
            PHP);

        $vendorProvider = $tempDir . '/modules/vendor-mod/src/VendorServiceProvider.php';
        file_put_contents($vendorProvider, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleVendor;

            use Hypervel\Support\ServiceProvider;
            use ObserverModuleLocalA\LocalAObserver;

            class VendorServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    VendorModel::observe(LocalAObserver::class);
                }
            }
            PHP);

        $appProvider = $tempDir . '/app/AppObserverServiceProvider.php';
        file_put_contents($appProvider, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ObserverModuleApp;

            use Hypervel\Support\ServiceProvider;
            use ObserverModuleLocalA\LocalAModel;
            use ObserverModuleLocalA\LocalAObserver;

            class AppObserverServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    LocalAModel::observe(LocalAObserver::class);
                }
            }
            PHP);

        $vendorPath = dirname(__DIR__, 3) . '/vendor';
        $composerDir = $vendorPath . '/composer';

        $registry = new ModuleRegistry([
            'modules/local-a' => [
                'providers' => [],
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => 'modules/local-a',
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'install-path' => Path::makeRelative($tempDir . '/modules/local-a', $composerDir),
                    'dist' => ['type' => 'path'],
                    'require' => [],
                    'autoload' => ['psr-4' => ['ObserverModuleLocalA\\' => 'src/']],
                ]),
            ],
            'modules/local-b' => [
                'providers' => [],
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => 'modules/local-b',
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'install-path' => Path::makeRelative($tempDir . '/modules/local-b', $composerDir),
                    'dist' => ['type' => 'path'],
                    'require' => [],
                    'autoload' => ['psr-4' => ['ObserverModuleLocalB\\' => 'src/']],
                ]),
            ],
            'acme/vendor-mod' => [
                'providers' => [],
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => 'acme/vendor-mod',
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'install-path' => Path::makeRelative($tempDir . '/modules/vendor-mod', $composerDir),
                    'dist' => ['type' => 'zip'],
                    'require' => [],
                    'autoload' => ['psr-4' => ['ObserverModuleVendor\\' => 'src/']],
                ]),
            ],
        ], $vendorPath);

        $loader = new ClassLoader;
        $loader->addPsr4('ObserverModuleLocalA\\', $tempDir . '/modules/local-a/src');
        $loader->addPsr4('ObserverModuleLocalB\\', $tempDir . '/modules/local-b/src');
        $loader->addPsr4('ObserverModuleVendor\\', $tempDir . '/modules/vendor-mod/src');
        $loader->register();

        $container = Container::getInstance();
        $previousRegistry = $container->make(ModuleRegistry::class);

        try {
            $container->instance(ModuleRegistry::class, $registry);

            $this->analyse([$localAProvider, $vendorProvider, $appProvider], [
                [
                    'ObserverModuleLocalA\LocalAModel registers its observers with observe() in a service provider.',
                    15,
                    'By convention, list them in #[ObservedBy] on the model. Subclasses inherit attribute observers, so keep observe() with an ignore when they are meant for this class only.',
                ],
            ]);
        } finally {
            $container->instance(ModuleRegistry::class, $previousRegistry);
            $loader->unregister();
            $filesystem->deleteDirectory($tempDir);
        }
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/phpstan-rules.neon'];
    }
}
