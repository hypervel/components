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
        Schema::create('tenant_purge_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('target_tenant_id')->index();
            $table->jsonb('table_stats');
            $table->jsonb('completed_cleaners');
            $table->timestamp('completed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_purge_records');
    }
};
