<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Determine if this migration should run.
     */
    public function shouldRun(): bool
    {
        return Container::getInstance()->bound(TenancyManager::class)
            && config()->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Shared;
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::pretending() && ! $this->shouldRun()) {
            return;
        }

        Schema::create('oauth_client_tenant', function (Blueprint $table): void {
            $table->tenantUuid(indexed: false);
            $table->foreignUuid('client_id')->index()->constrained('oauth_clients')->restrictOnDelete();
            $table->primary(['tenant_id', 'client_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_client_tenant');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
