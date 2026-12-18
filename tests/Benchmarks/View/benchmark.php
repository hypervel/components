#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\View;

use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\View\Fixtures\Badge;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Component;
use ReflectionMethod;
use RuntimeException;

use function count;
use function dirname;
use function function_exists;
use function opcache_get_status;
use function opcache_is_script_cached;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class PlainBadge extends Component
{
    /**
     * Render a badge without method variables.
     */
    public function render(): string
    {
        return '<span>Inbox (3)</span>';
    }
}

trait ExtraMethods
{
    /**
     * Return a value without arguments.
     */
    public function value(): string
    {
        return 'inbox';
    }

    /**
     * Format an argument.
     */
    public function format(string $value): string
    {
        return "({$value})";
    }
}

class DetailedBadge extends Badge
{
    // Expose twenty methods in total without changing the template or its output.
    use ExtraMethods {
        value as value2;
        value as value3;
        value as value4;
        value as value5;
        value as value6;
        value as value7;
        format as format2;
        format as format3;
        format as format4;
        format as format5;
        format as format6;
        format as format7;
        format as format8;
    }
}

class CustomBadge extends Badge
{
    /**
     * Exercise the reflection hook with the same output.
     */
    protected function createVariableFromMethod(ReflectionMethod $method): mixed
    {
        return parent::createVariableFromMethod($method);
    }
}

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);

try {
    $factory = $app->make('view');
    $compiler = $app->make('blade.compiler');
    $scenarios = [];

    foreach ([0 => PlainBadge::class, 5 => Badge::class, 20 => DetailedBadge::class, 'custom' => CustomBadge::class] as $name => $class) {
        $component = new $class;
        $variables = $component->data();
        $methodCount = count($variables) - ($name === 0 ? 2 : 3);

        if ($methodCount !== ($name === 'custom' ? 5 : $name)) {
            throw new RuntimeException("Unexpected number of methods on {$class}.");
        }

        // Compile the inline view and warm the engine's timestamp check before measuring renders.
        for ($index = 0; $index < 3; ++$index) {
            if (BladeCompiler::renderComponent($component) !== '<span>Inbox (3)</span>') {
                throw new RuntimeException("Unexpected output from {$class}.");
            }
        }

        $path = $compiler->getCompiledPath($factory->make($component->resolveView())->getPath());

        if (function_exists('opcache_is_script_cached') && opcache_get_status(false) && ! opcache_is_script_cached($path)) {
            throw new RuntimeException('The compiled view is not cached. Set opcache.file_update_protection=0.');
        }

        $scenarios["data-{$name}"] = static function (int $operations) use ($class): void {
            for ($index = 0; $index < $operations; ++$index) {
                (new $class)->data();
            }
        };
        $scenarios["render-{$name}"] = static function (int $operations) use ($class): void {
            for ($index = 0; $index < $operations; ++$index) {
                BladeCompiler::renderComponent(new $class);
            }
        };
        $scenarios["cold-data-{$name}"] = static function (int $operations) use ($class): void {
            for ($index = 0; $index < $operations; ++$index) {
                Component::flushCache();
                (new $class)->data();
            }
        };
    }

    MicroBenchmark::run($scenarios);
} finally {
    $app->terminate();
}
