<?php

declare(strict_types=1);

$project = $argv[1] ?? throw new InvalidArgumentException('Provide the installation directory.');

$replace = static function (string $path, string $target, string $replacement): void {
    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException("Unable to read {$path}");
    }

    $updated = str_replace($target, $replacement, $contents, $count);

    if ($count !== 1) {
        throw new RuntimeException("Expected exactly 1 match for snippet in {$path}, found {$count}");
    }

    if (file_put_contents($path, $updated) === false) {
        throw new RuntimeException("Unable to write {$path}");
    }
};

$userModel = $project . '/app/Models/User.php';
$replace(
    $userModel,
    'use Hypervel\Notifications\Notifiable;',
    "use Hypervel\Notifications\Notifiable;\nuse Hypervel\Tenancy\Concerns\HasTenantAccessGrants;\nuse Hypervel\Tenancy\Contracts\HasTenantAccess;",
);
$replace(
    $userModel,
    'class User extends Authenticatable',
    'class User extends Authenticatable implements HasTenantAccess',
);
$replace(
    $userModel,
    '    use Notifiable;',
    "    use HasTenantAccessGrants;\n    use Notifiable;",
);

$replace(
    $project . '/config/tenancy.php',
    "'global_tables' => [],",
    "'global_tables' => ['users'],",
);

$routesPath = $project . '/routes/web.php';
$dashboardRoute = <<<'PHP'

Route::middleware('tenant.app')->group(function () {
    Route::get('/dashboard', static fn (): string => tenancy()->tenantOrFail()->getTenantIdentifier())
        ->middleware('auth')
        ->name('dashboard');
});
PHP;

if (file_put_contents($routesPath, $dashboardRoute . "\n", FILE_APPEND) === false) {
    throw new RuntimeException("Unable to append dashboard route to {$routesPath}");
}

echo "Configured Tenancy skeleton app in {$project}\n";
