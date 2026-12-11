<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    protected ?string $connection = 'testing';

    /**
     * Create the transactional half of a hybrid test application.
     */
    public function up(): void
    {
        Schema::create('transactional_records', static function (Blueprint $table): void {
            $table->unsignedBigInteger('id');
            $table->string('label');
        });
    }

    /**
     * Remove the transactional table.
     */
    public function down(): void
    {
        Schema::dropIfExists('transactional_records');
    }
};
