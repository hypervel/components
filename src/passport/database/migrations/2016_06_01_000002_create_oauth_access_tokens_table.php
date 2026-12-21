<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class);

        Schema::create('oauth_access_tokens', function (Blueprint $table) use ($usesTenancy): void {
            $table->char('id', 80)->primary();

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->morphKey('user_id')->nullable();
            } else {
                $table->foreignId('user_id')->nullable();
            }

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

            if ($usesTenancy) {
                $table->index(['tenant_id', 'user_id', 'provider', 'client_id'], 'oauth_access_tokens_tenant_consent_index');
            } else {
                $table->index(['user_id', 'provider', 'client_id']);
            }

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
