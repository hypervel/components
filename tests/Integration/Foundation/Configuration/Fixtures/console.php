<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Artisan;

Artisan::command('test:inspire', function (): void {
    $this->comment('Scheduled command');
})->hourly();
