<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\ConnectionScope;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Create a new migration instance.
     */
    public function __construct()
    {
        $this->connection = Container::getInstance()->make(ConnectionScope::class)->override() === 'default-direct'
            ? 'context-target'
            : 'wrong-target';
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('context_probe', function (Blueprint $table) {
            $table->id();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('context_probe');
    }
};
