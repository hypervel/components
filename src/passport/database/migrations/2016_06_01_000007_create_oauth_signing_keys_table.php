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
        $tenantServers = $usesTenancy
            && config()->enum('passport.tenancy.servers', TenancyMode::class) === TenancyMode::Tenant;

        Schema::create('oauth_signing_keys', function (Blueprint $table) use ($tenantServers): void {
            $table->uuid('id')->primary();

            if ($tenantServers) {
                $table->tenantUuid(indexed: false);
            }

            $table->text('public_key');
            $table->text('private_key')->nullable();
            $table->dateTime('activates_at');
            $table->unsignedBigInteger('max_token_lifetime')->default(0);
            $table->dateTime('retain_until')->nullable();
            $table->dateTime('retires_at')->nullable();
            $table->timestamps();

            if ($tenantServers) {
                $table->index(['tenant_id', 'activates_at']);
                $table->index('retires_at')->whereNotNull('retires_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_signing_keys');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
