<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ai\Database;

use Hypervel\Ai\AiServiceProvider;
use Hypervel\Ai\AnonymousAgent;
use Hypervel\Ai\Enums\MessageStatus;
use Hypervel\Ai\Models\Conversation;
use Hypervel\Ai\Models\ConversationMessage;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\QueryException;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;

use function array_any;
use function array_column;
use function array_search;
use function bin2hex;
use function dirname;
use function random_bytes;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantAiMigrationDatabaseTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            AiServiceProvider::class,
        ];
    }

    /**
     * Define the integration test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
        ]);
    }

    public function testTenantAiMigrationBuildsValidSchemaIndexesAndCompositeForeignKeys(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver): void {
            $migration = require dirname(__DIR__, 4) . '/src/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php';
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
            $schema = $connection->getSchemaBuilder();

            try {
                $migration->up();

                $this->assertTrue($schema->hasColumn('agent_conversations', 'tenant_id'));
                $this->assertTrue($schema->hasColumn('agent_conversation_messages', 'tenant_id'));

                $this->assertTrue($schema->hasIndex('agent_conversations', ['tenant_id', 'id'], 'unique'));
                $this->assertTrue($schema->hasIndex('agent_conversations', ['tenant_id', 'participant_type', 'participant_id', 'updated_at']));
                $this->assertTrue($schema->hasIndex('agent_conversation_messages', ['tenant_id', 'conversation_id', 'id']));
                $this->assertTrue($schema->hasIndex('agent_conversation_messages', ['tenant_id', 'participant_type', 'participant_id', 'agent', 'id']));
                $this->assertTrue($schema->hasIndex('agent_conversation_messages', ['tenant_id', 'conversation_id', 'status', 'id']));
                $this->assertTrue($schema->hasIndex('agent_conversation_messages', ['tenant_id', 'conversation_id', 'has_replay_blocks', 'id']));

                $prefix = $connection->getTablePrefix();
                $messageForeignKeys = $schema->getForeignKeys('agent_conversation_messages');
                $this->assertCount(2, $messageForeignKeys);
                $this->assertTrue(array_any(
                    $messageForeignKeys,
                    static fn (array $foreignKey): bool => $foreignKey['foreign_table'] === $prefix . 'tenants'
                        && $foreignKey['columns'] === ['tenant_id']
                        && $foreignKey['foreign_columns'] === ['id'],
                ));
                $this->assertTrue(array_any(
                    $messageForeignKeys,
                    static fn (array $foreignKey): bool => $foreignKey['foreign_table'] === $prefix . 'agent_conversations'
                        && $foreignKey['columns'] === ['tenant_id', 'conversation_id']
                        && $foreignKey['foreign_columns'] === ['tenant_id', 'id'],
                ));

                $tables = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), 'table');
                $this->assertContains('agent_conversations', $tables);
                $this->assertContains('agent_conversation_messages', $tables);
                $this->assertLessThan(
                    array_search('agent_conversation_messages', $tables, true),
                    array_search('agent_conversations', $tables, true),
                );

                $tenantA = Tenant::factory()->create(['slug' => 'ai-a-' . bin2hex(random_bytes(3))]);
                $tenantB = Tenant::factory()->create(['slug' => 'ai-b-' . bin2hex(random_bytes(3))]);
                $tenancy = $this->app->make(TenancyManager::class);

                $conversationId = $tenancy->forTenant($tenantA, static function (): string {
                    $conversation = Conversation::create([
                        'id' => (string) Str::uuid7(),
                        'participant_type' => 'user',
                        'participant_id' => 42,
                        'title' => 'Scoped',
                    ]);
                    $conversation->messages()->create([
                        'id' => (string) Str::uuid7(),
                        'participant_type' => 'user',
                        'participant_id' => 42,
                        'agent' => AnonymousAgent::class,
                        'role' => 'user',
                        'content' => 'Hi',
                        'attachments' => [],
                        'steps' => [],
                        'usage' => [],
                        'meta' => [],
                        'status' => MessageStatus::Completed,
                    ]);

                    return $conversation->id;
                });

                try {
                    $tenancy->forTenant($tenantB, static function () use ($conversationId): void {
                        ConversationMessage::create([
                            'id' => (string) Str::uuid7(),
                            'conversation_id' => $conversationId,
                            'participant_type' => 'user',
                            'participant_id' => 42,
                            'agent' => AnonymousAgent::class,
                            'role' => 'user',
                            'content' => 'Foreign',
                            'attachments' => [],
                            'steps' => [],
                            'usage' => [],
                            'meta' => [],
                            'status' => MessageStatus::Completed,
                        ]);
                    });
                    $this->fail("Expected cross-tenant composite FK rejection on [{$driver}].");
                } catch (QueryException) {
                    $this->assertSame(1, $connection->table('agent_conversation_messages')->count());
                }

                $tenancy->forTenant($tenantA, static function () use ($conversationId): void {
                    Conversation::query()->whereKey($conversationId)->firstOrFail()->delete();
                });
                $this->assertSame(0, $connection->table('agent_conversation_messages')->count());
            } finally {
                $migration->down();
            }

            $this->assertFalse($schema->hasTable('agent_conversation_messages'));
            $this->assertFalse($schema->hasTable('agent_conversations'));
        });
    }
}
