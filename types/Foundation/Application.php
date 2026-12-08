<?php

declare(strict_types=1);

namespace Hypervel\Types\Foundation;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Support\Providers\EventServiceProvider;
use Hypervel\Support\ServiceProvider;

use function PHPStan\Testing\assertType;

function testApplicationProviderGenerics(
    Application $app,
    string $providerName,
): void {
    assertType(EventServiceProvider::class, $app->register(EventServiceProvider::class));
    assertType(ServiceProvider::class, $app->register($providerName));

    assertType(EventServiceProvider::class . '|null', $app->getProvider(EventServiceProvider::class));
    assertType(ServiceProvider::class . '|null', $app->getProvider($providerName));

    assertType(
        'array<class-string<' . EventServiceProvider::class . '>, ' . EventServiceProvider::class . '>',
        $app->getProviders(EventServiceProvider::class),
    );
    assertType(
        'array<class-string<' . ServiceProvider::class . '>, ' . ServiceProvider::class . '>',
        $app->getProviders($providerName),
    );

    assertType(EventServiceProvider::class, $app->resolveProvider(EventServiceProvider::class));
    assertType(ServiceProvider::class, $app->resolveProvider($providerName));
}
