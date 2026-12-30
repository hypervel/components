<?php

declare(strict_types=1);

namespace Hypervel\Permission\Commands;

use Hypervel\Console\Command;
use Hypervel\Permission\PermissionRegistrar;

class CacheResetCommand extends Command
{
    protected ?string $signature = 'permission:cache-reset';

    protected string $description = 'Reset the permission cache';

    /**
     * Execute the console command.
     */
    public function handle(PermissionRegistrar $permissionRegistrar): int
    {
        $permissionRegistrar->forgetCachedPermissions();

        $this->info('Permission cache flushed.');

        return self::SUCCESS;
    }
}
