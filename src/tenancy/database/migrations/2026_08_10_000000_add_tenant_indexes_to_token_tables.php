<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    private const string IMPERSONATION_TOKEN_INDEX = 'impersonation_tokens_tenant_lookup_index';

    private const string SESSION_HANDOFF_TOKEN_INDEX = 'session_handoff_tokens_tenant_lookup_index';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $sessionHandoffTokenIndex = Schema::qualifyIndexName(
            self::SESSION_HANDOFF_TOKEN_INDEX,
        );

        if (! $this->hasTenantLeadingIndex('session_handoff_tokens')) {
            Schema::table('session_handoff_tokens', function (Blueprint $table) use ($sessionHandoffTokenIndex): void {
                $table->index(
                    'tenant_id',
                    $sessionHandoffTokenIndex,
                );
            });
        }

        $impersonationTokenIndex = Schema::qualifyIndexName(
            self::IMPERSONATION_TOKEN_INDEX,
        );

        if (! $this->hasTenantLeadingIndex('impersonation_tokens')) {
            Schema::table('impersonation_tokens', function (Blueprint $table) use ($impersonationTokenIndex): void {
                $table->index(
                    'tenant_id',
                    $impersonationTokenIndex,
                );
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $impersonationTokenIndex = Schema::qualifyIndexName(
            self::IMPERSONATION_TOKEN_INDEX,
        );

        if (Schema::hasIndex(
            'impersonation_tokens',
            $impersonationTokenIndex,
        )) {
            Schema::table('impersonation_tokens', function (Blueprint $table) use ($impersonationTokenIndex): void {
                $table->dropIndex($impersonationTokenIndex);
            });
        }

        $sessionHandoffTokenIndex = Schema::qualifyIndexName(
            self::SESSION_HANDOFF_TOKEN_INDEX,
        );

        if (Schema::hasIndex(
            'session_handoff_tokens',
            $sessionHandoffTokenIndex,
        )) {
            Schema::table('session_handoff_tokens', function (Blueprint $table) use ($sessionHandoffTokenIndex): void {
                $table->dropIndex($sessionHandoffTokenIndex);
            });
        }
    }

    /**
     * Determine whether a table has an index beginning with its tenant key.
     */
    private function hasTenantLeadingIndex(string $table): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! $index['partial'] && ($index['key_columns'][0] ?? null) === 'tenant_id') {
                return true;
            }
        }

        return false;
    }
};
