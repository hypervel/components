<?php

declare(strict_types=1);

namespace Hypervel\Tests\View\Blade;

use Hypervel\View\ComponentAttributeBag;

use function get_defined_vars;
use function ob_get_clean;
use function ob_start;

class BladePropsTest extends AbstractBladeTestCase
{
    public function testPropsAreCompiled(): void
    {
        $this->assertSame(<<<'PHP'
<?php $attributes ??= new \Hypervel\View\ComponentAttributeBag;
$__remaining = $attributes->all();

foreach ((['one' => true, 'two' => 'string']) as $__key => $__value) {
    $__name = is_int($__key) ? $__value : $__key;
    $__kebab = \Hypervel\Support\Str::kebab($__name);

    if (!isset($__hypervel_slots) || !array_key_exists($__name === 'slot' ? '__default' : $__name, $__hypervel_slots)) {
        if (array_key_exists($__name, $__remaining)) {
            $$__name = $__remaining[$__name];
        } elseif (array_key_exists($__kebab, $__remaining)) {
            $$__name = $__remaining[$__kebab];
        } elseif (is_string($__key)) {
            $$__name ??= $__value;
        }
    }

    unset($__remaining[$__name], $__remaining[$__kebab]);
}

$attributes = new \Hypervel\View\ComponentAttributeBag($__remaining);
unset($__remaining, $__key, $__value, $__name, $__kebab); ?>
PHP, $this->compiler->compileString('@props([\'one\' => true, \'two\' => \'string\'])'));
    }

    public function testPropsAreExtractedFromParentAttributesCorrectly(): void
    {
        $test1 = $test2 = $test4 = null;

        $attributes = new ComponentAttributeBag(['test1' => 'value1', 'test2' => 'value2', 'test3' => 'value3', 'icon-name' => null, 'attributes' => 'literal']);

        $template = $this->compiler->compileString('@props([\'test1\' => \'default\', \'test2\', \'test4\' => \'default\', \'iconName\' => \'fallback\'])');

        ob_start();
        eval(" ?> {$template} <?php ");
        ob_get_clean();

        $this->assertSame('value1', $test1);
        $this->assertSame('value2', $test2);
        $this->assertFalse(isset($test3));
        $this->assertSame('default', $test4);
        $this->assertArrayHasKey('iconName', get_defined_vars());
        $this->assertNull($iconName);
        $this->assertSame(['test3' => 'value3', 'attributes' => 'literal'], $attributes->all());

        $this->assertNull($attributes->get('test1'));
        $this->assertNull($attributes->get('test2'));
        $this->assertSame('value3', $attributes->get('test3'));
    }

    public function testPropsCleanupDoesNotLeakCompilerHelperVariables(): void
    {
        $attributes = new ComponentAttributeBag([
            'message' => 'Hello',
            'class' => 'font-bold',
        ]);

        $template = $this->compiler->compileString('@props([\'message\' => \'Default\'])');

        ob_start();
        eval(" ?> {$template} <?php ");
        ob_get_clean();

        $definedVariables = get_defined_vars();

        $this->assertSame('Hello', $message);
        $this->assertNull($attributes->get('message'));
        $this->assertSame('font-bold', $attributes->get('class'));
        $this->assertArrayNotHasKey('__remaining', $definedVariables);
        $this->assertArrayNotHasKey('__key', $definedVariables);
        $this->assertArrayNotHasKey('__value', $definedVariables);
    }
}
