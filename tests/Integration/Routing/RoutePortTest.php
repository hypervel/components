<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\TestCase;

class RoutePortTest extends TestCase
{
    public function testPortScopedRouteMatchesCorrectPort(): void
    {
        Route::port(8080)->get('/foo', fn () => 'port 8080');

        $response = $this->call('GET', 'http://localhost:8080/foo');

        $response->assertOk();
        $this->assertSame('port 8080', $response->content());
    }

    public function testPortScopedRouteRejectsWrongPort(): void
    {
        Route::port(8080)->get('/foo', fn () => 'port 8080');

        $response = $this->call('GET', 'http://localhost:8000/foo');

        $response->assertNotFound();
    }

    public function testUnscopedRouteMatchesAnyPort(): void
    {
        Route::get('/foo', fn () => 'any port');

        $this->call('GET', 'http://localhost:8080/foo')->assertOk();
        $this->call('GET', 'http://localhost:8000/foo')->assertOk();
    }

    public function testPortGroupScopesAllChildRoutes(): void
    {
        Route::port(8080)->group(function () {
            Route::get('/foo', fn () => 'foo');
            Route::get('/bar', fn () => 'bar');
        });

        $this->call('GET', 'http://localhost:8080/foo')->assertOk();
        $this->call('GET', 'http://localhost:8080/bar')->assertOk();

        $this->call('GET', 'http://localhost:8000/foo')->assertNotFound();
        $this->call('GET', 'http://localhost:8000/bar')->assertNotFound();
    }
}
