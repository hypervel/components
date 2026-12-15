<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Tests\TestCase;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use Hypervel\View\ComponentSlot;
use Hypervel\View\InvokableComponentVariable;
use ReflectionMethod;

use function array_keys;

class ViewComponentTest extends TestCase
{
    public function testDataExposure(): void
    {
        $component = new TestViewComponent;

        $variables = $component->data();

        $this->assertEquals(10, $variables['votes']);
        $this->assertSame('world', $variables['hello']());
        $this->assertSame('taylor', $variables['hello']('taylor'));
    }

    public function testDeferredMethodValuesCanBeEscaped(): void
    {
        $component = new class extends Component {
            /**
             * Get the view that represents the component.
             */
            public function render(): string
            {
                return 'test';
            }

            /**
             * Get the vote count.
             */
            public function votes(): int
            {
                return 42;
            }

            /**
             * Get the optional label.
             */
            public function label(): ?string
            {
                return null;
            }
        };

        $variables = $component->data();

        $this->assertSame('42', e($variables['votes']));
        $this->assertSame('', e($variables['label']));
    }

    public function testCachedMethodsBindToTheCurrentComponent(): void
    {
        $first = new TestSampleViewComponent;
        $second = new TestSampleViewComponent;
        $firstData = $first->data();
        $secondData = $second->data();

        $secondData['publicHello']();
        $firstData['noArgs']();
        $secondData['noArgs']();

        $this->assertSame(1, $first->counter);
        $this->assertSame(101, $second->counter);
    }

    public function testInheritedStaticMethodsKeepTheCalledClassAndInvokableHook(): void
    {
        $component = new class extends TestViewComponent {
            public bool $wrapped = false;

            /**
             * Record when the component wraps a deferred method.
             */
            protected function createInvokableVariable(string $method): InvokableComponentVariable
            {
                $this->wrapped = true;

                return parent::createInvokableVariable($method);
            }
        };

        $data = $component->data();

        $this->assertTrue($component->wrapped);
        $this->assertSame($component::class, $data['methodVariable']());
    }

    public function testCustomMethodVariablesReceiveReflectionOnEveryRender(): void
    {
        $component = new class extends TestViewComponent {
            /**
             * Expose the current vote count alongside the method signature.
             */
            protected function createVariableFromMethod(ReflectionMethod $method): mixed
            {
                return [$this->votes, $method->getNumberOfParameters()];
            }
        };

        $this->assertSame([10, 1], $component->data()['hello']);
        $component->votes = 20;
        $this->assertSame([20, 1], $component->data()['hello']);
    }

    public function testIgnoredMethodsAreNotExposedToViewData(): void
    {
        $component = new class extends Component {
            protected array $except = ['goodbye'];

            public function render(): ViewContract|Htmlable|Closure|string
            {
                return 'test';
            }

            public function hello()
            {
                return 'hello world';
            }

            public function goodbye()
            {
                return 'goodbye';
            }
        };

        $data = $component->data();

        $this->assertArrayHasKey('hello', $data);
        $this->assertArrayNotHasKey('goodbye', $data);

        $reflectionMethod = new ReflectionMethod($component, 'ignoredMethods');

        $ignoredMethods = $reflectionMethod->invoke($component);

        foreach ($ignoredMethods as $method) {
            $this->assertArrayNotHasKey($method, $data);
        }
    }

    public function testFrameworkMethodsAreNotExposedToViewData(): void
    {
        $component = new class extends Component {
            public function render(): ViewContract|Htmlable|Closure|string
            {
                return 'test';
            }
        };

        $this->assertSame(['componentName', 'attributes'], array_keys($component->data()));
    }

    public function testAttributeParentInheritance(): void
    {
        $component = new TestViewComponent;
        $attributes = new ComponentAttributeBag(['class' => 'bar', 'type' => 'button']);

        $component->withAttributes(['class' => 'foo', 'attributes' => $attributes]);

        $this->assertSame('class="foo bar" type="button"', (string) $component->attributes);

        // Test overriding parent class attributes
        $component->withAttributes(['class' => 'override', 'type' => 'submit']);
        $this->assertSame('class="override" type="submit"', (string) $component->attributes);
    }

    public function testSlotAttributeParentInheritance(): void
    {
        $attributes = new ComponentAttributeBag(['class' => 'bar', 'type' => 'button']);

        $slot = new ComponentSlot('test', [
            'class' => 'foo',
            'attributes' => $attributes,
        ]);

        $this->assertSame('class="foo bar" type="button"', (string) $slot->attributes);

        // Test overriding parent class attributes
        $slot->withAttributes(['class' => 'override', 'type' => 'submit']);
        $this->assertSame('class="override" type="submit"', (string) $slot->attributes);
    }

    public function testPublicMethodsWithNoArgsAreConvertedToStringableCallablesInvokedAndNotCached(): void
    {
        $component = new TestSampleViewComponent;

        $this->assertEquals(0, $component->counter);
        $this->assertEquals(0, TestSampleViewComponent::$publicStaticCounter);
        $variables = $component->data();
        $this->assertEquals(0, $component->counter);
        $this->assertEquals(0, TestSampleViewComponent::$publicStaticCounter);

        $this->assertSame('noArgs val', $variables['noArgs']());
        $this->assertSame('noArgs val', (string) $variables['noArgs']);
        $this->assertEquals(0, $variables['counter']);

        // make sure non-public members are not invoked nor counted.
        $this->assertEquals(2, $component->counter);
        $this->assertArrayHasKey('publicHello', $variables);
        $this->assertArrayNotHasKey('protectedHello', $variables);
        $this->assertArrayNotHasKey('privateHello', $variables);

        $this->assertArrayNotHasKey('publicStaticCounter', $variables);
        $this->assertArrayNotHasKey('protectedCounter', $variables);
        $this->assertArrayNotHasKey('privateCounter', $variables);

        // test each time we invoke data(), the non-argument methods aren't invoked
        $this->assertEquals(2, $component->counter);
        $component->data();
        $this->assertEquals(2, $component->counter);
        $component->data();
        $this->assertEquals(2, $component->counter);
    }

    public function testItIgnoresExceptedMethodsAndProperties(): void
    {
        $component = new TestExceptedViewComponent;
        $variables = $component->data();

        // Ignored methods (with no args) are not invoked behind the scenes.
        $this->assertSame('Otwell', $component->taylor);

        $this->assertArrayNotHasKey('hello', $variables);
        $this->assertArrayNotHasKey('hello2', $variables);
        $this->assertArrayNotHasKey('taylor', $variables);
    }

    public function testMethodsOverridePropertyValues(): void
    {
        $component = new TestHelloPropertyHelloMethodComponent;
        $variables = $component->data();
        $this->assertArrayHasKey('hello', $variables);
        $this->assertSame('world', $variables['hello']());

        // protected methods do not override public properties.
        $this->assertArrayHasKey('world', $variables);
        $this->assertSame('world property', $variables['world']);
    }
}

class TestViewComponent extends Component
{
    public $votes = 10;

    /**
     * Return the class that invoked the method.
     */
    public static function methodVariable(): string
    {
        return static::class;
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'test';
    }

    public function hello($string = 'world')
    {
        return $string;
    }
}

class TestSampleViewComponent extends Component
{
    public $counter = 0;

    public static $publicStaticCounter = 0;

    protected $protectedCounter = 0;

    private $privateCounter = 0;

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'test';
    }

    public function publicHello($string = 'world')
    {
        $this->counter = 100;

        return $string;
    }

    public function noArgs()
    {
        ++$this->counter;

        return 'noArgs val';
    }

    protected function protectedHello()
    {
        ++$this->counter;
    }

    private function privateHello()
    {
        ++$this->counter;
    }
}

class TestExceptedViewComponent extends Component
{
    protected array $except = ['hello', 'hello2', 'taylor'];

    public $taylor = 'Otwell';

    public function hello($string = 'world')
    {
        return $string;
    }

    public function hello2()
    {
        return $this->taylor = '';
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'test';
    }
}

class TestHelloPropertyHelloMethodComponent extends Component
{
    public function render(): ViewContract|Htmlable|Closure|string
    {
        return 'test';
    }

    public $hello = 'hello property';

    public $world = 'world property';

    public function hello($string = 'world')
    {
        return $string;
    }

    protected function world($string = 'world')
    {
        return $string;
    }
}
