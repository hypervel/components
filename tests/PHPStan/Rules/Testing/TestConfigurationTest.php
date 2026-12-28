<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use PHPStan\Analyser\Analyser;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;

use function dirname;

class TestConfigurationTest extends PHPStanTestCase
{
    public function testOnlyTestDiagnosticsSurviveTheCombinedConfiguration(): void
    {
        // PHPStanTestCase adds level 8, which enables the discard rule even if tests.neon omits it.
        $root = dirname(__DIR__, 4);
        $files = [__DIR__ . '/data/test-configuration.php'];
        $container = (new ContainerFactory($root))->create(
            self::getContainer()->getParameter('tmpDir'),
            [$root . '/src/phpstan/extension.neon', $root . '/src/phpstan/tests.neon'],
            $files,
            [$root],
        );

        try {
            $container->getService('pathRoutingParser')->setAnalysedFiles($files);
            $analyser = $container->getByType(Analyser::class);
            $errors = $analyser->analyse($files, null, null, true)->getErrors();
        } finally {
            ContainerFactory::postInitializeContainer(self::getContainer());
        }

        $this->assertCount(2, $errors);
        $this->assertSame('method.resultDiscarded', $errors[0]->getIdentifier());
        $this->assertSame(16, $errors[0]->getLine());
        $this->assertSame('hypervel.removedMethod', $errors[1]->getIdentifier());
        $this->assertStringContainsString('Hypervel\Testbench\artisan()', $errors[1]->getMessage());
    }
}
