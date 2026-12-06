<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Auth\Events\PasswordConfirmed;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\Listeners\RecordPasswordConfirmation;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class AuthenticationContextTest extends TestCase
{
    use VerifiesDoubles;

    public function testConfirmationReplacesAssuranceEvenWithinTheSameSecond(): void
    {
        $container = Container::setInstance(new Container);

        Date::setTestNow('2026-01-01 12:00:00');
        $session = new Store('oidc-test', new ArraySessionHandler(120));
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('user')->returns(new User(['id' => 42]));
        $auth = Double::for(AuthManager::class)->strict();
        $auth->allows('guard')->with('web')->returns($guard);
        $auth->allows('getUserProviderName')->with('web')->returns('users');
        $context = new AuthenticationContext($auth, $session);
        $events = new Dispatcher($container);
        $container->instance('events', $events);
        $listener = new RecordPasswordConfirmation($context);
        $events->listen(PasswordConfirmed::class, $listener->handle(...));

        $this->assertNull($context->authenticationTime('web'));
        $context->recordAuthentication('web', acr: 'urn:example:mfa', amr: ['pwd', 'otp']);
        $session->passwordConfirmed('web');
        $this->assertSame(['auth_time' => Date::now()->unix(), 'acr' => null, 'amr' => []], $context->evidence('web'));

        $context->recordAuthentication('web', acr: 'urn:example:passkey', amr: ['hwk']);
        $this->assertSame(['hwk'], $context->evidence('web')['amr']);
        $session->passwordConfirmed('web');
        $this->assertSame([], $context->evidence('web')['amr']);
    }

    public function testEvidenceCannotFollowAChangedPrincipalOrProvider(): void
    {
        $session = new Store('oidc-test', new ArraySessionHandler(120));
        $user = new User(['id' => 42]);
        $provider = 'users';
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('user')->resolves(fn () => $user);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->allows('guard')->with('web')->returns($guard);
        $auth->allows('getUserProviderName')->with('web')->resolves(function () use (&$provider): string {
            return $provider;
        });
        $context = new AuthenticationContext($auth, $session);
        $context->recordAuthentication('web', 123);
        $this->assertSame(123, $context->authenticationTime('web'));
        $user->id = 43;
        $this->assertNull($context->authenticationTime('web'));
        $user->id = 42;
        $provider = 'staff';
        $this->assertNull($context->authenticationTime('web'));
        $context->recordAuthentication('web', 456);
        $this->assertSame(456, $context->authenticationTime('web'));
        $context->forgetAuthentication('web');
        $this->assertNull($context->authenticationTime('web'));
    }

    public function testRequestedAuthenticationSurvivesLoginRedirectsUntilReplacedOrCleared(): void
    {
        $context = new AuthenticationContext(Double::for(AuthManager::class)->strict(), new Store('oidc-test', new ArraySessionHandler(120)));
        RequestContext::set(Request::create('/authorize'));
        $context->setRequestedAuthentication(['urn:example:mfa'], 'taylor@example.com');
        $this->assertSame(['urn:example:mfa'], $context->requestedAcrValues());
        $this->assertSame('taylor@example.com', $context->loginHint());
        RequestContext::set(Request::create('/login'));
        $this->assertSame(['urn:example:mfa'], $context->requestedAcrValues());
        $this->assertSame('taylor@example.com', $context->loginHint());
        $context->setRequestedAuthentication(['urn:example:password'], 'other@example.com');
        $this->assertSame(['urn:example:password'], $context->requestedAcrValues());
        $this->assertSame('other@example.com', $context->loginHint());
        $context->forgetRequestedAuthentication();
        $this->assertSame([], $context->requestedAcrValues());
        $this->assertNull($context->loginHint());
    }
}
