<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithViews;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\View;
use Hypervel\Support\HtmlString;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\TestComponent;
use Hypervel\View\Component;
use Hypervel\View\RawTemplate;

use function hash;

class InteractsWithViewsTest extends TestCase
{
    use InteractsWithViews;

    public function testBladeCorrectlyRendersString(): void
    {
        $string = (string) $this->blade('@if(true)test @endif');

        $this->assertSame('test ', $string);
    }

    public function testBladeComposesWithoutTemporaryFiles(): void
    {
        $finder = View::getFinder();
        $paths = $finder->getPaths();
        $compiler = $this->app->make('blade.compiler');
        $path = $compiled = null;
        View::composer('*', function (ViewContract $view) use ($compiler, &$path, &$compiled): void {
            $path = $view->getPath();
            $compiled = $compiler->getCompiledPath($path);
            $this->assertFileDoesNotExist($path);
            $this->assertFileDoesNotExist($compiled);
            $this->assertSame('__components::' . hash('xxh128', '{{ $title }}'), $view->name());
            $view->with('title', 'Welcome');
        });

        $this->assertSame('Welcome', (string) $this->blade('{{ $title }}'));

        $this->assertFileDoesNotExist($path);
        $this->assertFileDoesNotExist($compiled);
        $this->assertSame($paths, $finder->getPaths());
    }

    public function testComponentCanAccessPublicProperties(): void
    {
        $exampleComponent = new class extends Component {
            public string $foo = 'bar';

            public function speak(): string
            {
                return 'hello';
            }

            public function render(): RawTemplate
            {
                return new RawTemplate('rendered content');
            }
        };

        $previous = Container::getInstance();
        Container::setInstance(new Container);
        try {
            $component = $this->component($exampleComponent::class);
        } finally {
            Container::setInstance($previous);
        }

        $this->assertSame('bar', $component->foo);
        $this->assertSame('hello', $component->speak());
        $component->assertSee('rendered content');
    }

    public function testHiddenComponentIsNotRenderedOrReused(): void
    {
        $example = new class extends Component {
            public function shouldRender(): bool
            {
                return false;
            }

            public function render(): string
            {
                return 'missing';
            }
        };

        $first = $this->component($example::class);
        $this->assertSame('', (string) $first);
        $this->assertNotSame($first->component, $this->component($example::class)->component);
    }

    public function testComponentMacroable(): void
    {
        TestComponent::macro('foo', fn (): string => 'bar');

        $exampleComponent = new class extends Component {
            public function render(): RawTemplate
            {
                return new RawTemplate('rendered content');
            }
        };

        $component = $this->component($exampleComponent::class);

        $this->assertSame('bar', $component->foo());
    }

    public function testComponentRendersHtmlWithoutTreatingItAsAViewName(): void
    {
        $exampleComponent = new class extends Component {
            public function render(): HtmlString
            {
                return new HtmlString('<b>Ready</b>');
            }
        };

        $this->component($exampleComponent::class)->assertSeeHtml('<b>Ready</b>');
    }

    public function testComponentAcceptsArrayableData(): void
    {
        $exampleComponent = new class extends Component {
            public string $name;

            public function __construct(string $name = '')
            {
                $this->name = "Team {$name}";
            }

            public function render(): Closure
            {
                $this->name .= '!';
                return static fn (array $data): HtmlString => new HtmlString("hello {$data['name']}");
            }
        };

        $component = $this->component($exampleComponent::class, new Collection(['name' => 'Hypervel']));

        $this->assertSame('Team Hypervel!', $component->name);
        $component->assertSee('hello Team Hypervel!');
    }
}
