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
        Schema::create('tenant_domains', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('domain')->unique();
            $table->string('platform_domain_key')->nullable();
            $table->string('subdomain')->nullable();
            $table->string('base_domain')->nullable();
            $table->string('registrable_domain')->index();
            $table->string('type');
            $table->boolean('is_primary')->default(false);
            $table->string('primary_slot');
            $table->string('canonical_behavior');
            $table->string('verification_token')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->boolean('is_validated')->default(false);
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('verification_checked_at')->nullable();
            $table->string('verification_outcome')->nullable();
            $table->string('validation_outcome')->nullable();
            $table->unsignedSmallInteger('verification_failures')->default(0);
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'primary_slot']);
            $table->unique(['tenant_id', 'platform_domain_key']);
            $table->index(['platform_domain_key', 'id']);
            $table->index(
                ['platform_domain_key', 'verification_checked_at', 'id'],
                Schema::qualifyIndexName('tenant_domains_due_check_index'),
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_domains');
    }
};
