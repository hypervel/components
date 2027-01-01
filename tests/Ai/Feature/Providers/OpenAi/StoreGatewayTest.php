<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenAi;

use Hypervel\Ai\AiManager;
use Hypervel\Ai\Enums\StoreDocumentStatus;
use Hypervel\Ai\Events\FileRemovedFromStore;
use Hypervel\Ai\Events\RemovingFileFromStoreFailed;
use Hypervel\Ai\Events\StoreDeleted;
use Hypervel\Ai\Exceptions\AiException;
use Hypervel\Ai\Providers\OpenAiProvider;
use Hypervel\Ai\Responses\Data\StoreDocument;
use Hypervel\Ai\Stores;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_key_exists;
use function Hypervel\Support\days;
use function json_decode;

class StoreGatewayTest extends TestCase
{
    /**
     * Configure the provider credentials.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.openai.key', 'test-key');
    }

    public function testGetStoreSendsCorrectRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        $store = Stores::get('vs-123', provider: 'openai');

        $this->assertSame('vs-123', $store->id);
        $this->assertSame('Test Store', $store->name);
        $this->assertSame(5, $store->fileCounts->completed);
        $this->assertSame(1, $store->fileCounts->pending);
        $this->assertSame(0, $store->fileCounts->failed);
        $this->assertTrue($store->ready);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123'
            && $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testCreateStoreSendsCorrectRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        $store = Stores::create('Test Store', provider: 'openai');

        $this->assertSame('vs-123', $store->id);
        $this->assertSame('Test Store', $store->name);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.openai.com/v1/vector_stores'
            && ($request->data()['name'] ?? null) === 'Test Store');
    }

    public function testCreateStoreMapsDescriptionToMetadata(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        Stores::create('Test Store', description: 'A test store', provider: 'openai');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ! array_key_exists('description', $request->data())
            && ($request->data()['metadata'] ?? null) === ['description' => 'A test store']);
    }

    public function testCreateStoreIncludesFileIdsInRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        Stores::create('Test Store', fileIds: ['file-1', 'file-2'], provider: 'openai');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ($request->data()['file_ids'] ?? null) === ['file-1', 'file-2']);
    }

    public function testCreateStoreIncludesExpirationWhenProvided(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        Stores::create('Expiring Store', expiresWhenIdleFor: days(7), provider: 'openai');

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            $expires = $request->data()['expires_after'] ?? [];

            return ($expires['anchor'] ?? null) === 'last_active_at'
                && ($expires['days'] ?? null) === 7;
        });
    }

    public function testCreateStoreKeepsAFalsyNameAndOmitsEmptyOptionalFields(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse())]);

        Stores::create('0', provider: 'openai');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['name' => '0']);
    }

    public function testAddFileSendsCorrectRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'doc-456'])]);
        $provider = $this->openAiProvider();

        $document = $provider->storeGateway()->addFile($provider, 'vs-123', 'file-789');

        $this->assertSame('doc-456', $document->id);
        $this->assertSame('file-789', $document->fileId);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123/files'
            && ($request->data()['file_id'] ?? null) === 'file-789');
    }

    #[DataProvider('metadata')]
    public function testAddFileWithMetadataIncludesAttributes(array $metadata): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'doc-456'])]);
        $provider = $this->openAiProvider();

        $provider->storeGateway()->addFile($provider, 'vs-123', 'file-789', $metadata);

        Http::assertSent(fn (Request $request): bool => (json_decode($request->body(), true)['attributes'] ?? null) === $metadata
            && json_decode($request->body())->attributes instanceof stdClass);
    }

    /**
     * Supply metadata keys that must remain JSON object properties.
     */
    public static function metadata(): array
    {
        return ['named' => [['company' => 'hypervel']], 'numeric' => [['0' => 'hypervel']]];
    }

    public function testRemoveFileSendsCorrectRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['deleted' => true])]);
        $provider = $this->openAiProvider();

        $provider->storeGateway()->removeFile($provider, 'vs-123', 'doc-456');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123/files/doc-456');
    }

    public function testDeleteStoreSendsCorrectRequest(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['deleted' => true])]);

        Stores::delete('vs-123', provider: 'openai');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123'
            && $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testFailedRemovalLeavesTheSourceFileAlone(): void
    {
        Event::fake();
        Http::fake([
            '*/vs-123' => Http::response($this->fakeOpenAiStoreResponse()),
            '*' => Http::response(['deleted' => false]),
        ]);
        $store = Stores::get('vs-123', provider: 'openai');

        $this->expectException(AiException::class);
        try {
            $store->removeAndDeleteFile(new StoreDocument('file-1', 'file-1'));
        } finally {
            Event::assertDispatchedTimes(RemovingFileFromStoreFailed::class, 1);
            Event::assertNotDispatched(FileRemovedFromStore::class);
            Http::assertSentCount(2);
        }
    }

    public function testUnconfirmedStoreDeletionDoesNotDispatchSuccess(): void
    {
        Event::fake();
        Http::fake(['*' => Http::response(['id' => 'vs-123'])]);

        $this->expectException(AiException::class);
        try {
            Stores::delete('vs-123', provider: 'openai');
        } finally {
            Event::assertNotDispatched(StoreDeleted::class);
        }
    }

    public function testRemoveFileEncodesTheStoreAndDocumentIdsAsSinglePathSegments(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['deleted' => true]),
        ]);

        $provider = $this->openAiProvider();
        $provider->storeGateway()->removeFile($provider, 'vs-123#', '../../files/file-456');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123%23/files/..%2F..%2Ffiles%2Ffile-456');
    }

    public function testDeleteStoreEncodesTheIdAsASinglePathSegment(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['deleted' => true]),
        ]);

        Stores::delete('../files/file-456', provider: 'openai');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/..%2Ffiles%2Ffile-456');
    }

    /**
     * Resolve the OpenAI provider.
     */
    private function openAiProvider(): OpenAiProvider
    {
        return $this->app->make(AiManager::class)->instance('openai');
    }

    /**
     * Create a store response.
     */
    private function fakeOpenAiStoreResponse(string $id = 'vs-123', string $name = 'Test Store'): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'status' => 'completed',
            'file_counts' => ['completed' => 5, 'in_progress' => 1, 'failed' => 0],
        ];
    }

    public function testListFilesReturnsTheDocumentsInTheStore(): void
    {
        Http::fake([
            'api.openai.com/v1/vector_stores/vs-123/files*' => Http::response([
                'object' => 'list',
                'data' => [
                    $this->fakeOpenAiStoreFile('file-1', 'completed', ['company' => 'hypervel']),
                    $this->fakeOpenAiStoreFile('file-2', 'in_progress'),
                    $this->fakeOpenAiStoreFile('file-3', 'failed'),
                    $this->fakeOpenAiStoreFile('file-4', 'cancelled'),
                ],
                'first_id' => 'file-1',
                'last_id' => 'file-4',
                'has_more' => false,
            ]),
            'api.openai.com/*' => Http::response($this->fakeOpenAiStoreResponse()),
        ]);

        $documents = Stores::get('vs-123', provider: 'openai')->documents()->all();

        $this->assertCount(4, $documents);
        $this->assertInstanceOf(StoreDocument::class, $documents[0]);
        $this->assertSame('file-1', $documents[0]->id);
        $this->assertSame('file-1', $documents[0]->fileId);
        $this->assertSame(StoreDocumentStatus::Completed, $documents[0]->status);
        $this->assertTrue($documents[0]->completed());
        $this->assertSame(['company' => 'hypervel'], $documents[0]->metadata);
        $this->assertSame(StoreDocumentStatus::Pending, $documents[1]->status);
        $this->assertSame([], $documents[1]->metadata);
        $this->assertSame(StoreDocumentStatus::Failed, $documents[2]->status);
        $this->assertSame(StoreDocumentStatus::Failed, $documents[3]->status);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123/files?limit=100'
            && $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testListFilesFollowsTheCursorToTheNextPage(): void
    {
        Http::fake([
            'api.openai.com/v1/vector_stores/vs-123/files*' => Http::sequence()
                ->push([
                    'object' => 'list',
                    'data' => [$this->fakeOpenAiStoreFile('file-1'), $this->fakeOpenAiStoreFile('file-2')],
                    'last_id' => 'file-2',
                    'has_more' => true,
                ])
                ->push([
                    'object' => 'list',
                    'data' => [$this->fakeOpenAiStoreFile('file-3')],
                    'last_id' => 'file-3',
                    'has_more' => false,
                ]),
        ]);

        $provider = $this->openAiProvider();

        $ids = $provider->storeGateway()->listFiles($provider, 'vs-123')->pluck('id')->all();

        $this->assertSame(['file-1', 'file-2', 'file-3'], $ids);

        Http::assertSentCount(2);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123/files?limit=100&after=file-2');
    }

    public function testListFilesOnlyFetchesThePagesThatAreIterated(): void
    {
        Http::fake([
            'api.openai.com/v1/vector_stores/vs-123/files*' => Http::response([
                'object' => 'list',
                'data' => [$this->fakeOpenAiStoreFile('file-1'), $this->fakeOpenAiStoreFile('file-2')],
                'last_id' => 'file-2',
                'has_more' => true,
            ]),
        ]);

        $provider = $this->openAiProvider();

        $files = $provider->storeGateway()->listFiles($provider, 'vs-123');

        Http::assertNothingSent();

        $this->assertSame('file-1', $files->first()->id);

        Http::assertSentCount(1);
    }

    public function testListFilesReturnsAnEmptyCollectionForAnEmptyStore(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['object' => 'list', 'data' => [], 'has_more' => false]),
        ]);

        $provider = $this->openAiProvider();

        $this->assertSame([], $provider->storeGateway()->listFiles($provider, 'vs-123')->all());
    }

    public function testListedDocumentCanBeRemovedWithItsSourceFile(): void
    {
        Http::fake([
            '*/vs-123/files?*' => Http::response(['data' => [$this->fakeOpenAiStoreFile('file-1')]]),
            '*/vs-123' => Http::response($this->fakeOpenAiStoreResponse()),
            '*' => Http::response(['deleted' => true]),
        ]);
        $store = Stores::get('vs-123', provider: 'openai');

        $store->removeAndDeleteFile($store->documents()->first());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/vector_stores/vs-123/files/file-1');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.openai.com/v1/files/file-1');
    }

    public function testListFilesEncodesTheStoreIdAsASinglePathSegment(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['object' => 'list', 'data' => [], 'has_more' => false]),
        ]);

        $provider = $this->openAiProvider();
        $provider->storeGateway()->listFiles($provider, '../files')->all();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/vector_stores/..%2Ffiles/files?limit=100');
    }

    /**
     * Build a vector store file response.
     */
    private function fakeOpenAiStoreFile(string $id, string $status = 'completed', ?array $attributes = null): array
    {
        return [
            'id' => $id,
            'object' => 'vector_store.file',
            'vector_store_id' => 'vs-123',
            'status' => $status,
            'attributes' => $attributes,
        ];
    }
}
