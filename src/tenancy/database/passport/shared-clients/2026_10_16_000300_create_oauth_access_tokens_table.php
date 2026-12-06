<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('oauth_access_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->tenantUuid(indexed: false);
            $table->uuid('user_id')->nullable();
            $table->string('provider')->nullable();
            $table->foreignUuid('client_id')->index();
            $table->uuid('consent_id')->nullable()->index();
            $table->string('name')->nullable();
            $table->jsonb('scopes')->nullable();
            $table->jsonb('audience')->nullable();
            $table->char('dpop_jkt', 43)->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();

            $table->index(['tenant_id', 'user_id', 'provider', 'client_id'], 'oauth_access_tokens_tenant_consent_index');
            $table->foreign('client_id')->references('id')->on('oauth_clients');
            // Expiry pruning only matches non-null dates.
            $table->index('expires_at')->whereNotNull('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_access_tokens');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
