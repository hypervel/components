<?php

declare(strict_types=1);

use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    protected ?string $connection = 'clickhouse';

    /**
     * Create the tables managed by native database-testing traits.
     */
    public function up(): void
    {
        foreach (['native_records', 'native_preserved'] as $name) {
            Schema::create($name, static function (Blueprint $table): void {
                $table->uint64('id');
                $table->string('label');
                $table->engine('Memory');
            });
        }
    }

    /**
     * Remove the native testing tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('native_records');
        Schema::dropIfExists('native_preserved');
    }
};
