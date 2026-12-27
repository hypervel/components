<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope;

use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Tests\TestCase;
use JsonException;

use function file_get_contents;
use function json_decode;

class PackageMetadataTest extends TestCase
{
    /**
     * Ensure split-package dependencies match the monorepo constraints.
     *
     * @throws JsonException
     */
    public function testDirectDependenciesAndProviderAreDeclared(): void
    {
        $composer = json_decode(
            file_get_contents(__DIR__ . '/../../src/telescope/composer.json'),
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

        $hypervelDependencies = [
            'hypervel/attributes',
            'hypervel/auth',
            'hypervel/broadcasting',
            'hypervel/bus',
            'hypervel/cache',
            'hypervel/collections',
            'hypervel/console',
            'hypervel/container',
            'hypervel/context',
            'hypervel/contracts',
            'hypervel/coroutine',
            'hypervel/database',
            'hypervel/di',
            'hypervel/events',
            'hypervel/filesystem',
            'hypervel/foundation',
            'hypervel/http',
            'hypervel/http-server',
            'hypervel/log',
            'hypervel/mail',
            'hypervel/notifications',
            'hypervel/queue',
            'hypervel/redis',
            'hypervel/reflection',
            'hypervel/sentinel',
            'hypervel/support',
            'hypervel/view',
        ];
        $externalDependencies = [
            'ext-mbstring',
            'ext-pdo',
            'hypervel/guzzle',
            'hypervel/guzzle-promises',
            'nesbot/carbon',
            'psr/http-message',
            'psr/log',
            'symfony/console',
            'symfony/http-foundation',
            'symfony/http-kernel',
            'symfony/mime',
            'symfony/var-dumper',
        ];

        $this->assertSame('^8.5', $composer['require']['php']);

        foreach ($hypervelDependencies as $dependency) {
            $this->assertArrayHasKey($dependency, $composer['require']);
            $this->assertArrayHasKey($dependency, $rootComposer['replace']);
            $this->assertSame('^0.4', $composer['require'][$dependency]);
            $this->assertSame('self.version', $rootComposer['replace'][$dependency]);
        }

        foreach ($externalDependencies as $dependency) {
            $this->assertArrayHasKey($dependency, $rootComposer['require']);
            $this->assertArrayHasKey($dependency, $composer['require']);
            $this->assertSame($rootComposer['require'][$dependency], $composer['require'][$dependency]);
        }

        $this->assertArrayNotHasKey('hypervel/server', $composer['require']);
        $this->assertSame(
            [TelescopeServiceProvider::class],
            $composer['extra']['hypervel']['providers'],
        );
        $this->assertContains(
            TelescopeServiceProvider::class,
            $rootComposer['extra']['hypervel']['providers'],
        );
    }
}
