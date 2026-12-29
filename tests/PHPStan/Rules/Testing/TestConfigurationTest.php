<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;

use function array_map;
use function dirname;

class TestConfigurationTest extends PHPStanTestCase
{
    public function testTestAnalysisReportsRemovedCallsAndFiltersUnrelatedSourceRules(): void
    {
        // PHPStanTestCase's default level would also register the rule through its attribute.
        $root = dirname(__DIR__, 4);
        $files = [__DIR__ . '/data/removed-helpers.php'];
        $container = (new ContainerFactory($root))->create(
            self::getContainer()->getParameter('tmpDir'),
            [$root . '/src/phpstan/extension.neon', $root . '/src/phpstan/tests.neon'],
            $files,
            [$root],
        );

        try {
            $container->getService('pathRoutingParser')->setAnalysedFiles($files);
            $errors = $container->getByType(Analyser::class)->analyse($files, null, null, true)->getErrors();
        } finally {
            ContainerFactory::postInitializeContainer(self::getContainer());
        }

        $this->assertSame([10, 18, 19, 20, 21, 34, 35, 36, 37, 38, 49, 57, 58, 71, 76, 82, 83, 84], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('throw_if() was removed. Use an if statement', $errors[3]->getMessage());

        $this->assertStringContainsString('Use acquire()', $errors[5]->getMessage());
        $this->assertStringContainsString('release()', $errors[8]->getMessage());
        $this->assertStringContainsString('wasSkippedDueToOverlapping()', $errors[9]->getMessage());

        $this->assertStringContainsString('totalProcessCount()', $errors[10]->getMessage());
        $this->assertStringContainsString('Pass lockSeconds', $errors[11]->getMessage());
        $this->assertStringContainsString('supportsFlushingLocks()', $errors[13]->getMessage());

        $this->assertStringContainsString('staleWhileRevalidate()', $errors[15]->getMessage());
        $this->assertStringContainsString('staleWhileRevalidateNullable()', $errors[16]->getMessage());

        foreach ($errors as $error) {
            $this->assertSame($error->getLine() === 58 ? 'hypervel.extraArguments' : 'hypervel.removedMethod', $error->getIdentifier());
        }
    }
}
