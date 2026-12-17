<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Pennant\Migrations\PennantMigration;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends PennantMigration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesTenancy = Container::getInstance()->bound(TenancyManager::class)
            && Container::getInstance()->make(TenancyIntegration::class)->usesTenantTableLayout(
                'features',
                Schema::getConnection()->getName(),
            );

        Schema::create('features', function (Blueprint $table) use ($usesTenancy): void {
            if ($usesTenancy) {
                $table->uuid('id')->primary();
                $table->tenantUuid(indexed: false);
                $table->binary('name', length: Builder::$defaultStringLength * 4);
                $table->binary('scope', length: Builder::$defaultStringLength * 4);
            } else {
                $table->id();

                // MySQL and MariaDB string collations ignore case, accents and trailing spaces.
                if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $table->binary('name', length: Builder::$defaultStringLength * 4);
                    $table->binary('scope', length: Builder::$defaultStringLength * 4);
                } else {
                    $table->string('name');
                    $table->string('scope');
                }
            }

            $table->text('value');
            $table->timestamps();

            if ($usesTenancy) {
                $table->tenantUnique(['name', 'scope']);
            } else {
                $table->unique(['name', 'scope']);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('features');
    }
};
