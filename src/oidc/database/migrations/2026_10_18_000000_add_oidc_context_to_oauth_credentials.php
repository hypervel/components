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
        foreach (['oauth_auth_codes', 'oauth_device_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_refresh_token_families'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->jsonb('oidc')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['oauth_auth_codes', 'oauth_device_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_refresh_token_families'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('oidc');
            });
        }
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
