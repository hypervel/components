<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithViews;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\View;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\TestComponent;
use Hypervel\View\Component;

use function sys_get_temp_dir;

class InteractsWithViewsTest extends TestCase
{
    use InteractsWithViews;

    public function testBladeCorrectlyRendersString(): void
    {
        $string = (string) $this->blade('@if(true)test @endif');

        $this->assertSame('test ', $string);
    }

    public function testBladeRemovesItsTemporaryFiles(): void
    {
        // Other parallel workers share the temporary directory, so follow this view's own file.
        $path = null;
        View::composer('*', function (ViewContract $view) use (&$path): void {
            $path = $view->getPath();
            $this->assertFileExists($path);
        });

        $this->blade('test');

        $this->assertStringStartsWith(sys_get_temp_dir() . '/hypervel-blade', $path);
        $this->assertFileDoesNotExist($path);
        $this->assertFileDoesNotExist(Str::beforeLast($path, '.blade.php'));
    }

    public function testComponentCanAccessPublicProperties(): void
    {
        $exampleComponent = new class extends Component {
            public string $foo = 'bar';

            public function speak(): string
            {
                return 'hello';
            }

            public function render(): string
            {
                return 'rendered content';
            }
        };

        $component = $this->component($exampleComponent::class);

        $this->assertSame('bar', $component->foo);
        $this->assertSame('hello', $component->speak());
        $component->assertSee('content');
    }

    public function testComponentMacroable(): void
    {
        TestComponent::macro('foo', fn (): string => 'bar');

        $exampleComponent = new class extends Component {
            public function render(): string
            {
                return 'rendered content';
            }
        };

        $component = $this->component($exampleComponent::class);

        $this->assertSame('bar', $component->foo());
    }

    public function testComponentAcceptsArrayableData(): void
    {
        $exampleComponent = new class extends Component {
            public function __construct(public string $name = '')
            {
            }

            public function render(): Closure
            {
                return static fn (array $data): string => "hello {$data['name']}";
            }
        };

        $component = $this->component($exampleComponent::class, new Collection(['name' => 'Hypervel']));

        $this->assertSame('Hypervel', $component->name);
        $component->assertSee('hello Hypervel');
    }
}
