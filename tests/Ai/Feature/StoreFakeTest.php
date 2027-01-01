<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature;

use DateInterval;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Contracts\Gateway\StoreGateway;
use Hypervel\Ai\Contracts\Providers\FileProvider;
use Hypervel\Ai\Contracts\Providers\StoreProvider;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Enums\StoreDocumentStatus;
use Hypervel\Ai\Files;
use Hypervel\Ai\Files\Document;
use Hypervel\Ai\Files\LocalDocument;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Responses\Data\StoreDocument;
use Hypervel\Ai\Responses\Data\StoreFileCounts;
use Hypervel\Ai\Responses\StoredFileResponse;
use Hypervel\Ai\Store;
use Hypervel\Ai\Stores;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;
use TypeError;

use function Hypervel\Support\days;
use function trim;

class StoreFakeTest extends TestCase
{
    use VerifiesDoubles;

    public function testStoreOperationsAcceptProviderEnums(): void
    {
        Stores::fake();
        $store = Stores::create('Documents', provider: Lab::OpenAI);
        $this->assertSame($store->id, Stores::get($store->id, provider: Lab::OpenAI)->id);
        Stores::delete($store->id, provider: Lab::OpenAI);
        Stores::assertDeleted($store->id);
    }

    public function testStoresCanBeFaked(): void
    {
        Stores::fake([
            'first-store',
            fn (string $storeId): string => "store-{$storeId}",
            'Custom Store',
        ]);

        $response = Stores::get('vs_1');
        $this->assertSame('vs_1', $response->id);
        $this->assertSame('first-store', $response->name);

        $response = Stores::get('vs_2');
        $this->assertSame('vs_2', $response->id);
        $this->assertSame('store-vs_2', $response->name);

        $response = Stores::get('vs_3');
        $this->assertSame('vs_3', $response->id);
        $this->assertSame('Custom Store', $response->name);
    }

    public function testStoresCanBeFakedWithNoPredefinedResponses(): void
    {
        Stores::fake();

        $response = Stores::get('vs_1');

        $this->assertSame('vs_1', $response->id);
        $this->assertSame('fake-store', $response->name);
    }

    public function testStoresCanBeFakedWithAClosure(): void
    {
        Stores::fake(fn (string $storeId): string => "name-for-{$storeId}");

        $response = Stores::get('vs_1');

        $this->assertSame('vs_1', $response->id);
        $this->assertSame('name-for-vs_1', $response->name);
    }

    public function testStoresCanPreventStrayOperations(): void
    {
        Stores::fake()->preventStrayOperations();

        $this->expectException(RuntimeException::class);
        Stores::get('vs_1');
    }

    public function testCanAssertStoreWasCreatedByName(): void
    {
        Stores::fake();

        Stores::create('My Vector Store');

        Stores::assertCreated('My Vector Store');
        Stores::assertNotCreated('Other Store');
    }

    public function testCanAssertStoreWasCreatedWithClosure(): void
    {
        Stores::fake();

        Stores::create(
            name: 'My Vector Store',
            description: 'A test store',
            expiresWhenIdleFor: days(7),
        );

        Stores::assertCreated(fn (string $name): bool => $name === 'My Vector Store');
        Stores::assertCreated(fn (string $name, ?string $description): bool => $description === 'A test store');

        Stores::assertCreated(fn (
            string $name,
            ?string $description,
            Collection $fileIds,
            ?DateInterval $expiresWhenIdleFor
        ): bool => $expiresWhenIdleFor instanceof DateInterval);

        Stores::assertNotCreated(fn (string $name): bool => $name === 'Other Store');
    }

    public function testCanAssertNoStoresWereCreated(): void
    {
        Stores::fake();

        Stores::assertNothingCreated();
    }

    public function testCanAssertStoreWasDeleted(): void
    {
        Stores::fake();

        Stores::delete('vs_123');

        Stores::assertDeleted('vs_123');
        Stores::assertDeleted(fn (string $id): bool => $id === 'vs_123');

        Stores::assertNotDeleted('vs_456');
        Stores::assertNotDeleted(fn (string $id): bool => $id === 'vs_456');
    }

    public function testCanAssertNoStoresWereDeleted(): void
    {
        Stores::fake();

        Stores::assertNothingDeleted();
    }

    public function testCanAddFileToStoreWithProviderId(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $searchable = $store->add(new ProviderDocument('file_123'));

        $this->assertSame('file_123', $searchable->id);
        $this->assertSame('file_123', $searchable->fileId);
    }

    public function testAddingAStoreDocumentCannotImportItsIdAsAFile(): void
    {
        Stores::fake();
        $store = Stores::create('My Store');

        $this->expectException(TypeError::class);
        $store->add(new StoreDocument('document_456', 'file_123'));
    }

    public function testCanDetachAStoreDocument(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $store->remove(new StoreDocument('document_456', 'file_123'));

        $store->assertRemoved('document_456');
    }

    public function testCanRemoveFileFromStoreWithStringId(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $store->remove('file_123');

        $store->assertRemoved('file_123');
    }

    public function testCanAddStorableFileToStore(): void
    {
        Stores::fake();

        $response = Stores::create('My Store')
            ->add(Document::fromString('Hello, world!', 'text/plain'));

        $this->assertNotEmpty($response);

        Files::assertStored(
            fn (StorableFile $file): bool => $file->content() === 'Hello, world!'
        );
    }

    public function testCanAddAnUploadedFileToStoreFromItsPath(): void
    {
        Stores::fake();

        Stores::create('My Store')
            ->add(new UploadedFile(__DIR__ . '/../Fixtures/report.txt', 'report.txt', 'text/plain'));

        Files::assertStored(fn (StorableFile $file): bool => $file instanceof LocalDocument);
        Files::assertStored(fn (StorableFile $file): bool => $file->name() === 'report.txt');
        Files::assertStored(fn (StorableFile $file): bool => $file->mimeType() === 'text/plain');
        Files::assertStored(fn (StorableFile $file): bool => trim((string) $file) === 'I am an expense report.');
    }

    public function testAnAddedFakeUploadCanStillBeReadAfterTheUploadObjectIsGone(): void
    {
        Stores::fake();

        Stores::create('My Store')
            ->add(UploadedFile::fake()->createWithContent('report.txt', 'I am an expense report.'));

        Files::assertStored(fn (StorableFile $file): bool => trim((string) $file) === 'I am an expense report.');
    }

    public function testCannotAddAnUploadedFileThatFailedToUploadToStore(): void
    {
        Stores::fake();

        $this->expectException(InvalidArgumentException::class);
        Stores::create('My Store')
            ->add(new UploadedFile('', 'report.txt', 'text/plain', UPLOAD_ERR_NO_TMP_DIR));
    }

    public function testCanAssertFileAddedToStore(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $file = new ProviderDocument(Files::fakeId('test.txt'));

        $store->add($file);

        // Using closure receives the original file...
        $store->assertAdded(fn (mixed $candidate): bool => $candidate instanceof ProviderDocument && $candidate->id() === $file->id());

        // Using exact IDs...
        $store->assertAdded($file->id());

        // Using friendly names (automatically converted to fake IDs)...
        $store->assertAdded('test.txt');
    }

    public function testCanAssertFileAddedToStoreWithStorableFile(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $store->add(Document::fromString('Hello, world!', 'text/plain')->as('hello.txt'));

        // Using closure receives the original StorableFile...
        $store->assertAdded(fn (StorableFile $file): bool => $file->name() === 'hello.txt');
        $store->assertAdded(fn (StorableFile $file): bool => $file->content() === 'Hello, world!');
        $store->assertAdded('hello.txt');
        Ai::assertFileAddedToStore('My Store', 'hello.txt');
    }

    #[DataProvider('literalFileAssertions')]
    public function testLiteralFileIdsAreMatchedByPositiveAndNegativeAssertions(bool $removed, bool $throughStore): void
    {
        Stores::fake();
        $store = Stores::get('vs_123');
        $removed ? $store->remove('file_abc') : $store->add('file_abc');

        if ($throughStore) {
            $removed ? $store->assertRemoved('file_abc') : $store->assertAdded('file_abc');
        } else {
            $removed ? Ai::assertFileRemovedFromStore('vs_123', 'file_abc') : Ai::assertFileAddedToStore('vs_123', 'file_abc');
        }

        $this->expectException(ExpectationFailedException::class);

        if ($throughStore) {
            $removed ? $store->assertNotRemoved('file_abc') : $store->assertNotAdded('file_abc');
        } else {
            $removed ? Ai::assertFileNotRemovedFromStore('vs_123', 'file_abc') : Ai::assertFileNotAddedToStore('vs_123', 'file_abc');
        }
    }

    /**
     * Cover additions and removals through facade assertions and store removals.
     */
    public static function literalFileAssertions(): array
    {
        return [
            'facade add' => [false, false],
            'facade remove' => [true, false],
            'store remove' => [true, true],
        ];
    }

    public function testCanAssertFileNotAddedToStore(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $file = new ProviderDocument('file_123');

        $store->add($file);

        $store->assertNotAdded(fn (mixed $candidate): bool => $candidate instanceof ProviderDocument && $candidate->id() === 'file_456');
    }

    public function testCanAssertFileRemovedFromStore(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $fileId = Files::fakeId('test.txt');

        $store->remove($fileId);

        // Using closure...
        $store->assertRemoved(fn (string $removedId): bool => $removedId === $fileId);

        // Using exact IDs...
        $store->assertRemoved($fileId);

        // Using friendly names (automatically converted to fake IDs)...
        $store->assertRemoved('test.txt');
    }

    public function testCanAssertFileNotRemovedFromStore(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $store->remove('file_123');

        $store->assertNotRemoved(fn (string $fileId): bool => $fileId === 'file_456');
    }

    public function testCanAssertProviderFileIdsAddedToAndRemovedFromStore(): void
    {
        Stores::fake();

        $store = Stores::get('vs_123');

        $store->add('file_123');
        $store->add(new ProviderDocument('file_456'));
        $store->remove('file_789');

        $store->assertAdded('file_123');
        $store->assertAdded('file_456');
        $store->assertRemoved('file_789');

        $store->assertNotAdded('file_789');
        $store->assertNotRemoved('file_123');
    }

    public function testAssertingAProviderFileIdWasNotAddedFailsWhenItWasAdded(): void
    {
        Stores::fake();

        $store = Stores::get('vs_123');

        $store->add('file_123');

        $this->expectException(ExpectationFailedException::class);

        $store->assertNotAdded('file_123');
    }

    public function testFileOperationsUseTheCapturedProvider(): void
    {
        $provider = Double::for(FileProvider::class, StoreProvider::class)->strict();
        $provider->allows('name')->returns('unregistered');
        $file = Document::fromString('Hello, world!', 'text/plain');
        $stored = new StoredFileResponse('file_123');

        $provider->expects('putFile')->with(Argument::same($file))->returns($stored);
        $provider->expects('addFileToStore')->with('store_123', Argument::same($stored), [])->returns(new StoreDocument('document_456', 'file_123'));
        $provider->expects('removeFileFromStore')->with('store_123', Argument::type(StoreDocument::class));
        $provider->expects('deleteFile')->with('file_123');

        $store = new Store($provider, 'store_123', 'My Store', new StoreFileCounts(0, 0, 0), true);
        $document = $store->add($file);

        $this->assertSame('document_456', $document->id);
        $store->removeAndDeleteFile($document);
    }

    public function testRemovingAFileCanFakeItsDeletion(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');
        $store->removeAndDeleteFile($store->add('file_123'));

        Files::assertDeleted('file_123');
    }

    public function testThrowingSequenceEntryIsConsumed(): void
    {
        $exception = new RuntimeException('Store lookup failed.');
        Stores::fake([fn (): never => throw $exception, 'Second Store']);

        try {
            Stores::get('vs_1');
            $this->fail('The first response must throw.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame('Second Store', Stores::get('vs_2')->name);
    }

    public function testDocumentsAddedToAFakeStoreAreListed(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $store->add('file_1', ['company' => 'hypervel']);
        $store->add('file_2');

        $documents = $store->documents()->all();

        $this->assertCount(2, $documents);
        $this->assertInstanceOf(StoreDocument::class, $documents[0]);
        $this->assertSame('file_1', $documents[0]->id);
        $this->assertSame('file_1', $documents[0]->fileId);
        $this->assertSame(StoreDocumentStatus::Completed, $documents[0]->status);
        $this->assertSame(['company' => 'hypervel'], $documents[0]->metadata);
        $this->assertSame('file_2', $documents[1]->id);
    }

    public function testDocumentsRemovedFromAFakeStoreAreNoLongerListed(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $store->add('file_1');
        $store->add('file_2');
        $store->remove('file_1');

        $this->assertSame(['file_2'], $store->documents()->pluck('id')->all());
    }

    public function testFakeStoreDocumentsAreReadWhenTheCollectionIsIterated(): void
    {
        Stores::fake();

        $store = Stores::create('My Store');

        $documents = $store->documents();

        $store->add('file_1');

        $this->assertSame(['file_1'], $documents->pluck('id')->all());
    }

    public function testDocumentsAreListedPerStore(): void
    {
        Stores::fake();

        $first = Stores::create('First Store');
        $second = Stores::create('Second Store');

        $first->add('file_1');
        $second->add('file_2');

        $this->assertSame(['file_1'], $first->documents()->pluck('id')->all());
        $this->assertSame(['file_2'], $second->documents()->pluck('id')->all());
    }

    public function testAFakeStoreCanBeSeededWithDocuments(): void
    {
        Stores::fake()->withDocuments('vs_1', [
            'file_1',
            new StoreDocument('doc_2', status: StoreDocumentStatus::Pending),
        ]);

        $documents = Stores::get('vs_1')->documents()->all();

        $this->assertCount(2, $documents);
        $this->assertSame('file_1', $documents[0]->id);
        $this->assertTrue($documents[0]->completed());
        $this->assertSame('doc_2', $documents[1]->id);
        $this->assertNull($documents[1]->fileId);
        $this->assertFalse($documents[1]->completed());
    }

    public function testAnUnknownFakeStoreHasNoDocuments(): void
    {
        Stores::fake();

        $this->assertSame([], Stores::get('vs_unknown')->documents()->all());
    }

    public function testInitialFilesAreListedUntilTheFakeStoreIsDeleted(): void
    {
        Stores::fake();
        $store = Stores::create('Manuals', fileIds: ['file_1', 'file_2']);

        $this->assertSame(['file_1', 'file_2'], $store->documents()->pluck('id')->all());
        $store = Stores::create('Manuals', fileIds: ['new_file']);
        $this->assertSame(['new_file'], $store->documents()->pluck('id')->all());

        $store->delete();
        $this->assertSame([], $store->documents()->all());
    }

    public function testRemovingAListedDocumentDeletesItsSourceFile(): void
    {
        Stores::fake()->withDocuments('vs_1', [new StoreDocument('doc_1', 'file_2')]);
        $store = Stores::get('vs_1');
        $store->removeAndDeleteFile($store->documents()->first());

        $store->assertRemoved('doc_1');
        Files::assertDeleted('file_2');
        Files::assertNotDeleted('doc_1');
    }

    public function testListingDocumentsThrowsWhenTheStoreGatewayCannotListThem(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Provider [openai] does not support listing store files.');

        Ai::storeProvider('openai')
            ->useStoreGateway(Double::for(StoreGateway::class)->strict()->instance())
            ->listStoreFiles('vs_1');
    }

    public function testCustomDriversCanListDocumentsWithoutTheCapabilityInterfaces(): void
    {
        $documents = LazyCollection::make([new StoreDocument('doc_1')]);
        $provider = Double::for(StoreProvider::class, CustomStoreListingMethods::class)->strict();
        $provider->expects('listStoreFiles')->with('vs_1')->returns($documents);

        $store = new Store($provider->instance(), 'vs_1', 'Store', new StoreFileCounts(0, 0, 0), true);
        $this->assertSame($documents, $store->documents());

        $openAi = Ai::storeProvider('openai');
        $gateway = Double::for(StoreGateway::class, CustomStoreListingMethods::class)->strict();
        $gateway->expects('listFiles')->with($openAi, 'vs_1')->returns($documents);
        $this->assertSame($documents, $openAi->useStoreGateway($gateway->instance())->listStoreFiles('vs_1'));
    }

    public function testListingDocumentsThrowsWhenTheStoreProviderCannotListThem(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Provider [custom] does not support listing store files.');

        $provider = Double::for(StoreProvider::class)->strict();
        $provider->allows('name')->returns('custom');

        (new Store($provider->instance(), 'vs_1', 'Store', new StoreFileCounts(0, 0, 0), true))->documents();
    }
}

interface CustomStoreListingMethods
{
    /**
     * List the documents using a custom provider.
     */
    public function listStoreFiles(string $storeId): LazyCollection;

    /**
     * List the documents using a custom gateway.
     */
    public function listFiles(StoreProvider $provider, string $storeId): LazyCollection;
}
