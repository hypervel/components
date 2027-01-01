<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use Hypervel\Contracts\View\ViewCompilationException;

use function explode;
use function preg_match;
use function str_ends_with;
use function trim;

trait CompilesComponents
{
    protected function compileComponent(string $expression): string
    {
        $target = trim(explode(',', $this->stripParentheses($expression), 2)[0], " \t\n\r'\"");
        if (str_ends_with($target, '::class') || preg_match('/^[\w\\\]*\\\\\w+$/D', $target)) {
            throw new ViewCompilationException('Use a component tag such as <x-alert> for a class component.');
        }

        return "<?php \$__env->startComponent{$expression}; ?>";
    }

    protected function compileEndComponent(): string
    {
        return '<?php echo $__env->renderComponent(); ?>';
    }

    protected function compileEndComponentClass(): never
    {
        throw new ViewCompilationException('Close the component with its tag, such as </x-alert>.');
    }

    /**
     * Compile the slot statements into valid PHP.
     */
    protected function compileSlot(string $expression): string
    {
        return "<?php \$__env->slot{$expression}; ?>";
    }

    /**
     * Compile the end-slot statements into valid PHP.
     */
    protected function compileEndSlot(): string
    {
        return '<?php $__env->endSlot(); ?>';
    }

    /**
     * Compile the component-first statements into valid PHP.
     */
    protected function compileComponentFirst(string $expression): string
    {
        return "<?php \$__env->startComponentFirst{$expression}; ?>";
    }

    /**
     * Compile the end-component-first statements into valid PHP.
     */
    protected function compileEndComponentFirst(): string
    {
        return $this->compileEndComponent();
    }

    /**
     * Compile the prop statement into valid PHP.
     */
    protected function compileProps(string $expression): string
    {
        return <<<PHP
<?php \$attributes ??= new \\Hypervel\\View\\ComponentAttributeBag;
\$__remaining = \$attributes->all();

foreach ({$expression} as \$__key => \$__value) {
    \$__name = is_int(\$__key) ? \$__value : \$__key;
    \$__kebab = \\Hypervel\\Support\\Str::kebab(\$__name);

    if (!isset(\$__hypervel_slots) || !array_key_exists(\$__name === 'slot' ? '__default' : \$__name, \$__hypervel_slots)) {
        if (array_key_exists(\$__name, \$__remaining)) {
            \$\$__name = \$__remaining[\$__name];
        } elseif (array_key_exists(\$__kebab, \$__remaining)) {
            \$\$__name = \$__remaining[\$__kebab];
        } elseif (is_string(\$__key)) {
            \$\$__name ??= \$__value;
        }
    }

    unset(\$__remaining[\$__name], \$__remaining[\$__kebab]);
}

\$attributes = new \\Hypervel\\View\\ComponentAttributeBag(\$__remaining);
unset(\$__remaining, \$__key, \$__value, \$__name, \$__kebab); ?>
PHP;
    }

    /**
     * Compile the aware statement into valid PHP.
     */
    protected function compileAware(string $expression): string
    {
        return "<?php foreach ({$expression} as \$__key => \$__value) {
    \$__consumeVariable = is_string(\$__key) ? \$__key : \$__value;
    \$\$__consumeVariable = is_string(\$__key) ? \$__env->getConsumableComponentData(\$__key, \$__value) : \$__env->getConsumableComponentData(\$__value);
} unset(\$__key, \$__value, \$__consumeVariable); ?>";
    }
}
