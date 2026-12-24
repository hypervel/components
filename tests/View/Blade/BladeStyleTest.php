<?php

declare(strict_types=1);

namespace Hypervel\Tests\View\Blade;

class BladeStyleTest extends AbstractBladeTestCase
{
    public function testStylesAreConditionallyCompiledFromArray(): void
    {
        $string = "<span @style(['font-weight: bold', 'text-decoration: underline', 'color: red' => true, 'margin-top: 10px' => false])></span>";
        $expected = "<span style=\"<?php echo e(\\Hypervel\\Support\\Arr::toCssStyles(['font-weight: bold', 'text-decoration: underline', 'color: red' => true, 'margin-top: 10px' => false]), false); ?>\"></span>";

        $this->assertEquals($expected, $this->compiler->compileString($string));
    }
}
