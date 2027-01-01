<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;

use function array_map;
use function array_slice;
use function dirname;
use function range;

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

    public function testIterationHints(): void
    {
        $errors = $this->analyseFixture('iteration.php', withExtension: false);

        $this->assertSame([12, 13, 14, 17, 20, 21, 22, 24, 25], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('lazyById()', $errors[1]->getMessage());
        $this->assertStringContainsString('foreach and break', $errors[3]->getMessage());
    }

    public function testModelWritesAndEventDispatch(): void
    {
        $errors = $this->analyseFixture('model-events.php', withExtension: false);

        $this->assertSame(range(14, 27), array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('getConnection()->transaction', $errors[0]->getMessage());
        $this->assertStringContainsString('dispatchBefore()', $errors[3]->getMessage());
        $this->assertStringContainsString('after-commit event', $errors[5]->getMessage());
        foreach (array_slice($errors, 10) as $error) {
            $this->assertSame('hypervel.extraArguments', $error->getIdentifier());
        }
    }

    public function testTestAnalysisReportsRemovedCallsAndFiltersUnrelatedSourceRules(): void
    {
        $errors = $this->analyseFixture('removed-helpers.php', withExtension: true);

        $this->assertSame([10, 18, 19, 20, 21, 34, 35, 36, 37, 38, 49, 57, 58, 59, 66, 67, 80, 85, 91, 92, 93, 98, 99, 100, 101, 102, 103, 104, 105, 106, 119, 120, 121, 122, 123, 124, 135, 136, 137, 147, 148, 149, 150, 151, 152, 153, 163, 164], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('throw_if() was removed. Use an if statement', $errors[3]->getMessage());

        $this->assertStringContainsString('Use acquire()', $errors[5]->getMessage());
        $this->assertStringContainsString('release()', $errors[8]->getMessage());
        $this->assertStringContainsString('wasSkippedDueToOverlapping()', $errors[9]->getMessage());

        $this->assertStringContainsString('totalProcessCount()', $errors[10]->getMessage());
        $this->assertStringContainsString('RedisRequirements::clientError', $errors[11]->getMessage());
        $this->assertStringContainsString('hashFieldExpiration: true', $errors[12]->getMessage());
        $this->assertStringContainsString('RedisConnections::resolve()', $errors[13]->getMessage());
        $this->assertStringContainsString('Pass lockSeconds', $errors[14]->getMessage());
        $this->assertStringContainsString('supportsFlushingLocks()', $errors[16]->getMessage());

        $this->assertStringContainsString('staleWhileRevalidate()', $errors[18]->getMessage());
        $this->assertStringContainsString('staleWhileRevalidateNullable()', $errors[19]->getMessage());
        $this->assertStringContainsString('build()', $errors[21]->getMessage());
        $this->assertStringContainsString('build()', $errors[23]->getMessage());
        $this->assertStringContainsString('cache.default', $errors[25]->getMessage());
        $this->assertStringContainsString('store()', $errors[27]->getMessage());

        $this->assertStringContainsString('cache.coordination_store', $errors[31]->getMessage());
        $this->assertStringContainsString('fixable()', $errors[34]->getMessage());
        $this->assertStringContainsString('DB::transaction()', $errors[36]->getMessage());

        foreach ($errors as $error) {
            $this->assertSame($error->getLine() === 67 ? 'hypervel.extraArguments' : 'hypervel.removedMethod', $error->getIdentifier());
        }
    }
}
