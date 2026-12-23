<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature;

use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Promptable;
use Hypervel\Ai\Tools\FileStorage;
use Hypervel\Ai\Tools\Filesystem\CopyFile;
use Hypervel\Ai\Tools\Filesystem\DeleteFile;
use Hypervel\Ai\Tools\Filesystem\FileExists;
use Hypervel\Ai\Tools\Filesystem\GetFileMetadata;
use Hypervel\Ai\Tools\Filesystem\GetFileUrl;
use Hypervel\Ai\Tools\Filesystem\ListFiles;
use Hypervel\Ai\Tools\Filesystem\MoveFile;
use Hypervel\Ai\Tools\Filesystem\ReadFile;
use Hypervel\Ai\Tools\Filesystem\WriteFile;
use Hypervel\Ai\Tools\Request;
use Hypervel\Ai\Tools\ToolNameResolver;
use Hypervel\Container\Container;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Http\Client\Request as HttpRequest;
use Hypervel\Http\UploadedFile;
use Hypervel\JsonSchema\JsonSchemaTypeFactory;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Facades\Storage;
use Hypervel\Tests\Ai\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToRetrieveMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_diff;
use function array_keys;
use function Hypervel\Ai\agent;
use function Hypervel\Tests\Ai\Fixtures\fakeOpenAiResponse;
use function json_decode;
use function json_encode;
use function str_repeat;
use function uniqid;

require_once __DIR__ . '/../Fixtures/helpers.php';

class FilesystemToolsTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Create an isolated local disk for each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function testResolvedFilesystemToolsDoNotShareApprovalRequirements(): void
    {
        $first = Container::getInstance()->make(ReadFile::class)->requireApproval('Review this file.');
        $second = Container::getInstance()->make(ReadFile::class);

        $this->assertNotNull($first->shouldRequestApproval(new Request));
        $this->assertNull($second->shouldRequestApproval(new Request));
    }

    #[DataProvider('cancellationPaths')]
    public function testFilesystemCancellationIsNotConvertedToAToolResult(string $toolClass, string $method, bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('Download canceled.');
        if ($cleanupThrows) {
            $cancellation = new RuntimeException('Filesystem cleanup failed.', previous: $cancellation);
        }
        $disk = Double::for(FilesystemAdapter::class)->strict();
        $disk->allows('fileExists')->returns(true);
        foreach (['size' => 10, 'lastModified' => 1, 'mimeType' => 'text/plain', 'getVisibility' => 'public'] as $operation => $value) {
            if ($operation !== $method) {
                $disk->allows($operation)->returns($value);
            }
        }
        $disk->expects($method)->throws($cancellation);
        $caught = null;

        try {
            (new $toolClass($disk))->handle(new Request(['path' => 'file.txt', 'from' => 'file.txt', 'to' => 'copy.txt']));
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
    }

    /**
     * Provide filesystem operations whose ordinary errors become tool results.
     */
    public static function cancellationPaths(): array
    {
        $paths = [
            'copy' => [CopyFile::class, 'copy'],
            'move' => [MoveFile::class, 'move'],
            'read metadata' => [ReadFile::class, 'size'],
            'metadata size' => [GetFileMetadata::class, 'size'],
            'metadata modification time' => [GetFileMetadata::class, 'lastModified'],
            'metadata MIME type' => [GetFileMetadata::class, 'mimeType'],
            'metadata visibility' => [GetFileMetadata::class, 'getVisibility'],
            'URL' => [GetFileUrl::class, 'url'],
        ];
        $cases = [];

        foreach ($paths as $name => $arguments) {
            $cases[$name] = [...$arguments, false];
            $cases[$name . ' with cleanup failure'] = [...$arguments, true];
        }

        return $cases;
    }

    #[DataProvider('invalidSourcePaths')]
    public function testInvalidSourcePathsBecomeToolResults(string $toolClass, bool $debug, string $result): void
    {
        config(['app.debug' => $debug]);
        Exceptions::fake();

        $this->assertSame(
            $result,
            (new $toolClass('local'))->handle(new Request(['path' => '../report.txt', 'from' => '../report.txt', 'to' => 'copy.txt'])),
        );

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(PathTraversalDetected::class);
    }

    /**
     * Provide tools whose source existence check rejects paths outside the disk root, with and without debug mode.
     */
    public static function invalidSourcePaths(): array
    {
        return [
            'copy' => [CopyFile::class, false, 'Unable to copy [../report.txt] to [copy.txt].'],
            'move' => [MoveFile::class, false, 'Unable to move [../report.txt] to [copy.txt].'],
            'URL' => [GetFileUrl::class, false, 'Unable to generate a URL for [../report.txt].'],
            'copy in debug mode' => [CopyFile::class, true, 'Unable to copy [../report.txt] to [copy.txt]: Path traversal detected: ../report.txt'],
            'move in debug mode' => [MoveFile::class, true, 'Unable to move [../report.txt] to [copy.txt]: Path traversal detected: ../report.txt'],
            'URL in debug mode' => [GetFileUrl::class, true, 'Unable to generate a URL for [../report.txt]: Path traversal detected: ../report.txt'],
        ];
    }

    #[DataProvider('existingFileLookupFailures')]
    public function testLookupFailuresForExistingFilesAreReportedInsteadOfDescribedAsMissing(string $toolClass, string $result): void
    {
        Exceptions::fake();
        $failure = UnableToRetrieveMetadata::fileSize('file.txt', 'Access denied.');
        $disk = Double::for(FilesystemAdapter::class)->strict();
        $disk->expects('size')->with('file.txt')->throws($failure);
        $disk->expects('fileExists')->with('file.txt')->returns(true);

        $this->assertSame($result, (new $toolClass($disk))->handle(new Request(['path' => 'file.txt'])));

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (UnableToRetrieveMetadata $exception): bool => $exception === $failure);
    }

    /**
     * Provide tools that look up a file's size before using it.
     */
    public static function existingFileLookupFailures(): array
    {
        return [
            'read' => [ReadFile::class, 'Unable to read [file.txt].'],
            'metadata' => [GetFileMetadata::class, 'Unable to get metadata for [file.txt].'],
        ];
    }

    public function testListFilesReturnsFilesAndDirectoriesUnderAPath(): void
    {
        Storage::disk('local')->put('docs/a.txt', 'A');
        Storage::disk('local')->put('docs/nested/b.txt', 'B');
        Storage::disk('local')->put('root.txt', 'R');

        $result = (new ListFiles('local'))->handle(new Request(['path' => 'docs']));

        $this->assertStringContainsString('docs/a.txt', $result);
        $this->assertStringContainsString('docs/nested', $result);
        $this->assertStringNotContainsString('root.txt', $result);
    }

    public function testOneInvalidFilenameDoesNotDiscardTheDirectoryListing(): void
    {
        $disk = Double::for(FilesystemAdapter::class)->strict();
        $disk->expects('directories')->with('docs')->returns([]);
        $disk->expects('files')->with('docs')->returns(["docs/old\xff.txt", 'docs/ok.txt']);

        $result = (new ListFiles($disk))->handle(new Request(['path' => 'docs']));

        $this->assertContains('docs/ok.txt', json_decode($result, true)['files']);
    }

    public function testListFilesCanRecurseIntoSubdirectories(): void
    {
        Storage::disk('local')->put('docs/a.txt', 'A');
        Storage::disk('local')->put('docs/nested/b.txt', 'B');

        $result = (new ListFiles('local'))->handle(new Request(['path' => 'docs', 'recursive' => true]));

        $this->assertStringContainsString('docs/a.txt', $result);
        $this->assertStringContainsString('docs/nested/b.txt', $result);
    }

    public function testReadFileReturnsTextContents(): void
    {
        Storage::disk('local')->put('note.txt', 'Hello world');

        $result = (new ReadFile('local'))->handle(new Request(['path' => 'note.txt']));

        $this->assertSame('Hello world', $result);
    }

    public function testReadFileReportsAMissingFile(): void
    {
        Exceptions::fake();

        $result = (new ReadFile('local'))->handle(new Request(['path' => 'missing.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
        Exceptions::assertNothingReported();
    }

    public function testReadFileRejectsAnOversizedFile(): void
    {
        Storage::disk('local')->put('big.txt', str_repeat('a', 300 * 1024));

        $result = (new ReadFile('local'))->handle(new Request(['path' => 'big.txt']));

        $this->assertStringContainsString('too large to read inline', $result);
    }

    public function testReadFileRejectsABinaryFile(): void
    {
        Storage::disk('local')->put('image.bin', "\xff\xfe\x00\x01binary");

        $result = (new ReadFile('local'))->handle(new Request(['path' => 'image.bin']));

        $this->assertStringContainsString('appears to be binary', $result);
    }

    public function testReadFileReportsAnUnreadableFile(): void
    {
        $disk = Double::for(FilesystemAdapter::class)->strict();
        $disk->expects('size')->with('note.txt')->returns(10);
        $disk->expects('get')->with('note.txt')->returns(null);

        $result = (new ReadFile($disk))->handle(new Request(['path' => 'note.txt']));

        $this->assertSame('Unable to read [note.txt].', $result);
    }

    public function testFileExistsReportsPresenceAndAbsence(): void
    {
        Storage::disk('local')->put('there.txt', 'x');

        $this->assertSame('File [there.txt] exists.', (new FileExists('local'))->handle(new Request(['path' => 'there.txt'])));

        $this->assertSame('File [nope.txt] does not exist.', (new FileExists('local'))->handle(new Request(['path' => 'nope.txt'])));
    }

    public function testFileExistsDoesNotReportDirectoriesAsFiles(): void
    {
        Storage::disk('local')->makeDirectory('docs');

        $result = (new FileExists('local'))->handle(new Request(['path' => 'docs']));

        $this->assertSame('File [docs] does not exist.', $result);
    }

    public function testFileMetadataReturnsSizeAndMimeType(): void
    {
        Storage::disk('local')->put('data.txt', 'twelve bytes');

        $metadata = json_decode((new GetFileMetadata('local'))->handle(new Request(['path' => 'data.txt'])), true);

        $this->assertSame(12, $metadata['size']);
        $this->assertArrayHasKey('mime_type', $metadata);
        $this->assertArrayHasKey('last_modified', $metadata);
        $this->assertArrayHasKey('visibility', $metadata);
    }

    public function testFileMetadataReportsAMissingFile(): void
    {
        Exceptions::fake();

        $result = (new GetFileMetadata('local'))->handle(new Request(['path' => 'missing.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
        Exceptions::assertNothingReported();
    }

    public function testFileUrlReturnsAUsableStringAndNeverThrows(): void
    {
        Storage::disk('local')->put('pic.txt', 'x');

        $this->assertStringContainsString('pic.txt', (new GetFileUrl('local'))->handle(new Request(['path' => 'pic.txt'])));

        $this->assertStringContainsString('pic.txt', (new GetFileUrl('local'))->handle(new Request(['path' => 'pic.txt', 'expires_in_minutes' => 5])));
    }

    public function testFileUrlReportsAMissingFile(): void
    {
        $result = (new GetFileUrl('local'))->handle(new Request(['path' => 'missing.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
    }

    public function testFileUrlDoesNotGenerateUrlsForDirectories(): void
    {
        Storage::disk('local')->makeDirectory('docs');

        $result = (new GetFileUrl('local'))->handle(new Request(['path' => 'docs']));

        $this->assertSame('File [docs] does not exist.', $result);
    }

    public function testFileUrlReportsUnsupportedDisksWithoutReportingExceptions(): void
    {
        Exceptions::fake();
        $plainDisk = Double::for(Filesystem::class)->strict();
        $plainDisk->expects('fileExists')->with('pic.txt')->returns(true);

        $this->assertSame(
            'This disk does not support generating URLs.',
            (new GetFileUrl($plainDisk))->handle(new Request(['path' => 'pic.txt'])),
        );

        $cloudDisk = Double::for(Cloud::class)->strict();
        $cloudDisk->expects('fileExists')->with('pic.txt')->returns(true);
        $cloudDisk->expects('providesTemporaryUrls')->returns(false);

        $this->assertSame(
            'This disk does not support generating temporary URLs.',
            (new GetFileUrl($cloudDisk))->handle(new Request(['path' => 'pic.txt', 'expires_in_minutes' => 5])),
        );

        Exceptions::assertNothingReported();
    }

    public function testWriteFileCreatesAFile(): void
    {
        $result = (new WriteFile('local'))->handle(new Request(['path' => 'out.txt', 'contents' => 'written']));

        $this->assertStringContainsString('Wrote', $result);
        Storage::disk('local')->assertExists('out.txt');
        $this->assertSame('written', Storage::disk('local')->get('out.txt'));
    }

    public function testWriteFileReportsWriteFailures(): void
    {
        Storage::disk('local')->makeDirectory('out.txt');

        $result = (new WriteFile('local'))->handle(new Request(['path' => 'out.txt', 'contents' => 'written']));

        $this->assertSame('Unable to write [out.txt].', $result);
    }

    public function testDeleteFileRemovesAFile(): void
    {
        Storage::disk('local')->put('gone.txt', 'x');

        $result = (new DeleteFile('local'))->handle(new Request(['path' => 'gone.txt']));

        $this->assertSame('Deleted [gone.txt].', $result);
        Storage::disk('local')->assertMissing('gone.txt');
    }

    public function testDeleteFileReportsAMissingFile(): void
    {
        $result = (new DeleteFile('local'))->handle(new Request(['path' => 'missing.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
    }

    public function testDeleteFileDoesNotReportDirectoriesAsFiles(): void
    {
        Storage::disk('local')->makeDirectory('docs');

        $result = (new DeleteFile('local'))->handle(new Request(['path' => 'docs']));

        $this->assertSame('File [docs] does not exist.', $result);
        Storage::disk('local')->assertExists('docs');
    }

    public function testDeleteFileReportsDeleteFailures(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('fileExists')->with('gone.txt')->returns(true);
        $disk->expects('delete')->with('gone.txt')->returns(false);

        $result = (new DeleteFile($disk))->handle(new Request(['path' => 'gone.txt']));

        $this->assertSame('Unable to delete [gone.txt].', $result);
    }

    public function testCopyFileDuplicatesAFile(): void
    {
        Storage::disk('local')->put('src.txt', 'data');

        $result = (new CopyFile('local'))->handle(new Request(['from' => 'src.txt', 'to' => 'dst.txt']));

        $this->assertSame('Copied [src.txt] to [dst.txt].', $result);
        Storage::disk('local')->assertExists('dst.txt');
    }

    public function testCopyFileReportsAMissingSource(): void
    {
        $result = (new CopyFile('local'))->handle(new Request(['from' => 'missing.txt', 'to' => 'dst.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
    }

    public function testCopyFileDoesNotCopyDirectories(): void
    {
        Storage::disk('local')->makeDirectory('photos');

        $result = (new CopyFile('local'))->handle(new Request(['from' => 'photos', 'to' => 'archive/photos']));

        $this->assertSame('File [photos] does not exist.', $result);
        Storage::disk('local')->assertExists('photos');
        Storage::disk('local')->assertMissing('archive/photos');
    }

    public function testCopyFileReportsCopyFailures(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('fileExists')->with('a.txt')->returns(true);
        $disk->expects('copy')->with('a.txt', 'b.txt')->returns(false);

        $result = (new CopyFile($disk))->handle(new Request(['from' => 'a.txt', 'to' => 'b.txt']));

        $this->assertSame('Unable to copy [a.txt] to [b.txt].', $result);
    }

    public function testMoveFileRelocatesAFile(): void
    {
        Storage::disk('local')->put('src.txt', 'data');

        $result = (new MoveFile('local'))->handle(new Request(['from' => 'src.txt', 'to' => 'dst.txt']));

        $this->assertSame('Moved [src.txt] to [dst.txt].', $result);
        Storage::disk('local')->assertMissing('src.txt');
        Storage::disk('local')->assertExists('dst.txt');
    }

    public function testMoveFileReportsAMissingSource(): void
    {
        $result = (new MoveFile('local'))->handle(new Request(['from' => 'missing.txt', 'to' => 'dst.txt']));

        $this->assertSame('File [missing.txt] does not exist.', $result);
    }

    public function testMoveFileDoesNotMoveDirectories(): void
    {
        Storage::disk('local')->makeDirectory('photos');

        $result = (new MoveFile('local'))->handle(new Request(['from' => 'photos', 'to' => 'archive/photos']));

        $this->assertSame('File [photos] does not exist.', $result);
        Storage::disk('local')->assertExists('photos');
        Storage::disk('local')->assertMissing('archive/photos');
    }

    public function testMoveFileReportsMoveFailures(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('fileExists')->with('a.txt')->returns(true);
        $disk->expects('move')->with('a.txt', 'b.txt')->returns(false);

        $result = (new MoveFile($disk))->handle(new Request(['from' => 'a.txt', 'to' => 'b.txt']));

        $this->assertSame('Unable to move [a.txt] to [b.txt].', $result);
    }

    public function testFileStorageToolsAllReturnsEveryToolAsACollection(): void
    {
        $tools = FileStorage::all('local');

        $this->assertInstanceOf(Collection::class, $tools);
        $this->assertCount(9, $tools);
        $this->assertTrue($tools->contains(fn (Tool $tool): bool => $tool instanceof WriteFile));
    }

    public function testFileStorageToolsCanBeFilteredAsACollection(): void
    {
        $tools = FileStorage::all('local')
            ->reject(fn (Tool $tool): bool => $tool instanceof DeleteFile);

        $this->assertCount(8, $tools);
        $this->assertFalse($tools->contains(fn (Tool $tool): bool => $tool instanceof DeleteFile));
    }

    public function testFileStorageToolsReadOnlyReturnsOnlyReadTools(): void
    {
        $tools = FileStorage::readOnly('local');

        $this->assertInstanceOf(Collection::class, $tools);
        $this->assertCount(5, $tools);
        $this->assertTrue($tools->contains(fn (Tool $tool): bool => $tool instanceof ReadFile));
        $this->assertFalse($tools->contains(fn (Tool $tool): bool => $tool instanceof WriteFile));
        $this->assertFalse($tools->contains(fn (Tool $tool): bool => $tool instanceof DeleteFile));
        $this->assertFalse($tools->contains(fn (Tool $tool): bool => $tool instanceof CopyFile));
    }

    public function testFilesystemToolNamesResolveToClassBasenames(): void
    {
        $this->assertSame('ReadFile', ToolNameResolver::resolve(new ReadFile('local')));
        $this->assertSame('ListFiles', ToolNameResolver::resolve(new ListFiles('local')));
        $this->assertSame('WriteFile', ToolNameResolver::resolve(new WriteFile('local')));
    }

    public function testFilesystemToolSchemasBuild(): void
    {
        $schema = (new CopyFile('local'))->schema(new JsonSchemaTypeFactory);

        $this->assertArrayHasKey('from', $schema);
        $this->assertArrayHasKey('to', $schema);
    }

    public function testEveryFilesystemToolMapsToAStrictCompliantOpenAiSchema(): void
    {
        config(['ai.providers.openai' => [
            ...config('ai.providers.openai'),
            'key' => 'test-key',
        ]]);

        Http::fake(['*' => fakeOpenAiResponse('ok')]);

        agent(tools: FileStorage::all('local'))
            ->prompt('List the files', provider: 'openai');

        Http::assertSent(function (HttpRequest $request): bool {
            $tools = collect(data_get(json_decode($request->body(), true), 'tools'))->where('type', 'function');

            if ($tools->count() !== 9) {
                return false;
            }

            foreach ($tools as $tool) {
                $properties = array_keys($tool['parameters']['properties'] ?? []);

                if (($tool['strict'] ?? false) !== true
                    || array_diff($properties, $tool['parameters']['required'] ?? [])
                    || ($tool['parameters']['additionalProperties'] ?? null) !== false) {
                    return false;
                }
            }

            return true;
        });
    }

    public function testAgentCopiesAFileEndToEnd(): void
    {
        config(['ai.providers.openai' => [
            ...config('ai.providers.openai'),
            'key' => 'test-key',
        ]]);

        Storage::disk('local')->putFileAs('photos', UploadedFile::fake()->image('photo1.jpg'), 'photo1.jpg');

        Http::fake([
            'api.openai.com/*' => Http::sequence([
                fakeOpenAiFileToolCall('CopyFile', ['from' => 'photos/photo1.jpg', 'to' => 'wallpapers/photo1.jpg']),
                fakeOpenAiResponse('Done'),
            ]),
        ]);

        (new FileStorageAgent)->prompt('Copy photo1 into the wallpapers folder', provider: 'openai');

        $this->assertCount(2, Http::recorded());

        Storage::disk('local')->assertExists(['photos/photo1.jpg', 'wallpapers/photo1.jpg']);
        Storage::disk('local')->assertCount('wallpapers', 1);
    }

    public function testAgentDeletesAFileEndToEnd(): void
    {
        config(['ai.providers.openai' => [
            ...config('ai.providers.openai'),
            'key' => 'test-key',
        ]]);

        Storage::disk('local')->putFileAs('photos', UploadedFile::fake()->image('photo1.jpg'), 'photo1.jpg');
        Storage::disk('local')->assertExists('photos/photo1.jpg');

        Http::fake([
            'api.openai.com/*' => Http::sequence([
                fakeOpenAiFileToolCall('DeleteFile', ['path' => 'photos/photo1.jpg']),
                fakeOpenAiResponse('Deleted'),
            ]),
        ]);

        (new FileStorageAgent)->prompt('Delete photo1', provider: 'openai');

        Storage::disk('local')->assertMissing('photos/photo1.jpg');
        Storage::disk('local')->assertDirectoryEmpty('photos');
    }
}

function fakeOpenAiFileToolCall(string $name, array $arguments): PromiseInterface
{
    $id = uniqid();

    return Http::response([
        'id' => 'resp_tool_' . $id,
        'status' => 'completed',
        'model' => 'gpt-5.4',
        'output' => [[
            'type' => 'function_call',
            'id' => 'fc_' . $id,
            'call_id' => 'call_' . $id,
            'name' => $name,
            'arguments' => json_encode($arguments),
            'status' => 'completed',
        ]],
        'usage' => [
            'input_tokens' => 10,
            'output_tokens' => 5,
        ],
    ]);
}

class FileStorageAgent implements Agent, HasTools
{
    use Promptable;

    /**
     * Get the agent instructions.
     */
    public function instructions(): string
    {
        return 'You manage files on disk using the available tools.';
    }

    /**
     * Get the available filesystem tools.
     */
    public function tools(): iterable
    {
        return FileStorage::all('local');
    }
}
