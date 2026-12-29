<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;

use function array_map;
use function array_pop;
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

        $this->assertSame([10, 18, 19, 20, 21, 34, 35, 36, 37, 38, 49, 57, 58, 59, 66, 67], array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertStringContainsString('throw_if() was removed. Use an if statement', $errors[3]->getMessage());

        $this->assertStringContainsString('Use acquire()', $errors[5]->getMessage());
        $this->assertStringContainsString('release()', $errors[8]->getMessage());
        $this->assertStringContainsString('wasSkippedDueToOverlapping()', $errors[9]->getMessage());

        $this->assertStringContainsString('totalProcessCount()', $errors[10]->getMessage());
        $this->assertStringContainsString('RedisRequirements::clientError', $errors[11]->getMessage());
        $this->assertStringContainsString('hashFieldExpiration: true', $errors[12]->getMessage());
        $this->assertStringContainsString('RedisConnections::usage()', $errors[13]->getMessage());
        $this->assertStringContainsString('Pass lockSeconds', $errors[14]->getMessage());
        $this->assertSame('hypervel.extraArguments', array_pop($errors)->getIdentifier());

        foreach ($errors as $error) {
            $this->assertSame('hypervel.removedMethod', $error->getIdentifier());
        }
    }
}
