<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Tests\TestCase;
use JsonException;

use function file_get_contents;
use function json_decode;

class PackageMetadataTest extends TestCase
{
    /**
     * Ensure Support and Collections declare their direct runtime dependencies.
     *
     * @throws JsonException
     */
    public function testRuntimeDependenciesAreDeclared(): void
    {
        $supportComposer = json_decode(
            file_get_contents(__DIR__ . '/../../src/support/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $collectionsComposer = json_decode(
            file_get_contents(__DIR__ . '/../../src/collections/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $rootComposer = json_decode(
            file_get_contents(__DIR__ . '/../../composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach (['hypervel/guzzle-promises', 'league/commonmark'] as $dependency) {
            $this->assertArrayHasKey($dependency, $rootComposer['require']);
            $this->assertArrayHasKey($dependency, $supportComposer['require']);
            $this->assertSame($rootComposer['require'][$dependency], $supportComposer['require'][$dependency]);
        }

        $this->assertArrayNotHasKey('symfony/polyfill-php85', $rootComposer['require']);
        $this->assertArrayNotHasKey('symfony/polyfill-php85', $collectionsComposer['require']);
        $this->assertArrayHasKey('symfony/polyfill-php86', $rootComposer['require']);
        $this->assertArrayHasKey('symfony/polyfill-php86', $collectionsComposer['require']);
        $this->assertSame($rootComposer['require']['symfony/polyfill-php86'], $collectionsComposer['require']['symfony/polyfill-php86']);
    }
}
