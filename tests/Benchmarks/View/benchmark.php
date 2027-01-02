#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\View;

use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Mail\Mailable;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\View\Fixtures\Badge;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Component;
use Hypervel\View\RawTemplate;
use ReflectionMethod;
use RuntimeException;

use function array_map;
use function count;
use function dirname;
use function file_put_contents;
use function function_exists;
use function implode;
use function opcache_get_status;
use function opcache_is_script_cached;
use function range;
use function str_repeat;
use function time;
use function touch;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class Receipt extends Mailable
{
    public string $customer = 'Dana';

    public int $amount = 42;

    public string $note;
}

class PlainBadge extends Component
{
    /**
     * Render a badge without method variables.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('<span>Inbox (3)</span>');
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

        [, $source] = $compiler->inlineViewSource($component->render()->template);
        $path = $compiler->getCompiledPath($source);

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
                Component::flushState();
                (new $class)->data();
            }
        };
    }

    $compiler->component('benchmark-badge', Badge::class);
    $directory = BASE_PATH . '/resources/views';
    $app->make('files')->ensureDirectoryExists($directory);
    $factory->prependLocation($directory);
    $rows = range(1, 500);
    $templates = [
        'receipt' => '<p>{{ $customer }} paid {{ $amount }}</p>',
        'single' => '<p>Row</p>',
        'loop-500' => '@foreach ($rows as $row){{ $loop->iteration }}:{{ $row }};@endforeach',
        'includes-50' => '@for ($i = 0; $i < 50; ++$i)@include("single")@endfor',
        'components-50' => '@for ($i = 0; $i < 50; ++$i)<x-benchmark-badge label="Inbox" />@endfor',
        'once-500' => '@foreach ($rows as $row)@include("item")@endforeach',
        'item' => '@once($row){{ $row }};@endonce',
    ];

    foreach ($templates as $name => $template) {
        $path = "{$directory}/{$name}.blade.php";
        file_put_contents($path, $template);
        // Keep the source older than the compiled file even on a one-second timestamp clock.
        touch($path, time() - 1);
    }

    foreach ([
        'single' => '<p>Row</p>',
        'loop-500' => implode('', array_map(static fn (int $row) => "{$row}:{$row};", $rows)),
        'includes-50' => str_repeat('<p>Row</p>', 50),
        'components-50' => str_repeat('<span>Inbox (3)</span>', 50),
        'once-500' => implode(';', $rows) . ';',
    ] as $name => $expected) {
        $data = ['rows' => $rows];
        for ($index = 0; $index < 3; ++$index) {
            if ($factory->make($name, $data)->render() !== $expected) {
                throw new RuntimeException("Unexpected output from {$name}.");
            }
        }

        $scenarios[$name] = static function (int $operations) use ($factory, $name, $data): void {
            for ($index = 0; $index < $operations; ++$index) {
                $factory->make($name, $data)->render();
            }
        };
    }

    if ((new Receipt)->view('receipt')->render() !== '<p>Dana paid 42</p>') {
        throw new RuntimeException('Unexpected mailable output.');
    }

    $scenarios['mail-data'] = static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new Receipt)->buildViewData();
        }
    };
    $scenarios['cold-mail-data'] = static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            Mailable::flushState();
            (new Receipt)->buildViewData();
        }
    };
    $scenarios['mail-render'] = static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new Receipt)->view('receipt')->render();
        }
    };

    if (function_exists('opcache_is_script_cached') && opcache_get_status(false)) {
        foreach ($templates as $name => $template) {
            if (! opcache_is_script_cached($compiler->getCompiledPath($factory->make($name)->getPath()))) {
                throw new RuntimeException("The compiled view {$name} is not cached. Set opcache.file_update_protection=0.");
            }
        }
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
