<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout;

use Hypervel\Tests\TestCase;
use JsonException;

use function file_get_contents;
use function json_decode;
use function trim;

class PackageMetadataTest extends TestCase
{
    /**
     * Ensure direct runtime dependencies are installed with the split package.
     *
     * @throws JsonException
     */
    public function testDirectRuntimeDependenciesAreDeclared(): void
    {
        $composer = json_decode(
            file_get_contents(__DIR__ . '/../../src/scout/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $rootComposer = json_decode(
            file_get_contents(__DIR__ . '/../../composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ([
            'ext-filter',
            'hypervel/attributes',
            'hypervel/collections',
            'hypervel/conditionable',
            'hypervel/config',
            'hypervel/console',
            'hypervel/container',
            'hypervel/context',
            'hypervel/contracts',
            'hypervel/coroutine',
            'hypervel/database',
            'hypervel/foundation',
            'hypervel/guzzle',
            'hypervel/http',
            'hypervel/log',
            'hypervel/macroable',
            'hypervel/pagination',
            'hypervel/queue',
            'hypervel/reflection',
            'hypervel/support',
            'monolog/monolog',
            'psr/http-client',
            'psr/http-message',
        ] as $dependency) {
            $this->assertArrayHasKey($dependency, $composer['require']);
            $this->assertIsString($composer['require'][$dependency]);
            $this->assertNotSame('', trim($composer['require'][$dependency]));
        }

        foreach (['hypervel/guzzle', 'monolog/monolog', 'psr/http-client', 'psr/http-message'] as $dependency) {
            $this->assertArrayHasKey($dependency, $rootComposer['require']);
            $this->assertSame($rootComposer['require'][$dependency], $composer['require'][$dependency]);
        }

        foreach ([
            'algolia/algoliasearch-client-php',
            'meilisearch/meilisearch-php',
            'typesense/typesense-php',
        ] as $dependency) {
            $this->assertArrayHasKey($dependency, $composer['suggest']);
            $this->assertArrayNotHasKey($dependency, $composer['require']);
        }
    }
}
