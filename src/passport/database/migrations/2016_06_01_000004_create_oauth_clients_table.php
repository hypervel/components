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

        Schema::create('oauth_clients', function (Blueprint $table) use ($tenantClients): void {
            $table->uuid('id')->primary();
            $table->uuid('registration_id')->nullable()->unique();

            if ($tenantClients) {
                $table->tenantUuid(indexed: false);
                $table->tenantUnique('id');
                $table->string('owner_type')->nullable();
                $table->morphKey('owner_id')->nullable();
            } else {
                $table->nullableMorphs('owner');
            }

            $table->boolean('third_party')->default(false);
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->jsonb('redirect_uris');
            $table->jsonb('grant_types');
            $table->jsonb('scopes')->nullable();
            $table->string('token_endpoint_auth_method')->nullable();
            $table->string('token_endpoint_auth_signing_alg')->nullable();
            $table->jsonb('jwks')->nullable();
            $table->text('jwks_uri')->nullable();
            $table->boolean('dpop_bound_access_tokens')->default(false);
            $table->boolean('require_pushed_authorization_requests')->default(false);
            $table->string('application_type')->default('web');
            $table->boolean('revoked');
            $table->timestamps();

            if ($tenantClients) {
                $table->index(['tenant_id', 'owner_type', 'owner_id']);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_clients');
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
