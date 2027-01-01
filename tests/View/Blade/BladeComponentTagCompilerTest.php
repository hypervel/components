<?php

declare(strict_types=1);

namespace Hypervel\Tests\View\Blade;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory;
use Hypervel\Contracts\View\View;
use Hypervel\Contracts\View\ViewCompilationException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Application;
use Hypervel\Pagination\Paginator;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use Hypervel\View\Factory as ViewFactory;
use InvalidArgumentException;
use JMac\Testing\Double;
use Stringable;

class BladeComponentTagCompilerTest extends AbstractBladeTestCase
{
    public function testSlotsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot name="foo">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, []); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testUnnamedSlotsUseTheDefaultSlotName(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot>
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('slot', null, []); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testInlineSlotsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot:foo>
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, []); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testDynamicSlotsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot :name="$foo">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot(\$foo, null, []); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testDynamicSlotsCanBeCompiledWithKeyOfObjects(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot :name="$foo->name">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot(\$foo->name, null, []); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testQuotedSlotExpressionAndAdjacentParenthesesArePreserved(): void
    {
        $this->assertSame(
            '<?php $__env->slot($key . "Label", null, []); ?>Text<?php $__env->endSlot(); ?>(tail)',
            $this->compiler->compileString('<x-slot :name=\'$key . "Label"\'>Text</x-slot>(tail)')
        );
    }

    public function testSelfClosingSlotCannotStartAnUnclosedBuffer(): void
    {
        $this->expectException(ViewCompilationException::class);

        $this->compiler->compileString('<x-slot:title />');
    }

    public function testSlotsWithAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot name="foo" class="font-bold">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, ['class' => 'font-bold']); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testInlineSlotsWithAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot:foo class="font-bold">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, ['class' => 'font-bold']); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithDynamicAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot name="foo" :class="$classes">
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, ['class' => \$classes]); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithClassDirectiveCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot name="foo" @class($classes)>
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, ['class' => \\Hypervel\\Support\\Arr::toCssClasses(\$classes)]); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithStyleDirectiveCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler->compileString('<x-slot name="foo" @style($styles)>
</x-slot>');

        $this->assertSame(
            "<?php \$__env->slot('foo', null, ['style' => \\Hypervel\\Support\\Arr::toCssStyles(\$styles)]); ?>\n" . '<?php $__env->endSlot(); ?>',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testBasicComponentParsing(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<div><x-alert type="foo" limit="5" @click="foo" wire:click="changePlan(\'{{ $plan }}\')" required x-intersect.margin.-50%.0px="visibleSection = \'profile\'" /><x-alert /></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes(['type' => 'foo','limit' => '5','@click' => 'foo','wire:click' => 'changePlan(\\''.\\Hypervel\\View\\ComponentAttributeBag::valueText(\$plan).'\\')','required' => true,'x-intersect.margin.-50%.0px' => 'visibleSection = \\'profile\\''])") . $this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes([])") . '</div>', \trim($result));
    }

    public function testNestedDefaultComponentParsing(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        Container::setInstance($container);

        $result = $this->compiler->compileString('<div><x-card /></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\App\\View\\Components\\Card\\Card::resolve([])->withName('card')->withAttributes([])") . '</div>', \trim($result));
    }

    public function testCustomNamespaceNestedDefaultComponentParsing(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(namespaces: ['nightshade' => 'Nightshade\View\Components'])
            ->compileString('<div><x-nightshade::accordion /></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\Nightshade\\View\\Components\\Accordion\\Accordion::resolve([])->withName('nightshade::accordion')->withAttributes([])") . '</div>', \trim($result));
    }

    public function testBasicComponentWithEmptyAttributesParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<div><x-alert type="" limit=\'\' @click="" required /></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes(['type' => '','limit' => '','@click' => '','required' => true])") . '</div>', \trim($result));
    }

    public function testDataCamelCasing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile user-id="1"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => '1'])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testColonData(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :user-id="1"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => 1])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testColonDataShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :$userId></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => \$userId])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testColonDataWithStaticClassProperty(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :userId="User::$id"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => User::\$id])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testColonDataWithStaticClassPropertyAndMultipleAttributes(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['input' => TestInputComponent::class])->compileString('<x-input :label="Input::$label" :$name value="Joe"></x-input>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::resolve(['label' => Input::\$label,'name' => \$name,'value' => 'Joe'])->withName('input')->withAttributes([])"), \trim($result));

        $result = $this->compiler(['input' => TestInputComponent::class])->compileString('<x-input value="Joe" :$name :label="Input::$label"></x-input>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::resolve(['value' => 'Joe','name' => \$name,'label' => Input::\$label])->withName('input')->withAttributes([])"), \trim($result));
    }

    public function testSelfClosingComponentWithColonDataShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :$userId/>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => \$userId])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testSelfClosingComponentWithColonDataAndStaticClassPropertyShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :userId="User::$id"/>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => User::\$id])->withName('profile')->withAttributes([])"), \trim($result));
    }

    public function testSelfClosingComponentWithColonDataMultipleAttributesAndStaticClassPropertyShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['input' => TestInputComponent::class])->compileString('<x-input :label="Input::$label" value="Joe" :$name />');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::resolve(['label' => Input::\$label,'value' => 'Joe','name' => \$name])->withName('input')->withAttributes([])"), \trim($result));

        $result = $this->compiler(['input' => TestInputComponent::class])->compileString('<x-input :$name :label="Input::$label" value="Joe" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::resolve(['name' => \$name,'label' => Input::\$label,'value' => 'Joe'])->withName('input')->withAttributes([])"), \trim($result));
    }

    public function testEscapedColonAttribute(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :user-id="1" ::title="user.name"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve(['userId' => 1])->withName('profile')->withAttributes([':title' => 'user.name'])"), \trim($result));
    }

    public function testBoundStringAttributesRemainRaw(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile :src="\'foo\'"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve([])->withName('profile')->withAttributes(['src' => 'foo'])"), \trim($result));
    }

    public function testClassDirective(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile @class(["bar"=>true])></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve([])->withName('profile')->withAttributes(['class' => \\Hypervel\\Support\\Arr::toCssClasses([\"bar\"=>true])])"), \trim($result));
    }

    public function testStyleDirective(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile @style(["bar"=>true])></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve([])->withName('profile')->withAttributes(['style' => \\Hypervel\\Support\\Arr::toCssStyles([\"bar\"=>true])])"), \trim($result));
    }

    public function testColonNestedComponentParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['foo:alert' => TestAlertComponent::class])->compileString('<x-foo:alert></x-foo:alert>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('foo:alert')->withAttributes([])"), \trim($result));
    }

    public function testColonStartingNestedComponentParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['foo:alert' => TestAlertComponent::class])->compileString('<x:foo:alert></x-foo:alert>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('foo:alert')->withAttributes([])"), \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<div><x-alert/></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes([])") . '</div>', \trim($result));
    }

    public function testClassesCanBeFoundByComponents(): void
    {
        $this->mockViewFactory();
        $compiler = $this->compiler(namespaces: ['nightshade' => 'Nightshade\View\Components'])->getComponentTagCompiler();

        $result = $compiler->findClassByComponent('nightshade::calendar');
        $this->assertSame('Nightshade\View\Components\Calendar', \trim($result));

        $result = $compiler->findClassByComponent('nightshade::accordion');
        $this->assertSame('Nightshade\View\Components\Accordion\Accordion', \trim($result));
    }

    public function testClassNamesCanBeGuessed(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $app->expects('getNamespace')->returns('App\\');
        $container->instance(ApplicationContract::class, $app->instance());
        Container::setInstance($container);

        $result = $this->compiler->getComponentTagCompiler()->guessClassName('alert');

        $this->assertSame('App\View\Components\Alert', \trim($result));
    }

    public function testClassNamesCanBeGuessedWithNamespaces(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $app->expects('getNamespace')->returns('App\\');
        Container::setInstance($container);

        $result = $this->compiler->getComponentTagCompiler()->guessClassName('base.alert');

        $this->assertSame('App\View\Components\Base\Alert', \trim($result));
    }

    public function testComponentsCanBeCompiledWithHyphenAttributes(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<x-alert class="bar" wire:model="foo" x-on:click="bar" @click="baz" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes(['class' => 'bar','wire:model' => 'foo','x-on:click' => 'bar','@click' => 'baz'])"), \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiledWithDataAndAttributes(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<x-alert title="foo" class="bar" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve(['title' => 'foo'])->withName('alert')->withAttributes(['class' => 'bar','wire:model' => 'foo'])"), \trim($result));
    }

    public function testComponentCanReceiveAttributeBag(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile class="bar" {{ $attributes }} wire:model="foo"></x-profile>');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\Compilers\\ComponentTagCompiler::resolveWithBag(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::class, 'profile', [], ['class' => 'bar','wire:model' => 'foo'], \$attributes, ['userId' => 'user-id'])"), \trim($result));
    }

    public function testSelfClosingComponentCanReceiveAttributeBag(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<div><x-alert title="foo" class="bar" {{ $attributes->merge([\'class\' => \'test\']) }} wire:model="foo" /></div>');

        $this->assertSame('<div>' . $this->componentPhp("\\Hypervel\\View\\Compilers\\ComponentTagCompiler::resolveWithBag(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::class, 'alert', ['title' => 'foo'], ['class' => 'bar','wire:model' => 'foo'], \$attributes->merge(['class' => 'test']), ['title' => 'title','userId' => 'user-id'])") . '</div>', \trim($result));
    }

    public function testComponentsCanHaveAttachedWord(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile></x-profile>Words');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::resolve([])->withName('profile')->withAttributes([])") . 'Words', \trim($result));
    }

    public function testSelfClosingComponentsCanHaveAttachedWord(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<x-alert/>Words');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes([])") . 'Words', \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiledWithBoundData(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<x-alert :title="$title" class="bar" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve(['title' => \$title])->withName('alert')->withAttributes(['class' => 'bar'])"), \trim($result));
    }

    public function testPairedComponentTags(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileString('<x-alert>
</x-alert>');

        $this->assertSame($this->componentPhp("\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::resolve([])->withName('alert')->withAttributes([])", "\n"), \trim($result));
    }

    public function testClasslessComponents(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->returns(true);
        Container::setInstance($container);

        $result = $this->compiler->compileString('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'components.anonymous-component'])->withName('anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testClasslessComponentsWithIndexView(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(3)->returns(false, true, true);
        Container::setInstance($container);

        $result = $this->compiler->compileString('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'components.anonymous-component.index'])->withName('anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));

        $this->assertStringContainsString("'view' => 'components.anonymous-component'", $this->compiler->compileString('<x-anonymous-component />'));
    }

    public function testClasslessComponentsWithComponentView(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(3)->returns(false, false, true);
        Container::setInstance($container);

        $result = $this->compiler->compileString('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'components.anonymous-component.anonymous-component'])->withName('anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testPackagesClasslessComponents(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->returns(true);
        Container::setInstance($container);

        $result = $this->compiler->compileString('<x-package::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'package::components.anonymous-component'])->withName('package::anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testClasslessComponentsWithAnonymousComponentNamespace(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(4)->resolves(function (string $arg): bool {
            // In our test, we'll do as if the 'public.frontend.anonymous-component'
            // view exists and not the others.
            return $arg === 'public.frontend.anonymous-component';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentNamespaces')->returns([
            'frontend' => 'public.frontend',
        ]);

        $result = $blade->compileString('<x-frontend::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'public.frontend.anonymous-component'])->withName('frontend::anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testClasslessComponentsWithAnonymousComponentNamespaceWithIndexView(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(5)->resolves(function (string $viewNameBeingCheckedForExistence): bool {
            // In our test, we'll do as if the 'admin.auth.components.anonymous-component.index'
            // view exists and not the others.
            return $viewNameBeingCheckedForExistence === 'admin.auth.components.anonymous-component.index';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentNamespaces')->returns([
            'admin.auth' => 'admin.auth.components',
        ]);

        $result = $blade->compileString('<x-admin.auth::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'admin.auth.components.anonymous-component.index'])->withName('admin.auth::anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testClasslessComponentsWithAnonymousComponentNamespaceWithComponentView(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(6)->resolves(function (string $viewNameBeingCheckedForExistence): bool {
            // In our test, we'll do as if the 'admin.auth.components.anonymous-component.anonymous-component'
            // view exists and not the others.
            return $viewNameBeingCheckedForExistence === 'admin.auth.components.anonymous-component.anonymous-component';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentNamespaces')->returns([
            'admin.auth' => 'admin.auth.components',
        ]);

        $result = $blade->compileString('<x-admin.auth::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => 'admin.auth.components.anonymous-component.anonymous-component'])->withName('admin.auth::anonymous-component')->withAttributes(['name' => 'Taylor','age' => 31,'wire:model' => 'foo'])"), \trim($result));
    }

    public function testClasslessComponentsWithAnonymousComponentPath(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(5)->resolves(function (string $arg): bool {
            return $arg === \hash('xxh128', 'test-directory') . '::panel.index';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentPaths')->returns([
            ['path' => 'test-directory', 'prefix' => null, 'prefixHash' => \hash('xxh128', 'test-directory')],
        ]);

        $result = $blade->compileString('<x-panel />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => '" . \hash('xxh128', 'test-directory') . "::panel.index'])->withName('panel')->withAttributes([])"), \trim($result));
    }

    public function testAnonymousComponentPathGeneratesXxh128PrefixHash(): void
    {
        $expectedHash = \hash('xxh128', 'test-directory');
        $factory = Double::for(Factory::class)->strict();
        $factory->expects('addNamespace')->with($expectedHash, 'test-directory')->returns($factory);

        $container = new TestBladeApplication('base_path');
        $container->instance(Factory::class, $factory);
        $container->alias(Factory::class, 'view');

        Container::setInstance($container);

        $this->compiler->anonymousComponentPath('test-directory');

        $this->assertSame([
            [
                'path' => 'test-directory',
                'prefix' => null,
                'prefixHash' => $expectedHash,
            ],
        ], $this->compiler->getAnonymousComponentPaths());
    }

    public function testClasslessComponentsWithAnonymousComponentPathComponentName(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(6)->resolves(function (string $arg): bool {
            return $arg === \hash('xxh128', 'test-directory') . '::panel.panel';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentPaths')->returns([
            ['path' => 'test-directory', 'prefix' => null, 'prefixHash' => \hash('xxh128', 'test-directory')],
        ]);

        $result = $blade->compileString('<x-panel />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => '" . \hash('xxh128', 'test-directory') . "::panel.panel'])->withName('panel')->withAttributes([])"), \trim($result));
    }

    public function testClasslessIndexComponentsWithAnonymousComponentPath(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(4)->resolves(function (string $arg): bool {
            return $arg === \hash('xxh128', 'test-directory') . '::panel';
        });
        Container::setInstance($container);

        $blade = Double::for(BladeCompiler::class)->passthru();

        $blade->expects('getAnonymousComponentPaths')->returns([
            ['path' => 'test-directory', 'prefix' => null, 'prefixHash' => \hash('xxh128', 'test-directory')],
        ]);

        $result = $blade->compileString('<x-panel />');

        $this->assertSame($this->componentPhp("\\Hypervel\\View\\AnonymousComponent::resolve(['view' => '" . \hash('xxh128', 'test-directory') . "::panel'])->withName('panel')->withAttributes([])"), \trim($result));
    }

    public function testAttributesKeepTheirTypesUntilRendered(): void
    {
        $this->mockViewFactory();
        $class = new class implements Stringable {
            public function __toString(): string
            {
                return '<hi>';
            }
        };

        $model = new class extends Model {
            public static function getEventDispatcher(): ?Dispatcher
            {
                return null;
            }
        };

        $paginator = new Paginator([], 15);

        $bag = new ComponentAttributeBag(['text' => '<hi>', 'string' => '1', 'number' => 1, 'object' => $class, 'model' => $model, 'paginator' => $paginator]);

        $this->assertSame('<hi>', $bag->get('text'));
        $this->assertSame('1', $bag->get('string'));
        $this->assertSame(1, $bag->get('number'));
        $this->assertSame($class, $bag->get('object'));
        $this->assertSame($model, $bag->get('model'));
        $this->assertSame($paginator, $bag->get('paginator'));
        $this->assertSame('text="&lt;hi&gt;" string="1" number="1" object="&lt;hi&gt;"', (string) $bag->except(['model', 'paginator']));
    }

    public function testItThrowsAnExceptionForNonExistingAliases(): void
    {
        $this->mockViewFactory(false);

        $this->expectException(InvalidArgumentException::class);

        $this->compiler(['alert' => 'foo.bar'])->compileString('<x-alert />');
    }

    public function testItThrowsAnExceptionForNonExistingClass(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(3)->returns(false);
        Container::setInstance($container);

        $this->expectException(InvalidArgumentException::class);

        $this->compiler->compileString('<x-alert />');
    }

    public function testAttributesTreatedAsPropsAreRemovedFromFinalAttributes(): void
    {
        $factory = Double::for(Factory::class)->strict();
        $factory->expects('exists')->never();

        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $app->expects('getNamespace')->never();
        $container->instance(Factory::class, $factory);
        $container->alias(Factory::class, 'view');

        Container::setInstance($container);

        $attributes = new ComponentAttributeBag(['userId' => 'bar', 'other' => 'ok']);

        $component = Double::for(TestProfileComponent::class)->strict();
        $component->expects('withName')->with('profile')->returns($component);
        $component->expects('shouldRender')->returns(true);
        $component->expects('render')->returns('');
        $component->expects('data')->returns([]);
        $component->expects('withAttributes')->with(['attributes' => new ComponentAttributeBag(['other' => 'ok'])])->returns($component);

        Component::resolveComponentsUsing(fn () => $component);

        $__env = Double::for(ViewFactory::class)->strict();
        $__env->expects('startComponent');
        $__env->expects('renderComponent');

        $template = $this->compiler(['profile' => TestProfileComponent::class])->compileString('<x-profile {{ $attributes }} />');

        \ob_start();
        eval(" ?> {$template} <?php ");
        \ob_get_clean();

        $this->assertSame('bar', $attributes->get('userId'));
        $this->assertSame('ok', $attributes->get('other'));
    }

    public function testOriginalAttributesAreRestoredAfterRenderingChildComponentWithProps(): void
    {
        $factory = Double::for(Factory::class)->strict();
        $factory->expects('exists')->never();

        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $app->expects('getNamespace')->never();
        $container->instance(Factory::class, $factory);
        $container->alias(Factory::class, 'view');

        Container::setInstance($container);

        $attributes = new ComponentAttributeBag(['userId' => 'bar', 'other' => 'ok']);

        $containerComponent = Double::for(TestContainerComponent::class)->strict();
        $containerComponent->expects('withName')->with('container')->returns($containerComponent);
        $containerComponent->expects('shouldRender')->returns(true);
        $containerComponent->expects('render')->returns('');
        $containerComponent->expects('data')->returns([]);
        $containerComponent->expects('withAttributes')->returns($containerComponent);

        $profileComponent = Double::for(TestProfileComponent::class)->strict();
        $profileComponent->expects('withName')->with('profile')->returns($profileComponent);
        $profileComponent->expects('shouldRender')->returns(true);
        $profileComponent->expects('render')->returns('');
        $profileComponent->expects('data')->returns([]);
        $profileComponent->expects('withAttributes')->with(['attributes' => new ComponentAttributeBag(['other' => 'ok'])])->returns($profileComponent);

        Component::resolveComponentsUsing(fn ($component) => match ($component) {
            TestContainerComponent::class => $containerComponent,
            TestProfileComponent::class => $profileComponent,
        });

        $__env = Double::for(ViewFactory::class)->strict();
        $__env->expects('startComponent')->times(2);
        $__env->expects('renderComponent')->times(2);

        $template = $this->compiler([
            'container' => TestContainerComponent::class,
            'profile' => TestProfileComponent::class,
        ])->compileString('<x-container><x-profile {{ $attributes }} /></x-container>');

        \ob_start();
        eval(" ?> {$template} <?php ");
        \ob_get_clean();

        $this->assertSame('bar', $attributes->get('userId'));
        $this->assertSame('ok', $attributes->get('other'));
    }

    public function testLateComponentAliasAndNamespaceRegistrationsInvalidateCachedTagCompiler(): void
    {
        $this->mockViewFactory(false);

        // Warm up the cached ComponentTagCompiler on the BladeCompiler instance.
        $this->compiler->compileString('<div>warm</div>');

        $this->compiler->component('late-alert', TestAlertComponent::class);
        $aliasCompiled = $this->compiler->compileString('<x-late-alert />');
        $this->assertStringContainsString(TestAlertComponent::class . '::resolve', $aliasCompiled);

        $this->compiler->componentNamespace(__NAMESPACE__, 'late');
        $namespaceCompiled = $this->compiler->compileString('<x-late::test-profile-component />');
        $this->assertStringContainsString(TestProfileComponent::class . '::resolve', $namespaceCompiled);
    }

    /**
     * Register a view factory with a default existence result.
     */
    protected function mockViewFactory(bool $existsSucceeds = true): void
    {
        $container = new Container;
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $container->alias(Factory::class, 'view');
        $factory->allows('exists')->returns($existsSucceeds);

        Container::setInstance($container);
    }

    /**
     * @param array<string, string> $aliases
     * @param array<string, string> $namespaces
     */
    private function compiler(array $aliases = [], array $namespaces = []): BladeCompiler
    {
        $this->compiler->components($aliases);
        foreach ($namespaces as $prefix => $namespace) {
            $this->compiler->componentNamespace($namespace, $prefix);
        }

        return $this->compiler;
    }

    private function componentPhp(string $expression, string $body = ''): string
    {
        return <<<PHP
<?php \$__componentOriginal1 = \$component ?? null; ?>
<?php \$component = {$expression}; ?>
<?php if (\$component->shouldRender()): ?>
<?php \$__env->startComponent(\$component->render(), \$component->data()); ?>{$body}<?php echo \$__env->renderComponent(); ?>
<?php endif; ?>
<?php \$component = \$__componentOriginal1; unset(\$__componentOriginal1); ?>
PHP;
    }
}

class TestAlertComponent extends Component
{
    public function __construct(
        public $title = 'foo',
        $userId = 1,
    ) {
    }

    public function render(): View|Htmlable|Closure|string
    {
        return 'alert';
    }
}

class TestProfileComponent extends Component
{
    public function __construct(public $userId = 'foo')
    {
    }

    public function render(): View|Htmlable|Closure|string
    {
        return 'profile';
    }
}

class TestInputComponent extends Component
{
    public $userId;

    public function __construct(
        protected $name,
        protected $label,
        protected $value,
    ) {
    }

    public function render(): View|Htmlable|Closure|string
    {
        return 'input';
    }
}

class TestContainerComponent extends Component
{
    public function render(): View|Htmlable|Closure|string
    {
        return 'container';
    }
}

class TestBladeApplication extends Application
{
    public function getNamespace(): string
    {
        return 'App\\';
    }
}

namespace App\View\Components\Card;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View;
use Hypervel\View\Component;

class Card extends Component
{
    public function render(): View|Htmlable|Closure|string
    {
        return 'card';
    }
}

namespace Nightshade\View\Components;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View;
use Hypervel\View\Component;

class Calendar extends Component
{
    /**
     * Get the view that represents the component.
     */
    public function render(): View|Htmlable|Closure|string
    {
        return 'calendar';
    }
}

namespace Nightshade\View\Components\Accordion;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View;
use Hypervel\View\Component;

class Accordion extends Component
{
    public function render(): View|Htmlable|Closure|string
    {
        return 'accordion';
    }
}
