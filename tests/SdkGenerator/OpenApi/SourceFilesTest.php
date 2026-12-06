<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function symlink;

class SourceFilesTest extends TestCase
{
    protected SourceFiles $sources;

    /**
     * Create source and sibling directories for path-boundary checks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->makeDirectory($this->tempDir . '/sdk/resources', recursive: true);
        $this->files->makeDirectory($this->tempDir . '/sdk-other');
        $this->files->put($this->tempDir . '/sdk/resources/api.yaml', '{}');
        $this->files->put($this->tempDir . '/sdk-other/api.yaml', '{}');
        $this->sources = new SourceFiles($this->tempDir . '/sdk');
    }

    public function testResolvesAbsoluteAndDefinitionRelativeSources(): void
    {
        $file = $this->tempDir . '/sdk/resources/api.yaml';

        $this->assertSame($file, $this->sources->file('resources/api.yaml'));
        $this->assertSame($file, $this->sources->file($file));
        $this->assertSame($file, $this->sources->file('./resources/../resources/api.yaml'));
        $this->assertSame($this->tempDir . '/sdk', $this->sources->directory('.'));
        $this->assertSame($this->tempDir . '/sdk/resources', $this->sources->directory('resources'));
    }

    public function testPathLookupDoesNotRequireAnExistingFile(): void
    {
        $this->assertSame($this->tempDir . '/sdk/resources/missing.yaml', $this->sources->path('./resources/../resources/missing.yaml'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the SDK component');
        $this->sources->path('../sdk-other/missing.yaml');
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsInvalidFileTargets(string $path, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->sources->file($path);
    }

    /**
     * Supply missing, directory and traversal targets.
     */
    public static function invalidFiles(): array
    {
        return [
            'missing' => ['resources/missing.yaml', 'not a regular file'],
            'directory' => ['resources', 'not a regular file'],
            'sibling' => ['../sdk-other/api.yaml', 'outside the SDK component'],
            'escaped root' => ['../../api.yaml', 'outside the SDK component'],
        ];
    }

    public function testRejectsFileAndDirectorySymlinksEvenWhenTheyStayInsideTheRoot(): void
    {
        symlink($this->tempDir . '/sdk/resources/api.yaml', $this->tempDir . '/sdk/linked.yaml');
        symlink($this->tempDir . '/sdk/resources', $this->tempDir . '/sdk/linked');

        foreach (['linked.yaml', 'linked/api.yaml', 'linked/../resources/api.yaml'] as $path) {
            try {
                $this->sources->file($path);
                $this->fail('A source symlink must be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('must not contain symlinks', $exception->getMessage());
            }
        }
    }

    public function testRejectsMissingSourceAndComponentDirectories(): void
    {
        try {
            $this->sources->directory('missing');
            $this->fail('A missing source directory must fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not exist', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('component directory');

        new SourceFiles($this->tempDir . '/missing');
    }
}
