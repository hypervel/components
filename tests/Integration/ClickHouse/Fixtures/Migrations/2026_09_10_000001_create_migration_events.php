<?php

declare(strict_types=1);

use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    protected ?string $connection = 'migration_clickhouse';

    /**
     * Create an append-only table through the migration's selected connection.
     */
    public function up(): void
    {
        Schema::create('migration_events', static function (Blueprint $table): void {
            $table->uint64('id');
            $table->string('label')->default('initial');
            $table->engine('MergeTree');
            $table->orderBy('id');
        });
    }

    /**
     * Remove the migrated table.
     */
    public function down(): void
    {
        Schema::dropIfExists('migration_events');
    }
};
