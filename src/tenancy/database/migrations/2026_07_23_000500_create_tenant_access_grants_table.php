<?php

declare(strict_types=1);

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Determine if this migration should run.
     */
    public function shouldRun(): bool
    {
        /** @var class-string<Model> $model */
        $model = Config::string('tenancy.access_grants.model');

        return (new $model)->getTable() === 'tenant_access_grants';
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::pretending() && ! $this->shouldRun()) {
            return;
        }

        Schema::create('tenant_access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->morphs('subject');
            $table->string('grant_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'subject_type', 'subject_id'],
                Schema::qualifyIndexName('tenant_access_grants_tenant_subject_unique'),
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_access_grants');
    }
};
