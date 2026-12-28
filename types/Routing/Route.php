<?php

declare(strict_types=1);

use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Routing\RouteRegistrar;
use Hypervel\Support\Facades\Route as RouteFacade;

use function PHPStan\Testing\assertType;

assertType(RouteRegistrar::class, app(Router::class)->middleware('auth'));
assertType('array<int, Closure|string>', RouteFacade::get('/')->middleware());
assertType(Route::class, RouteFacade::get('/')->middleware('auth'));
assertType(Route::class, RouteFacade::get('/')->middleware(['auth']));

assertType('array<int, string>', RouteFacade::get('/')->methods());

assertType('string|null', RouteFacade::get('/')->domain());
assertType(Route::class, RouteFacade::get('/')->domain('example.com'));

assertType('array<mixed>', RouteFacade::get('/')->getMetadata());
assertType('mixed', RouteFacade::get('/')->getMetadata('key'));
