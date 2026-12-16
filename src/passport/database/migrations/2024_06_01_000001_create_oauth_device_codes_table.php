<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class);
        $tenantClients = $usesTenancy
            && config()->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Tenant;

        Schema::create('oauth_device_codes', function (Blueprint $table) use ($usesTenancy, $tenantClients): void {
            $table->char('id', 80)->primary();

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->morphKey('user_id')->nullable();
            } else {
                $table->foreignId('user_id')->nullable()->index();
            }

            $table->string('provider')->nullable();
            $table->foreignUuid('client_id')->index();
            $table->uuid('consent_id')->nullable()->index();
            $table->char('user_code', 8)->unique();
            $table->jsonb('scopes');
            $table->jsonb('resources')->nullable();
            $table->boolean('revoked');
            $table->dateTime('user_approved_at')->nullable();
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('expires_at')->nullable();

            // Expiry pruning only matches non-null dates.
            $table->index('expires_at')->whereNotNull('expires_at');

            if ($usesTenancy) {
                $table->index(['tenant_id', 'user_id']);

                if ($tenantClients) {
                    $table->sameTenantForeign('oauth_clients', 'client_id');
                } else {
                    $table->foreign('client_id')->references('id')->on('oauth_clients');
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_device_codes');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
