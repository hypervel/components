<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing;

use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Tests\TestCase;

use function Hypervel\Coroutine\parallel;
use function Hypervel\Coroutine\run;

/**
 * URL defaults are worker-wide only when set outside a coroutine, as a service
 * provider does while booting, so these tests start outside one.
 */
class UrlGeneratorWorkerDefaultsTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testDefaultsSetOutsideACoroutineApplyToEveryCoroutine(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $urls = [];

        run(function () use ($url, &$urls): void {
            $urls = parallel([
                function () use ($url) {
                    RequestContext::set(Request::create('https://first.example.com/'));

                    return $url->route('dashboard');
                },
                fn () => $url->route('dashboard'),
            ]);
        });

        $this->assertSame('https://first.example.com/en/dashboard', $urls[0]);
        $this->assertSame('https://www.foo.com/en/dashboard', $urls[1]);
    }

    public function testCoroutineDefaultsOverrideWorkerDefaults(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en', 'tenant' => 'global']);
        $routes->add(new Route(['GET'], '{locale}/{tenant}/dashboard', ['as' => 'dashboard', fn () => '']));

        $generated = null;

        run(function () use ($url, &$generated): void {
            $url->defaults(['locale' => 'fr']);

            $generated = $url->route('dashboard');
        });

        $this->assertSame('https://www.foo.com/fr/global/dashboard', $generated);
        $this->assertSame(['locale' => 'en', 'tenant' => 'global'], $url->getDefaultParameters());
    }

    public function testCoroutineDefaultsCanMaskWorkerDefaultsWithNull(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $exception = null;

        run(function () use ($url, &$exception): void {
            $url->defaults(['locale' => null]);

            try {
                $url->route('dashboard');
            } catch (UrlGenerationException $caught) {
                $exception = $caught;
            }
        });

        $this->assertInstanceOf(UrlGenerationException::class, $exception);
    }

    public function testDefaultResolverPrecedence(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'worker' => 'worker',
            'shared' => 'worker',
        ]);
        $url->resolveDefaultsUsing(fn () => [
            'resolved' => 'resolved',
            'shared' => 'resolved',
        ]);
        $url->useDefaults([
            'local' => 'local',
            'shared' => 'local',
        ]);

        $routes->add(new Route(
            ['GET'],
            '{worker}/{resolved}/{local}/{shared}',
            ['as' => 'defaults', fn () => '']
        ));

        $this->assertSame(
            'https://www.foo.com/worker/resolved/local/explicit',
            $url->route('defaults', ['shared' => 'explicit'])
        );
    }

    public function testDefaultResolverCanBeCleared(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $url->resolveDefaultsUsing(fn () => ['locale' => 'fr']);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://www.foo.com/fr/dashboard', $url->route('dashboard'));

        $url->resolveDefaultsUsing(null);

        $this->assertSame('https://www.foo.com/en/dashboard', $url->route('dashboard'));
    }

    public function testDefaultParameterOverridesCanBeRestored(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->defaults(['locale' => 'en', 'worker' => 'worker']);
        $locale = 'fr';
        $url->resolveDefaultsUsing(function () use (&$locale): array {
            return ['locale' => $locale];
        });

        $observed = [];

        run(function () use ($url, &$locale, &$observed): void {
            $previous = $url->getDefaultParameterOverrides();
            $observed['before'] = $previous;

            $url->useDefaults(['locale' => 'it']);
            $observed['replaced'] = $url->getDefaultParameterOverrides();

            $url->useDefaults($previous);
            $locale = 'de';

            $observed['restored'] = $url->getDefaultParameterOverrides();
            $observed['restored_effective'] = $url->getDefaultParameters();

            $url->defaults(['locale' => 'nl']);
            $previous = $url->getDefaultParameterOverrides();
            $observed['merged'] = $previous;

            $url->useDefaults(['locale' => 'it']);
            $url->useDefaults($previous);

            $observed['merged_effective'] = $url->getDefaultParameters();

            $url->useDefaults(null);

            $observed['cleared'] = $url->getDefaultParameterOverrides();
            $observed['cleared_effective'] = $url->getDefaultParameters();
        });

        $this->assertSame([
            'before' => [],
            'replaced' => ['locale' => 'it'],
            'restored' => [],
            'restored_effective' => ['locale' => 'de', 'worker' => 'worker'],
            'merged' => ['locale' => 'nl'],
            'merged_effective' => ['locale' => 'nl', 'worker' => 'worker'],
            'cleared' => [],
            'cleared_effective' => ['locale' => 'de', 'worker' => 'worker'],
        ], $observed);
    }
}
