<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Modules;

use Composer\Autoload\ClassLoader;
use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\PHPStan\Fixtures\RunsWithNeonOverride;
use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\Testing\PHPStanTestCase;
use Symfony\Component\Filesystem\Path;

use function array_fill_keys;
use function array_map;
use function class_basename;
use function dirname;
use function is_array;
use function mkdir;
use function usort;

abstract class ModuleBoundaryTestCase extends PHPStanTestCase
{
    use RunsWithNeonOverride;

    private ?ClassLoader $classLoader = null;

    private ?ModuleRegistry $previousRegistry = null;

    private ?string $tempDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        $root = $this->fixturesPath();

        $this->classLoader = new ClassLoader;
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\\', $root . '/alpha/src');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests\\', $root . '/alpha/tests');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\\', $root . '/beta/src');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Database\Seeders\\', $root . '/beta/database/seeders');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\\', $root . '/gamma/src');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\\', $root . '/delta/src');
        $this->classLoader->addPsr4('App\Modules\Orders\\', $root . '/app-namespaced/src');
        $this->classLoader->addPsr4('App\Attributes\\', $root . '/app');
        $this->classLoader->addPsr4('Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\App\\', $root . '/app');
        $this->classLoader->register();

        $container = Container::getInstance();
        $this->previousRegistry = $container->make(ModuleRegistry::class);
        $container->instance(ModuleRegistry::class, $this->buildBoundaryRegistry($root));
    }

    protected function tearDown(): void
    {
        if ($this->previousRegistry !== null) {
            Container::getInstance()->instance(ModuleRegistry::class, $this->previousRegistry);
            $this->previousRegistry = null;
        }

        if ($this->classLoader !== null) {
            $this->classLoader->unregister();
            $this->classLoader = null;
        }

        if ($this->tempDir !== null) {
            (new Filesystem)->deleteDirectory($this->tempDir);
            $this->tempDir = null;
        }

        parent::tearDown();
    }

    /**
     * Get the directory containing the boundary rule fixture modules.
     */
    protected function fixturesPath(): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/Rules/Modules';
    }

    /**
     * Analyze once and assert both the identifier and formatted rows of every reported error.
     *
     * @param list<string>|string $files
     * @param list<array{int, string, null|string}> $expected
     */
    protected function assertBoundaryErrors(array|string $files, string $identifier, array $expected, ?string $neonOverride = null): void
    {
        $errors = $this->runAnalyser($files, $neonOverride);

        foreach ($errors as $error) {
            $this->assertSame($identifier, $error->getIdentifier(), $error->getMessage());
        }

        $formatted = array_map(
            static fn (Error $error): array => [$error->getLine() ?? 0, $error->getMessage(), $error->getTip()],
            $errors,
        );

        usort($formatted, static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);

        $this->assertSame($expected, $formatted);
    }

    /**
     * Analyze the given file or files and return all reported errors, optionally overriding extension parameters.
     *
     * @param list<string>|string $files
     *
     * @return list<Error>
     */
    protected function runAnalyser(array|string $files, ?string $neonOverride = null): array
    {
        if ($neonOverride !== null) {
            return $this->analyseWithNeonOverride($files, $neonOverride, $this->ensureTempDir());
        }

        $fileHelper = $this->getFileHelper();
        $normalizedFiles = array_map(
            static fn (string $file): string => $fileHelper->normalizePath($file),
            is_array($files) ? $files : [$files],
        );

        /** @var Analyser $analyser */
        $analyser = self::getContainer()->getByType(Analyser::class);

        return $analyser->analyse($normalizedFiles, null, null, true)->getErrors();
    }

    /**
     * Get the base PHPStan config files for the shared container.
     *
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-rules.neon'];
    }

    /**
     * Build a ModuleRegistry describing the boundary fixture modules.
     */
    private function buildBoundaryRegistry(string $root): ModuleRegistry
    {
        $vendorPath = dirname(__DIR__, 4) . '/vendor';
        $composerDir = $vendorPath . '/composer';

        $record = static fn (
            string $name,
            string $directory,
            array $namespaces,
            array $requires = [],
            array $devRequires = [],
        ): array => [
            'providers' => [],
            'version' => '1.0.0',
            'module' => PackageManifest::moduleMetadata([
                'name' => 'modules/' . $name,
                'type' => Module::PACKAGE_TYPE,
                'version' => '1.0.0',
                'install-path' => Path::makeRelative($root . '/' . $directory, $composerDir),
                'dist' => ['type' => 'path'],
                'require' => array_fill_keys($requires, '*'),
                'require-dev' => array_fill_keys($devRequires, '*'),
                'autoload' => ['psr-4' => $namespaces],
            ]),
        ];

        $modules = [
            'modules/alpha' => $record(
                'alpha',
                'alpha',
                [
                    'Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\\' => 'src/',
                    'Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests\\' => 'tests/',
                ],
                requires: ['modules/beta', 'modules/orders'],
                devRequires: ['modules/gamma'],
            ),
            'modules/beta' => $record(
                'beta',
                'beta',
                [
                    'Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\\' => 'src/',
                    'Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Database\Seeders\\' => 'database/seeders/',
                ],
                requires: ['modules/delta'],
            ),
            'modules/gamma' => $record(
                'gamma',
                'gamma',
                ['Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\\' => 'src/'],
            ),
            'modules/delta' => $record(
                'delta',
                'delta',
                ['Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\\' => 'src/'],
            ),
            'modules/orders' => $record(
                'orders',
                'app-namespaced',
                ['App\Modules\Orders\\' => 'src/'],
            ),
        ];

        return new ModuleRegistry($modules, $vendorPath);
    }

    /**
     * Create and return an isolated temporary directory for this test.
     */
    private function ensureTempDir(): string
    {
        if ($this->tempDir === null) {
            $this->tempDir = ParallelTesting::tempDir('PHPStan' . class_basename(static::class));
            (new Filesystem)->deleteDirectory($this->tempDir);
            mkdir($this->tempDir . '/cache', 0777, true);
        }

        return $this->tempDir;
    }
}
