<?php

declare(strict_types=1);

namespace Hypervel\Tests\Container;

use Attribute;
use Hypervel\Container\Container;
use Hypervel\Tests\TestCase;

use function method_exists;

class AfterResolvingAttributeCallbackTest extends TestCase
{
    public function testCallbackIsCalledAfterDependencyResolutionWithAttribute(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(ContainerTestOnTenant::class, function (ContainerTestOnTenant $attribute, HasTenantImpl $hasTenantImpl, Container $container) {
            $hasTenantImpl->onTenant($attribute->tenant);
        });

        $hasTenantA = $container->make(ContainerTestHasTenantImplPropertyWithTenantA::class);
        $this->assertInstanceOf(HasTenantImpl::class, $hasTenantA->property);
        $this->assertEquals(Tenant::TenantA, $hasTenantA->property->tenant);

        $hasTenantB = $container->make(ContainerTestHasTenantImplPropertyWithTenantB::class);
        $this->assertInstanceOf(HasTenantImpl::class, $hasTenantB->property);
        $this->assertEquals(Tenant::TenantB, $hasTenantB->property->tenant);
    }

    public function testCallbackIsCalledAfterClassWithAttributeIsResolved(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(
            ContainerTestBootable::class,
            fn ($_, $instance, Container $container) => method_exists($instance, 'booting') && $container->call([$instance, 'booting'])
        );

        $instance = $container->make(ContainerTestHasBootable::class);

        $this->assertInstanceOf(ContainerTestHasBootable::class, $instance);
        $this->assertTrue($instance->hasBooted);
    }

    public function testCallbackIsCalledAfterClassWithConstructorAndAttributeIsResolved(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(ContainerTestConfiguresClass::class, function (ContainerTestConfiguresClass $attribute, $class) {
            $class->value = $attribute->value;
        });

        $container->when(ContainerTestHasSelfConfiguringAttributeAndConstructor::class)
            ->needs('$value')
            ->give('no-the-right-value');

        $instance = $container->make(ContainerTestHasSelfConfiguringAttributeAndConstructor::class);

        $this->assertInstanceOf(ContainerTestHasSelfConfiguringAttributeAndConstructor::class, $instance);
        $this->assertSame('the-right-value', $instance->value);
    }

    public function testCallbackIsCalledOnAppCall(): void
    {
        $container = new Container;

        $container->afterResolvingAttribute(ContainerTestOnTenant::class, function (ContainerTestOnTenant $attribute, HasTenantImpl $hasTenantImpl, Container $container) {
            $hasTenantImpl->onTenant($attribute->tenant);
        });

        $tenant = $container->call(function (#[ContainerTestOnTenant(Tenant::TenantA)] HasTenantImpl $property) {
            return $property->tenant;
        });

        $this->assertEquals(Tenant::TenantA, $tenant);
    }

    public function testCallbackDoesNotFireWhenNoAttributesOnBuildPath(): void
    {
        $container = new Container;
        $callCount = 0;

        $container->afterResolvingAttribute(
            ContainerTestOnTenant::class,
            function () use (&$callCount) {
                ++$callCount;
            }
        );

        // HasTenantImpl has no attribute on itself or its constructor params.
        $container->make(HasTenantImpl::class);

        $this->assertSame(0, $callCount);
    }

    public function testCallbackDoesNotFireWhenNoAttributesOnCallPath(): void
    {
        $container = new Container;
        $callCount = 0;

        $container->afterResolvingAttribute(
            ContainerTestOnTenant::class,
            function () use (&$callCount) {
                ++$callCount;
            }
        );

        $container->call(function (HasTenantImpl $property) {
            return $property;
        });

        $this->assertSame(0, $callCount);
    }

    public function testCallbackFiresForAnnotatedParameterButNotUnannotatedInSameCall(): void
    {
        $container = new Container;
        $invocations = [];

        $container->afterResolvingAttribute(
            ContainerTestOnTenant::class,
            function (ContainerTestOnTenant $attribute) use (&$invocations) {
                $invocations[] = $attribute->tenant;
            }
        );

        $container->call(function (
            #[ContainerTestOnTenant(Tenant::TenantA)]
            HasTenantImpl $annotated,
            HasTenantImpl $plain,
        ) {
            return [$annotated, $plain];
        });

        $this->assertSame([Tenant::TenantA], $invocations);
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class ContainerTestOnTenant
{
    public function __construct(
        public Tenant $tenant
    ) {
    }
}

enum Tenant
{
    case TenantA;
    case TenantB;
}

final class HasTenantImpl
{
    public ?Tenant $tenant = null;

    public function onTenant(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }
}

final readonly class ContainerTestHasTenantImplPropertyWithTenantA
{
    public function __construct(
        #[ContainerTestOnTenant(Tenant::TenantA)]
        public HasTenantImpl $property
    ) {
    }
}

final readonly class ContainerTestHasTenantImplPropertyWithTenantB
{
    public function __construct(
        #[ContainerTestOnTenant(Tenant::TenantB)]
        public HasTenantImpl $property
    ) {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ContainerTestConfiguresClass
{
    public function __construct(
        public string $value
    ) {
    }
}

#[ContainerTestConfiguresClass(value: 'the-right-value')]
final class ContainerTestHasSelfConfiguringAttributeAndConstructor
{
    public function __construct(
        public string $value
    ) {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class ContainerTestBootable
{
}

#[ContainerTestBootable]
final class ContainerTestHasBootable
{
    public bool $hasBooted = false;

    public function booting(): void
    {
        $this->hasBooted = true;
    }
}
