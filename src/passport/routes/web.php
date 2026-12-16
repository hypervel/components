<?php

declare(strict_types=1);

use Hypervel\Passport\RouteRegistrar;

$routes = app()->make(RouteRegistrar::class);
$routes->forProtocol();
$routes->forAuthorizationEntry();
$routes->forAuthorization();
