<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Support\Facades\App;

use function PHPStan\Testing\assertType;

function testContainerBuildTypes(Container $container, ContainerContract $contract, string $abstract): void
{
    assertType('User', $container->build(User::class));
    assertType('User', $container->build(fn () => new User));
    assertType('User', $container->build(fn ($app) => new User));
    assertType('User', $container->build(function (Container $app) {
        return new User;
    }));
    assertType('1', $container->build(function ($app, $parameters): int {
        assertType(Container::class, $app);
        assertType('array<mixed>', $parameters);

        return 1;
    }));
    assertType('mixed', $container->build($abstract));

    assertType('User', $container->buildWith(User::class, ['name' => 'Taylor']));
    assertType("'x'", $container->buildWith(fn (): string => 'x'));
    assertType('mixed', $container->buildWith($abstract));

    assertType('User', $contract->build(User::class));
    assertType('1.5', $contract->build(fn (): float => 1.5));
    assertType('mixed', $contract->build($abstract));

    assertType('User', App::build(User::class));
    assertType('true', App::build(fn (): bool => true));
    assertType('mixed', App::build($abstract));
}
