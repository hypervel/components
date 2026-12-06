<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('registration_id')->nullable()->unique();
            $table->tenantUuid(indexed: false);
            $table->tenantUnique('id');
            $table->nullableUuidMorphs('owner');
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
            $table->index(['tenant_id', 'owner_type', 'owner_id']);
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
