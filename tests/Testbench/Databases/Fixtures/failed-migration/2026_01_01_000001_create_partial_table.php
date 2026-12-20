<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Support\Facades\DB;

return new class extends Migration {
    public bool $withinTransaction = false;

    /**
     * Fail after changing the schema but before recording the migration.
     */
    public function up(): void
    {
        DB::statement('create table partial_work (id integer)');

        throw new RuntimeException('Incomplete migration.');
    }
};
