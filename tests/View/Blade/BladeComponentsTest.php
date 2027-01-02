<?php

declare(strict_types=1);

namespace Hypervel\Tests\View\Blade;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Contracts\View\ViewCompilationException;
use Hypervel\View\Compilers\CompilationState;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use RuntimeException;

use function ob_get_clean;
use function ob_start;
use function trim;

class BladeComponentsTest extends AbstractBladeTestCase
{
    public function testComponentsAreCompiled(): void
    {
        $this->assertSame('<?php $__env->startComponent(\'foo\', ["foo" => "bar"]); ?>', $this->compiler->compileString('@component(\'foo\', ["foo" => "bar"])'));
        $this->assertSame('<?php $__env->startComponent(\'foo\'); ?>', $this->compiler->compileString('@component(\'foo\')'));
        $this->assertSame('<?php $__env->startComponent(fn () => \App\Views::panel()); ?>', $this->compiler->compileString('@component(fn () => \App\Views::panel())'));
    }

    public function testClassComponentsRequireTagSyntax(): void
    {
        $this->expectException(ViewCompilationException::class);
        $this->expectExceptionMessageIsOrContains('<x-alert>');

        $this->compiler->compileString("@component('Hypervel\\Tests\\View\\Blade\\ComponentStub::class', 'test', ['foo' => 'bar'])");
    }

    public function testRemovedClassClosingDirectiveCannotPassThroughAsText(): void
    {
        $this->expectException(ViewCompilationException::class);
        $this->expectExceptionMessageIsOrContains('</x-alert>');

        $this->compiler->compileString('@endComponentClass');
    }

    public function testEndComponentsAreCompiled(): void
    {
        $this->assertSame('<?php echo $__env->renderComponent(); ?>', $this->compiler->compileString('@endcomponent'));
    }

    public function testComponentDepthIsClearedAfterCompilationFailure(): void
    {
        $failure = new RuntimeException('failed');
        $caught = null;

        $this->compiler->component('test', ComponentStub::class);
        $this->compiler->directive('fail', fn (): never => throw $failure);

        try {
            $this->compiler->compileString('<x-test> @fail');
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertFalse(CoroutineContext::has(CompilationState::CONTEXT_KEY));
        $this->expectException(ViewCompilationException::class);
        $this->compiler->compileString('</x-test>');
    }

    public function testSlotsAreCompiled(): void
    {
        $this->assertSame('<?php $__env->slot(\'foo\', null, ["foo" => "bar"]); ?>', $this->compiler->compileString('@slot(\'foo\', null, ["foo" => "bar"])'));
        $this->assertSame('<?php $__env->slot(\'foo\'); ?>', $this->compiler->compileString('@slot(\'foo\')'));
    }

    public function testEndSlotsAreCompiled(): void
    {
        $this->assertSame('<?php $__env->endSlot(); ?>', $this->compiler->compileString('@endslot'));
    }

    public function testClassComponentsReceiveOnlyExplicitData(): void
    {
        $attributes = new ComponentAttributeBag(['foo' => 'baz', 'other' => 'ok']);

        $component = new BladeComponentsTestComponent;

        $resolvedData = null;
        Component::resolveComponentsUsing(function (string $componentClass, array $data) use ($component, &$resolvedData): Component {
            $resolvedData = $data;

            return $component;
        });

        $this->compiler->component('test', ComponentStub::class);
        $template = $this->compiler->compileString('<x-test foo="bar" />');

        ob_start();
        eval(" ?> {$template} <?php ");

        $this->assertSame('', trim((string) ob_get_clean()));
        $this->assertSame(['foo' => 'bar'], $resolvedData);
        $this->assertSame(['foo' => 'baz', 'other' => 'ok'], $attributes->all());
        $this->assertSame('test', $component->componentName);
    }
}

class ComponentStub extends Component
{
    public function __construct(string $foo = '')
    {
    }

    public function render(): ViewContract|Htmlable|Closure|string
    {
        return '';
    }
}

class BladeComponentsTestComponent extends ComponentStub
{
    /**
     * Determine whether the component should be rendered.
     */
    public function shouldRender(): bool
    {
        return false;
    }
}
