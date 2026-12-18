<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class)
            && ! Container::getInstance()->make(TenantTablePolicyRegistrar::class)->declaresGlobal('notifications');

        Schema::create('notifications', function (Blueprint $table) use ($usesTenancy): void {
            $table->uuid('id')->primary();
            $table->string('type');

            if ($usesTenancy) {
                $table->tenantUuid(indexed: false);
                $table->string('notifiable_type');
                $table->morphKey('notifiable_id');
            } else {
                $table->morphs('notifiable');
            }

            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            if ($usesTenancy) {
                $table->index(
                    ['tenant_id', 'notifiable_type', 'notifiable_id', 'created_at'],
                    Schema::qualifyIndexName('notifications_tenant_notifiable_index'),
                );
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
