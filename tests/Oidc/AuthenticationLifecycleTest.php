<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Auth\Events\CurrentDeviceLogout;
use Hypervel\Auth\Events\Login;
use Hypervel\Auth\Events\Logout;
use Hypervel\Auth\Events\OtherDeviceLogout;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Cookie\CookieJar;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Listeners\ManageBrowserSessions;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class AuthenticationLifecycleTest extends TestCase
{
    use VerifiesDoubles;

    public function testRecallPreservesContinuityButExplicitLoginRecordsFreshEvidenceAndEndsOldParticipation(): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $user = new User(['id' => 42]);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->allows('user')->returns($user);
        $guard->allows('viaRemember')->returns(true, true, true, false);
        [$listener, $authentication, $browsers, $sessions] = $this->services($guard);
        $listener->handle(new Login('web', $user, true));
        $this->assertNull($browsers->get('web'));
        $original = $browsers->forUser('web', 'users', '42');
        $listener->handle(new Login('web', $user, true));
        $this->assertNull($authentication->authenticationTime('web'));
        $this->assertSame($original, $browsers->get('web'));

        $sessions->expects('endBrowser')->with($original['id'], 'web')->returns(1);
        $listener->handle(new Login('web', new User(['id' => 43]), true));
        $this->assertNull($browsers->get('web'));

        $replacement = $browsers->forUser('web', 'users', '42');
        $sessions->expects('endBrowser')->with($replacement['id'], 'web')->returns(1);
        $listener->handle(new Login('web', $user, false));
        $this->assertSame(Date::now()->unix(), $authentication->authenticationTime('web'));
        $this->assertNull($browsers->get('web'));
    }

    #[TestWith([Logout::class])]
    #[TestWith([CurrentDeviceLogout::class])]
    public function testLogoutWithAnExpiredApplicationSessionStillEndsItsBrowserParticipation(string $eventClass): void
    {
        $guard = Double::for(StatefulGuard::class)->strict();
        [$listener, $authentication, $browsers, $sessions] = $this->services($guard);
        $browser = $browsers->forUser('web', 'users', '42');
        $sessions->expects('endBrowser')->with($browser['id'], 'web')->returns(2);
        $listener->handle(new $eventClass('web', null));
        $listener->handle(new $eventClass('web', null));
        $this->assertNull($browsers->get('web'));
    }

    public function testOtherDeviceLogoutKeepsTheCurrentBrowserAndItsAuthenticationEvidence(): void
    {
        $user = new User(['id' => 42]);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->allows('user')->returns($user);
        [$listener, $authentication, $browsers, $sessions] = $this->services($guard);
        $authentication->recordAuthentication('web', 123);
        $browser = $browsers->forUser('web', 'users', '42');
        $sessions->expects('endOtherBrowsers')->with('users', '42', 'web', $browser['id'])->returns(3);
        $listener->handle(new OtherDeviceLogout('web', $user));
        $this->assertSame($browser, $browsers->get('web'));
        $this->assertSame(123, $authentication->authenticationTime('web'));
    }

    protected function services(StatefulGuard $guard): array
    {
        $auth = Double::for(AuthManager::class)->strict();
        $auth->allows('guard')->with('web')->returns($guard);
        $auth->allows('getUserProviderName')->with('web')->returns('users');
        $authentication = new AuthenticationContext($auth, new Store('oidc', new ArraySessionHandler(120)));
        $sessions = Double::for(ClientSessionRepository::class)->strict();
        $browsers = new BrowserSession(new CookieJar, new Repository(['app' => ['env' => 'testing'], 'session' => ['secure' => null], 'oidc' => ['session_lifetime' => 300]]), $sessions);

        return [new ManageBrowserSessions($auth, $authentication, $browsers, $sessions), $authentication, $browsers, $sessions];
    }
}
