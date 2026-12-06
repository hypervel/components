<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia;

use Hypervel\Tests\TestCase;
use JsonException;

use function json_decode;

class PackageMetadataTest extends TestCase
{
    /**
     * Ensure Inertia dependencies match the classes it imports directly.
     *
     * @throws JsonException
     */
    public function testRuntimeDependenciesAreDeclared(): void
    {
        $composer = json_decode(
            file_get_contents(__DIR__ . '/../../src/inertia/composer.json'),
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

        $this->assertArrayHasKey('hypervel/guzzle-promises', $rootComposer['require']);
        $this->assertArrayHasKey('hypervel/guzzle-promises', $composer['require']);
        $this->assertSame($rootComposer['require']['hypervel/guzzle-promises'], $composer['require']['hypervel/guzzle-promises']);
    }
}
