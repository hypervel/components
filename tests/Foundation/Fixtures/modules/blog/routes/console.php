<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Schedule;

Artisan::command('blog:hello', function () {
    $this->info('Hello from the blog module');
})->purpose('Say hello from the blog module');

Schedule::command('blog:hello')->daily();
