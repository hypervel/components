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

        Schema::create('oauth_auth_codes', function (Blueprint $table) use ($usesTenancy): void {
            $table->char('id', 80)->primary();

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->morphKey('user_id');
            } else {
                $table->foreignId('user_id')->index();
            }

            $table->string('provider')->nullable();

            if ($usesTenancy) {
                $table->foreignUuid('client_id')->index();
            } else {
                $table->foreignUuid('client_id');
            }

            $table->uuid('consent_id')->nullable()->index();
            $table->char('access_token_id', 80)->nullable();
            $table->uuid('family_id')->nullable();
            $table->jsonb('scopes')->nullable();
            $table->jsonb('resources')->nullable();
            $table->char('dpop_jkt', 43)->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();

            // Expiry pruning only matches non-null dates.
            $table->index('expires_at')->whereNotNull('expires_at');

            if ($usesTenancy) {
                $table->index(['tenant_id', 'user_id']);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_auth_codes');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
