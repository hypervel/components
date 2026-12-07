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
    assertType('User', $container->buildWith(fn ($app, $parameters) => new User, [1, 2]));
    assertType("'x'", $container->buildWith(fn (): string => 'x'));
    assertType('mixed', $container->buildWith($abstract));

    assertType('User', $contract->build(User::class));
    assertType('1.5', $contract->build(fn (): float => 1.5));
    assertType('mixed', $contract->build($abstract));
    assertType('User', $contract->buildWith(User::class, ['name' => 'Taylor']));
    assertType('User', $contract->buildWith(fn ($app, $parameters) => new User, [1, 2]));

    assertType('User', App::build(User::class));
    assertType('true', App::build(fn (): bool => true));
    assertType('mixed', App::build($abstract));
}

function testContainerContractTypes(ContainerContract $contract, string $abstract): void
{
    $contract->tag(User::class, 'users', 'models');
    $contract->tag([User::class], ['users']);
    $contract->bindMethod([User::class, 'handle'], fn () => null);
    $contract->when([User::class])->needs(User::class)->give(User::class);

    assertType('iterable<int, mixed>', $contract->tagged('users'));
    assertType('User', $contract->make(User::class, ['name' => 'Taylor']));
    assertType('User', $contract->make(User::class, [1, 2]));
    assertType('User', $contract->makeWith(User::class, ['name' => 'Taylor']));
    assertType('User', $contract->makeWith(User::class, [1, 2]));
    assertType('mixed', $contract->makeWith($abstract));
    assertType('mixed', $contract->call(fn (string $first, string $second): string => $first . $second, ['foo', 'bar']));
}
