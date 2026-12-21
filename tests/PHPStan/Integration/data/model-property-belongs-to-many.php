<?php

/** @var \App\User $user */
$user->roles()->findSole(1, ['foo']);
$user->roles()->findOr(1, ['foo'], fn () => null);
$user->roles()->findOr(1, 'foo', fn () => null);
$user->roles()->firstOr(['foo'], fn () => null);
$user->roles()->createMany([['foo' => 'bar']]);

$user->roles()->findSole(1, ['id', 'name']);
$user->roles()->findSole(1);
$user->roles()->findOr(1, ['id', 'name'], fn () => null);
$user->roles()->findOr(1, 'name', fn () => null);
$user->roles()->findOr(1, fn () => null);
$user->roles()->firstOr(['name'], fn () => null);
$user->roles()->firstOr(fn () => null);
$user->roles()->createMany([['name' => 'admin']]);
$user->roles()->createQuietly(['foo' => 'bar']);
$user->roles()->createManyQuietly([['foo' => 'bar']]);
$user->roles()->forceCreate(['foo' => 'bar']);
$user->roles()->forceCreateQuietly(['foo' => 'bar']);
$user->transactions()->findSole(1, ['foo']);
$user->transactions()->findSole(1, ['id']);
