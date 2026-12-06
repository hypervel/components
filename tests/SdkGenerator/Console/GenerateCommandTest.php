<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Console\Application;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\Tests\SdkGenerator\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

use function dirname;
use function glob;
use function json_encode;
use function str_replace;
use function strpos;

class GenerateCommandTest extends TestCase
{
    public function testDryRunDiffGenerationAndCheckUseDistinctExitCodes(): void
    {
        $directory = $this->component('service');
        $command = $this->command();
        $this->assertSame(0, $command->execute(['definition' => [$directory], '--dry-run' => true, '--diff' => true]));
        $this->assertStringContainsString('--- /dev/null', $command->getDisplay());
        $this->assertStringContainsString('1 selected, 0 skipped', $command->getDisplay());
        $this->assertStringContainsString('OpenAPI 3.1.0, API provider-1', $command->getDisplay());
        $this->assertDirectoryDoesNotExist($directory . '/generated');
        $this->assertSame(1, $command->execute(['definition' => [$directory], '--check' => true]));
        $this->assertDirectoryDoesNotExist($directory . '/generated');
        $this->assertSame(0, $command->execute(['definition' => [$directory]]));
        $this->assertSame(0, $command->execute(['definition' => [$directory], '--check' => true]));
        $this->files->put($directory . '/generated/.untracked', 'manual');
        $this->assertSame(2, $command->execute(['definition' => [$directory], '--check' => true]));
        $this->assertStringContainsString('untracked', $command->getDisplay());
        $this->assertSame([], glob($directory . '/.generated.hypervel-sdk-stage-*'));
    }

    public function testOnlyIsDiagnosticAndCannotBeUsedForCheck(): void
    {
        $directory = $this->component('service');
        $command = $this->command();
        $this->assertSame(0, $command->execute(['definition' => [$directory], '--only' => 'get*', '--diff' => true]));
        $this->assertStringContainsString('unused-policy and naming checks did not run', $command->getDisplay());
        $this->assertStringNotContainsString('.hypervel-sdk.json', $command->getDisplay());
        $this->assertDirectoryDoesNotExist($directory . '/generated');
        $this->assertSame(2, $command->execute(['definition' => [$directory], '--only' => 'get*', '--check' => true]));
        $this->assertStringContainsString('cannot be combined', $command->getDisplay());
        $this->assertSame(2, $command->execute(['definition' => [$directory], '--only' => 'missing']));
        $this->assertStringContainsString('matches no selected operation', $command->getDisplay());
    }

    public function testDefinitionsAreSortedAndAnInvalidLaterSourcePreservesEveryInstalledTree(): void
    {
        $first = $this->component('alpha');
        $last = $this->component('zeta');
        $command = $this->command();
        $arguments = ['definition' => [$last, $first]];
        $this->assertSame(0, $command->execute($arguments));
        $this->assertLessThan(strpos($command->getDisplay(), $last . '/sdk.php'), strpos($command->getDisplay(), $first . '/sdk.php'));
        $before = $this->files->get($first . '/generated/.hypervel-sdk.json');
        $this->files->append($first . '/sdk.php', "\n// changed definition\n");
        $this->files->put($last . '/api.yaml', 'malformed: [');
        $this->assertSame(2, $command->execute($arguments));
        $this->assertSame($before, $this->files->get($first . '/generated/.hypervel-sdk.json'));
        $this->assertSame([], glob($first . '/.generated.hypervel-sdk-stage-*'));
        $this->assertSame([], glob($last . '/.generated.hypervel-sdk-stage-*'));
    }

    public function testDuplicateAndNestedOutputTargetsAreRejectedBeforeStaging(): void
    {
        $directory = $this->component('service');
        $command = $this->command();
        $this->assertSame(2, $command->execute(['definition' => [$directory, $directory . '/sdk.php']]));
        $this->assertStringContainsString('overlaps', $command->getDisplay());
        $nested = $this->component('service/generated/child');
        $this->assertSame(2, $command->execute(['definition' => [$directory, $nested]]));
        $this->assertStringContainsString('overlaps', $command->getDisplay());
        $this->assertSame([], glob($directory . '/.generated.hypervel-sdk-stage-*'));
    }

    public function testLaterInstallFailureNamesTheEarlierSuccessfulTarget(): void
    {
        $first = $this->component('alpha');
        $last = $this->component('zeta');
        $files = new class($last) extends Filesystem {
            /**
             * Select the later target whose installation will fail.
             */
            public function __construct(private string $last)
            {
            }

            /**
             * Fail the later rename without changing generation or earlier installation.
             */
            public function move(string $path, string $target): bool
            {
                if ($target === $this->last . '/generated') {
                    throw new RuntimeException('simulated disk failure');
                }

                return parent::move($path, $target);
            }
        };
        $command = $this->command($files);
        $this->assertSame(2, $command->execute(['definition' => [$last, $first]]));
        $this->assertStringContainsString('simulated disk failure', $command->getDisplay());
        $this->assertStringContainsString('Previously installed output remains valid: ' . $first . '/generated', $command->getDisplay());
        $this->assertFileExists($first . '/generated/.hypervel-sdk.json');
        $this->assertDirectoryDoesNotExist($last . '/generated');
        $this->assertSame([], glob($last . '/.generated.hypervel-sdk-stage-*'));
    }

    public function testBinaryLoadsYamlAndReferencesWithOnlyComposerAutoloading(): void
    {
        $directory = $this->component('standalone');
        $binary = dirname(__DIR__, 3) . '/src/sdk-generator/bin/hypervel-sdk';
        $this->files->put($directory . '/sdk.php', str_replace('<?php', "<?php if (defined('BASE_PATH')) { throw new \\LogicException('Application bootstrap detected'); }", $this->files->get($directory . '/sdk.php')));
        $process = new Process([PHP_BINARY, $binary, 'generate'], $directory);

        $this->assertSame(0, $process->run(), $process->getErrorOutput() . $process->getOutput());
        $this->assertFileExists($directory . '/generated/.hypervel-sdk.json');
        $process = new Process([PHP_BINARY, $binary, 'generate', '--check'], $directory);
        $this->assertSame(0, $process->run(), $process->getErrorOutput() . $process->getOutput());
        $process = new Process([PHP_BINARY, $binary, 'generate', 'missing.php'], $directory);
        $this->assertSame(2, $process->run());
        $this->assertStringContainsString('missing.php', $process->getErrorOutput());

        foreach ([['--chekc'], ['--only']] as $arguments) {
            $process = new Process([PHP_BINARY, $binary, 'generate', ...$arguments], $directory);
            $this->assertSame(2, $process->run());
            $this->assertStringStartsWith('Error: ', $process->getErrorOutput());
        }
    }

    /**
     * Use Symfony's command harness without framework application boot.
     */
    private function command(?Filesystem $files = null): CommandTester
    {
        $files ??= $this->files;

        return new CommandTester((new Application($this->sdkGenerator($files), new OutputManager($files)))->find('generate'));
    }

    /**
     * Write a complete local YAML component with a lazily loaded response file.
     */
    private function component(string $name): string
    {
        $directory = $this->tempDir . '/' . $name;
        $this->files->ensureDirectoryExists($directory);
        $this->files->put($directory . '/sdk.php', "<?php return \\Hypervel\\SdkGenerator\\SdkDefinition::make('api.yaml', 'Test\\Sdk');");
        $this->files->put($directory . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Test\Sdk\\' => ['src/', 'generated/']]],
            'require' => ['php' => '^8.4', 'hypervel/data' => '^0.4', 'hypervel/saloon' => '^0.4', 'hypervel/support' => '^0.4'],
        ], JSON_THROW_ON_ERROR));
        $this->files->put($directory . '/api.yaml', "openapi: 3.1.0\ninfo: {title: CLI, version: provider-1}\npaths:\n  /items:\n    get:\n      operationId: getItems\n      responses:\n        '204': {\$ref: response.yaml}\n");
        $this->files->put($directory . '/response.yaml', "description: Ready\n");

        return $directory;
    }
}
