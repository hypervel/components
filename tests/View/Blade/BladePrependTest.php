<?php

declare(strict_types=1);

namespace Hypervel\Tests\View\Blade;

class BladePrependTest extends AbstractBladeTestCase
{
    public function testPrependIsCompiled(): void
    {
        $string = '@prepend(\'foo\')
bar
@endprepend';
        $expected = '<?php $__env->startPrepend(\'foo\'); ?>
bar
<?php $__env->stopPrepend(); ?>';

        $this->assertEquals($expected, $this->compiler->compileString($string));
    }

    public function testPrependOnceIsCompiled(): void
    {
        $string = '@prependOnce(\'foo\', \'bar\')
test
@endPrependOnce';

        $expected = '<?php if ($__env->markAsRenderedOnce(\'bar\')):
$__env->startPrepend(\'foo\'); ?>
test
<?php $__env->stopPrepend(); endif; ?>';

        $this->assertEquals($expected, $this->compiler->compileString($string));
    }

    public function testPrependOnceIsCompiledWhenIdIsMissing(): void
    {
        $string = '@prependOnce(\'foo\')
test
@endPrependOnce';

        $expected = '<?php if ($__env->markAsRenderedOnce(\'fd5c68a9b7f293773198907410e551c1\')):
$__env->startPrepend(\'foo\'); ?>
test
<?php $__env->stopPrepend(); endif; ?>';

        $this->assertEquals($expected, $this->compiler->compileString($string));
    }

    public function testPrependOnceCompilesCommaBearingStackWithExplicitId(): void
    {
        $expected = "<?php if (\$__env->markAsRenderedOnce('id')):\n"
            . "\$__env->startPrepend('body,end'); ?>";

        $this->assertSame($expected, $this->compiler->compileString("@prependOnce('body,end', 'id')"));
    }

    public function testPrependOnceCompilesNestedCommaExpressionWithGeneratedId(): void
    {
        $expected = "<?php if (\$__env->markAsRenderedOnce('b0cc09d11ebc04093a4fe8feb01931ec')):\n"
            . "\$__env->startPrepend(config('view.stack', 'fallback')); ?>";

        $this->assertSame($expected, $this->compiler->compileString("@prependOnce(config('view.stack', 'fallback'))"));
    }
}
