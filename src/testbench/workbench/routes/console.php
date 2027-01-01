<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Artisan;

Artisan::command('workbench:probe', function (): void {
    $this->line('Workbench is ready.');
});
