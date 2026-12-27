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
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject', Schema::qualifyIndexName('activity_log_subject'));
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', Schema::qualifyIndexName('activity_log_causer'));
            $table->jsonb('attribute_changes')->nullable();
            $table->jsonb('properties')->nullable();
            $table->timestamps();

            $table->index(
                ['created_at', 'id'],
                Schema::qualifyIndexName('activity_log_created_at_id_index'),
            );
            $table->index(
                ['log_name', 'created_at', 'id'],
                Schema::qualifyIndexName('activity_log_name_created_at_id_index'),
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
