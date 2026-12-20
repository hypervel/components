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
        Schema::create('searchable_models', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
        });

        Schema::create('soft_deletable_searchable_models', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('scout_through_owners', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        Schema::create('scout_through_intermediates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id');
            $table->timestamps();
        });

        Schema::create('scout_through_models', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('intermediate_id');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('chirps', function (Blueprint $table): void {
            $table->id();
            $table->text('content');
            $table->timestamps();
        });

        Schema::create('bookmarks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('chirp_id');
            $table->string('label');
            $table->timestamps();
        });

        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('chirp_id')->nullable();
            $table->jsonb('meta');
        });
    }
};
