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
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->string('subject_type')->default('public');
            $table->text('sector_identifier_uri')->nullable();
            $table->string('id_token_signed_response_alg')->default('RS256');
            $table->jsonb('post_logout_redirect_uris')->nullable();
            $table->text('backchannel_logout_uri')->nullable();
            $table->boolean('backchannel_logout_session_required')->default(false);
            $table->boolean('require_auth_time')->default(false);
            $table->unsignedBigInteger('default_max_age')->nullable();
            $table->jsonb('default_acr_values')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->dropColumn([
                'subject_type', 'sector_identifier_uri', 'id_token_signed_response_alg',
                'post_logout_redirect_uris', 'backchannel_logout_uri',
                'backchannel_logout_session_required', 'require_auth_time',
                'default_max_age', 'default_acr_values',
            ]);
        });
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
