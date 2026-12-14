<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Session;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;

class CookieSessionHandlerTest extends TestCase
{
    public function testCookieSessionDriverCookiesCanExpireOnClose(): void
    {
        Route::get('/', fn () => '')->middleware('web');

        $response = $this->get('/');
        $sessionIdCookie = $response->getCookie('hypervel_session');
        $sessionValueCookie = $response->getCookie($sessionIdCookie->getValue());

        $this->assertEquals(0, $sessionIdCookie->getExpiresTime());
        $this->assertEquals(0, $sessionValueCookie->getExpiresTime());
    }

    public function testCookieSessionInheritsRequestSecureState(): void
    {
        Route::get('/', fn () => '')->middleware('web');

        $unsecureResponse = $this->get('/');
        $unsecureSessionIdCookie = $unsecureResponse->getCookie('hypervel_session');
        $unsecureSessionValueCookie = $unsecureResponse->getCookie($unsecureSessionIdCookie->getValue());

        $this->assertFalse($unsecureSessionIdCookie->isSecure());
        $this->assertFalse($unsecureSessionValueCookie->isSecure());

        $secureResponse = $this->get('https://localhost/');
        $secureSessionIdCookie = $secureResponse->getCookie('hypervel_session');
        $secureSessionValueCookie = $secureResponse->getCookie($secureSessionIdCookie->getValue());

        $this->assertTrue($secureSessionIdCookie->isSecure());
        $this->assertTrue($secureSessionValueCookie->isSecure());
    }

    #[WithConfig('session.secure', true)]
    public function testCookieSessionRespectsExplicitSecureOverrideOverHttp(): void
    {
        Route::get('/', fn (): string => '')->middleware('web');

        $response = $this->get('/');
        $sessionIdCookie = $response->getCookie('hypervel_session');
        $sessionValueCookie = $response->getCookie($sessionIdCookie->getValue());

        $this->assertTrue($sessionIdCookie->isSecure());
        $this->assertTrue($sessionValueCookie->isSecure());
    }

    #[WithConfig('session.secure', false)]
    public function testCookieSessionRespectsExplicitInsecureOverrideOverHttps(): void
    {
        Route::get('/', fn (): string => '')->middleware('web');

        $response = $this->get('https://localhost/');
        $sessionIdCookie = $response->getCookie('hypervel_session');
        $sessionValueCookie = $response->getCookie($sessionIdCookie->getValue());

        $this->assertFalse($sessionIdCookie->isSecure());
        $this->assertFalse($sessionValueCookie->isSecure());
    }

    public function testReadOnlySessionRouteSendsNoSessionCookies(): void
    {
        Route::get('/', function (Request $request): string {
            $request->session()->regenerate(true);

            return '';
        })->middleware('web')->readOnlySession();

        $this->assertSame([], $this->get('/')->headers->getCookies());
    }

    public function testSessionMarkedReadOnlyDuringTheRequestSendsNoSessionCookies(): void
    {
        Route::get('/', function (Request $request): string {
            $request->session()->markAsReadOnly();
            $request->session()->regenerate(true);

            return '';
        })->middleware('web');

        $this->assertSame([], $this->get('/')->headers->getCookies());
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $config->set('app.key', Str::random(32));
        $config->set('session.driver', 'cookie');
        $config->set('session.expire_on_close', true);
    }
}
