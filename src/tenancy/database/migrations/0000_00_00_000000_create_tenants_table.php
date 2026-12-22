<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status');
            $table->jsonb('settings')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->timestamp('archived_at')->nullable();
            $table->dateTime('purge_eligible_at')->nullable();
            $table->timestamp('purge_started_at')->nullable();
            $table->char('imported_manifest_hash', 32)->nullable();
            $table->jsonb('import_finalization')->nullable();
        });

        $now = CarbonImmutable::now();
        DB::table('tenants')->insert([
            'id' => Tenant::LANDLORD_KEY,
            'name' => 'Landlord',
            'slug' => Tenant::LANDLORD_SLUG,
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
            'activated_at' => $now->ceilSecond(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
