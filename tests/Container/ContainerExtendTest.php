<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use Hypervel\Container\Container;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Tests\TestCase;
use stdClass;

class ContainerExtendTest extends TestCase
{
    public function testExtendedBindings(): void
    {
        $container = new Container;
        $container->bind('foo', fn () => 'foo');
        $container->extend('foo', function ($old, $container) {
            return $old . 'bar';
        });

        $this->assertSame('foobar', $container->make('foo'));

        $container = new Container;

        $container->singleton('foo', function () {
            return (object) ['name' => 'taylor'];
        });
        $container->extend('foo', function ($old, $container) {
            $old->age = 26;

            return $old;
        });

        $result = $container->make('foo');

        $this->assertSame('taylor', $result->name);
        $this->assertSame(26, $result->age);
        $this->assertSame($result, $container->make('foo'));
    }

    public function testImmediateExtensionCannotCaptureAScopedInstance(): void
    {
        $container = new Container;
        $container->scoped('current', static fn () => new stdClass);
        $container->singleton('worker', static fn () => new stdClass);
        $worker = $container->make('worker');

        try {
            $container->extend('worker', fn () => $container->make('current'));
            $this->fail('An extender replaced the worker with a scoped instance.');
        } catch (BindingResolutionException $exception) {
            $this->assertStringContainsString('[worker]', $exception->getMessage());
        }

        $this->assertSame($worker, $container->make('worker'));
        $this->assertNotSame($worker, $container->make('current'));
    }

    public function testExtendInstancesArePreserved(): void
    {
        $container = new Container;
        $container->bind('foo', function () {
            $obj = new stdClass;
            $obj->foo = 'bar';

            return $obj;
        });

        $obj = new stdClass;
        $obj->foo = 'foo';
        $container->instance('foo', $obj);
        $container->extend('foo', function ($obj, $container) {
            $obj->bar = 'baz';

            return $obj;
        });
        $container->extend('foo', function ($obj, $container) {
            $obj->baz = 'foo';

            return $obj;
        });

        $this->assertSame('foo', $container->make('foo')->foo);
        $this->assertSame('baz', $container->make('foo')->bar);
        $this->assertSame('foo', $container->make('foo')->baz);
    }

    public function testExtendIsLazyInitialized(): void
    {
        ContainerLazyExtendStub::$initialized = false;

        $container = new Container;
        $container->bind(ContainerLazyExtendStub::class);
        $container->extend(ContainerLazyExtendStub::class, function ($obj, $container) {
            $obj->init();

            return $obj;
        });
        $this->assertFalse(ContainerLazyExtendStub::$initialized);
        $container->make(ContainerLazyExtendStub::class);
        $this->assertTrue(ContainerLazyExtendStub::$initialized);
    }

    public function testExtendCanBeCalledBeforeBind(): void
    {
        $container = new Container;
        $container->extend('foo', function ($old, $container) {
            return $old . 'bar';
        });
        $container->bind('foo', fn () => 'foo');

        $this->assertSame('foobar', $container->make('foo'));
    }

    public function testExtendInstanceRebindingCallback(): void
    {
        $_SERVER['_test_rebind'] = false;

        $container = new Container;
        $container->rebinding('foo', function () {
            $_SERVER['_test_rebind'] = true;
        });

        $obj = new stdClass;
        $container->instance('foo', $obj);

        $container->extend('foo', function ($obj, $container) {
            return $obj;
        });

        $this->assertTrue($_SERVER['_test_rebind']);
    }

    public function testExtendBindRebindingCallback(): void
    {
        $_SERVER['_test_rebind'] = false;

        $container = new Container;
        $container->rebinding('foo', function () {
            $_SERVER['_test_rebind'] = true;
        });
        $container->bind('foo', function () {
            return new stdClass;
        });

        $this->assertFalse($_SERVER['_test_rebind']);

        $container->make('foo');

        $container->extend('foo', function ($obj, $container) {
            return $obj;
        });

        $this->assertTrue($_SERVER['_test_rebind']);
    }

    public function testExtensionWorksOnAliasedBindings(): void
    {
        $container = new Container;
        $container->singleton('something', function () {
            return 'some value';
        });
        $container->alias('something', 'something-alias');
        $container->extend('something-alias', function ($value) {
            return $value . ' extended';
        });

        $this->assertSame('some value extended', $container->make('something'));
    }

    public function testMultipleExtends(): void
    {
        $container = new Container;
        $container->bind('foo', fn () => 'foo');
        $container->extend('foo', function ($old, $container) {
            return $old . 'bar';
        });
        $container->extend('foo', function ($old, $container) {
            return $old . 'baz';
        });

        $this->assertSame('foobarbaz', $container->make('foo'));
    }

    public function testForgetExtenders(): void
    {
        $container = new Container;
        $container->bind('foo', function () {
            $obj = new stdClass;
            $obj->foo = 'bar';

            return $obj;
        });

        $container->extend('foo', function ($obj, $container) {
            $obj->bar = 'baz';

            return $obj;
        });

        $container->forgetExtenders('foo');

        $container->bind('foo', function () {
            return 'foo';
        });

        $this->assertSame('foo', $container->make('foo'));
    }

    public function testExtendContextualBinding(): void
    {
        $container = new Container;
        $container->when(ContainerExtendConsumesInterfaceStub::class)
            ->needs(ContainerExtendInterfaceStub::class)
            ->give(fn () => new ContainerExtendInterfaceImplementationStub('foo'));

        $container->extend(ContainerExtendInterfaceStub::class, function ($instance) {
            $this->assertInstanceOf(ContainerExtendInterfaceImplementationStub::class, $instance);
            $this->assertSame('foo', $instance->value);

            return new ContainerExtendInterfaceImplementationStub('bar');
        });

        $this->assertSame('bar', $container->make(ContainerExtendConsumesInterfaceStub::class)->stub->value);
    }

    public function testExtendOnResolvedScopedInstanceAppliesImmediately(): void
    {
        $container = new Container;
        $container->scoped('foo', function () {
            $obj = new stdClass;
            $obj->extended = false;

            return $obj;
        });

        // Resolve to cache in Context
        $first = $container->make('foo');
        $this->assertFalse($first->extended);

        // Extend the already-resolved scoped binding
        $container->extend('foo', function ($obj) {
            $obj->extended = true;

            return $obj;
        });

        // The cached scoped instance should now have the extender applied
        $second = $container->make('foo');
        $this->assertTrue($second->extended);
    }

    public function testExtendOnResolvedScopedInstanceAppliesAfterScopedReset(): void
    {
        $container = new Container;
        $container->scoped('foo', function () {
            $obj = new stdClass;
            $obj->extended = false;

            return $obj;
        });

        // Resolve to cache, then extend
        $container->make('foo');
        $container->extend('foo', function ($obj) {
            $obj->extended = true;

            return $obj;
        });

        // Reset scoped instances (simulates next request)
        $container->forgetScopedInstances();

        // The fresh instance should also have the extender applied
        $fresh = $container->make('foo');
        $this->assertTrue($fresh->extended);
    }

    // https://github.com/laravel/framework/issues/53501
    public function testExtendContextualBindingAfterResolution(): void
    {
        $container = new Container;

        // Bind explicitly to prevent auto-singleton caching, since we need
        // the consumer to be rebuilt after extending its dependency.
        $container->bind(ContainerExtendConsumesInterfaceStub::class);

        $container->when(ContainerExtendConsumesInterfaceStub::class)
            ->needs(ContainerExtendInterfaceStub::class)
            ->give(fn () => new ContainerExtendInterfaceImplementationStub('foo'));

        $container->make(ContainerExtendConsumesInterfaceStub::class);

        $container->extend(ContainerExtendInterfaceStub::class, function ($instance) {
            $this->assertInstanceOf(ContainerExtendInterfaceImplementationStub::class, $instance);
            $this->assertSame('foo', $instance->value);

            return new ContainerExtendInterfaceImplementationStub('bar');
        });

        $this->assertSame('bar', $container->make(ContainerExtendConsumesInterfaceStub::class)->stub->value);
    }
}

class ContainerLazyExtendStub
{
    public static $initialized = false;

    public function init()
    {
        static::$initialized = true;
    }
}

interface ContainerExtendInterfaceStub
{
}

class ContainerExtendInterfaceImplementationStub implements ContainerExtendInterfaceStub
{
    public function __construct(
        public string $value,
    ) {
    }
}

class ContainerExtendConsumesInterfaceStub
{
    public function __construct(
        public ContainerExtendInterfaceStub $stub,
    ) {
    }
}
