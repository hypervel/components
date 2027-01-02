<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Attributes;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\Define;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\DefineRoute;
use Hypervel\Testbench\Attributes\ResolvesHypervel;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

#[DefineEnvironment(static function (ApplicationContract $app): void {
    $app->make('config')->set('testbench.class', 'testbench');
})]
class AttributeClosureTest extends TestCase
{
    #[Test]
    #[ResolvesHypervel(static function (ApplicationContract $app): void {
        $app->registered(static function (): void {
            Event::fake();
        });
    })]
    public function itCanDefineEnvironmentUsingClassClosureWithFakedEvents(): void
    {
        $this->assertSame('testbench', config('testbench.class'));
    }

    #[Test]
    #[DefineEnvironment(static function (ApplicationContract $app): void {
        $app->make('config')->set('testbench.method', 'testbench');
    })]
    public function itCanDefineEnvironmentUsingClosure(): void
    {
        $this->assertSame('testbench', config('testbench.method'));
    }

    #[Test]
    #[Define('env', static function (ApplicationContract $app): void {
        $app->make('config')->set('testbench.define', 'testbench');
    })]
    public function itCanDefineEnvironmentUsingDefineClosure(): void
    {
        $this->assertSame('testbench', config('testbench.define'));
    }

    #[Test]
    #[DefineEnvironment('stringConfig')]
    #[DefineEnvironment(static function (ApplicationContract $app): void {
        $app->make('config')->set('testbench.closure', 'testbench');
    })]
    public function itCanMixMethodNameAndClosure(): void
    {
        $this->assertSame('testbench', config('testbench.string'));
        $this->assertSame('testbench', config('testbench.closure'));
    }

    #[Test]
    #[DefineEnvironment(self::firstClassCallableConfig(...))]
    public function itCanDefineEnvironmentUsingFirstClassCallable(): void
    {
        $this->assertSame('testbench', config('testbench.callable'));
    }

    #[Test]
    #[ResolvesHypervel(static function (ApplicationContract $app): void {
        $app->instance('testbench.resolved', true);
    })]
    public function itCanResolveHypervelUsingClosure(): void
    {
        $this->assertTrue($this->app->make('testbench.resolved'));
    }

    #[Test]
    #[DefineDatabase(static function (ApplicationContract $app): void {
        $app->instance('testbench.database', 'deferred');
    })]
    public function itCanDefineDatabaseUsingClosure(): void
    {
        $this->assertSame('deferred', $this->app->make('testbench.database'));
    }

    #[Test]
    #[DefineDatabase(static function (ApplicationContract $app): void {
        $app->instance('testbench.database', 'eager');
    }, defer: false)]
    public function itCanDefineEagerDatabaseUsingClosure(): void
    {
        $this->assertSame('eager', $this->app->make('testbench.database'));
    }

    #[Test]
    #[DefineRoute(static function (Router $router): void {
        $router->get('/testbench-closure', static fn () => 'Hello from closure');
    })]
    public function itCanDefineRouteUsingClosure(): void
    {
        $this->get('/testbench-closure')
            ->assertOk()
            ->assertSee('Hello from closure');
    }

    /**
     * Define environment setup.
     */
    protected function stringConfig(ApplicationContract $app): void
    {
        $app->make('config')->set('testbench.string', 'testbench');
    }

    /**
     * Define environment setup.
     */
    public static function firstClassCallableConfig(ApplicationContract $app): void
    {
        $app->make('config')->set('testbench.callable', 'testbench');
    }
}
