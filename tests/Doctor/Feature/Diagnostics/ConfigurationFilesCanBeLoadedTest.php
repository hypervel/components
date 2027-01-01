<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\ConfigurationFilesCanBeLoaded;
use Hypervel\Doctor\Results\Link;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Facades\File;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Doctor\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Filesystem\Path;

use function file_put_contents;
use function str_replace;
use function ucwords;

class ConfigurationFilesCanBeLoadedTest extends TestCase
{
    private string $directory;

    /**
     * Create an isolated, relocated configuration directory.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = ParallelTesting::tempDir('DoctorConfigurationFiles');
        File::deleteDirectory($this->directory);
        File::makeDirectory($this->directory . '/nested', 0775, true);
        $this->app->useConfigPath($this->directory);
    }

    /**
     * Remove the configuration fixture.
     */
    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('configurationFiles')]
    public function testReportsConfigurationFilesThatCannotLoad(string $file): void
    {
        file_put_contents($this->directory . '/' . $file, "<?php\n\n\$file = 'application-data.json';\nthrow new RuntimeException('broken config');\n");

        $result = $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame($file . ': broken config', $result->details);
        $this->assertEquals([Link::docs('configuration')], $result->links);
    }

    /**
     * Provide flat and nested configuration files.
     */
    public static function configurationFiles(): array
    {
        return [['broken.php'], ['nested/broken.php']];
    }

    public function testSkipsAnEmptyConfigurationDirectoryAndLoadsNestedFiles(): void
    {
        $this->assertSame('skip', $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check()->status->value);

        file_put_contents($this->directory . '/nested/valid.php', '<?php return ["key" => "value"];');

        $this->assertSame('pass', $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check()->status->value);
    }

    public function testConfigurationEvaluationDoesNotSwallowCancellation(): void
    {
        File::put($this->directory . '/nested/canceled.php', '<?php throw new \Swoole\Coroutine\CanceledException("Configuration load canceled.");');

        $this->expectException(CanceledException::class);
        $this->expectExceptionMessage('Configuration load canceled.');

        $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check();
    }

    public function testLoadsEnabledLocalModuleTopLevelConfigFilesAndSkipsDisabledAndVendorModules(): void
    {
        $files = new Filesystem;
        $modulesRoot = $this->app->basePath('modules');
        $vendorTemp = ParallelTesting::tempDir('DoctorModuleConfigVendor');
        $files->deleteDirectory($modulesRoot);
        $files->deleteDirectory($vendorTemp);
        $files->ensureDirectoryExists("{$vendorTemp}/vendor/composer");

        try {
            // 1. Enabled local module with a broken top-level config file and missing app config dir.
            $files->ensureDirectoryExists("{$modulesRoot}/shop/config/nested");
            $files->put("{$modulesRoot}/shop/config/shop.php", "<?php throw new RuntimeException('broken shop config');\n");
            $files->put("{$modulesRoot}/shop/config/nested/ignored.php", "<?php throw new RuntimeException('nested should not load');\n");

            // 2. Disabled local module with a broken config file (must not be loaded).
            $files->ensureDirectoryExists("{$modulesRoot}/disabled-mod/config");
            $files->put("{$modulesRoot}/disabled-mod/config/disabled.php", "<?php throw new RuntimeException('disabled should not load');\n");

            // 3. Vendor-installed module with a broken config file (must not be loaded).
            $files->ensureDirectoryExists("{$modulesRoot}/vendor-mod/config");
            $files->put("{$modulesRoot}/vendor-mod/config/vendor.php", "<?php throw new RuntimeException('vendor should not load');\n");

            $buildRecord = fn (string $name, string $distType): array => [
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => "modules/{$name}",
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'autoload' => ['psr-4' => ['Modules\\' . str_replace('-', '', ucwords($name, '-')) . '\\' => 'src/']],
                    'install-path' => Path::makeRelative("{$modulesRoot}/{$name}", "{$vendorTemp}/vendor/composer"),
                    'dist' => ['type' => $distType],
                ]),
            ];

            $manifest = [
                'modules/shop' => $buildRecord('shop', 'path'),
                'modules/disabled-mod' => $buildRecord('disabled-mod', 'path'),
                'modules/vendor-mod' => $buildRecord('vendor-mod', 'zip'),
            ];

            $this->app->instance(
                ModuleRegistry::class,
                new ModuleRegistry($manifest, "{$vendorTemp}/vendor", ['disabled-mod']),
            );

            // Remove the application config directory completely to verify module configs are still checked.
            $files->deleteDirectory($this->directory);

            $result = $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check();
            $this->assertSame('fail', $result->status->value);
            $this->assertSame('modules/shop/config/shop.php: broken shop config', $result->details);

            // Fix shop's top-level config; disabled, vendor, and nested files must remain ignored and check passes.
            $files->put("{$modulesRoot}/shop/config/shop.php", "<?php return ['ok' => true];\n");

            $passResult = $this->app->makeTransient(ConfigurationFilesCanBeLoaded::class)->check();
            $this->assertSame('pass', $passResult->status->value);
        } finally {
            $files->deleteDirectory($modulesRoot);
            $files->deleteDirectory($vendorTemp);
        }
    }
}
