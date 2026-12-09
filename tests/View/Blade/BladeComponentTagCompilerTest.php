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
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Application;
use Hypervel\Pagination\Paginator;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Compilers\ComponentTagCompiler;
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
        $result = $this->compiler()->compileSlots('<x-slot name="foo">
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, []) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testUnnamedSlotsUseTheDefaultSlotName(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot>
</x-slot>');

        $this->assertSame(
            "@slot('slot', null, []) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testInlineSlotsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot:foo>
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, []) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testDynamicSlotsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot :name="$foo">
</x-slot>');

        $this->assertSame(
            "@slot(\$foo, null, []) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testDynamicSlotsCanBeCompiledWithKeyOfObjects(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot :name="$foo->name">
</x-slot>');

        $this->assertSame(
            "@slot(\$foo->name, null, []) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot name="foo" class="font-bold">
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, ['class' => 'font-bold']) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testInlineSlotsWithAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot:foo class="font-bold">
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, ['class' => 'font-bold']) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithDynamicAttributesCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot name="foo" :class="$classes">
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, ['class' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$classes)]) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithClassDirectiveCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot name="foo" @class($classes)>
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, ['class' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\\Hypervel\\Support\\Arr::toCssClasses(\$classes))]) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testSlotsWithStyleDirectiveCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler()->compileSlots('<x-slot name="foo" @style($styles)>
</x-slot>');

        $this->assertSame(
            "@slot('foo', null, ['style' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\\Hypervel\\Support\\Arr::toCssStyles(\$styles))]) \n" . ' @endslot',
            \str_replace("\r\n", "\n", \trim($result))
        );
    }

    public function testBasicComponentParsing(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<div><x-alert type="foo" limit="5" @click="foo" wire:click="changePlan(\'{{ $plan }}\')" required x-intersect.margin.-50%.0px="visibleSection = \'profile\'" /><x-alert /></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['type' => 'foo','limit' => '5','@click' => 'foo','wire:click' => 'changePlan(\\''.e(\$plan).'\\')','required' => true,'x-intersect.margin.-50%.0px' => 'visibleSection = \\'profile\\'']); ?>\n"
. "@endComponentClass##END-COMPONENT-CLASS####BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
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

        $result = $this->compiler()->compileTags('<div><x-card /></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('App\\View\\Components\\Card\\Card', 'card', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\App\\View\\Components\\Card\\Card::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
    }

    public function testCustomNamespaceNestedDefaultComponentParsing(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(namespaces: ['nightshade' => 'Nightshade\View\Components'])
            ->compileTags('<div><x-nightshade::accordion /></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('Nightshade\\View\\Components\\Accordion\\Accordion', 'nightshade::accordion', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Nightshade\\View\\Components\\Accordion\\Accordion::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
    }

    public function testBasicComponentWithEmptyAttributesParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<div><x-alert type="" limit=\'\' @click="" required /></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['type' => '','limit' => '','@click' => '','required' => true]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
    }

    public function testDataCamelCasing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile user-id="1"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => '1'])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonData(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :user-id="1"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => 1])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonDataShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :$userId></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => \$userId])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonDataWithStaticClassProperty(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :userId="User::$id"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => User::\$id])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonDataWithStaticClassPropertyAndMultipleAttributes(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['input' => TestInputComponent::class])->compileTags('<x-input :label="Input::$label" :$name value="Joe"></x-input>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestInputComponent', 'input', ['label' => Input::\$label,'name' => \$name,'value' => 'Joe'])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));

        $result = $this->compiler(['input' => TestInputComponent::class])->compileTags('<x-input value="Joe" :$name :label="Input::$label"></x-input>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestInputComponent', 'input', ['value' => 'Joe','name' => \$name,'label' => Input::\$label])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testSelfClosingComponentWithColonDataShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :$userId/>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => \$userId])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testSelfClosingComponentWithColonDataAndStaticClassPropertyShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :userId="User::$id"/>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => User::\$id])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testSelfClosingComponentWithColonDataMultipleAttributesAndStaticClassPropertyShortSyntax(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['input' => TestInputComponent::class])->compileTags('<x-input :label="Input::$label" value="Joe" :$name />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestInputComponent', 'input', ['label' => Input::\$label,'value' => 'Joe','name' => \$name])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));

        $result = $this->compiler(['input' => TestInputComponent::class])->compileTags('<x-input :$name :label="Input::$label" value="Joe" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestInputComponent', 'input', ['name' => \$name,'label' => Input::\$label,'value' => 'Joe'])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestInputComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testEscapedColonAttribute(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :user-id="1" ::title="user.name"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', ['userId' => 1])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([':title' => 'user.name']); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonAttributesIsEscapedIfStrings(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile :src="\'foo\'"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['src' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('foo')]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testClassDirective(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile @class(["bar"=>true])></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\\Hypervel\\Support\\Arr::toCssClasses(['bar'=>true]))]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testStyleDirective(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile @style(["bar"=>true])></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['style' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\\Hypervel\\Support\\Arr::toCssStyles(['bar'=>true]))]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonNestedComponentParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['foo:alert' => TestAlertComponent::class])->compileTags('<x-foo:alert></x-foo:alert>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'foo:alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testColonStartingNestedComponentParsing(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['foo:alert' => TestAlertComponent::class])->compileTags('<x:foo:alert></x-foo:alert>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'foo:alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiled(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<div><x-alert/></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
    }

    public function testClassesCanBeFoundByComponents(): void
    {
        $this->mockViewFactory();
        $compiler = $this->compiler(namespaces: ['nightshade' => 'Nightshade\View\Components']);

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

        $result = $this->compiler()->guessClassName('alert');

        $this->assertSame('App\View\Components\Alert', \trim($result));
    }

    public function testClassNamesCanBeGuessedWithNamespaces(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $app->expects('getNamespace')->returns('App\\');
        Container::setInstance($container);

        $result = $this->compiler()->guessClassName('base.alert');

        $this->assertSame('App\View\Components\Base\Alert', \trim($result));
    }

    public function testComponentsCanBeCompiledWithHyphenAttributes(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<x-alert class="bar" wire:model="foo" x-on:click="bar" @click="baz" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => 'bar','wire:model' => 'foo','x-on:click' => 'bar','@click' => 'baz']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiledWithDataAndAttributes(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<x-alert title="foo" class="bar" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', ['title' => 'foo'])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => 'bar','wire:model' => 'foo']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testComponentCanReceiveAttributeBag(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile class="bar" {{ $attributes }} wire:model="foo"></x-profile>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => 'bar','attributes' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$attributes),'wire:model' => 'foo']); ?> @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
    }

    public function testSelfClosingComponentCanReceiveAttributeBag(): void
    {
        $this->mockViewFactory();

        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<div><x-alert title="foo" class="bar" {{ $attributes->merge([\'class\' => \'test\']) }} wire:model="foo" /></div>');

        $this->assertSame("<div>##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', ['title' => 'foo'])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => 'bar','attributes' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$attributes->merge(['class' => 'test'])),'wire:model' => 'foo']); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##</div>', \trim($result));
    }

    public function testComponentsCanHaveAttachedWord(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile></x-profile>Words');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestProfileComponent', 'profile', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestProfileComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?> @endComponentClass##END-COMPONENT-CLASS##Words", \trim($result));
    }

    public function testSelfClosingComponentsCanHaveAttachedWord(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<x-alert/>Words');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##Words', \trim($result));
    }

    public function testSelfClosingComponentsCanBeCompiledWithBoundData(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<x-alert :title="$title" class="bar" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', ['title' => \$title])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['class' => 'bar']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testPairedComponentTags(): void
    {
        $this->mockViewFactory();
        $result = $this->compiler(['alert' => TestAlertComponent::class])->compileTags('<x-alert>
</x-alert>');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\Tests\\View\\Blade\\TestAlertComponent', 'alert', [])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\Tests\\View\\Blade\\TestAlertComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>
 @endComponentClass##END-COMPONENT-CLASS##", \trim($result));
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

        $result = $this->compiler()->compileTags('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'anonymous-component', ['view' => 'components.anonymous-component','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testClasslessComponentsWithIndexView(): void
    {
        $container = new Container;
        $app = Double::for(ApplicationContract::class, override: true)->strict();
        $container->instance(ApplicationContract::class, $app->instance());
        $factory = Double::for(Factory::class)->strict();
        $container->instance(Factory::class, $factory);
        $app->expects('getNamespace')->returns('App\\');
        $factory->expects('exists')->times(2)->returns(false, true);
        Container::setInstance($container);

        $result = $this->compiler()->compileTags('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'anonymous-component', ['view' => 'components.anonymous-component.index','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $result = $this->compiler()->compileTags('<x-anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'anonymous-component', ['view' => 'components.anonymous-component.anonymous-component','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $result = $this->compiler()->compileTags('<x-package::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'package::anonymous-component', ['view' => 'package::components.anonymous-component','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
. '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-frontend::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'frontend::anonymous-component', ['view' => 'public.frontend.anonymous-component','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-admin.auth::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'admin.auth::anonymous-component', ['view' => 'admin.auth.components.anonymous-component.index','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-admin.auth::anonymous-component :name="\'Taylor\'" :age="31" wire:model="foo" />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'admin.auth::anonymous-component', ['view' => 'admin.auth.components.anonymous-component.anonymous-component','data' => ['name' => 'Taylor','age' => 31,'wire:model' => 'foo']])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes(['name' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute('Taylor'),'age' => 31,'wire:model' => 'foo']); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-panel />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'panel', ['view' => '" . \hash('xxh128', 'test-directory') . "::panel.index','data' => []])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-panel />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'panel', ['view' => '" . \hash('xxh128', 'test-directory') . "::panel.panel','data' => []])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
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

        $compiler = $this->compiler([], [], $blade);

        $result = $compiler->compileTags('<x-panel />');

        $this->assertSame("##BEGIN-COMPONENT-CLASS##@component('Hypervel\\View\\AnonymousComponent', 'panel', ['view' => '" . \hash('xxh128', 'test-directory') . "::panel','data' => []])
<?php if (isset(\$attributes) && \$attributes instanceof Hypervel\\View\\ComponentAttributeBag): ?>
<?php \$attributes = \$attributes->except(\\Hypervel\\View\\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php \$component->withAttributes([]); ?>\n"
            . '@endComponentClass##END-COMPONENT-CLASS##', \trim($result));
    }

    public function testAttributeSanitization(): void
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

        $this->assertEquals(e('<hi>'), BladeCompiler::sanitizeComponentAttribute('<hi>'));
        $this->assertEquals(e('1'), BladeCompiler::sanitizeComponentAttribute('1'));
        $this->assertEquals(1, BladeCompiler::sanitizeComponentAttribute(1));
        $this->assertEquals(e('<hi>'), BladeCompiler::sanitizeComponentAttribute($class));
        $this->assertSame($model, BladeCompiler::sanitizeComponentAttribute($model));
        $this->assertSame($paginator, BladeCompiler::sanitizeComponentAttribute($paginator));
    }

    public function testItThrowsAnExceptionForNonExistingAliases(): void
    {
        $this->mockViewFactory(false);

        $this->expectException(InvalidArgumentException::class);

        $this->compiler(['alert' => 'foo.bar'])->compileTags('<x-alert />');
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

        $this->compiler()->compileTags('<x-alert />');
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
        $component->expects('resolveView')->returns('');
        $component->expects('data')->returns([]);
        $component->expects('withAttributes')->with(['attributes' => new ComponentAttributeBag(['other' => 'ok'])])->returns($component);

        Component::resolveComponentsUsing(fn () => $component);

        $__env = Double::for(ViewFactory::class)->strict();
        $__env->expects('startComponent');
        $__env->expects('renderComponent');

        $template = $this->compiler(['profile' => TestProfileComponent::class])->compileTags('<x-profile {{ $attributes }} />');
        $template = $this->compiler->compileString($template);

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
        $containerComponent->expects('resolveView')->returns('');
        $containerComponent->expects('data')->returns([]);
        $containerComponent->expects('withAttributes')->returns($containerComponent);

        $profileComponent = Double::for(TestProfileComponent::class)->strict();
        $profileComponent->expects('withName')->with('profile')->returns($profileComponent);
        $profileComponent->expects('shouldRender')->returns(true);
        $profileComponent->expects('resolveView')->returns('');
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
        ])->compileTags('<x-container><x-profile {{ $attributes }} /></x-container>');
        $template = $this->compiler->compileString($template);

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
     * Create a component tag compiler.
     */
    protected function compiler(array $aliases = [], array $namespaces = [], ?BladeCompiler $blade = null): ComponentTagCompiler
    {
        return new ComponentTagCompiler(
            $aliases,
            $namespaces,
            $blade
        );
    }
}

class TestAlertComponent extends Component
{
    public $title;

    public function __construct($title = 'foo', $userId = 1)
    {
        $this->title = $title;
    }

    public function render(): View|Htmlable|Closure|string
    {
        return 'alert';
    }
}

class TestProfileComponent extends Component
{
    public $userId;

    public function __construct($userId = 'foo')
    {
        $this->userId = $userId;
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
