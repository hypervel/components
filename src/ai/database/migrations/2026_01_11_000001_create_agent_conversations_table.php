<?php

declare(strict_types=1);

use Hypervel\Ai\Migrations\AiMigration;
use Hypervel\Ai\Models\Conversation;
use Hypervel\Ai\Models\ConversationMessage;
use Hypervel\Container\Container;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\TenancyManager;

return new class extends AiMigration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $conversationsTable = config()->string('ai.conversations.tables.conversations', Conversation::DEFAULT_TABLE);
        $messagesTable = config()->string('ai.conversations.tables.messages', ConversationMessage::DEFAULT_TABLE);
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class);
        $tenantColumns = $usesTenancy ? ['tenant_id'] : [];
        $connection = Schema::getConnection();
        $prefix = $connection->getConfig('prefix_indexes') ? $connection->getTablePrefix() : '';
        $indexName = static function (string $table, string $suffix) use ($prefix): string {
            $stem = str_replace('-', '_', strtolower($prefix . Str::afterLast($table, '.')));
            $name = $stem . $suffix;

            // PostgreSQL limits identifiers to 63 bytes; retain readable names when they fit.
            return strlen($name) <= 63
                ? $name
                : mb_strcut($name, 0, 30, 'UTF-8') . '_' . hash('xxh128', $name);
        };

        Schema::create($conversationsTable, function (Blueprint $table) use ($conversationsTable, $usesTenancy, $tenantColumns, $indexName): void {
            $table->uuid('id')->primary();

            if ($usesTenancy) {
                $table->foreignUuid('tenant_id')
                    ->constrained('tenants', indexName: $indexName($conversationsTable, '_tenant_id_foreign'))
                    ->restrictOnDelete();
            }

            $table->string('participant_type')->nullable();
            $table->morphKey('participant_id')->nullable();
            $table->string('title');
            $table->timestamps();

            if ($usesTenancy) {
                $table->tenantUnique('id', $indexName($conversationsTable, '_tenant_id_unique'));
            }

            $table->index([...$tenantColumns, 'participant_type', 'participant_id', 'updated_at'], $indexName($conversationsTable, '_participant_index'));
        });

        Schema::create($messagesTable, function (Blueprint $table) use ($conversationsTable, $messagesTable, $usesTenancy, $tenantColumns, $indexName): void {
            $table->uuid('id')->primary();

            if ($usesTenancy) {
                $table->foreignUuid('tenant_id')
                    ->constrained('tenants', indexName: $indexName($messagesTable, '_tenant_id_foreign'))
                    ->restrictOnDelete();
                $table->foreignUuid('conversation_id');
                $table->sameTenantForeign(
                    $conversationsTable,
                    'conversation_id',
                    name: $indexName($messagesTable, '_conversation_id_foreign'),
                )->cascadeOnDelete();
            } else {
                $table->foreignUuid('conversation_id')
                    ->constrained($conversationsTable, indexName: $indexName($messagesTable, '_conversation_id_foreign'))
                    ->cascadeOnDelete();
            }

            $table->string('participant_type')->nullable();
            $table->morphKey('participant_id')->nullable();
            $table->string('agent');
            $table->string('role');
            $table->longText('content');
            // Keep opaque JSON unchanged, including key order and escaped NUL characters.
            $table->longText('attachments');
            $table->longText('steps');
            $table->longText('usage');
            $table->longText('meta');
            $table->string('status');
            $table->uuid('approval_claim')->nullable();
            $table->boolean('has_replay_blocks')->default(false);
            $table->timestamps();

            $table->index([...$tenantColumns, 'conversation_id', 'id'], $indexName($messagesTable, '_conversation_index'));
            $table->index([...$tenantColumns, 'participant_type', 'participant_id', 'agent', 'id'], $indexName($messagesTable, '_participant_index'));
            $table->index([...$tenantColumns, 'conversation_id', 'status', 'id'], $indexName($messagesTable, '_status_index'));
            $table->index([...$tenantColumns, 'conversation_id', 'has_replay_blocks', 'id'], $indexName($messagesTable, '_replay_index'));
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(config()->string('ai.conversations.tables.messages', ConversationMessage::DEFAULT_TABLE));
        Schema::dropIfExists(config()->string('ai.conversations.tables.conversations', Conversation::DEFAULT_TABLE));
    }
};
