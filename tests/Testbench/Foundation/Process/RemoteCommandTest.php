<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Process;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Concerns\Database\InteractsWithSqliteDatabaseFile;
use Hypervel\Testbench\Foundation\Process\ProcessDecorator;
use Hypervel\Testbench\Foundation\Process\ProcessResult;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;
use Stringable;
use Symfony\Component\Process\Process as SymfonyProcess;

use function array_key_exists;
use function array_keys;
use function base64_encode;
use function getenv;
use function hash_hmac;
use function Hypervel\Testbench\remote;
use function json_decode;
use function json_encode;
use function putenv;

#[WithConfig('app.key', 'SECXIvnK5r28GVIWUAxmbBSjTsmF')]
class RemoteCommandTest extends TestCase
{
    use InteractsWithSqliteDatabaseFile;

    /**
     * The assertions to run once the test case has been torn down.
     */
    private ?Closure $afterTearDown = null;

    /**
     * Clean up the test environment.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->afterTearDown !== null) {
            ($this->afterTearDown)();
        }
    }

    #[Test]
    public function itCanCallRemoteAndGetCurrentVersion(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $process = remote(['--version', '--no-ansi']);
            $result = $process->mustRun();

            $this->assertInstanceOf(ProcessDecorator::class, $process);
            $this->assertInstanceOf(ProcessResult::class, $result);
            $this->assertSame('Hypervel Framework ' . Application::VERSION . PHP_EOL, $process->getOutput());
            $this->assertSame('Hypervel Framework ' . Application::VERSION . PHP_EOL, $result->output());
        });
    }

    #[Test]
    public function itCanCallRemoteUsingASerializedClosure(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $process = remote(static fn () => 1 + 1);
            $result = $process->mustRun();

            $this->assertInstanceOf(ProcessDecorator::class, $process);
            $this->assertInstanceOf(ProcessResult::class, $result);
            $encoded = base64_encode('{"successful":true,"result":"aToyOw=="}');
            $signature = hash_hmac('sha256', $encoded, $this->processEnvironment($process)['HYPERVEL_CONCURRENCY_HMAC_KEY']);
            $this->assertSame("\n@@HYPERVEL-CONCURRENCY-V1@@{$encoded}@@{$signature}@@\n", $process->getOutput());
            $this->assertSame(2, $result->output());
        });
    }

    #[Test]
    public function itCanReturnBinaryDataFromASerializedClosure(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $result = remote(static fn () => "binary-\xFF\x00\x8B")->mustRun();

            $this->assertSame("binary-\xFF\x00\x8B", $result->output());
        });
    }

    #[Test]
    public function itCanPassQuotedArgumentsInStringCommands(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $process = remote('about --json --only="environment"')->mustRun();

            /** @var array<string, mixed> $output */
            $output = json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(['environment'], array_keys($output));
        });
    }

    #[Test]
    public function itDoesNotForwardTheParentRuntimeCopyToServeCommands(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $serveCommands = [
                'serve --help',
                '--no-ansi serve --help',
                '--env workbench serve --help',
                ['--no-ansi', 'serve', '--help'],
            ];

            // Values this process inherited from a parent remote process must be removed.
            $this->withInheritedEnvironment([
                'TESTBENCH_BASE_PATH' => BASE_PATH,
                'TESTBENCH_RUNTIME_COPY' => '(true)',
            ], function () use ($serveCommands): void {
                foreach ($serveCommands as $serveCommand) {
                    $environment = $this->processEnvironment(remote($serveCommand));
                    $description = 'Forwarded the parent runtime copy to ' . json_encode($serveCommand) . '.';

                    $this->assertFalse($environment['TESTBENCH_BASE_PATH'], $description);
                    $this->assertFalse($environment['TESTBENCH_RUNTIME_COPY'], $description);
                }
            });

            $aboutEnvironment = $this->processEnvironment(remote('about --json'));

            $this->assertSame(BASE_PATH, $aboutEnvironment['TESTBENCH_BASE_PATH'] ?? null);
            $this->assertSame('(true)', $aboutEnvironment['TESTBENCH_RUNTIME_COPY']);
        });
    }

    #[Test]
    public function itForwardsTheRootDiscoveryDecisionOnlyToChildrenSharingTheRuntime(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $this->withInheritedEnvironment(['TESTBENCH_PACKAGE_TESTER' => null], function (): void {
                // An explicit false keeps a root-off decision; Process removes false values.
                $this->assertSame('false', $this->processEnvironment(remote('about --json'))['TESTBENCH_DISCOVERS_ROOT_PACKAGE']);
                $this->assertFalse($this->processEnvironment(remote('serve --help'))['TESTBENCH_DISCOVERS_ROOT_PACKAGE']);
            });

            $this->withInheritedEnvironment(['TESTBENCH_PACKAGE_TESTER' => '(true)'], function (): void {
                $this->assertSame('true', $this->processEnvironment(remote('about --json'))['TESTBENCH_DISCOVERS_ROOT_PACKAGE']);
            });
        });
    }

    #[Test]
    public function itOnlyMarksABasePathItKnowsIsADisposableCopy(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $runtimePath = new ReflectionProperty(Bootstrapper::class, 'runtimePath');
            $ownedRuntimePath = $runtimePath->getValue();

            $this->withInheritedEnvironment(['TESTBENCH_RUNTIME_COPY' => '(true)'], function () use ($runtimePath, $ownedRuntimePath): void {
                // A caller-supplied path has no known origin, whatever this process inherited.
                $environment = $this->processEnvironment(remote('about --json', ['TESTBENCH_BASE_PATH' => BASE_PATH]));

                $this->assertSame(BASE_PATH, $environment['TESTBENCH_BASE_PATH']);
                $this->assertFalse($environment['TESTBENCH_RUNTIME_COPY']);

                // A base path this process neither created nor borrowed as a copy is persistent.
                $runtimePath->setValue(null, null);

                try {
                    $this->assertFalse($this->processEnvironment(remote('about --json'))['TESTBENCH_RUNTIME_COPY']);

                    // A remote child passes on the copy it borrowed from its parent.
                    $this->withInheritedEnvironment([
                        'TESTBENCH_PACKAGE_REMOTE' => '(true)',
                        'TESTBENCH_BASE_PATH' => BASE_PATH,
                    ], function (): void {
                        $this->assertSame('(true)', $this->processEnvironment(remote('about --json'))['TESTBENCH_RUNTIME_COPY']);
                    });
                } finally {
                    $runtimePath->setValue(null, $ownedRuntimePath);
                }
            });
        });
    }

    #[Test]
    public function itRestoresThePackageManifestAfterRemoteCommands(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $files = new Filesystem;
            $path = $this->app->getCachedPackagesPath();
            // This must match the baseline captured by the base TestCase earlier in setUp.
            $existed = $files->isFile($path);
            $contents = $existed ? $files->get($path) : '';

            // The base TestCase restores the manifest while the application is
            // destroyed, so check it once teardown has finished.
            $this->afterTearDown = function () use ($files, $path, $existed, $contents): void {
                if ($existed) {
                    $this->assertFileExists($path);
                    $this->assertSame($contents, $files->get($path));
                } else {
                    $this->assertFileDoesNotExist($path);
                }
            };

            // Force the child to build the manifest instead of reusing the baseline cache.
            if ($files->isFile($path)) {
                $this->assertTrue($files->delete($path));
            }

            remote('about --json')->mustRun();

            $this->assertFileExists($path);

            // Exercise restoration deterministically even when the child's
            // rebuilt manifest matches the captured baseline byte-for-byte.
            $probe = "<?php\n\nreturn ['__testbench_manifest_probe__' => true];\n";
            $files->replace($path, $probe);

            $this->assertSame($probe, $files->get($path));
        });
    }

    /**
     * Run the callback with the given inherited values, restoring the originals afterwards.
     *
     * A null value removes an inherited variable, such as one a package:test worker received.
     *
     * @param array<string, null|string> $values
     * @param Closure(): void $callback
     */
    private function withInheritedEnvironment(array $values, Closure $callback): void
    {
        $originals = [];

        foreach ($values as $key => $value) {
            $originals[$key] = [
                array_key_exists($key, $_SERVER),
                $_SERVER[$key] ?? null,
                array_key_exists($key, $_ENV),
                $_ENV[$key] ?? null,
                getenv($key),
            ];

            if ($value === null) {
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        try {
            $callback();
        } finally {
            foreach ($originals as $key => [$existedInServer, $server, $existedInEnvironment, $environment, $process]) {
                unset($_SERVER[$key], $_ENV[$key]);

                if ($existedInServer) {
                    $_SERVER[$key] = $server;
                }

                if ($existedInEnvironment) {
                    $_ENV[$key] = $environment;
                }

                if ($process !== false) {
                    putenv("{$key}={$process}");
                }
            }
        }
    }

    /**
     * Get the configured environment variables for the wrapped Symfony process.
     *
     * @return array<string, null|false|string|Stringable>
     */
    private function processEnvironment(ProcessDecorator $process): array
    {
        $reflection = new ReflectionClass($process);
        $property = $reflection->getProperty('process');
        /** @var SymfonyProcess $symfonyProcess */
        $symfonyProcess = $property->getValue($process);

        return $symfonyProcess->getEnv();
    }
}
