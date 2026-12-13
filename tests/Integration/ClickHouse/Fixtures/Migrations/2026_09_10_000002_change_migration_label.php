<?php

declare(strict_types=1);

use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    protected ?string $connection = 'migration_clickhouse';

    /**
     * Remove the default through replacement-style column changes.
     */
    public function up(): void
    {
        Schema::table('migration_events', static function (Blueprint $table): void {
            $table->string('label')->change();
        });
    }

    /**
     * Restore the original default.
     */
    public function down(): void
    {
        Schema::table('migration_events', static function (Blueprint $table): void {
            $table->string('label')->default('initial')->change();
        });
    }
};
