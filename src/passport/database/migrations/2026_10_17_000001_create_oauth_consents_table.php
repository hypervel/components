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

        Schema::create('oauth_consents', function (Blueprint $table) use ($usesTenancy): void {
            $table->uuid('id')->primary();

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
            }

            $table->foreignUuid('client_id');
            $table->string('provider');

            if ($usesTenancy) {
                $table->morphKey('user_id');
            } else {
                $table->foreignId('user_id');
            }

            $table->jsonb('scopes')->nullable();
            $table->jsonb('permissions');
            $table->dateTime('remembered_until')->nullable();
            $table->timestamps();

            if ($usesTenancy) {
                $table->unique(['tenant_id', 'client_id', 'provider', 'user_id'], 'oauth_consents_identity_unique');
                $table->index(['tenant_id', 'provider', 'user_id']);
            } else {
                $table->unique(['client_id', 'provider', 'user_id']);
                $table->index(['provider', 'user_id']);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_consents');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
