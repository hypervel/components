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
        Schema::create('impersonation_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('token_hash', 64)->unique();
            $table->tenantUuid();
            $table->uuidMorphs(
                'source_actor',
                Schema::qualifyIndexName('impersonation_tokens_source_actor_index'),
            );
            $table->string('source_guard');
            $table->string('source_host');
            $table->string('target_host');
            $table->string('target_guard');
            $table->string('target_provider');
            $table->uuid('user_id');
            $table->string('return_path')->nullable();
            $table->dateTime('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('impersonation_tokens');
    }
};
