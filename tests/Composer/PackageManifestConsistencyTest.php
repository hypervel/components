<?php

declare(strict_types=1);

namespace Hypervel\Tests\Composer;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Hypervel\Support\DefaultProviders;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\TestCase;
use JsonException;

use function array_column;
use function array_map;
use function dirname;
use function file_exists;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function in_array;
use function json_decode;

/**
 * Enforce root-checkable Composer structures without constraining package-specific metadata.
 */
class PackageManifestConsistencyTest extends TestCase
{
    /**
     * Ensure split package requirements are declared consistently in the root manifest.
     *
     * @throws JsonException
     */
    public function testSplitPackageRequirementsAreDeclaredConsistentlyInRootManifest(): void
    {
        $rootComposer = $this->decodeManifest(__DIR__ . '/../../composer.json');
        $splitPackages = array_column(array_map($this->decodeManifest(...), $this->splitManifests()), null, 'name');
        $versionParser = new VersionParser;

        foreach ($splitPackages as $package => $composer) {
            foreach (['require', 'require-dev'] as $section) {
                foreach ($composer[$section] ?? [] as $dependency => $constraint) {
                    if ($dependency === 'php') {
                        continue;
                    }

                    $message = "Split package [{$package}] declares [{$dependency}] in [{$section}]";

                    if (isset($splitPackages[$dependency])) {
                        $this->assertArrayHasKey($dependency, $rootComposer['replace'], $message);
                        $this->assertSame('self.version', $rootComposer['replace'][$dependency], $message);

                        continue;
                    }

                    $rootConstraint = $rootComposer['require'][$dependency]
                        ?? $rootComposer['require-dev'][$dependency]
                        ?? null;

                    $this->assertNotNull($rootConstraint, "{$message}, but it is absent from the root manifest.");

                    if ($dependency === 'ext-redis') {
                        // Native test doubles require a newer development client than published packages.
                        // Remove this exception when published packages also require PhpRedis 6.3.
                        $this->assertTrue(
                            Intervals::isSubsetOf(
                                $versionParser->parseConstraints($rootConstraint),
                                $versionParser->parseConstraints($constraint),
                            ),
                            "{$message} with a root constraint outside the package range.",
                        );

                        continue;
                    }

                    $this->assertSame($constraint, $rootConstraint, "{$message} with a different root constraint.");
                }
            }
        }
    }

    /**
     * Ensure split package providers remain discoverable from the root package.
     *
     * @throws JsonException
     */
    public function testSplitPackageProvidersAreDiscoverableFromRootPackage(): void
    {
        $rootComposer = $this->decodeManifest(__DIR__ . '/../../composer.json');
        $rootProviders = $rootComposer['extra']['hypervel']['providers'] ?? [];
        $defaultProviders = (new DefaultProviders)->toArray();

        foreach ($this->splitManifests() as $manifest) {
            $composer = $this->decodeManifest($manifest);

            foreach ($composer['extra']['hypervel']['providers'] ?? [] as $provider) {
                // The development app boots root providers with single-tenant models. See Tenancy's PackageMetadataTest and docs/todo.md.
                if ($composer['name'] === 'hypervel/tenancy' && $provider === TenancyServiceProvider::class) {
                    continue;
                }

                $this->assertTrue(
                    in_array($provider, $rootProviders, true)
                        || in_array($provider, $defaultProviders, true),
                    "Split package [{$composer['name']}] provider [{$provider}] is not discoverable from the root package.",
                );
            }
        }
    }

    /**
     * Ensure every declared autoload path exists.
     *
     * @throws JsonException
     */
    public function testDeclaredAutoloadPathsExist(): void
    {
        foreach ([__DIR__ . '/../../composer.json', ...$this->splitManifests()] as $manifest) {
            $composer = $this->decodeManifest($manifest);
            $package = $composer['name'];

            foreach (['autoload', 'autoload-dev'] as $section) {
                foreach (['psr-4', 'files', 'classmap'] as $type) {
                    foreach ($composer[$section][$type] ?? [] as $paths) {
                        foreach ((array) $paths as $path) {
                            $resolvedPath = dirname($manifest) . '/' . $path;

                            $this->assertTrue(
                                file_exists($resolvedPath),
                                "Package [{$package}] declares missing autoload path [{$path}] in [{$section}.{$type}].",
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Ensure split package support metadata matches the root manifest.
     *
     * @throws JsonException
     */
    public function testSplitPackageSupportMetadataMatchesRootManifest(): void
    {
        $rootComposer = $this->decodeManifest(__DIR__ . '/../../composer.json');

        foreach ($this->splitManifests() as $manifest) {
            $composer = $this->decodeManifest($manifest);

            $this->assertSame(
                $rootComposer['support'],
                $composer['support'] ?? null,
                "Split package [{$composer['name']}] has inconsistent support metadata.",
            );
        }
    }

    /**
     * Decode a Composer manifest.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    private function decodeManifest(string $path): array
    {
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Return every split package manifest path.
     *
     * @return list<string>
     */
    private function splitManifests(): array
    {
        $manifests = glob(glob_quote(dirname(__DIR__, 2)) . '/src/*/composer.json');

        $this->assertNotFalse($manifests);

        return $manifests;
    }
}
