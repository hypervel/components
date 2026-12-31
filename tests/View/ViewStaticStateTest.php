<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Hypervel\Tests\TestCase;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use Hypervel\View\Factory;
use Hypervel\View\View;
use ReflectionProperty;

class ViewStaticStateTest extends TestCase
{
    public function testViewFlushStateClearsMacros(): void
    {
        View::macro('testingStaticStateProbe', static fn (): string => 'ok');

        $this->assertTrue(View::hasMacro('testingStaticStateProbe'));

        View::flushState();

        $this->assertFalse(View::hasMacro('testingStaticStateProbe'));
    }

    public function testComponentAttributeBagFlushStateClearsMacros(): void
    {
        ComponentAttributeBag::macro('testingStaticStateProbe', static fn (): string => 'ok');

        $this->assertTrue(ComponentAttributeBag::hasMacro('testingStaticStateProbe'));

        ComponentAttributeBag::flushState();

        $this->assertFalse(ComponentAttributeBag::hasMacro('testingStaticStateProbe'));
    }

    public function testFactoryMacrosCanBeFlushed(): void
    {
        Factory::macro('testingStaticStateProbe', static fn (): string => 'ok');

        $this->assertTrue(Factory::hasMacro('testingStaticStateProbe'));

        Factory::flushMacros();

        $this->assertFalse(Factory::hasMacro('testingStaticStateProbe'));
    }

    public function testComponentFlushStateClearsAllStaticState(): void
    {
        $properties = ['constructorParametersCache', 'methodCache', 'propertyCache', 'ignoredParameterNames'];
        foreach ($properties as $property) {
            (new ReflectionProperty(Component::class, $property))->setValue(null, ['cached']);
        }
        (new ReflectionProperty(Component::class, 'componentsResolver'))->setValue(null, static fn (): null => null);

        Component::flushState();

        foreach ($properties as $property) {
            $this->assertSame([], (new ReflectionProperty(Component::class, $property))->getValue());
        }
        $this->assertNull((new ReflectionProperty(Component::class, 'componentsResolver'))->getValue());
    }
}
