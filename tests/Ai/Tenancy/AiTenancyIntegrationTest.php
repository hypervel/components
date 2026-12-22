<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Tenancy;

use Closure;
use Generator;
use Hypervel\Ai\Ai;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\AiServiceProvider;
use Hypervel\Ai\AnonymousAgent;
use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Contracts\Providers\EmbeddingProvider;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Embeddings;
use Hypervel\Ai\Enums\MessageStatus;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Jobs\GenerateEmbeddings;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Models\Conversation;
use Hypervel\Ai\Prompts\AgentPrompt;
use Hypervel\Ai\Responses\AgentResponse;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\Step;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Ai\Responses\Data\Usage;
use Hypervel\Ai\Responses\EmbeddingsResponse;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Storage\DatabaseConversationStore;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Builder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_diff_key;
use function array_flip;
use function array_map;
use function count;
use function crc32;
use function dirname;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function iterator_to_array;
use function serialize;
use function str_contains;
use function str_repeat;
use function unserialize;
use function usleep;

#[WithConfig('database.default', 'testing')]
#[WithConfig('database.connections.testing.foreign_key_constraints', true)]
class AiTenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AiServiceProvider::class,
        ];
    }

    /**
     * Configure array caching for embeddings tests.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'ai.caching.embeddings.store' => 'array',
            'ai.providers.tenant-embed' => ['driver' => 'tenant-embed', 'key' => 'key-1'],
            'ai.providers.tenant-embed-failover' => ['driver' => 'tenant-embed-failover', 'key' => 'key-1'],
            'ai.providers.tenant-embed-secondary' => ['driver' => 'tenant-embed-secondary', 'key' => 'key-1'],
            'cache.stores.array.serialize' => true,
        ]);
    }

    /**
     * Load AI's stock conditional migration after Tenancy's root migration.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(dirname(__DIR__, 3) . '/src/ai/database/migrations');
    }

    #[DataProvider('participantKeyTypes')]
    public function testConditionalMigrationCreatesTenantLayoutForSupportedMorphTypes(string $morphType, int|string $participantId, string $columnType): void
    {
        $migration = require dirname(__DIR__, 3) . '/src/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php';
        $migration->down();

        Builder::defaultMorphKeyType($morphType);

        try {
            $migration->up();

            $this->assertTrue(Schema::hasColumn('agent_conversations', 'tenant_id'));
            $this->assertTrue(Schema::hasColumn('agent_conversation_messages', 'tenant_id'));
            $this->assertSame($columnType, Schema::getColumnType('agent_conversations', 'participant_id'));
            $this->assertSame($columnType, Schema::getColumnType('agent_conversation_messages', 'participant_id'));

            $tenant = Tenant::factory()->create(['slug' => "ai-{$morphType}"]);
            $tenancy = $this->app->make(TenancyManager::class);

            $tenancy->forTenant($tenant, function () use ($participantId): void {
                $conversation = Conversation::create([
                    'id' => (string) Str::uuid7(),
                    'participant_type' => 'user',
                    'participant_id' => $participantId,
                    'title' => 'Scoped',
                ]);
                $message = $conversation->messages()->create([
                    'id' => (string) Str::uuid7(),
                    'participant_type' => 'user',
                    'participant_id' => $participantId,
                    'agent' => AnonymousAgent::class,
                    'role' => 'user',
                    'content' => 'Hi',
                    'attachments' => [],
                    'steps' => [],
                    'usage' => [],
                    'meta' => [],
                    'status' => MessageStatus::Completed,
                ]);

                $this->assertSame((string) $participantId, (string) $conversation->fresh()->participant_id);
                $this->assertSame((string) $participantId, (string) $message->fresh()->participant_id);
            });
        } finally {
            Builder::defaultMorphKeyType('int');
        }
    }

    /**
     * Provide the supported participant key families.
     */
    public static function participantKeyTypes(): array
    {
        return [
            'integer' => ['int', 42, 'integer'],
            'uuid' => ['uuid', '019c1234-5678-7abc-8def-0123456789ab', 'varchar'],
            'ulid' => ['ulid', '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'varchar'],
        ];
    }

    public function testConversationStoreAndModelsEnforceTenantIsolationAndWriteFreeze(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'ai-write-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'ai-write-b']);
        $importShell = Tenant::factory()->create(['slug' => 'ai-import-shell']);
        $importShell->withLifecycleMutation(static function () use ($importShell): void {
            $importShell->forceFill([
                'status' => TenantStatus::Provisioning,
                'imported_manifest_hash' => str_repeat('a', 32),
                'import_finalization' => ['skipped_rows' => []],
            ])->save();
        });

        $tenancy = $this->app->make(TenancyManager::class);
        /** @var DatabaseConversationStore $store */
        $store = $this->app->make(ConversationStore::class);
        $allowingOverrideStore = new class extends DatabaseConversationStore {
            protected function ensureWriteAllowed(): void
            {
            }
        };
        $denyingOverrideStore = new class extends DatabaseConversationStore {
            protected function ensureWriteAllowed(): void
            {
                throw new RuntimeException('Write denied by app policy.');
            }
        };

        $this->assertThrows(
            static fn () => $store->storeConversation('user', 1, 'Central'),
            TenantContextMissingException::class,
            'Tenancy::forTenant()',
        );

        $tenancy->withoutTenantScope(function () use ($store): void {
            $this->assertThrows(
                static fn () => Conversation::query()->count(),
                TenantContextMissingException::class,
            );
            $this->assertThrows(
                static fn () => $store->latestConversationId('user', 1, AnonymousAgent::class),
                TenantContextMissingException::class,
            );
        });

        [$conversationA, $pausedResponse] = $tenancy->forTenant($tenantA, function () use ($store): array {
            $id = (string) Str::uuid7();
            $response = $this->response()->withSteps(collect([
                new Step('', [new ToolCall('call-1', 'run_action', [])], [], FinishReason::ToolCalls, new TextUsage, new Meta, '', []),
            ]))->withPendingApprovals(collect([new PendingApproval('call-1', 'run_action', [], 'Needs approval')]));
            $store->storeTurn($id, 'Tenant A', 'user', 1, $this->prompt(), $response);

            return [$id, $response];
        });

        $conversationB = $tenancy->forTenant($tenantB, function () use ($store): string {
            $id = (string) Str::uuid7();
            $store->storeTurn($id, 'Tenant B', 'user', 1, $this->prompt(), $this->response());

            return $id;
        });

        $tenancy->forTenant($tenantA, function () use ($denyingOverrideStore, $conversationA): void {
            $this->assertTrue($denyingOverrideStore->conversationBelongsTo($conversationA, 'user', 1));

            try {
                $denyingOverrideStore->storeConversation('user', 1, 'Denied');
                $this->fail('Expected custom app write policy to reject write on active tenant.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Write denied by app policy.', $exception->getMessage());
            }
        });

        $tenancy->forTenant($tenantB, function () use ($store, $conversationA, $conversationB): void {
            $this->assertFalse($store->conversationBelongsTo($conversationA, 'user', 1));
            $this->assertTrue($store->conversationBelongsTo($conversationB, 'user', 1));
            $this->assertSame($conversationB, $store->latestConversationId('user', 1, AnonymousAgent::class));
            $this->assertSame([$conversationB], Conversation::query()->pluck('id')->all());
        });

        $claim = $tenancy->forTenant($tenantA, static fn () => $store->claimPendingApprovals($conversationA, ['call-1']));
        $this->assertNotNull($claim);

        config()->set('tenancy.data_operations.lock_store', 'array');
        $suspendedA = $this->app->make(SuspendTenant::class)->handle($tenantA);
        $archivedA = $this->app->make(ArchiveTenant::class)->handle($suspendedA);

        $tenancy->forTenant($archivedA, function () use ($store, $allowingOverrideStore, $conversationA, $pausedResponse, $claim): void {
            $this->assertTrue($store->conversationBelongsTo($conversationA, 'user', 1));
            $this->assertSame($conversationA, $store->latestConversationId('user', 1, AnonymousAgent::class));
            $this->assertCount(3, $store->getLatestConversationMessages($conversationA, 10));
            $this->assertCount(2, $store->paginateConversationMessages($conversationA)->items());
            $conversation = Conversation::query()->whereKey($conversationA)->firstOrFail();
            $conversation->refresh();
            $message = $conversation->messages()->firstOrFail();

            $storeWrites = [
                fn () => $allowingOverrideStore->storeConversation('user', 1, 'Blocked'),
                fn () => $allowingOverrideStore->storeUserMessage($conversationA, 'user', 1, AnonymousAgent::class, new UserMessage('Blocked')),
                fn () => $allowingOverrideStore->storeAssistantMessage($conversationA, 'user', 1, $this->prompt(), $pausedResponse),
                fn () => $allowingOverrideStore->storeTurn($conversationA, null, 'user', 1, $this->prompt(), $this->response()),
                fn () => $allowingOverrideStore->claimPendingApprovals($conversationA, ['call-1']),
                fn () => $allowingOverrideStore->recordApprovalResult($claim, new ToolResult('call-1', 'run_action', [], 'ok')),
                fn () => $allowingOverrideStore->storeApprovalResults($conversationA, [new ToolResult('call-1', 'run_action', [], 'ok')]),
            ];

            foreach ($storeWrites as $write) {
                try {
                    $write();
                    $this->fail('Expected TenantArchivedException on archived store write.');
                } catch (TenantArchivedException) {
                }
            }

            $modelWrites = [
                static fn () => Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Blocked']),
                static fn () => $conversation->update(['title' => 'Blocked']),
                static fn () => $conversation->delete(),
                static fn () => $message->update(['content' => 'Blocked']),
                static fn () => $message->delete(),
            ];

            foreach ($modelWrites as $write) {
                try {
                    $write();
                    $this->fail('Expected TenantArchivedException on archived model write.');
                } catch (TenantArchivedException) {
                }
            }
        });

        $tenancy->withImportFinalization($importShell, $importShell->imported_manifest_hash, function () use ($tenancy): void {
            $run = Ai::captureContext();
            $this->assertThrows(fn () => $run(fn () => $tenancy->ensureTenantWriteAllowed('conversation')), TenantLifecycleException::class);
        });

        $tenancy->forTenant($importShell, function () use ($allowingOverrideStore): void {
            try {
                $allowingOverrideStore->storeConversation('user', 1, 'Shell');
                $this->fail('Expected TenantLifecycleException on import shell store write.');
            } catch (TenantLifecycleException) {
            }

            try {
                Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Shell']);
                $this->fail('Expected TenantLifecycleException on import shell model write.');
            } catch (TenantLifecycleException) {
            }
        });
    }

    #[DataProvider('cacheModes')]
    public function testEmbeddingsCacheIsScopedByTenantAndSupportsSharingAcrossTenants(bool $individually): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'embed-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'embed-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        $calls = 0;
        $this->registerFakeEmbeddingDriver('tenant-embed', static function (array $inputs) use (&$calls): EmbeddingsResponse {
            ++$calls;

            return new EmbeddingsResponse(
                array_map(static fn (string $input): array => [$calls, crc32($input)], $inputs),
                new Usage(count($inputs)),
                new Meta('tenant-embed', 'embed-model'),
            );
        });

        $aFirst = $tenancy->forTenant($tenantA, static fn () => Embeddings::for(['alpha'])->cache(3600, individually: $individually)->generate('tenant-embed'));
        $aSecond = $tenancy->forTenant($tenantA, static fn () => Embeddings::for(['alpha'])->cache(3600, individually: $individually)->generate('tenant-embed'));
        $bFirst = $tenancy->forTenant($tenantB, static fn () => Embeddings::for(['alpha', 'beta'])->cache(3600, individually: $individually)->generate('tenant-embed'));
        $centralFirst = Embeddings::for(['alpha'])->cache(3600, individually: $individually)->generate('tenant-embed');

        $this->assertSame($aFirst->embeddings, $aSecond->embeddings);
        $this->assertNotSame($aFirst->embeddings[0], $bFirst->embeddings[0]);
        $this->assertNotSame($aFirst->embeddings[0], $centralFirst->embeddings[0]);
        $this->assertSame(3, $calls);

        Ai::resolveEmbeddingsCacheScopeUsing(static fn (): ?string => CoroutineContext::get('ai-test.app-scope'));
        CoroutineContext::set('ai-test.app-scope', 'catalog-v1');

        $sharedA = $tenancy->forTenant($tenantA, static fn () => Embeddings::for(['shared-doc'])->cache(3600, individually: $individually)->cacheAcrossTenants()->generate('tenant-embed'));
        $sharedB = $tenancy->forTenant($tenantB, static fn () => Embeddings::for(['shared-doc'])->cache(3600, individually: $individually)->cacheAcrossTenants()->generate('tenant-embed'));
        $this->assertSame($sharedA->embeddings, $sharedB->embeddings);
        $this->assertSame(4, $calls);

        CoroutineContext::set('ai-test.app-scope', 'catalog-v2');
        $sharedV2 = $tenancy->forTenant($tenantB, static fn () => Embeddings::for(['shared-doc'])->cache(3600, individually: $individually)->cacheAcrossTenants()->generate('tenant-embed'));
        $this->assertNotSame($sharedA->embeddings, $sharedV2->embeddings);
        $this->assertSame(5, $calls);

        CoroutineContext::set('ai-test.app-scope', 'catalog-v1');
        $pending = Embeddings::for(['shared-doc'])->cache(3600, individually: $individually)->cacheAcrossTenants();
        /** @var GenerateEmbeddings $job */
        $job = unserialize(serialize(new GenerateEmbeddings($pending, 'tenant-embed')));
        $tenancy->forTenant($tenantB, static fn () => $job->handle());
        $this->assertSame(5, $calls);

        $failoverCalls = 0;
        $this->registerFakeEmbeddingDriver('tenant-embed-failover', static function (): never {
            throw new ProviderOverloadedException('Primary failed.');
        });
        $this->registerFakeEmbeddingDriver('tenant-embed-secondary', static function (array $inputs) use (&$failoverCalls): EmbeddingsResponse {
            ++$failoverCalls;

            return new EmbeddingsResponse(
                array_map(static fn (string $input): array => [$failoverCalls, crc32($input)], $inputs),
                new Usage(count($inputs)),
                new Meta('tenant-embed-secondary', 'embed-model'),
            );
        });
        CoroutineContext::forget('ai-test.app-scope');

        $fa = $tenancy->forTenant($tenantA, static fn () => Embeddings::for(['failover-text'])->cache(3600, individually: $individually)->generate(['tenant-embed-failover', 'tenant-embed-secondary']));
        $fb = $tenancy->forTenant($tenantB, static fn () => Embeddings::for(['failover-text'])->cache(3600, individually: $individually)->generate(['tenant-embed-failover', 'tenant-embed-secondary']));
        $this->assertNotSame($fa->embeddings, $fb->embeddings);
        $this->assertSame(2, $failoverCalls);
    }

    /**
     * Provide both supported caching modes.
     */
    public static function cacheModes(): array
    {
        return ['individual' => [true], 'whole response' => [false]];
    }

    public function testDeferredStreamRestoresCapturedTenantAndCentralContextAndNestsAppCapture(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'stream-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'stream-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        Ai::captureContextUsing(static function (): Closure {
            $marker = CoroutineContext::get('ai-test.marker');

            return static function (Closure $callback) use ($marker): mixed {
                $previous = CoroutineContext::get('ai-test.marker');
                CoroutineContext::set('ai-test.marker', $marker);

                try {
                    return $callback();
                } finally {
                    CoroutineContext::set('ai-test.marker', $previous);
                }
            };
        });

        $observedA = [];
        $streamA = $tenancy->forTenant($tenantA, function () use (&$observedA, $tenancy): StreamableAgentResponse {
            CoroutineContext::set('ai-test.marker', 'marker-a');

            return (new StreamableAgentResponse('inv-a', function () use (&$observedA, $tenancy): Generator {
                try {
                    $observedA['produce'] = [$tenancy->tenantKey(), CoroutineContext::get('ai-test.marker')];
                    yield new TextDelta('1', 'msg', 'Hello', 1);
                } finally {
                    $observedA['cleanup'] = [$tenancy->tenantKey(), CoroutineContext::get('ai-test.marker')];
                }
            }))->usingContext(Ai::captureContext())->then(function () use (&$observedA, $tenancy): void {
                $observedA['then'] = [$tenancy->tenantKey(), CoroutineContext::get('ai-test.marker')];
                Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Streamed A']);
            });
        });

        [[$consumerYields, $afterB]] = parallel([
            function () use ($tenancy, $tenantB, $streamA): array {
                return $tenancy->forTenant($tenantB, static function () use ($tenancy, $streamA): array {
                    CoroutineContext::set('ai-test.marker', 'marker-b');
                    $yields = [];

                    foreach ($streamA as $event) {
                        $yields[] = [$tenancy->tenantKey(), CoroutineContext::get('ai-test.marker')];
                    }

                    return [$yields, [$tenancy->tenantKey(), CoroutineContext::get('ai-test.marker')]];
                });
            },
        ]);

        $this->assertSame([[$tenantB->id, 'marker-b']], $consumerYields);
        $this->assertSame([$tenantB->id, 'marker-b'], $afterB);
        $this->assertSame([$tenantA->id, 'marker-a'], $observedA['produce']);
        $this->assertSame([$tenantA->id, 'marker-a'], $observedA['cleanup']);
        $this->assertSame([$tenantA->id, 'marker-a'], $observedA['then']);
        $this->assertSame([$tenantA->id], DB::table('agent_conversations')->pluck('tenant_id')->all());

        CoroutineContext::set('ai-test.marker', 'marker-central');
        $observedCentral = [];
        $centralStream = (new StreamableAgentResponse('inv-central', function () use (&$observedCentral, $tenancy): Generator {
            $observedCentral['produce'] = [$tenancy->tenantKey(), $tenancy->isBypassed(), CoroutineContext::get('ai-test.marker')];
            yield new TextDelta('1', 'msg', 'Central', 1);
        }))->usingContext(Ai::captureContext());

        $tenancy->forTenant($tenantB, function () use ($tenancy, $centralStream, $tenantB): void {
            CoroutineContext::set('ai-test.marker', 'marker-b');
            iterator_to_array($centralStream);
            $this->assertSame($tenantB->id, $tenancy->tenantKey());
            $this->assertSame('marker-b', CoroutineContext::get('ai-test.marker'));
        });

        $this->assertSame([null, false, 'marker-central'], $observedCentral['produce']);

        $centralRole = new DomainRole('central', 'web', false, 'platform', 'domain', null, 'abort', DomainCanonicalBehavior::Serve);
        $tokenRole = new DomainRole('api', 'api', false, null, 'token', null, 'abort', DomainCanonicalBehavior::Serve);

        $tenancy->setRole($centralRole);

        try {
            $sameRoleRunner = Ai::captureContext();
            $this->assertNotNull($sameRoleRunner);
            $this->assertSame($centralRole, $sameRoleRunner(static fn () => $tenancy->currentRole()));
            $this->assertSame($centralRole, $tenancy->currentRole());
        } finally {
            $tenancy->forgetTenant();
        }

        $rolelessRunner = Ai::captureContext();
        $this->assertNotNull($rolelessRunner);
        $tenancy->setRole($tokenRole);

        try {
            $this->assertNull($rolelessRunner(static fn () => $tenancy->currentRole()));
            $this->assertSame($tokenRole, $tenancy->currentRole());
        } finally {
            $tenancy->forgetTenant();
        }

        $tenancy->withoutTenantScope(function () use ($tenancy): void {
            $centralBypassRunner = Ai::captureContext();
            $this->assertNotNull($centralBypassRunner);
            $this->assertFalse($centralBypassRunner(static fn (): bool => $tenancy->isBypassed()));
            $this->assertTrue($tenancy->isBypassed());
        });

        $nestedObserved = [];
        $innerStream = $tenancy->forTenant($tenantB, static function () use (&$nestedObserved, $tenancy): StreamableAgentResponse {
            return (new StreamableAgentResponse('inv-inner', static function () use (&$nestedObserved, $tenancy): Generator {
                $nestedObserved['inner'] = $tenancy->tenantKey();
                yield new TextDelta('1', 'msg', 'Inner', 1);
            }))->usingContext(Ai::captureContext());
        });

        $outerStream = $tenancy->forTenant($tenantA, static function () use (&$nestedObserved, $tenancy, $innerStream): StreamableAgentResponse {
            return (new StreamableAgentResponse('inv-outer', static function () use (&$nestedObserved, $tenancy, $innerStream): Generator {
                $nestedObserved['outer_before'] = $tenancy->tenantKey();
                iterator_to_array($innerStream);
                $nestedObserved['outer_after'] = $tenancy->tenantKey();
                yield new TextDelta('1', 'msg', 'Outer', 1);
            }))->usingContext(Ai::captureContext());
        });

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantB, $outerStream): void {
            iterator_to_array($outerStream);
            $this->assertSame($tenantB->id, $tenancy->tenantKey());
        });

        $this->assertSame([
            'outer_before' => $tenantA->id,
            'inner' => $tenantB->id,
            'outer_after' => $tenantA->id,
        ], $nestedObserved);

        $failure = new RuntimeException('Stream broke.');
        $failingStream = $tenancy->forTenant($tenantA, static fn (): StreamableAgentResponse => (new StreamableAgentResponse('inv-fail', static function () use ($failure): Generator {
            yield new TextDelta('1', 'msg', 'Partial', 1);

            throw $failure;
        }))->usingContext(Ai::captureContext()));

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantB, $failingStream, $failure): void {
            try {
                iterator_to_array($failingStream);
                $this->fail('Expected stream exception.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            $this->assertSame($tenantB->id, $tenancy->tenantKey());
        });
    }

    public function testDeferredStreamDoesNotInheritBypassOrCleanupPrivilegesAndPreservesRefreshedArchivedState(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'priv-a']);
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenantA, function () use ($tenancy, $tenantA): void {
            $sawBypass = null;
            $stream = (new StreamableAgentResponse('inv-priv', function () use ($tenancy, &$sawBypass): Generator {
                $sawBypass = $tenancy->isBypassed();
                yield new TextDelta('1', 'msg', 'Hello', 1);
            }))->usingContext(Ai::captureContext())->then(static function (): void {
                Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Should fail after archive']);
            });

            config()->set('tenancy.data_operations.lock_store', 'array');
            $suspended = $this->app->make(SuspendTenant::class)->handle($tenantA);
            $this->app->make(ArchiveTenant::class)->handle($suspended);
            $this->assertSame(TenantStatus::Archived, $tenancy->tenantOrFail()->getTenantStatus());

            $tenancy->withoutTenantScope(function () use ($tenancy, $stream, &$sawBypass): void {
                $this->assertTrue($tenancy->isBypassed());

                try {
                    iterator_to_array($stream);
                    $this->fail('Expected TenantArchivedException under withoutTenantScope().');
                } catch (TenantArchivedException) {
                }

                $this->assertFalse($sawBypass);
                $this->assertTrue($tenancy->isBypassed());
                $this->assertSame(TenantStatus::Archived, $tenancy->tenantOrFail()->getTenantStatus());
            });

            $stream2 = (new StreamableAgentResponse('inv-cleanup', static function (): Generator {
                yield new TextDelta('1', 'msg', 'Hello', 1);
            }))->usingContext(Ai::captureContext())->then(static function (): void {
                Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Blocked cleanup']);
            });

            $tenancy->withExternalStateCleanup(function () use ($tenancy, $stream2): void {
                try {
                    iterator_to_array($stream2);
                    $this->fail('Expected TenantArchivedException under withExternalStateCleanup().');
                } catch (TenantArchivedException) {
                }

                $this->assertTrue($tenancy->captureState()?->externalStateCleanup);
            });
        });

        $this->assertSame(0, DB::table('agent_conversations')->count());
    }

    public function testDeferredStreamRejectsArchivedTenantWritesAcrossContexts(): void
    {
        config()->set('tenancy.data_operations.lock_store', 'array');

        $tenantA = Tenant::factory()->create(['slug' => 'archive-before-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'archive-before-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        $captureWriteStream = static fn (string $invocation): StreamableAgentResponse => $tenancy->forTenant(
            $tenantA,
            static fn (): StreamableAgentResponse => (new StreamableAgentResponse($invocation, static function (): Generator {
                yield new TextDelta('1', 'msg', 'Hello', 1);
            }))->usingContext(Ai::captureContext())->then(static function (): void {
                Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Should fail after archive']);
            }),
        );

        $centralStream = $captureWriteStream('inv-before-archive-central');
        $foreignStream = $captureWriteStream('inv-before-archive-foreign');

        $suspendedA = $this->app->make(SuspendTenant::class)->handle($tenantA);
        $this->app->make(ArchiveTenant::class)->handle($suspendedA);

        $this->assertThrows(static fn (): array => iterator_to_array($centralStream), TenantArchivedException::class);
        $this->assertNull($tenancy->tenantKey());

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantB, $foreignStream): void {
            $this->assertThrows(static fn (): array => iterator_to_array($foreignStream), TenantArchivedException::class);
            $this->assertSame($tenantB->id, $tenancy->tenantKey());
        });

        $this->assertSame(0, DB::table('agent_conversations')->count());
    }

    public function testDeferredStreamReusesSingleLookupAcrossDeltasAndReloadsLateThenAfterArchive(): void
    {
        config()->set('tenancy.data_operations.lock_store', 'array');

        $tenantA = Tenant::factory()->create(['slug' => 'deltas-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'deltas-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        $stream = $tenancy->forTenant($tenantA, static fn (): StreamableAgentResponse => (new StreamableAgentResponse('inv-deltas', static function (): Generator {
            for ($index = 1; $index <= 5; ++$index) {
                yield new TextDelta((string) $index, 'msg', "chunk-{$index}", $index);
            }
        }))->usingContext(Ai::captureContext()));

        $tenantQueries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$tenantQueries, $tenantA): void {
            if (str_contains($query->sql, 'tenants') && in_array($tenantA->id, $query->bindings, true)) {
                ++$tenantQueries;
            }
        });

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantB, $stream, &$tenantQueries): void {
            $this->assertCount(5, iterator_to_array($stream));
            $this->assertSame(1, $tenantQueries);
            $this->assertSame($tenantB->id, $tenancy->tenantKey());
        });

        $suspendedA = $this->app->make(SuspendTenant::class)->handle($tenantA);
        $this->app->make(ArchiveTenant::class)->handle($suspendedA);

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantB, $stream): void {
            $this->assertThrows(static function () use ($stream): void {
                $stream->then(static function (): void {
                    Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Should fail on late then']);
                });
            }, TenantArchivedException::class);

            $this->assertSame($tenantB->id, $tenancy->tenantKey());
        });

        $this->assertSame(0, DB::table('agent_conversations')->count());
    }

    #[TestWith([true], 'saved')]
    #[TestWith([false], 'unsaved')]
    public function testReusedDeferredStreamRunnerIsolatesTenantModelsAcrossCoroutines(bool $saved): void
    {
        if ($saved) {
            $tenantA = Tenant::factory()->create(['slug' => 'runner-a']);
        } else {
            $tenantA = new Tenant(['name' => 'Draft A', 'slug' => 'draft-a']);
            $tenantA->id = (string) Str::uuid7();
        }

        $tenantB = Tenant::factory()->create(['slug' => 'runner-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        if (! $saved) {
            $this->expectsDatabaseQueryCount(0);
        }

        $sharedRunner = $tenancy->forTenant($tenantA, static fn (): ?Closure => Ai::captureContext());
        $this->assertNotNull($sharedRunner);

        if (! $saved) {
            $tenantA->name = 'Mutated After Capture';
        }

        $tenancy->forTenant($tenantB, function () use ($tenancy, $tenantA, $tenantB, $sharedRunner, $saved): void {
            $parentModel = $sharedRunner(static fn () => $tenancy->tenantOrFail());

            $this->assertSame($tenantA->id, $parentModel->getTenantKey());
            $this->assertSame($tenantB->id, $tenancy->tenantKey());

            if (! $saved) {
                $this->assertSame('Draft A', $parentModel->name);
                $this->assertNotSame($tenantA, $parentModel);
                $parentModel->name = 'Parent Local Edit';
            }

            [[$childInitialKey, $childModel, $childAfterKey]] = parallel([
                static function () use ($tenancy, $sharedRunner): array {
                    $initialKey = $tenancy->tenantKey();
                    $model = $sharedRunner(static fn () => $tenancy->tenantOrFail());

                    return [$initialKey, $model, $tenancy->tenantKey()];
                },
            ]);

            $this->assertSame($tenantB->id, $childInitialKey);
            $this->assertSame($tenantA->id, $childModel->getTenantKey());
            $this->assertNotSame($parentModel, $childModel);
            $this->assertSame($tenantB->id, $childAfterKey);
            $this->assertSame($tenantB->id, $tenancy->tenantKey());

            $parentAfterChild = $sharedRunner(static fn () => $tenancy->tenantOrFail());
            $this->assertSame($parentModel, $parentAfterChild);

            if (! $saved) {
                $this->assertSame('Draft A', $childModel->name);
                $this->assertSame('Parent Local Edit', $parentAfterChild->name);
            }
        });
    }

    public function testDeferredStreamRestoresMatchingCallerFrameOnMutationOrFailure(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'restore-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'restore-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        $assertRestored = function () use ($tenancy, $tenantB): void {
            $expected = [$tenancy->tenantKey(), $tenancy->currentRole()];
            $failure = new RuntimeException('Mutated before throw.');
            $stream = (new StreamableAgentResponse('inv-mutate', static function () use ($tenancy, $tenantB, $failure): Generator {
                $tenancy->setTenant($tenantB);
                yield new TextDelta('1', 'msg', 'Leaked', 1);

                $tenancy->setTenant($tenantB);

                throw $failure;
            }))->usingContext(Ai::captureContext());

            $observed = [];

            try {
                foreach ($stream as $event) {
                    $observed[] = [$tenancy->tenantKey(), $tenancy->currentRole()];
                }

                $this->fail('Expected failure from mutating stream.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            $this->assertSame([$expected], $observed);
            $this->assertSame($expected, [$tenancy->tenantKey(), $tenancy->currentRole()]);
        };

        $tenancy->forTenant($tenantA, $assertRestored);
        $assertRestored();

        $tenancy->setRole(new DomainRole('central', 'web', false, 'platform', 'domain', null, 'abort', DomainCanonicalBehavior::Serve));

        try {
            $assertRestored();
        } finally {
            $tenancy->forgetTenant();
        }
    }

    public function testConcurrentCoroutinesKeepConversationsIsolated(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'concurrent-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'concurrent-b']);
        $tenancy = $this->app->make(TenancyManager::class);

        [$idA, $idB] = parallel([
            static fn (): string => $tenancy->forTenant($tenantA, static function (): string {
                usleep(5000);

                return Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Concurrent A'])->id;
            }),
            static fn (): string => $tenancy->forTenant($tenantB, static function (): string {
                usleep(5000);

                return Conversation::create(['id' => (string) Str::uuid7(), 'title' => 'Concurrent B'])->id;
            }),
        ]);

        $this->assertSame($tenantA->id, DB::table('agent_conversations')->where('id', $idA)->value('tenant_id'));
        $this->assertSame($tenantB->id, DB::table('agent_conversations')->where('id', $idB)->value('tenant_id'));
    }

    #[DataProvider('providerOrders')]
    public function testEarlyAiResolutionConfiguresTenancyInBothProviderOrders(array $providers): void
    {
        $app = TestbenchApplication::create(
            resolvingCallback: static function (Application $app): void {
                $app->booting(static function () use ($app): void {
                    $app->make('config')->set([
                        'tenancy.data_operations.lock_store' => 'database',
                        'tenancy.redis.purge_connections' => [],
                    ]);
                });
            },
            options: [
                'extra' => [
                    'dont-discover' => ['*'],
                    'providers' => $providers,
                ],
            ],
        );

        try {
            $manager = $app->make(AiManager::class);
            $this->assertTrue($manager->usesTenancyIntegration());
            $this->assertSame('tenant_id', $manager->conversationPartitionColumn());

            // Competing partition registration is rejected.
            $this->expectException(LogicException::class);
            $manager->resolveConversationPartitionUsing('account_id', static fn (): string => 'x');
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
        }
    }

    /**
     * Provide both provider orders with an early consumer resolving AiManager during register().
     */
    public static function providerOrders(): array
    {
        return [
            'ai first with early consumer' => [[
                DomainParserServiceProvider::class,
                AiServiceProvider::class,
                EarlyAiConsumerProvider::class,
                TenancyServiceProvider::class,
            ]],
            'tenancy first with early consumer' => [[
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                EarlyAiConsumerProvider::class,
                AiServiceProvider::class,
            ]],
        ];
    }

    public function testCompetingPartitionRegisteredBeforeTenancyFailsWithMisconfiguration(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Tenancy partitions AI conversations by [tenant_id]. Remove competing Ai::resolveConversationPartitionUsing() calls.');

        try {
            TestbenchApplication::create(
                resolvingCallback: static function (Application $app): void {
                    $app->booting(static function () use ($app): void {
                        $app->make('config')->set([
                            'tenancy.data_operations.lock_store' => 'database',
                            'tenancy.redis.purge_connections' => [],
                        ]);
                    });
                },
                options: [
                    'extra' => [
                        'dont-discover' => ['*'],
                        'providers' => [
                            DomainParserServiceProvider::class,
                            CompetingAiPartitionProvider::class,
                            AiServiceProvider::class,
                            TenancyServiceProvider::class,
                        ],
                    ],
                ],
            );
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
        }
    }

    public function testPrebuiltAiManagerInstalledInBootEnforcesTenantIsolation(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $store = $this->app->make(ConversationStore::class);
        $tenantA = Tenant::factory()->create(['slug' => 'prebuilt-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'prebuilt-b']);

        $conversationA = $tenancy->forTenant($tenantA, static function () use ($store): string {
            $id = $store->storeConversation('users', 42, 'Tenant A');
            $store->storeUserMessage($id, 'users', 42, AnonymousAgent::class, new UserMessage('Hello A'));

            return $id;
        });
        $conversationB = $tenancy->forTenant($tenantB, static function () use ($store): string {
            $id = $store->storeConversation('users', 42, 'Tenant B');
            $store->storeUserMessage($id, 'users', 42, AnonymousAgent::class, new UserMessage('Hello B'));

            return $id;
        });

        $this->app->register(PrebuiltAiManagerBootProvider::class);

        $this->assertSame(
            $conversationA,
            $tenancy->forTenant($tenantA, static fn (): ?string => $store->latestConversationId('users', 42, AnonymousAgent::class)),
        );
        $this->assertFalse(
            $tenancy->forTenant($tenantA, static fn (): bool => $store->conversationBelongsTo($conversationB, 'users', 42)),
        );
        $this->assertSame(
            $conversationB,
            $tenancy->forTenant($tenantB, static fn (): ?string => $store->latestConversationId('users', 42, AnonymousAgent::class)),
        );
        $this->assertFalse(
            $tenancy->forTenant($tenantB, static fn (): bool => $store->conversationBelongsTo($conversationA, 'users', 42)),
        );
    }

    public function testAiProviderDoesNotAttachTenancyWhenTenancyIsNotBound(): void
    {
        $app = TestbenchApplication::create(options: [
            'extra' => [
                'dont-discover' => ['*'],
                'providers' => [AiServiceProvider::class],
            ],
        ]);

        try {
            $manager = $app->make(AiManager::class);
            $this->assertFalse($manager->usesTenancyIntegration());
            $this->assertNull($manager->conversationPartitionColumn());
            $this->assertNull($manager->captureContext());
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
        }
    }

    /**
     * Register a contract-only embedding provider.
     */
    private function registerFakeEmbeddingDriver(string $driver, Closure $generate): void
    {
        Ai::extend($driver, function (Application $app, array $config) use ($driver, $generate): EmbeddingProvider {
            $provider = Double::for(EmbeddingProvider::class)->strict();
            $provider->allows('name')->returns($driver);
            $provider->allows('driver')->returns($driver);
            $provider->allows('providerCredentials')->returns(['key' => $config['key']]);
            $provider->allows('additionalConfiguration')->returns(array_diff_key($config, array_flip(['name', 'driver', 'key'])));
            $provider->allows('defaultEmbeddingsModel')->returns('embed-model');
            $provider->allows('defaultEmbeddingsDimensions')->returns(2);
            $provider->allows('withHeaders');
            $provider->allows('embeddings')->resolves($generate);

            return $provider;
        });
    }

    /**
     * Build a minimal agent prompt for store tests.
     */
    private function prompt(): AgentPrompt
    {
        return new AgentPrompt(
            new AnonymousAgent('', [], []),
            'Hello',
            [],
            Double::for(TextProvider::class)->strict(),
            'model',
        );
    }

    /**
     * Build a minimal agent response for store tests.
     */
    private function response(): AgentResponse
    {
        return new AgentResponse('invocation', 'Hello back', new TextUsage, new Meta('test', 'model'));
    }
}

class EarlyAiConsumerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(AiManager::class);
    }
}

class CompetingAiPartitionProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(AiManager::class)->resolveConversationPartitionUsing(
            'account_id',
            static fn (): string => 'custom',
        );
    }
}

class PrebuiltAiManagerBootProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->instance(AiManager::class, new AiManager($this->app));
    }
}
