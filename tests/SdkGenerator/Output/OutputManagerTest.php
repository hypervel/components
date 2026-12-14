<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Output;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Exceptions\UnsafeOutputException;
use Hypervel\SdkGenerator\Output\Manifest;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_keys;
use function basename;
use function clearstatcache;
use function filemtime;
use function implode;
use function is_dir;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function str_contains;
use function str_repeat;
use function symlink;
use function touch;

class OutputManagerTest extends TestCase
{
    private OutputManager $output;

    /**
     * Create a real component whose output is entirely owned by its manifest.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->packageLayout();
        $this->output = new OutputManager($this->files);
        $this->source();
    }

    public function testFirstInstallAndIdenticalRegenerationPreserveEveryMtime(): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $changes = $this->output->changes($sdk);
        $this->assertContains('created', $changes);
        $this->assertStringContainsString('--- /dev/null', implode('', iterator_to_array($this->output->diff($sdk, $changes))));
        $this->assertTrue($this->output->install($sdk, $changes));
        $this->assertDirectoryDoesNotExist($sdk->stage);

        foreach (array_keys($changes) as $path) {
            touch($sdk->package->output . '/' . $path, 1234567890);
        }

        $again = $this->sdkGenerator()->generate($this->definition());
        $this->assertSame([], $this->output->changes($again));
        $this->assertFalse($this->output->install($again, $this->output->changes($again)));
        $this->assertDirectoryDoesNotExist($again->stage);
        clearstatcache();

        foreach (array_keys($changes) as $path) {
            $this->assertSame(1234567890, filemtime($sdk->package->output . '/' . $path));
        }
    }

    public function testReplacementRemovesStaleFilesAndLeavesHandwrittenCodeUntouched(): void
    {
        $initial = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($initial, $this->output->changes($initial));
        $this->files->makeDirectory($this->tempDir . '/src');
        $this->files->put($this->tempDir . '/src/helper.php', '<?php namespace Test\Sdk; class Helper {}');
        $this->source('fetchItem');
        $next = $this->sdkGenerator()->generate($this->definition());
        $changes = $this->output->changes($next);
        $this->assertSame('deleted', $changes['Requests/Items/GetItem.php']);
        $this->assertSame('created', $changes['Requests/Items/FetchItem.php']);
        $this->assertSame('changed', $changes['Resources/ItemsResource.php']);
        $diff = implode('', iterator_to_array($this->output->diff($next, $changes)));
        $this->assertStringContainsString('+++ /dev/null', $diff);
        $this->assertTrue($this->output->install($next, $changes));
        $this->assertFileDoesNotExist($next->package->output . '/Requests/Items/GetItem.php');
        $this->assertFileExists($next->package->output . '/Requests/Items/FetchItem.php');
        $this->assertSame('<?php namespace Test\Sdk; class Helper {}', $this->files->get($this->tempDir . '/src/helper.php'));
        $this->assertDirectoryDoesNotExist($this->tempDir . '/.generated.hypervel-sdk-backup');
    }

    public function testPartialDiffOmitsManifestAndUnselectedDeletions(): void
    {
        $this->source(two: true);
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $partial = $this->sdkGenerator()->generate($this->definition(), 'get*');
        $changes = $this->output->changes($partial);

        $this->assertArrayNotHasKey(Manifest::FILE, $changes);
        $this->assertNotContains('deleted', $changes);
        $this->assertFileExists($partial->package->output . '/Requests/Other/Other.php');
        $this->output->discard($partial->stage);
    }

    #[DataProvider('ownershipChanges')]
    public function testEditedMissingAndUntrackedFilesRefuseReplacement(string $change): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $path = $sdk->package->output . '/Requests/Items/GetItem.php';

        match ($change) {
            'edited' => $this->files->append($path, '// handwritten'),
            'missing' => $this->files->delete($path),
            'untracked' => $this->files->put($sdk->package->output . '/.extra', 'keep me'),
        };

        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage('Modified, missing or untracked');
        $this->sdkGenerator()->generate($this->definition());
    }

    /**
     * Cover each file-set or hash mismatch that would otherwise lose local work.
     */
    public static function ownershipChanges(): iterable
    {
        yield ['edited'];
        yield ['missing'];
        yield ['untracked'];
    }

    #[DataProvider('manifestFailures')]
    public function testInvalidManifestsRefuseReplacement(string $field, mixed $value, string $error): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $manifest = json_decode($sdk->manifest->json());
        $manifest->{$field} = $value;
        $this->files->put($sdk->package->output . '/' . Manifest::FILE, json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage($error);
        $this->sdkGenerator()->generate($this->definition());
    }

    /**
     * Cover unsupported versions, unsafe paths and malformed ownership records.
     */
    public static function manifestFailures(): iterable
    {
        yield 'version' => ['manifestVersion', 2, 'compatible generator'];
        yield 'target' => ['output', '../other', 'output target'];
        yield 'traversal' => ['files', (object) ['../outside.php' => str_repeat('0', 32)], 'path or checksum'];
        yield 'file shape' => ['files', [], 'structure'];
        yield 'checksum' => ['files', (object) ['Example.php' => 'bad'], 'path or checksum'];
    }

    public function testUnownedNonEmptyDirectoryIsRefusedButEmptyDirectoryCanBeAdopted(): void
    {
        $this->files->makeDirectory($this->tempDir . '/generated');
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->discard($sdk->stage);
        $this->files->makeDirectory($this->tempDir . '/generated/empty');
        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage('has no generator manifest');
        $this->sdkGenerator()->generate($this->definition());
    }

    public function testGeneratedSymlinkIsRefusedWithoutTouchingItsTarget(): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $this->files->put($this->tempDir . '/keep.txt', 'keep');
        symlink($this->tempDir . '/keep.txt', $sdk->package->output . '/linked.php');
        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage('symlink');

        try {
            $this->output->validate($sdk->package);
        } finally {
            $this->assertSame('keep', $this->files->get($this->tempDir . '/keep.txt'));
        }
    }

    public function testInterruptedBackupIsRefusedWithRecoveryInstructions(): void
    {
        $this->files->makeDirectory($this->tempDir . '/.generated.hypervel-sdk-backup');
        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage('Restore it');
        $this->sdkGenerator()->generate($this->definition());
    }

    public function testOutputRootSymlinkIsRefusedBeforeItsContentsAreScanned(): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $saved = $this->tempDir . '/saved';
        $this->files->move($sdk->package->output, $saved);
        symlink($saved, $sdk->package->output);
        $this->expectException(UnsafeOutputException::class);
        $this->expectExceptionMessage('not a symlink');

        $this->output->validate($sdk->package);
    }

    public function testInstallFailureRestoresThePreviousDirectoryAndRemovesStage(): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $before = $this->output->validate($this->definition()->package);
        $this->source('fetchItem');
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $failure = new RuntimeException('simulated rename failure');
        $files = new class($failure) extends Filesystem {
            /**
             * Fail only the stage-to-target rename, leaving recovery operational.
             */
            public function __construct(private RuntimeException $failure)
            {
            }

            /**
             * Exercise the transaction through its real filesystem dependency.
             */
            public function move(string $path, string $target): bool
            {
                if (str_contains($path, '.hypervel-sdk-stage-')) {
                    throw $this->failure;
                }

                return parent::move($path, $target);
            }
        };

        try {
            (new OutputManager($files))->install($sdk, $this->output->changes($sdk));
            $this->fail('The failed rename was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($before, $this->output->validate($sdk->package));
        $this->assertDirectoryDoesNotExist($sdk->stage);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/.generated.hypervel-sdk-backup');
    }

    public function testInstallationRestoresAnEditMadeAfterTheDiffWasCalculated(): void
    {
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($sdk, $this->output->changes($sdk));
        $this->source('fetchItem');
        $sdk = $this->sdkGenerator()->generate($this->definition());
        $changes = $this->output->changes($sdk);
        $file = $sdk->package->output . '/notes.txt';
        $this->files->put($file, 'keep this edit');

        try {
            $this->output->install($sdk, $changes);
            $this->fail('An intervening edit must prevent replacement.');
        } catch (UnsafeOutputException $exception) {
            $this->assertStringContainsString('notes.txt', $exception->getMessage());
        }

        $this->assertSame('keep this edit', $this->files->get($file));
        $this->assertDirectoryDoesNotExist($sdk->stage);
    }

    public function testAStaleGenerationPreservesTheSdkInstalledInTheMeantime(): void
    {
        $stale = $this->sdkGenerator()->generate($this->definition());
        $changes = $this->output->changes($stale);
        $this->source('fetchItem');
        $current = $this->sdkGenerator()->generate($this->definition());
        $this->output->install($current, $this->output->changes($current));

        try {
            $this->output->install($stale, $changes);
            $this->fail('A stale generation must preserve the installed SDK.');
        } catch (UnsafeOutputException $exception) {
            $this->assertStringContainsString('changed during generation', $exception->getMessage());
        }

        $this->assertSame([], $this->output->changes($current));
    }

    public function testManifestRecordsOriginalReferencedBytesAndAppliedCorrections(): void
    {
        $this->files->put($this->tempDir . '/response.yaml', "description: Ready\n");
        $this->writeDocument('api.json', [
            'openapi' => '3.1.2', 'info' => ['title' => 'Output', 'version' => 'provider-2'],
            'paths' => ['/items' => ['get' => ['operationId' => 'getItem', 'responses' => ['204' => ['$ref' => 'response.yaml']]]]],
        ]);
        $source = OpenApiSource::file('api.json')->revision('release-2')
            ->patch(SpecPatch::replace('/description', 'Ready', 'Finished', 'Correct response description'), file: 'response.yaml');
        $definition = SdkDefinition::make($source, 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $sdk = $this->sdkGenerator()->generate($definition);
        $manifest = json_decode($sdk->manifest->json(), true);

        $this->assertSame('3.1.2', $manifest['sources'][0]['openapiVersion']);
        $this->assertSame('provider-2', $manifest['sources'][0]['apiVersion']);
        $this->assertSame('release-2', $manifest['sources'][0]['revision']);
        $this->assertSame(hash_file('xxh128', $this->tempDir . '/response.yaml'), $manifest['sources'][0]['documents']['response.yaml']);
        $this->assertSame('Correct response description', $manifest['patches'][0]['description']);
        $this->assertSame('response.yaml', $manifest['patches'][0]['file']);
        $this->assertSame('replace', $manifest['patches'][0]['operation']);
        $this->assertSame($definition->package->requirements, $manifest['requirements']);
    }

    #[DataProvider('installationStates')]
    public function testInstalledManifestReadFailureRestoresPriorState(bool $existing): void
    {
        $definition = $this->definition();

        if ($existing) {
            $sdk = $this->sdkGenerator()->generate($definition);
            $this->output->install($sdk, $this->output->changes($sdk));
        }

        $before = $this->output->validate($definition->package);
        $this->source('fetchItem');
        $sdk = $this->sdkGenerator()->generate($definition);
        $failure = new RuntimeException('installed manifest read failed');
        $files = new class($failure) extends Filesystem {
            private bool $installed = false;

            /**
             * Hold the specific I/O failure expected by the test.
             */
            public function __construct(private RuntimeException $failure)
            {
            }

            /**
             * Observe the real staging rename before failing its validation read.
             */
            public function move(string $path, string $target): bool
            {
                $moved = parent::move($path, $target);
                $this->installed = $moved && str_contains($path, '.hypervel-sdk-stage-');

                return $moved;
            }

            /**
             * Fail only validation of the newly installed manifest.
             */
            public function get(string $path, bool $lock = false): string
            {
                if ($this->installed && basename($path) === Manifest::FILE) {
                    throw $this->failure;
                }

                return parent::get($path, $lock);
            }
        };

        try {
            (new OutputManager($files))->install($sdk, $this->output->changes($sdk));
            $this->fail('The installed manifest read failure was ignored.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($before, $this->output->validate($definition->package));
        $this->assertSame($existing, is_dir($definition->package->output));
        $this->assertDirectoryDoesNotExist($sdk->stage);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/.generated.hypervel-sdk-backup');
    }

    /**
     * Cover rollback with and without a predecessor tree.
     */
    public static function installationStates(): iterable
    {
        yield 'first installation' => [false];
        yield 'replacement' => [true];
    }

    /**
     * Freeze the component against its unchanged output layout.
     */
    private function definition(): DefinitionConfiguration
    {
        return SdkDefinition::make('api.json', 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
    }

    /**
     * Replace provider metadata without editing generated files.
     */
    private function source(string $operation = 'getItem', bool $two = false): void
    {
        $paths = ['/items' => ['get' => ['operationId' => $operation, 'responses' => ['204' => ['description' => 'Ready']]]]];

        if ($two) {
            $paths['/other'] = ['get' => ['operationId' => 'other', 'responses' => ['204' => ['description' => 'Ready']]]];
        }

        $this->writeDocument('api.json', ['openapi' => '3.1.0', 'info' => ['title' => 'Output', 'version' => '1'], 'paths' => $paths]);
    }
}
