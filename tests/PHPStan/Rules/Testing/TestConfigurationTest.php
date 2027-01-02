<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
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

        $this->assertCount(8, $errors);
        $this->assertSame('method.resultDiscarded', $errors[0]->getIdentifier());
        $this->assertSame(17, $errors[0]->getLine());
        $this->assertSame('hypervel.removedMethod', $errors[1]->getIdentifier());
        $this->assertStringContainsString('Hypervel\Testbench\artisan()', $errors[1]->getMessage());
        $this->assertSame('hypervel.extraArguments', $errors[2]->getIdentifier());
        $this->assertStringContainsString('assertNotFound()', $errors[2]->getMessage());
        $this->assertSame('arguments.count', $errors[3]->getIdentifier());
        $this->assertSame('argument.missing', $errors[4]->getIdentifier());
        $this->assertSame('hypervel.objectOffsetAccess', $errors[5]->getIdentifier());
        $this->assertSame('hypervel.objectOffsetAccess', $errors[6]->getIdentifier());
        $this->assertSame('hypervel.removedMethod', $errors[7]->getIdentifier());
        $this->assertStringContainsString('json() or viewData()', $errors[5]->getMessage());
        $this->assertStringContainsString('json() or viewData()', $errors[7]->getMessage());
    }

    public function testReportsDoublesCreatedWithoutAnExplicitMode(): void
    {
        $errors = $this->analyseFixture('explicit-double-mode.php', withExtension: false);

        $this->assertSame(['hypervel.implicitDoubleMode'], array_values(array_unique(array_map(static fn (Error $error) => $error->getIdentifier(), $errors))));
    }

    public function testReportsDiagnosticMetadataDeclaredAsAPublicMember(): void
    {
        $errors = $this->analyseFixture('diagnostic-metadata-members.php', withExtension: false);

        $this->assertSame(['hypervel.diagnosticMetadata'], array_map(static fn (Error $error) => $error->getIdentifier(), $errors));
    }

    public function testReportsARemovedClassOnceAtItsImportOrItsQualifiedUse(): void
    {
        $errors = $this->analyseFixture('removed-static-access.php', withExtension: true);
        $removedClasses = array_filter($errors, static fn (Error $error): bool => $error->getIdentifier() === 'hypervel.removedClass');

        $this->assertSame(
            [9, 11, 12, 13, 34, 35, 36, 37, 38],
            array_values(array_map(static fn (Error $error) => $error->getLine(), $removedClasses)),
        );
    }

    public function testTestAnalysisReportsRemovedCallsAndFiltersUnrelatedSourceRules(): void
    {
        $errors = $this->analyseFixture('removed-helpers.php', withExtension: true);

        $this->assertSame([10, 18, 19, 20, 21, 34, 35, 36, 37, 38, 49, 57, 58, 59, 66, 67, 80, 85, 91, 92, 93, 98, 99, 100, 101, 102, 103, 104, 105, 106, 119, 120, 121, 122, 123, 124, 135, 136, 137, 149, 150, 151, 152], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('throw_if() was removed. Use an if statement', $errors[3]->getMessage());

        $this->assertStringContainsString('Use acquire()', $errors[5]->getMessage());
        $this->assertStringContainsString('release()', $errors[8]->getMessage());
        $this->assertStringContainsString('wasSkippedDueToOverlapping()', $errors[9]->getMessage());

        $this->assertStringContainsString('totalProcessCount()', $errors[10]->getMessage());
        $this->assertStringContainsString('RedisRequirements::clientError', $errors[11]->getMessage());
        $this->assertStringContainsString('hashFieldExpiration: true', $errors[12]->getMessage());
        $this->assertStringContainsString('RedisConnections and call resolve()', $errors[13]->getMessage());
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

        $this->assertStringContainsString("outcome's diagnostic property", $errors[40]->getMessage());
        $this->assertStringContainsString('DiagnosticSource::resolve($diagnostic::class).', $errors[41]->getMessage());
        $this->assertStringContainsString('DiagnosticSource::resolve($diagnostic::class)->package', $errors[42]->getMessage());

        foreach ($errors as $error) {
            $this->assertSame($error->getLine() === 67 ? 'hypervel.extraArguments' : 'hypervel.removedMethod', $error->getIdentifier());
        }
    }
}
