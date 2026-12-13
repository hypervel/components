<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures;

use PHPStan\Analyser\Analyser;
use PHPStan\Analyser\Error;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionClass;

use function array_map;
use function dirname;
use function file_put_contents;
use function hash;
use function is_array;
use function is_dir;
use function mkdir;

trait RunsWithNeonOverride
{
    /**
     * Analyze the given file or files using a temporary PHPStan container with overridden parameters.
     *
     * @param list<string>|string $files
     *
     * @return list<Error>
     */
    protected function analyseWithNeonOverride(array|string $files, string $neonOverride, string $tempDir): array
    {
        if (! is_dir($tempDir . '/cache')) {
            mkdir($tempDir . '/cache', 0777, true);
        }

        $fileHelper = $this->getFileHelper();
        $normalizedFiles = array_map(
            static fn (string $file): string => $fileHelper->normalizePath($file),
            is_array($files) ? $files : [$files],
        );

        $overrideFile = $tempDir . '/override-' . hash('xxh128', $neonOverride) . '.neon';
        file_put_contents($overrideFile, $neonOverride);

        $testCaseNeon = dirname((string) (new ReflectionClass(PHPStanTestCase::class))->getFileName()) . '/TestCase.neon';
        $containerFactory = new ContainerFactory(dirname(__DIR__, 3));
        $container = $containerFactory->create(
            $tempDir . '/cache',
            [
                $containerFactory->getConfigDirectory() . '/config.level8.neon',
                $testCaseNeon,
                dirname(__DIR__) . '/Rules/phpstan-rules.neon',
                $overrideFile,
            ],
            [],
        );

        try {
            /** @var Analyser $analyser */
            $analyser = $container->getByType(Analyser::class);

            return $analyser->analyse($normalizedFiles, null, null, true)->getErrors();
        } finally {
            ContainerFactory::postInitializeContainer(self::getContainer());
        }
    }
}
