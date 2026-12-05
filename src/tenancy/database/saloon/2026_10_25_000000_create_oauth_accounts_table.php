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
        Schema::create('oauth_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->string('owner_type');
            $table->uuid('owner_id');
            $table->string('provider');
            $table->string('provider_account_id')->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('refresh_at')->nullable();
            $table->text('scopes')->nullable();
            $table->uuid('credential_revision');
            $table->uuid('refresh_claim')->nullable();
            $table->timestamp('refresh_started_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'owner_type', 'owner_id']);
            $table->index(['tenant_id', 'provider', 'provider_account_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_accounts');
    }
};
