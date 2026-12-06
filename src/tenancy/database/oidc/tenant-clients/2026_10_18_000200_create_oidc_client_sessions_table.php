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
        Schema::create('oidc_client_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->string('browser_id', 64);
            $table->string('sid', 43);
            $table->foreignUuid('client_id');
            $table->text('audience');
            $table->string('guard');
            $table->string('provider');
            $table->uuid('user_id');
            $table->string('subject');
            $table->text('issuer');
            $table->dateTime('expires_at')->index();
            $table->timestamps();

            $table->unique(['tenant_id', 'sid', 'client_id']);
            $table->index(['tenant_id', 'client_id']);
            $table->index(['browser_id', 'guard']);
            $table->index(['provider', 'user_id']);
            $table->sameTenantForeign('oauth_clients', 'client_id');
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
