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

        Schema::create('oauth_refresh_tokens', function (Blueprint $table) use ($usesTenancy): void {
            $table->char('id', 80)->primary();

            if ($usesTenancy) {
                $table->tenantUuid();
            }

            // Used refresh tokens remain as replay evidence after their access token is purged.
            $table->char('access_token_id', 80)->index();
            $table->string('provider')->nullable();
            $table->foreignUuid('family_id')->index();
            $table->uuid('consent_id')->nullable()->index();
            $table->jsonb('resources')->nullable();
            $table->char('dpop_jkt', 43)->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();

            // Expiry pruning only matches non-null dates.
            $table->index('expires_at')->whereNotNull('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_refresh_tokens');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
