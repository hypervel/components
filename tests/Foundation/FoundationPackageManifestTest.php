<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use UnexpectedValueException;

use function array_keys;
use function basename;
use function class_exists;
use function json_encode;
use function ucfirst;

class FoundationPackageManifestTest extends TestCase
{
    private string $basePath;

    private string $manifestPath;

    private Filesystem $filesystem;

    private string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->basePath = __DIR__ . '/Fixtures';
        $this->tempDirectory = ParallelTesting::tempDir('FoundationPackageManifestTest');
        $this->manifestPath = $this->tempDirectory . '/packages.php';

        $this->filesystem->deleteDirectory($this->tempDirectory);
        $this->filesystem->ensureDirectoryExists($this->tempDirectory);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    private function makeManifest(): PackageManifest
    {
        return new PackageManifest($this->filesystem, $this->basePath, $this->manifestPath);
    }

    private function makeTempComposerRoot(string $name): string
    {
        $path = $this->tempDirectory . '/' . $name;

        $this->filesystem->deleteDirectory($path);
        $this->filesystem->ensureDirectoryExists($path . '/vendor/composer');

        return $path;
    }

    /**
     * @param list<array<string, mixed>> $packages
     */
    private function putInstalledPackages(string $basePath, array $packages): void
    {
        $this->filesystem->put(
            $basePath . '/vendor/composer/installed.json',
            json_encode(['packages' => $packages], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param array<string, mixed> $package
     */
    private function putComposerJson(string $directory, array $package): void
    {
        $this->filesystem->ensureDirectoryExists($directory);
        $this->filesystem->put($directory . '/composer.json', json_encode($package, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function modulePackage(string $name, array $metadata = []): array
    {
        return [
            'name' => $name,
            'type' => 'hypervel-module',
            'require' => ['php' => '^8.4'],
            'autoload' => ['psr-4' => ['Modules\\' . ucfirst(basename($name)) . '\\' => 'src/']],
            ...$metadata,
        ];
    }

    public function testProvidersReturnsDiscoveredProviders(): void
    {
        $manifest = $this->makeManifest();

        // package-a has TestOneServiceProvider
        // package-b has TestTwoServiceProvider + TestThreeServiceProvider
        // package-c is dont-discovered by package-a
        // package-d has no hypervel extra
        $providers = $manifest->providers();

        $this->assertContains('Hypervel\Tests\Foundation\Bootstrap\TestOneServiceProvider', $providers);
        $this->assertContains('Hypervel\Tests\Foundation\Bootstrap\TestTwoServiceProvider', $providers);
        $this->assertContains('Hypervel\Tests\Foundation\Bootstrap\TestThreeServiceProvider', $providers);
        $this->assertNotContains('Hypervel\Tests\Foundation\Bootstrap\TestFourServiceProvider', $providers);
    }

    public function testBuildWritesCacheFile(): void
    {
        $manifest = $this->makeManifest();

        $manifest->build();

        $this->assertFileExists($this->manifestPath);

        $cached = require $this->manifestPath;
        $this->assertIsArray($cached);
        $this->assertArrayHasKey('vendor-a/package-a', $cached);
        $this->assertArrayHasKey('vendor-a/package-b', $cached);
    }

    public function testBuildCachesVersions(): void
    {
        $manifest = $this->makeManifest();

        $manifest->build();

        $cached = require $this->manifestPath;

        $this->assertSame('v1.0.1', $cached['vendor-a/package-a']['version']);
        $this->assertSame('v2.3.0', $cached['vendor-a/package-b']['version']);
    }

    public function testDiscoverInstalledPackagesMatchesBuildCacheForFixtures(): void
    {
        $filesystem = new Filesystem;
        $manifest = $this->makeManifest();

        $manifest->build();

        $this->assertSame(
            require $this->manifestPath,
            PackageManifest::discoverInstalledPackages(
                $filesystem,
                $this->basePath . '/vendor',
                PackageManifest::packagesToIgnoreFromComposer($filesystem, $this->basePath)
            )
        );
    }

    public function testDiscoverInstalledPackagesHandlesLegacyBareInstalledJsonFormat(): void
    {
        $filesystem = new Filesystem;
        $basePath = $this->makeTempComposerRoot('legacy');
        $filesystem->put($basePath . '/composer.json', '{}');
        $filesystem->put($basePath . '/vendor/composer/installed.json', json_encode([
            [
                'name' => 'vendor-a/package-a',
                'version' => 'v1.0.0',
                'extra' => [
                    'hypervel' => [
                        'providers' => ['Vendor\Package\Provider'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(
            [
                'vendor-a/package-a' => [
                    'providers' => ['Vendor\Package\Provider'],
                    'version' => 'v1.0.0',
                ],
            ],
            PackageManifest::discoverInstalledPackages($filesystem, $basePath . '/vendor', [])
        );
    }

    public function testDiscoverInstalledPackagesKeepsVersionOnlyPackagesUnlessIgnored(): void
    {
        $packages = PackageManifest::discoverInstalledPackages(
            new Filesystem,
            $this->basePath . '/vendor',
            []
        );

        $this->assertSame(['version' => 'v3.1.4'], $packages['vendor-a/package-d']);
    }

    public function testDiscoverInstalledPackagesHonorsWildcardDontDiscover(): void
    {
        $this->assertSame(
            [],
            PackageManifest::discoverInstalledPackages(new Filesystem, $this->basePath . '/vendor', ['*'])
        );
    }

    public function testDiscoverInstalledPackagesReturnsEmptyArrayForMissingInstalledJson(): void
    {
        $basePath = $this->makeTempComposerRoot('missing-installed-json');

        (new Filesystem)->delete($basePath . '/vendor/composer/installed.json');

        $this->assertSame(
            [],
            PackageManifest::discoverInstalledPackages(new Filesystem, $basePath . '/vendor', [])
        );
    }

    public function testDiscoverInstalledPackagesFailsForMalformedInstalledJson(): void
    {
        $basePath = $this->makeTempComposerRoot('malformed-installed-json');
        $this->filesystem->put($basePath . '/vendor/composer/installed.json', '{');

        $this->expectException(JsonException::class);
        $this->expectExceptionMessageIs('Syntax error');

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testRootWildcardSkipsMalformedInstalledJsonBeforeParsing(): void
    {
        $basePath = $this->makeTempComposerRoot('wildcard-malformed-installed-json');
        $this->filesystem->put($basePath . '/composer.json', json_encode([
            'extra' => [
                'hypervel' => [
                    'dont-discover' => ['*'],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->filesystem->put($basePath . '/vendor/composer/installed.json', '{');

        $ignore = PackageManifest::packagesToIgnoreFromComposer($this->filesystem, $basePath);

        $this->assertSame(
            [],
            PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', $ignore)
        );
    }

    public function testDiscoverInstalledPackagesFailsForNonArrayRoot(): void
    {
        $basePath = $this->makeTempComposerRoot('non-array-installed-root');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, 'null');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs("Composer metadata [{$path}] must contain an array.");

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testDiscoverInstalledPackagesFailsForNonArrayPackagesMember(): void
    {
        $basePath = $this->makeTempComposerRoot('malformed-packages-shape');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => 'invalid',
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs("Composer metadata [{$path}] member [packages] must contain an array.");

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testDiscoverInstalledPackagesFailsForNonArrayPackageEntry(): void
    {
        $basePath = $this->makeTempComposerRoot('non-array-package-entry');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => ['invalid'],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs("Composer metadata package [0] in [{$path}] must contain an array.");

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testDiscoverInstalledPackagesFailsForNamelessPackageEntry(): void
    {
        $basePath = $this->makeTempComposerRoot('nameless-package-entry');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [['version' => 'v1.0.0']],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs(
            "Composer metadata package [0] in [{$path}] member [name] must be a non-empty string."
        );

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testDiscoverInstalledPackagesFailsForEmptyFormattedPackageName(): void
    {
        $basePath = $this->makeTempComposerRoot('empty-formatted-package-name');
        $vendorPath = $basePath . '/vendor';
        $path = $vendorPath . '/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [['name' => $vendorPath . '/']],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs(
            "Composer metadata package [0] in [{$path}] has an empty formatted package name."
        );

        PackageManifest::discoverInstalledPackages($this->filesystem, $vendorPath, []);
    }

    public function testDiscoverInstalledPackagesFailsForInvalidVersion(): void
    {
        $basePath = $this->makeTempComposerRoot('invalid-version');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [[
                'name' => 'vendor/package',
                'version' => [],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs(
            "Composer metadata package [vendor/package] in [{$path}] member [version] must be a string or null."
        );

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testDiscoverInstalledPackagesFailsForInvalidHypervelExtra(): void
    {
        $basePath = $this->makeTempComposerRoot('invalid-package-hypervel-extra');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [[
                'name' => 'vendor/package',
                'extra' => ['hypervel' => 'invalid'],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs(
            "Composer metadata package [0] in [{$path}] member [extra.hypervel] must contain an array."
        );

        PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);
    }

    public function testSpecificallyIgnoredPackagesSkipInvalidConsumedMetadata(): void
    {
        $basePath = $this->makeTempComposerRoot('ignored-invalid-metadata');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [
                [
                    'name' => 'vendor/invalid-version',
                    'version' => [],
                ],
                [
                    'name' => 'vendor/invalid-extra',
                    'extra' => ['hypervel' => 'invalid'],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(
            [],
            PackageManifest::discoverInstalledPackages(
                $this->filesystem,
                $basePath . '/vendor',
                ['vendor/invalid-version', 'vendor/invalid-extra']
            )
        );
    }

    public function testDiscoverInstalledPackagesToleratesNonArrayParentExtra(): void
    {
        $basePath = $this->makeTempComposerRoot('non-array-parent-extra');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [[
                'name' => 'vendor/package',
                'extra' => 'invalid',
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(
            ['vendor/package' => ['version' => null]],
            PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', [])
        );
    }

    public function testDiscoverInstalledPackagesPreservesConsumerOwnedHypervelValues(): void
    {
        $basePath = $this->makeTempComposerRoot('consumer-owned-hypervel-values');
        $path = $basePath . '/vendor/composer/installed.json';
        $this->filesystem->put($path, json_encode([
            'packages' => [[
                'name' => 'vendor/package',
                'version' => 'v1.2.3',
                'extra' => [
                    'hypervel' => [
                        'providers' => 'Vendor\Package\Provider',
                        'custom' => ['name' => 'example'],
                    ],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(
            [
                'vendor/package' => [
                    'providers' => 'Vendor\Package\Provider',
                    'custom' => ['name' => 'example'],
                    'version' => 'v1.2.3',
                ],
            ],
            PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', [])
        );
    }

    public function testDiscoverInstalledPackagesRecordsModules(): void
    {
        $basePath = $this->makeTempComposerRoot('modules');
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog', [
                'version' => '1.0.0',
                'install-path' => '../modules/blog',
                'dist' => ['type' => 'path', 'url' => 'modules/blog'],
                'require' => ['modules/shared' => '*', 'php' => '^8.4'],
                'require-dev' => ['modules/billing' => '*'],
                'autoload' => ['psr-4' => [
                    'Modules\Blog\\' => 'src/',
                    'Modules\Blog\Tests\\' => ['tests/', 'tests-support/'],
                ]],
                'extra' => ['hypervel' => [
                    'providers' => ['Modules\Blog\Providers\BlogServiceProvider'],
                    'module' => ['name' => 'supplied'],
                ]],
            ]),
            $this->modulePackage('acme/shared', ['install-path' => '../acme/shared']),
            [
                'name' => 'vendor/package',
                'extra' => ['hypervel' => ['module' => ['name' => 'supplied']]],
            ],
        ]);

        $packages = PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);

        $this->assertSame('blog', $packages['modules/blog']['module']['name']);
        $this->assertSame('../modules/blog', $packages['modules/blog']['module']['install_path']);
        $this->assertSame(
            ['Modules\Blog\\' => ['src/'], 'Modules\Blog\Tests\\' => ['tests/', 'tests-support/']],
            $packages['modules/blog']['module']['namespaces']
        );
        $this->assertSame(['modules/shared', 'php'], $packages['modules/blog']['module']['requires']);
        $this->assertSame(['modules/billing'], $packages['modules/blog']['module']['dev_requires']);
        $this->assertTrue($packages['modules/blog']['module']['local']);

        $this->assertSame('shared', $packages['acme/shared']['module']['name']);
        $this->assertFalse($packages['acme/shared']['module']['local']);

        $this->assertSame(['version' => null], $packages['vendor/package']);
    }

    public function testModulesReturnsModuleRecordsAndProvidersStillListsTheirProviders(): void
    {
        $basePath = $this->makeTempComposerRoot('module-records');
        $this->filesystem->put($basePath . '/composer.json', '{}');
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog', [
                'extra' => ['hypervel' => ['providers' => ['Modules\Blog\Providers\BlogServiceProvider']]],
            ]),
            ['name' => 'vendor/package', 'extra' => ['hypervel' => ['providers' => ['Vendor\Package\Provider']]]],
        ]);

        $manifest = new PackageManifest($this->filesystem, $basePath, $this->manifestPath);

        $this->assertSame(['modules/blog'], array_keys($manifest->modules()));
        $this->assertSame(
            ['Modules\Blog\Providers\BlogServiceProvider', 'Vendor\Package\Provider'],
            $manifest->providers()
        );
    }

    public function testModulesHonorsDontDiscover(): void
    {
        $basePath = $this->makeTempComposerRoot('module-dont-discover');
        $this->filesystem->put($basePath . '/composer.json', json_encode([
            'extra' => ['hypervel' => ['dont-discover' => ['modules/blog']]],
        ], JSON_THROW_ON_ERROR));
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog'),
            $this->modulePackage('modules/billing'),
        ]);

        $manifest = new PackageManifest($this->filesystem, $basePath, $this->manifestPath);

        $this->assertSame(['modules/billing'], array_keys($manifest->modules()));
    }

    public function testDiscoverInstalledPackagesFailsForDuplicateModuleNames(): void
    {
        $basePath = $this->makeTempComposerRoot('duplicate-module-names');
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog'),
            $this->modulePackage('acme/blog'),
        ]);

        try {
            PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);

            $this->fail('Expected duplicate module names to throw.');
        } catch (UnexpectedValueException $exception) {
            $this->assertStringContainsString('Packages [modules/blog] and [acme/blog] both define the module [blog].', $exception->getMessage());
            $this->assertStringContainsString('composer remove', $exception->getMessage());
            $this->assertStringContainsString('composer dump-autoload', $exception->getMessage());
        }
    }

    public function testDuplicateModuleNameIsAllowedWhenOneOfThePackagesIsNotDiscovered(): void
    {
        $basePath = $this->makeTempComposerRoot('undiscovered-duplicate-module-name');
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog', ['extra' => ['hypervel' => ['dont-discover' => ['acme/blog']]]]),
            $this->modulePackage('acme/blog'),
        ]);

        $this->assertSame(
            ['modules/blog'],
            array_keys(PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []))
        );
    }

    public function testDiscoverInstalledPackagesFailsForModuleWithoutPsr4Namespace(): void
    {
        $basePath = $this->makeTempComposerRoot('module-without-namespace');
        $this->putInstalledPackages($basePath, [
            ['name' => 'modules/blog', 'type' => 'hypervel-module', 'autoload' => ['classmap' => ['src/']]],
        ]);

        try {
            PackageManifest::discoverInstalledPackages($this->filesystem, $basePath . '/vendor', []);

            $this->fail('Expected a module without a PSR-4 namespace to throw.');
        } catch (UnexpectedValueException $exception) {
            $this->assertStringContainsString('Module package [modules/blog] must map a PSR-4 namespace', $exception->getMessage());
            $this->assertStringContainsString('[composer require modules/blog:*]', $exception->getMessage());
        }
    }

    public function testModuleChecksumIgnoresHowRequirementNamesAreWritten(): void
    {
        $written = $this->modulePackage('modules/blog', [
            'require' => ['php' => '^8.4', 'Modules/Shared' => '*'],
            'require-dev' => ['modules/zeta' => '*', 'modules/alpha' => '*'],
        ]);
        $installed = $this->modulePackage('modules/blog', [
            'version' => '1.0.0',
            'description' => 'Not part of the checksum.',
            'require' => ['modules/shared' => '*', 'php' => '^8.4'],
            'require-dev' => ['modules/alpha' => '*', 'modules/zeta' => '*'],
        ]);

        $this->assertSame(
            PackageManifest::moduleMetadata($installed)['checksum'],
            PackageManifest::moduleMetadata($written)['checksum']
        );
        $this->assertSame(['modules/shared', 'php'], PackageManifest::moduleMetadata($written)['requires']);
    }

    #[DataProvider('moduleChecksumChanges')]
    public function testModuleChecksumChangesWithInstalledMetadata(array $changes): void
    {
        $this->assertNotSame(
            PackageManifest::moduleMetadata($this->modulePackage('modules/blog'))['checksum'],
            PackageManifest::moduleMetadata($this->modulePackage('modules/blog', $changes))['checksum']
        );
    }

    public static function moduleChecksumChanges(): array
    {
        return [
            'namespace' => [['autoload' => ['psr-4' => ['Modules\Blog\\' => 'app/']]]],
            'autoloaded file' => [['autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/'], 'files' => ['src/helpers.php']]]],
            'requirement' => [['require' => ['modules/shared' => '*']]],
            'requirement constraint' => [['require' => ['php' => '^8.5']]],
            'development requirement' => [['require-dev' => ['modules/shared' => '*']]],
            'provider' => [['extra' => ['hypervel' => ['providers' => ['Modules\Blog\Providers\BlogServiceProvider']]]]],
        ];
    }

    public function testOutdatedModulesReturnsLocalModulesWhoseComposerFileChanged(): void
    {
        $basePath = $this->makeTempComposerRoot('outdated-modules');
        $this->filesystem->put($basePath . '/composer.json', '{}');

        $blog = $this->modulePackage('modules/blog');
        $reports = $this->modulePackage('acme/reports');

        $this->putComposerJson($basePath . '/modules/blog', $blog);
        $this->putComposerJson($basePath . '/vendor/acme/reports', $reports);
        $this->putInstalledPackages($basePath, [
            [...$blog, 'install-path' => '../../modules/blog', 'dist' => ['type' => 'path']],
            [...$reports, 'install-path' => '../acme/reports', 'dist' => ['type' => 'zip']],
        ]);

        $manifest = new PackageManifest($this->filesystem, $basePath, $this->manifestPath);

        $this->assertSame([], $manifest->outdatedModules());

        $this->putComposerJson($basePath . '/modules/blog', [...$blog, 'require' => ['modules/shop' => '*']]);
        $this->putComposerJson($basePath . '/vendor/acme/reports', [...$reports, 'require' => ['modules/shop' => '*']]);

        // A module installed from a registry has no composer.json a developer edits.
        $this->assertSame(['modules/blog'], $manifest->outdatedModules());
    }

    public function testUninstalledModulesReturnsModuleDirectoriesThatAreNotInstalled(): void
    {
        $basePath = $this->makeTempComposerRoot('uninstalled-modules');
        $this->filesystem->put($basePath . '/composer.json', json_encode([
            'extra' => ['hypervel' => ['dont-discover' => ['modules/hidden']]],
        ], JSON_THROW_ON_ERROR));

        $modulesPath = $basePath . '/modules';

        foreach (['blog', 'shop', 'hidden', 'quiet'] as $name) {
            $this->putComposerJson("{$modulesPath}/{$name}", $this->modulePackage("modules/{$name}"));
        }

        $this->putComposerJson($modulesPath . '/library', ['name' => 'modules/library', 'type' => 'library']);
        $this->filesystem->ensureDirectoryExists($modulesPath . '/empty');
        $this->putInstalledPackages($basePath, [
            $this->modulePackage('modules/blog', ['extra' => ['hypervel' => ['dont-discover' => ['modules/quiet']]]]),
            $this->modulePackage('modules/hidden'),
            $this->modulePackage('modules/quiet'),
        ]);

        $manifest = new PackageManifest($this->filesystem, $basePath, $this->manifestPath);

        // The two modules that are installed but not discovered are missing from the manifest.
        $this->assertSame(['modules/blog'], array_keys($manifest->modules()));
        $this->assertSame(['modules/shop' => $modulesPath . '/shop'], $manifest->uninstalledModules($modulesPath));
        $this->assertSame([], $manifest->uninstalledModules($basePath . '/missing'));
    }

    public function testRootHypervelExtraReturnsNullForMissingComposerJson(): void
    {
        $basePath = $this->makeTempComposerRoot('missing-root-composer-json');

        $this->assertNull(PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state'));
        $this->assertSame([], PackageManifest::packagesToIgnoreFromComposer($this->filesystem, $basePath));
    }

    public function testRootHypervelExtraFailsForMalformedComposerJson(): void
    {
        $basePath = $this->makeTempComposerRoot('malformed-composer-json');
        $this->filesystem->put($basePath . '/composer.json', '{');

        $this->expectException(JsonException::class);
        $this->expectExceptionMessageIs('Syntax error');

        PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state');
    }

    public function testRootHypervelExtraFailsForNonArrayRoot(): void
    {
        $basePath = $this->makeTempComposerRoot('non-array-root-composer');
        $path = $basePath . '/composer.json';
        $this->filesystem->put($path, 'null');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs("Composer metadata [{$path}] must contain an array.");

        PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state');
    }

    public function testRootHypervelExtraFailsForInvalidExplicitHypervelMetadata(): void
    {
        $basePath = $this->makeTempComposerRoot('invalid-root-hypervel-metadata');
        $path = $basePath . '/composer.json';
        $this->filesystem->put($path, json_encode([
            'extra' => ['hypervel' => 'invalid'],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs(
            "Composer metadata root package in [{$path}] member [extra.hypervel] must contain an array."
        );

        PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state');
    }

    public function testRootHypervelExtraToleratesNonArrayParentExtra(): void
    {
        $basePath = $this->makeTempComposerRoot('non-array-root-extra');
        $this->filesystem->put($basePath . '/composer.json', json_encode([
            'extra' => 'invalid',
        ], JSON_THROW_ON_ERROR));

        $this->assertNull(PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state'));
    }

    public function testRootHypervelExtraPreservesConsumerOwnedValues(): void
    {
        $basePath = $this->makeTempComposerRoot('consumer-owned-root-extra');
        $this->filesystem->put($basePath . '/composer.json', json_encode([
            'extra' => [
                'hypervel' => [
                    'test-state' => 'Vendor\Package\Registrar',
                    'dont-discover' => ['vendor/package'],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(
            'Vendor\Package\Registrar',
            PackageManifest::rootHypervelExtra($this->filesystem, $basePath, 'test-state')
        );
        $this->assertSame(
            ['vendor/package'],
            PackageManifest::packagesToIgnoreFromComposer($this->filesystem, $basePath)
        );
    }

    public function testBuildFailurePreservesExistingManifest(): void
    {
        $basePath = $this->makeTempComposerRoot('build-failure');
        $manifestPath = $basePath . '/packages.php';
        $existingManifest = "<?php return ['existing/package' => ['version' => 'v1.0.0']];";
        $this->filesystem->put($basePath . '/composer.json', '{}');
        $this->filesystem->put($basePath . '/vendor/composer/installed.json', '{');
        $this->filesystem->put($manifestPath, $existingManifest);
        $manifest = new PackageManifest($this->filesystem, $basePath, $manifestPath);

        try {
            $manifest->build();
            $this->fail('Expected malformed installed metadata to fail the manifest build.');
        } catch (JsonException $exception) {
            $this->assertSame('Syntax error', $exception->getMessage());
        }

        $this->assertSame($existingManifest, $this->filesystem->get($manifestPath));
    }

    public function testVersionReturnsPackageVersion(): void
    {
        $manifest = $this->makeManifest();

        $this->assertSame('v1.0.1', $manifest->version('vendor-a/package-a'));
        $this->assertSame('v2.3.0', $manifest->version('vendor-a/package-b'));
    }

    public function testVersionReturnsNullForUnknownPackage(): void
    {
        $manifest = $this->makeManifest();

        $this->assertNull($manifest->version('vendor-a/nonexistent'));
    }

    public function testHasPackageReturnsTrueForInstalledPackage(): void
    {
        $manifest = $this->makeManifest();

        $this->assertTrue($manifest->hasPackage('vendor-a/package-a'));
        $this->assertTrue($manifest->hasPackage('vendor-a/package-b'));
    }

    public function testHasPackageReturnsFalseForUnknownPackage(): void
    {
        $manifest = $this->makeManifest();

        $this->assertFalse($manifest->hasPackage('vendor-a/nonexistent'));
    }

    public function testHasPackageReturnsFalseForDontDiscoverPackage(): void
    {
        $manifest = $this->makeManifest();

        // package-c is dont-discovered by package-a
        $this->assertFalse($manifest->hasPackage('vendor-a/package-c'));
    }

    public function testDontDiscoverFromProjectComposerJson(): void
    {
        $manifest = $this->makeManifest();

        // package-d is dont-discovered by the project composer.json
        $this->assertFalse($manifest->hasPackage('vendor-a/package-d'));
    }

    public function testPackageDiscoveryIncludesTheLocalModuleAndAppliesItsExclusions(): void
    {
        $root = $this->makeTempComposerRoot('root-module');
        $this->putInstalledPackages($root, [
            ['name' => 'vendor/ignored', 'extra' => ['hypervel' => ['providers' => ['IgnoredProvider']]]],
        ]);
        $this->putComposerJson($root, $this->modulePackage('modules/blog', [
            'extra' => ['hypervel' => ['providers' => ['BlogProvider'], 'dont-discover' => ['vendor/ignored']]],
        ]));

        $manifest = new PackageManifest($this->filesystem, $root, $this->manifestPath, discoverRootPackage: true);
        $this->assertSame(['BlogProvider'], $manifest->providers());
        $module = $manifest->modules()['modules/blog']['module'];
        $this->assertSame($root, $module['install_path']);
        $this->assertTrue($module['local']);
        $this->assertSame([], $manifest->outdatedModules());
    }

    public function testIgnoresAreLocalToOneManifestSharingTheSameCache(): void
    {
        $first = $this->makeManifest();
        $second = $this->makeManifest();
        $providers = $first->providers();
        $first->ignorePackageDiscoveriesFrom(['*']);

        $this->assertEmpty($first->providers());
        $this->assertNotEmpty($providers);
        $this->assertSame($providers, $second->providers());
        $first->ignorePackageDiscoveriesFrom([]);
        $this->assertSame($providers, $first->providers());
    }

    public function testIgnoreSpecificPackage(): void
    {
        $manifest = $this->makeManifest();
        $manifest->ignorePackageDiscoveriesFrom(['vendor-a/package-a']);

        $providers = $manifest->providers();

        $this->assertNotContains('Hypervel\Tests\Foundation\Bootstrap\TestOneServiceProvider', $providers);
        $this->assertContains('Hypervel\Tests\Foundation\Bootstrap\TestTwoServiceProvider', $providers);
    }

    public function testManifestIsCachedAfterFirstRead(): void
    {
        $basePath = $this->makeTempComposerRoot('cached-manifest');
        $this->filesystem->copy(
            $this->basePath . '/vendor/composer/installed.json',
            $basePath . '/vendor/composer/installed.json'
        );
        $manifest = new PackageManifest($this->filesystem, $basePath, $this->manifestPath);

        $providers = $manifest->providers();

        $this->filesystem->delete($basePath . '/vendor/composer/installed.json');
        $this->filesystem->delete($this->manifestPath);

        $this->assertSame($providers, $manifest->providers());
    }

    public function testBuildDoesNotApplyRuntimeIgnoresToDiskCache(): void
    {
        $manifest = $this->makeManifest();
        $manifest->ignorePackageDiscoveriesFrom(['*']);
        $manifest->build();

        // The file on disk should contain all packages (minus project/inter-package dont-discover)
        $cached = require $this->manifestPath;

        $this->assertArrayHasKey('vendor-a/package-a', $cached);
        $this->assertArrayHasKey('vendor-a/package-b', $cached);

        // But getManifest() should still filter at read time
        $this->assertEmpty($manifest->providers());
    }

    public function testSatisfiesThrowsWithoutComposerSemver(): void
    {
        if (class_exists(\Composer\Semver\VersionParser::class)) {
            $this->markTestSkipped('composer/semver is installed — cannot test missing dependency path.');
        }

        $manifest = $this->makeManifest();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('composer/semver');

        $manifest->satisfies('vendor-a/package-a', '^1.0');
    }

    public function testSatisfiesReturnsTrueForMatchingConstraint(): void
    {
        $manifest = $this->makeManifest();

        // vendor-a/package-a is v1.0.1
        $this->assertTrue($manifest->satisfies('vendor-a/package-a', '^1.0'));
        $this->assertTrue($manifest->satisfies('vendor-a/package-a', '>=1.0'));
        $this->assertTrue($manifest->satisfies('vendor-a/package-a', '~1.0'));
    }

    public function testSatisfiesReturnsFalseForNonMatchingConstraint(): void
    {
        $manifest = $this->makeManifest();

        // vendor-a/package-a is v1.0.1
        $this->assertFalse($manifest->satisfies('vendor-a/package-a', '^2.0'));
        $this->assertFalse($manifest->satisfies('vendor-a/package-a', '<1.0'));
    }

    public function testSatisfiesReturnsFalseForUnknownPackage(): void
    {
        $manifest = $this->makeManifest();

        $this->assertFalse($manifest->satisfies('vendor-a/nonexistent', '^1.0'));
    }
}
