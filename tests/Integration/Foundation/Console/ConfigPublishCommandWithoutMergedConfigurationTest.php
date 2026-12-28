<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\UsesFrameworkConfiguration;
use Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;
use Hypervel\Testbench\TestCase;
use Symfony\Component\Finder\Finder;

use function array_keys;
use function basename;
use function file_get_contents;
use function ksort;

#[UsesFrameworkConfiguration]
class ConfigPublishCommandWithoutMergedConfigurationTest extends TestCase
{
    use InteractsWithPublishedFiles;

    protected array $files = [
        'published-config/*.php',
    ];

    protected function setUp(): void
    {
        $files = new Filesystem;

        $this->afterApplicationCreated(function () use ($files): void {
            $files->ensureDirectoryExists($this->app->basePath('published-config'));
            $this->app->useConfigPath($this->app->basePath('published-config'));

            $this->beforeApplicationDestroyed(function () use ($files): void {
                $files->deleteDirectory($this->app->basePath('published-config'));
            });
        });

        parent::setUp();
    }

    public function testItCanPublishConfigFilesWithoutMergedFrameworkConfiguration(): void
    {
        $destination = $this->app->basePath('published-config');
        $expectedConfigs = $this->getExpectedConfigFiles();

        $this->assertSame($destination, config_path());

        foreach (array_keys($expectedConfigs) as $name) {
            $this->assertFileDoesNotExist(config_path("{$name}.php"));
        }

        $this->artisan('config:publish', ['--all' => true])->assertOk();

        foreach ($expectedConfigs as $name => $source) {
            $this->assertFilenameExists("published-config/{$name}.php");
            $this->assertSame(file_get_contents($source), file_get_contents(config_path("{$name}.php")));
        }

        $this->assertSame(ServiceProvider::defaultProviders()->toArray(), config('app.providers'));

        // Testbench registers the application route provider while booting, so cached-route tests have a consumer.
        $this->assertNotNull($this->app->getProvider(RouteServiceProvider::class));
    }

    /**
     * Get the framework configuration files keyed by name.
     *
     * @return array<string, string>
     */
    private function getExpectedConfigFiles(): array
    {
        $files = [];

        foreach (Finder::create()->files()->name('*.php')->in(LoadConfiguration::frameworkConfigPath()) as $file) {
            $files[basename($file->getPathname(), '.php')] = $file->getPathname();
        }

        ksort($files);

        return $files;
    }
}
