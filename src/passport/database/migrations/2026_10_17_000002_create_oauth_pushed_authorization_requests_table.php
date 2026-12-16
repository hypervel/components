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

        Schema::create('oauth_pushed_authorization_requests', function (Blueprint $table) use ($tenantServers): void {
            $table->char('id', 64)->primary();

            if ($tenantServers) {
                $table->tenantUuid();
            }

            $table->foreignUuid('client_id')->nullable();
            $table->uuid('registration_id')->nullable();
            $table->jsonb('parameters');
            $table->jsonb('scopes');
            $table->text('redirect_uri');
            $table->dateTime('expires_at')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_pushed_authorization_requests');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
