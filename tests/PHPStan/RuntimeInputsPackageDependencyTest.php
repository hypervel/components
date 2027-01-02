<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan;

use Hypervel\Tests\PHPStan\Fixtures\RuntimeInputs\Package\FrenchGreeterServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\RuntimeInputs\Package\PackageServiceProvider;
use PHPUnit\Framework\Attributes\Large;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function mkdir;
use function symlink;
use function unlink;
use function var_export;

#[Large]
class RuntimeInputsPackageDependencyTest extends ResultCacheTestCase
{
    /**
     * The diagnostic while the English greeter is bound.
     */
    private const string ENGLISH = 'Usage.php:11 method.notFound';

    public function testPackageInputChangesReanalyzeTheirConsumers(): void
    {
        $packagePath = $this->createPackage();
        $unset = ['PACKAGE_GREETER' => false];

        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));

        $process = $this->analysePackage($packagePath, $unset);
        $this->assertSame([self::ENGLISH], $this->diagnostics($process, 1));
        $this->assertReanalyzed(0, $process);

        $this->edit($packagePath . '/config/package.php', "'english'", "'french'");
        $this->assertSame([], $this->diagnostics($this->analysePackage($packagePath, $unset), 0));
        $this->edit($packagePath . '/config/package.php', "'french'", "'english'");
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));

        file_put_contents($packagePath . '/.env', "PACKAGE_GREETER=french\n");
        $this->assertSame([], $this->diagnostics($this->analysePackage($packagePath, $unset), 0));
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, ['PACKAGE_GREETER' => 'english']), 1));

        $this->assertSame([], $this->diagnostics($this->analysePackage($packagePath, $unset), 0));
        $this->edit($packagePath . '/tests/app.php', '->useEnvironmentPath($root)', '');
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));

        $provider = json_encode(PackageServiceProvider::class, JSON_THROW_ON_ERROR);
        $french = json_encode(FrenchGreeterServiceProvider::class, JSON_THROW_ON_ERROR);
        $this->edit($packagePath . '/composer.json', $provider, $provider . ',' . $french);
        $this->assertSame([], $this->diagnostics($this->analysePackage($packagePath, $unset), 0));

        $process = $this->analysePackage($packagePath, $unset);
        $this->assertSame([], $this->diagnostics($process, 0));
        $this->assertReanalyzed(0, $process);

        mkdir($packagePath . '/bootstrap/cache', 0777, true);
        file_put_contents($packagePath . '/bootstrap/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;
            use Hypervel\Tests\PHPStan\Fixtures\RuntimeInputs\Package\PackageServiceProvider;

            return Application::configure(dirname(__DIR__))->withProviders([PackageServiceProvider::class])->create()->useEnvironmentPath(__DIR__);
            PHP);
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));

        $this->assertStringNotContainsString("env-pattern\t*", (string) file_get_contents($packagePath . '/cache/resultCache.php'));
    }

    public function testPackageAnalysisRespectsAnExternalManifest(): void
    {
        $packagePath = $this->createPackage();
        $manifest = $this->tempDir . '/packages.php';
        $contents = '<?php return ' . var_export([
            'custom/greeter' => ['providers' => [FrenchGreeterServiceProvider::class]],
        ], true) . ';';
        file_put_contents($manifest, $contents);

        $process = $this->analysePackage($packagePath, ['APP_PACKAGES_CACHE' => $manifest, 'PACKAGE_GREETER' => false]);

        $this->assertSame([], $this->diagnostics($process, 0));
        $this->assertSame($contents, file_get_contents($manifest));
    }

    public function testVendorSourceChangesReanalyzeTheirConsumers(): void
    {
        $packagePath = $this->createPackage();
        $unset = ['PACKAGE_GREETER' => false];
        $englishVendorPath = $this->createVendor($this->tempDir . '/english', french: false);
        $frenchVendorPath = $this->createVendor($this->tempDir . '/french', french: true);

        symlink($englishVendorPath, $packagePath . '/vendor');
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));

        $process = $this->analysePackage($packagePath, $unset);
        $this->assertSame([self::ENGLISH], $this->diagnostics($process, 1));
        $this->assertReanalyzed(0, $process);

        // The package's vendor link is repointed while its old target stays.
        unlink($packagePath . '/vendor');
        symlink($frenchVendorPath, $packagePath . '/vendor');
        $this->assertSame([], $this->diagnostics($this->analysePackage($packagePath, $unset), 0));

        unlink($packagePath . '/vendor');
        symlink($englishVendorPath, $packagePath . '/vendor');
        $this->assertSame([self::ENGLISH], $this->diagnostics($this->analysePackage($packagePath, $unset), 1));
    }

    private function createPackage(): string
    {
        $packagePath = $this->tempDir . '/package';
        mkdir($packagePath . '/config', 0777, true);
        mkdir($packagePath . '/tests');
        file_put_contents($packagePath . '/config/package.php', "<?php\n\nreturn ['greeter' => env('PACKAGE_GREETER', 'english')];\n");
        file_put_contents($packagePath . '/tests/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;

            $root = dirname(__DIR__);

            return static fn (string $path): Application => Application::configure($path)->create()
                ->useConfigPath($root . '/config')
                ->useEnvironmentPath($root);
            PHP);
        // The provider is declared only in the package's own Composer metadata, as an installing application would discover it.
        file_put_contents($packagePath . '/composer.json', json_encode([
            'name' => 'hypervel-phpstan/runtime-inputs-package',
            'extra' => ['hypervel' => ['providers' => [PackageServiceProvider::class]]],
        ], JSON_THROW_ON_ERROR));

        return $packagePath;
    }

    /**
     * Create a vendor directory whose Composer metadata lists the French greeter's package, or no packages.
     */
    private function createVendor(string $vendorPath, bool $french): string
    {
        $packages = $french ? [[
            'name' => 'hypervel-phpstan/french-greeter',
            'extra' => ['hypervel' => ['providers' => [FrenchGreeterServiceProvider::class]]],
        ]] : [];

        mkdir($vendorPath . '/composer', 0777, true);
        file_put_contents($vendorPath . '/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));

        return $vendorPath;
    }

    /**
     * Run PHPStan from the package over the package fixture directory, one file per job.
     *
     * @param array<string, false|string> $environment variables to set, or to unset with false, over the test's own
     */
    private function analysePackage(string $packagePath, array $environment): Process
    {
        $repositoryPath = dirname(__DIR__, 2);
        $fixturePath = __DIR__ . '/Fixtures/RuntimeInputs/Package';

        file_put_contents($packagePath . '/phpstan.neon', <<<NEON
            includes:
                - {$repositoryPath}/src/phpstan/extension.neon
            parameters:
                level: 5
                tmpDir: {$packagePath}/cache
                paths:
                    - {$fixturePath}
                parallel:
                    jobSize: 1
            NEON);

        $process = new Process(
            [PHP_BINARY, $repositoryPath . '/vendor/bin/phpstan', 'analyse', '--configuration=phpstan.neon', '--memory-limit=1G', '--no-progress', '--error-format=json', '--no-ansi', '-vv'],
            $packagePath,
            $environment,
            timeout: 300,
        );
        $process->run();

        return $process;
    }
}
