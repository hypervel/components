<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\TestCase;

class MethodOverrideTest extends TestCase
{
    public function testPostBodyMethodOverrideDispatchesToPutRoute(): void
    {
        Route::put('/widgets/{widget}', fn (string $widget) => "updated-{$widget}");

        $this->post('/widgets/42', ['_method' => 'PUT'])
            ->assertOk()
            ->assertContent('updated-42');
    }

    public function testQueryStringMethodOverrideDispatchesToPutRoute(): void
    {
        Route::put('/widgets/{widget}', fn (string $widget) => "updated-{$widget}");

        $this->post('/widgets/42?_method=PUT')
            ->assertOk()
            ->assertContent('updated-42');
    }
}
