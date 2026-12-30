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

    public function testReportsDiscardedResultsRemovedCallsAndExtraArguments(): void
    {
        $errors = $this->analyseFixture('test-configuration.php', withExtension: false);

        $this->assertCount(3, $errors);
        $this->assertSame('method.resultDiscarded', $errors[0]->getIdentifier());
        $this->assertSame(16, $errors[0]->getLine());
        $this->assertSame('hypervel.removedMethod', $errors[1]->getIdentifier());
        $this->assertStringContainsString('Hypervel\Testbench\artisan()', $errors[1]->getMessage());
        $this->assertSame('hypervel.extraArguments', $errors[2]->getIdentifier());
        $this->assertStringContainsString('assertNotFound()', $errors[2]->getMessage());
    }

    public function testTestAnalysisReportsRemovedCallsAndFiltersUnrelatedSourceRules(): void
    {
        $errors = $this->analyseFixture('removed-helpers.php', withExtension: true);

        $this->assertSame([10, 18, 19, 20, 21, 34, 35, 36, 37, 38, 49, 57, 58, 59, 66, 67, 76, 77, 78, 79, 80, 81], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('throw_if() was removed. Use an if statement', $errors[3]->getMessage());

        $this->assertStringContainsString('Use acquire()', $errors[5]->getMessage());
        $this->assertStringContainsString('release()', $errors[8]->getMessage());
        $this->assertStringContainsString('wasSkippedDueToOverlapping()', $errors[9]->getMessage());

        $this->assertStringContainsString('totalProcessCount()', $errors[10]->getMessage());
        $this->assertStringContainsString('RedisRequirements::clientError', $errors[11]->getMessage());
        $this->assertStringContainsString('hashFieldExpiration: true', $errors[12]->getMessage());
        $this->assertStringContainsString('RedisConnections::usage()', $errors[13]->getMessage());
        $this->assertStringContainsString('Pass lockSeconds', $errors[14]->getMessage());
        $this->assertSame('hypervel.extraArguments', $errors[15]->getIdentifier());
        unset($errors[15]);
        $this->assertStringContainsString('build()', $errors[16]->getMessage());
        $this->assertStringContainsString('build()', $errors[18]->getMessage());
        $this->assertStringContainsString('cache.default', $errors[20]->getMessage());

        foreach ($errors as $error) {
            $this->assertSame('hypervel.removedMethod', $error->getIdentifier());
        }
    }
}
