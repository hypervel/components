<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan;

use Hypervel\Support\Json;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use PHPUnit\Framework\Attributes\Large;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;

/**
 * Verifies that PHPStan analyzes installed modules even when they are disabled in the booted
 * application, resolving their resources and checking boundaries without loading their runtime
 * providers, routes, or commands.
 */
#[Large]
class DisabledModuleAnalysisTest extends ResultCacheTestCase
{
    protected string $fixture = 'DisabledModule';

    public function testDisabledModuleResourcesAndBoundariesAreAnalyzedWithoutBootingRuntimeCode(): void
    {
        $applicationPath = $this->copyApplication();
        $this->writeInstalledModules($applicationPath);

        $environment = ['MODULES_DISABLED' => 'reports'];

        // Verify the booted application kept the disabled module's providers, routes, and commands unloaded
        // while registering its migrations, views, and translations for static analysis.
        $repositoryPath = dirname(__DIR__, 2);
        $bootProbe = new Process(
            [
                PHP_BINARY,
                '-r',
                <<<'PHP'
                require $argv[1] . '/vendor/autoload.php';
                require $argv[2] . '/bootstrap/autoload.php';
                require $argv[1] . '/src/phpstan/bootstrap.php';

                $app = Hypervel\Container\Container::getInstance();
                $loadedProviders = $app->getLoadedProviders();
                $router = $app->make('router');
                $artisan = $app->make(Hypervel\Contracts\Console\Kernel::class)->getArtisan();

                echo json_encode([
                    'blog_provider' => isset($loadedProviders[Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Providers\BlogServiceProvider::class]),
                    'reports_provider' => isset($loadedProviders[Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Providers\ReportsServiceProvider::class]),
                    'reports_bound' => $app->bound('reports.registered'),
                    'blog_route' => $router->has('blog.home'),
                    'reports_route' => $router->has('reports.home'),
                    'blog_command' => $artisan->has('blog:publish'),
                    'reports_command' => $artisan->has('reports:generate'),
                ], JSON_THROW_ON_ERROR);
                PHP,
                $repositoryPath,
                $applicationPath,
            ],
            $applicationPath,
            $environment,
            timeout: 60,
        );
        $bootProbe->mustRun();

        $this->assertSame([
            'blog_provider' => true,
            'reports_provider' => false,
            'reports_bound' => false,
            'blog_route' => true,
            'reports_route' => false,
            'blog_command' => true,
            'reports_command' => false,
        ], json_decode($bootProbe->getOutput(), true, flags: JSON_THROW_ON_ERROR));

        $process = $this->analyse(
            $applicationPath,
            environment: $environment,
            paths: ["{$applicationPath}/modules/caller/src"],
        );

        // assertType() failures would appear as phpstan.assertType errors; only the intentional errors remain.
        $this->assertSame([
            'CallsDisabledReport.php:11 hypervel.module.internalAccess',
            'CallsDisabledReport.php:11 hypervel.module.undeclaredDependency',
            'UsesDisabledModule.php:14 hypervel.module.internalAccess',
            'UsesDisabledModule.php:18 property.notFound',
            'UsesDisabledModule.php:22 argument.type',
            'UsesDisabledModule.php:24 hypervel.missingTranslations',
            'UsesDisabledModule.php:30 hypervel.module.tableAccess',
        ], $this->diagnostics($process, 1));
    }

    /**
     * Write vendor/composer/installed.json registering the shared fixture modules and the local caller module.
     */
    private function writeInstalledModules(string $applicationPath): void
    {
        $composerDir = $applicationPath . '/vendor/composer';
        mkdir($composerDir, 0777, true);

        $packages = [];

        foreach (['blog', 'billing', 'reports'] as $name) {
            $package = Json::decode((string) file_get_contents(ModuleFixtures::path($name, 'composer.json')));
            $package['install-path'] = Path::makeRelative(ModuleFixtures::path($name), $composerDir);
            $package['dist'] = ['type' => 'path'];
            $packages[] = $package;
        }

        $packages[] = [
            'name' => 'modules/caller',
            'type' => 'hypervel-module',
            'version' => '1.0.0',
            'install-path' => '../../modules/caller',
            'dist' => ['type' => 'path'],
            'require' => [],
            'autoload' => [
                'psr-4' => [
                    'DisabledModuleFixture\Caller\\' => 'src/',
                ],
            ],
        ];

        file_put_contents(
            $composerDir . '/installed.json',
            json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
    }
}
