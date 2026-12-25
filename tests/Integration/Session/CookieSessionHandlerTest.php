<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Session;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Http\Request;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use LogicException;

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

    public function testSessionRotationScopesBothPayloadCookiesToTheCurrentRequest(): void
    {
        config(['session.domain' => '.example.test']);
        StartSession::configureSessionCookieUsing(static function (Request $request, array $cookie): array {
            $cookie['domain'] = $request->getHost() === 'private.example.test' ? '' : '.example.test';
            $cookie['path'] = '/app';

            return $cookie;
        });

        Route::get('/app', function (Request $request): string {
            $old = $request->session()->getId();
            $request->session()->regenerate(true);

            return $old;
        })->middleware('web');

        foreach (['private.example.test' => '', 'shared.example.test' => '.example.test'] as $host => $domain) {
            $response = $this->get("https://{$host}/app")->assertOk();
            $old = $response->getContent();
            $current = $response->getCookie('hypervel_session')->getValue();
            $response->assertCookieExpired($old)->assertCookieNotExpired($current);

            foreach ([$old, $current, 'XSRF-TOKEN'] as $name) {
                $cookie = $response->getCookie($name, false);
                $this->assertSame($domain, $cookie->getDomain());
                $this->assertSame('/app', $cookie->getPath());
            }
        }
    }

    public function testPartitionedSessionIncludesItsPayloadCookie(): void
    {
        config(['session.partitioned' => true, 'session.secure' => true, 'session.same_site' => 'none']);
        Route::get('/', fn () => '')->middleware('web');

        $response = $this->get('https://localhost/');
        $id = $response->getCookie('hypervel_session')->getValue();

        $this->assertTrue($response->getCookie($id, false)->isPartitioned());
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

    public function testCookieSessionDriverFailsBeforeTheRouteWhenOnlyListedCookiesAreEncrypted(): void
    {
        EncryptCookies::only(['hypervel_session']);

        $ran = false;
        Route::get('/', function () use (&$ran): string {
            $ran = true;

            return '';
        })->middleware('web');

        try {
            $this->withoutExceptionHandling()->get('/');
            $this->fail('Expected the cookie session driver to reject the encryption list.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'The cookie session driver cannot be used when only listed cookies are encrypted. '
                . 'Encrypt every cookie or use another session driver.',
                $exception->getMessage(),
            );
        }

        $this->assertFalse($ran);
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $config->set('app.key', Str::random(32));
        $config->set('session.driver', 'cookie');
        $config->set('session.expire_on_close', true);
    }
}
