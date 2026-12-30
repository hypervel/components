<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Http\Client\Response;
use Hypervel\Testing\TestResponse;
use Hypervel\Testing\TestView;

function checkResponse(TestResponse $response, TestView $view, Response $client): void
{
    $response->assertSessionHasAll(['status']);
    $response->assertViewHasAll(['user']);
    $view->assertViewHasAll(['user']);
    $response->collect('data');
    $client->collect('data');
}
