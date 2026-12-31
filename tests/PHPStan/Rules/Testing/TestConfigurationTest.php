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
    /** @return list<Error> */
    private function analyseFixture(string $fixture, bool $withExtension): array
    {
        // PHPStanTestCase adds level 8 rules even when tests.neon omits them.
        $root = dirname(__DIR__, 4);
        $files = [__DIR__ . '/data/' . $fixture];
        $container = (new ContainerFactory($root))->create(
            self::getContainer()->getParameter('tmpDir'),
            $withExtension
                ? [$root . '/src/phpstan/extension.neon', $root . '/src/phpstan/tests.neon']
                : [$root . '/src/phpstan/tests.neon'],
            $files,
            [$root],
        );

        try {
            $container->getService('pathRoutingParser')->setAnalysedFiles($files);
            return $container->getByType(Analyser::class)->analyse($files, null, null, true)->getErrors();
        } finally {
            ContainerFactory::postInitializeContainer(self::getContainer());
        }
    }

    public function testReportsDiscardedResultsRemovedCallsAndArgumentErrors(): void
    {
        $errors = $this->analyseFixture('test-configuration.php', withExtension: false);

        $this->assertCount(5, $errors);
        $this->assertSame('method.resultDiscarded', $errors[0]->getIdentifier());
        $this->assertSame(17, $errors[0]->getLine());
        $this->assertSame('hypervel.removedMethod', $errors[1]->getIdentifier());
        $this->assertStringContainsString('Hypervel\Testbench\artisan()', $errors[1]->getMessage());
        $this->assertSame('hypervel.extraArguments', $errors[2]->getIdentifier());
        $this->assertStringContainsString('assertNotFound()', $errors[2]->getMessage());
        $this->assertSame('arguments.count', $errors[3]->getIdentifier());
        $this->assertSame('argument.missing', $errors[4]->getIdentifier());
    }

    public function testTestAnalysisReportsRemovedCallsAndFiltersUnrelatedSourceRules(): void
    {
        $errors = $this->analyseFixture('removed-helpers.php', withExtension: true);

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
