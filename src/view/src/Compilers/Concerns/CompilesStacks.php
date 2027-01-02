<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

trait CompilesStacks
{
    /**
     * Compile the stack statements into the content.
     */
    protected function compileStack(string $expression): string
    {
        return "<?php echo \$__env->yieldPushContent{$expression}; ?>";
    }

    /**
     * Compile the push statements into valid PHP.
     */
    protected function compilePush(string $expression): string
    {
        return "<?php \$__env->startPush{$expression}; ?>";
    }

    /**
     * Compile the push-once statements into valid PHP.
     */
    protected function compilePushOnce(string $expression): string
    {
        [$stack, $id] = $this->splitTopLevel($expression, 2) + [1 => ''];

        return $this->onceCondition($id) . '
$__env->startPush(' . $stack . '); ?>';
    }

    /**
     * Compile the end-push statements into valid PHP.
     */
    protected function compileEndpush(): string
    {
        return '<?php $__env->stopPush(); ?>';
    }

    /**
     * Compile the end-push-once statements into valid PHP.
     */
    protected function compileEndpushOnce(): string
    {
        return '<?php $__env->stopPush(); endif; ?>';
    }

    /**
     * Compile the prepend statements into valid PHP.
     */
    protected function compilePrepend(string $expression): string
    {
        return "<?php \$__env->startPrepend{$expression}; ?>";
    }

    /**
     * Compile the prepend-once statements into valid PHP.
     */
    protected function compilePrependOnce(string $expression): string
    {
        [$stack, $id] = $this->splitTopLevel($expression, 2) + [1 => ''];

        return $this->onceCondition($id) . '
$__env->startPrepend(' . $stack . '); ?>';
    }

    /**
     * Compile the end-prepend statements into valid PHP.
     */
    protected function compileEndprepend(): string
    {
        return '<?php $__env->stopPrepend(); ?>';
    }

    /**
     * Compile the end-prepend-once statements into valid PHP.
     */
    protected function compileEndprependOnce(): string
    {
        return '<?php $__env->stopPrepend(); endif; ?>';
    }
}
