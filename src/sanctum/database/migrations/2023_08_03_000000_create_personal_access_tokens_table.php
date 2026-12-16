<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class);

        Schema::create('personal_access_tokens', function (Blueprint $table) use ($usesTenancy): void {
            $table->id();
            // Short qualified index name stays within PostgreSQL's 63-byte / MySQL's 64-byte identifier limit with table prefixes.
            $table->morphs(
                'tokenable',
                Schema::qualifyIndexName('personal_access_tokens_tokenable_index'),
            );

            if ($usesTenancy) {
                $table->tenantUuid();
            }

            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            // Expiry pruning only matches non-null timestamps, so never-expiring tokens do not need index entries.
            $table->index('expires_at')->whereNotNull('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
