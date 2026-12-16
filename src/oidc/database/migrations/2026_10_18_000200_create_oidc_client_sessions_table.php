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

        Schema::create('oidc_client_sessions', function (Blueprint $table) use ($usesTenancy, $tenantClients): void {
            $table->uuid('id')->primary();

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
            }

            $table->string('browser_id', 64);
            $table->string('sid', 43);

            if ($usesTenancy && ! $tenantClients) {
                $table->foreignUuid('client_id')->index();
            } else {
                $table->foreignUuid('client_id');
            }

            $table->text('audience');
            $table->string('guard');
            $table->string('provider');
            $table->string('user_id');
            $table->string('subject');
            $table->text('issuer');
            $table->dateTime('expires_at')->index();
            $table->timestamps();

            if ($usesTenancy) {
                $table->unique(['tenant_id', 'sid', 'client_id']);

                if ($tenantClients) {
                    $table->index(['tenant_id', 'client_id']);
                }
            } else {
                $table->unique(['sid', 'client_id']);
            }

            $table->index(['browser_id', 'guard']);
            $table->index(['provider', 'user_id']);

            if ($usesTenancy) {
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
        Schema::dropIfExists('oidc_client_sessions');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
