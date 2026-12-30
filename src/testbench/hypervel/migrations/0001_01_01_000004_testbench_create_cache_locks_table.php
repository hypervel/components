<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Grammars\MySqlGrammar;
use Hypervel\Database\Schema\Grammars\PostgresGrammar;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cache_locks', function (Blueprint $table) {
            if ($table->getGrammar() instanceof MySqlGrammar) {
                $table->binary('key', 1020)->primary();
                $table->binary('owner', 1020);
            } else {
                $key = $table->text('key')->primary();
                if ($table->getGrammar() instanceof PostgresGrammar) {
                    $key->collation('C');
                }

                $table->text('owner');
            }

            $table->unsignedBigInteger('expiration')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cache_locks');
    }
};
