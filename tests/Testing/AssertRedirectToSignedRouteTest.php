<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;

class AssertRedirectToSignedRouteTest extends TestCase
{
    private Registrar $router;

    private UrlGenerator $urlGenerator;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->router = $this->app->make(Registrar::class);

        $this->router->get('/')->name('home');

        $this->router
            ->get('signed-route')
            ->name('signed-route');

        $this->router
            ->get('signed-route-with-param/{param}')
            ->name('signed-route-with-param');

        $this->urlGenerator = $this->app->make(UrlGenerator::class);
    }

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set(['app.key' => 'AckfSECXIvnK5r28GVIWUAxmbBSjTsmF']);
    }

    public function testRedirectTargetCanBeCheckedForAValidSignature(): void
    {
        $this->router->get('test-route', function (): RedirectResponse {
            return new RedirectResponse($this->urlGenerator->signedRoute('signed-route'));
        });

        $target = $this->get('test-route')->redirectTarget();
        $this->assertTrue($this->urlGenerator->hasValidSignature(Request::create($target)));
    }

    public function testAssertRedirectToSignedRouteWithRouteName(): void
    {
        $this->router->get('test-route', function (): RedirectResponse {
            return new RedirectResponse($this->urlGenerator->signedRoute('signed-route'));
        });

        $this->get('test-route')
            ->assertRedirectToSignedRoute('signed-route');
    }

    public function testAssertRedirectToSignedRouteWithRouteNameAndParams(): void
    {
        $this->router->get('test-route', function (): RedirectResponse {
            return new RedirectResponse($this->urlGenerator->signedRoute('signed-route-with-param', 'hello'));
        });

        $this->router->get('test-route-with-extra-param', function (): RedirectResponse {
            return new RedirectResponse($this->urlGenerator->signedRoute('signed-route-with-param', [
                'param' => 'foo',
                'extra' => 'another',
            ]));
        });

        $this->get('test-route')
            ->assertRedirectToSignedRoute('signed-route-with-param', 'hello');

        $this->get('test-route-with-extra-param')
            ->assertRedirectToSignedRoute('signed-route-with-param', [
                'param' => 'foo',
                'extra' => 'another',
            ]);
    }

    #[TestWith(['home', [], true])]
    #[TestWith(['home', ['page' => 2], true])]
    #[TestWith(['signed-route', [], false])]
    #[TestWith(['signed-route', ['sort' => 'title', 'filter.name' => 'a b'], true])]
    public function testSignedRedirectMatchesTheGeneratedRoute(string $name, array $parameters, bool $absolute): void
    {
        $this->urlGenerator->useOrigin('http://example.test');
        $target = $this->urlGenerator->signedRoute($name, $parameters, absolute: $absolute);

        TestResponse::fromBaseResponse(new RedirectResponse($target))
            ->assertRedirectToSignedRoute($name, $parameters, $absolute);
    }

    public function testSignedRedirectWithFragmentStillMatchesAfterKeyRotation(): void
    {
        $target = $this->urlGenerator->temporarySignedRoute('signed-route', 60);
        config(['app.previous_keys' => [config()->string('app.key')], 'app.key' => 'new-test-key']);

        TestResponse::fromBaseResponse((new RedirectResponse($target))->withFragment('details'))
            ->assertRedirectToSignedRoute('signed-route');
    }

    public function testSignedRedirectMustMatchTheLiteralQueryKeys(): void
    {
        $target = $this->urlGenerator->signedRoute('signed-route', ['filter.name' => 'title']);
        $response = TestResponse::fromBaseResponse(new RedirectResponse($target));

        $this->expectException(ExpectationFailedException::class);
        $response->assertRedirectToSignedRoute('signed-route', ['filter_name' => 'title']);
    }

    public function testAssertRedirectToSignedRouteWithRouteNameToTemporarySignedRoute(): void
    {
        $this->router->get('test-route', function (): RedirectResponse {
            return new RedirectResponse($this->urlGenerator->temporarySignedRoute('signed-route', 60));
        });

        $this->get('test-route')
            ->assertRedirectToSignedRoute('signed-route');
    }
}
