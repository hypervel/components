<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Config\Repository;
use Hypervel\Context\RequestContext;
use Hypervel\Cookie\CookieJar;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Encryption\Encrypter;
use Hypervel\Http\Request;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Symfony\Component\HttpFoundation\Response;

use function array_replace;
use function hash;
use function json_encode;
use function str_repeat;
use function strlen;

class BrowserSessionTest extends TestCase
{
    use VerifiesDoubles;

    public function testEncryptedContinuitySurvivesNewRequestsWithoutSlidingItsExpiry(): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $jar = new CookieJar;
        $participation = Double::for(ClientSessionRepository::class)->strict();
        $config = new Repository([
            'app' => ['env' => 'production'],
            'oidc' => ['session_lifetime' => 300],
            'session' => [
                'path' => '/',
                'domain' => null,
                'secure' => null,
                'http_only' => true,
                'same_site' => 'lax',
                'partitioned' => false,
            ],
        ]);
        StartSession::configureSessionCookieUsing(static fn (Request $request, array $cookie): array => array_replace($cookie, [
            'path' => '/login',
            'domain' => '.example.com',
            'secure' => false,
            'http_only' => false,
            'same_site' => 'strict',
            'partitioned' => true,
        ]));
        $sessions = new BrowserSession($jar, $config, $participation);
        $middleware = new EncryptCookies(new Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
        RequestContext::set($request = Request::create('https://auth.example.com/login'));
        $session = $sessions->forUser('web', 'users', '42');
        $this->assertSame($session, $sessions->get('web'));
        $this->assertNull($sessions->get('staff'));
        $response = $middleware->handle($request, function () use ($jar): Response {
            $response = new Response;
            $response->headers->setCookie($jar->queued('oidc_session_' . hash('xxh128', 'web')));

            return $response;
        });
        $cookie = $response->headers->getCookies()[0];
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isPartitioned());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/login', $cookie->getPath());
        $this->assertSame('.example.com', $cookie->getDomain());
        $this->assertSame($session['expires_at'], $cookie->getExpiresTime());
        $this->assertNotSame(json_encode($session), $cookie->getValue());

        $jar->flushQueuedCookies();
        Date::setTestNow(Date::now()->addMinute());
        RequestContext::set($request = Request::create('https://auth.example.com/login', cookies: [$cookie->getName() => $cookie->getValue()]));
        $middleware->handle($request, function () use ($sessions, $session): Response {
            $this->assertSame($session, $sessions->get('web'));

            return new Response;
        });
        $this->assertSame([], $jar->getQueuedCookies());
        $sid = $sessions->sessionId($session['id'], 'https://one.example', 'client-a');
        $this->assertNotSame($sid, $sessions->sessionId($session['id'], 'https://two.example', 'client-a'));
        $this->assertNotSame($sid, $sessions->sessionId($session['id'], 'https://one.example', 'client-b'));
        $this->assertSame(43, strlen($sid));

        $participation->expects('endBrowser')->with($session['id'], 'web')->returns(1);
        $sessions->end('web');
        $this->assertNull($sessions->get('web'));
        $expired = $jar->queued($sessions->cookieName('web'));
        $this->assertLessThan(Date::now()->unix(), $expired->getExpiresTime());
        $this->assertSame($cookie->getPath(), $expired->getPath());
        $this->assertSame($cookie->getDomain(), $expired->getDomain());
        $this->assertTrue($expired->isSecure());
        $this->assertTrue($expired->isHttpOnly());
        $this->assertTrue($expired->isPartitioned());
        $this->assertSame('lax', $expired->getSameSite());
    }

    public function testModifiedContinuityCookieCannotSupplyABrowserIdentity(): void
    {
        $jar = new CookieJar;
        $sessions = new BrowserSession($jar, new Repository, Double::for(ClientSessionRepository::class)->strict());
        $middleware = new EncryptCookies(new Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
        RequestContext::set($request = Request::create('https://auth.example.com/login', cookies: [
            $sessions->cookieName('web') => '{"id":"forged","provider":"users","user_id":"42","expires_at":9999999999}',
        ]));
        $this->assertNull($sessions->get('web'));
        $middleware->handle($request, function () use ($sessions): Response {
            $this->assertNull($sessions->get('web'));

            return new Response;
        });
    }

    public function testPrincipalChangesAndExpiryEndOldParticipationBeforeCreatingContinuity(): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $participation = Double::for(ClientSessionRepository::class)->strict();
        $sessions = new BrowserSession(new CookieJar, new Repository(['app' => ['env' => 'testing'], 'session' => ['secure' => null], 'oidc' => ['session_lifetime' => 300]]), $participation);
        $first = $sessions->forUser('web', 'users', '42');
        $this->assertSame($first, $sessions->forUser('web', 'users', '42'));
        $participation->expects('endBrowser')->with($first['id'], 'web')->returns(1);
        $second = $sessions->forUser('web', 'staff', '42');
        $this->assertNotSame($first['id'], $second['id']);

        $participation->expects('endBrowser')->with($second['id'], 'web')->returns(1);
        Date::setTestNow(Date::now()->addMinutes(5));
        $third = $sessions->forUser('web', 'staff', '42');
        $this->assertNotSame($second['id'], $third['id']);
        $this->assertSame($second['expires_at'] + 300, $third['expires_at']);

        $participation->expects('endBrowser')->with($third['id'], 'web')->returns(1);
        $sessions->end('web');
        $sessions->end('web');
        $this->assertNull($sessions->get('web'));
    }
}
