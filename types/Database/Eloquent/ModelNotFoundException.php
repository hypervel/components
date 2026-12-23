<?php

declare(strict_types=1);

use Hypervel\Database\Eloquent\ModelNotFoundException;

use function PHPStan\Testing\assertType;

/** @var ModelNotFoundException<User> $exception */
$exception = new ModelNotFoundException;

assertType('array<int|string>', $exception->getIds());
assertType('class-string<User>', $exception->getModel());

$exception->setModel(User::class, 1);
$exception->setModel(User::class, [1]);
$exception->setModel(User::class, '1');
$exception->setModel(User::class, ['1']);
$exception->setModel(User::class, ['first' => '1']);
