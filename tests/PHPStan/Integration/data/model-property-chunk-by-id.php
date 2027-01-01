<?php

use App\User;

User::query()->chunkById(100, fn () => null, 'id');
User::query()->chunkById(100, fn () => null, 'foo');
User::query()->chunkByIdDesc(100, fn () => null, 'foo');
User::query()->chunkById(100, fn () => false, 'id');
User::query()->lazyById(100, 'foo');
User::query()->lazyByIdDesc(100, 'foo');
User::chunkById(100, fn () => null, 'foo');
(new User())->accounts()->chunkById(100, fn () => null, 'foo');
(new User())->roles()->chunkById(100, fn () => null, 'foo');
(new User())->roles()->chunkById(100, fn () => false, 'id');
(new User())->roles()->lazyById(100, 'foo');
(new User())->transactions()->chunkById(100, fn () => null, 'foo');
(new User())->transactions()->chunkById(100, fn () => false, 'id');
(new User())->transactions()->lazyById(100, 'foo');
(new User())->transactions()->lazyByIdDesc(100, 'foo');
