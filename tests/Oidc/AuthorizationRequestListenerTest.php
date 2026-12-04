<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Http\Request;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\AuthorizationRequestValidator;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\IdTokenValidator;
use Hypervel\Oidc\Listeners\ValidateAuthorizationRequest;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\Bridge\Client as BridgeClient;
use Hypervel\Passport\Bridge\Scope;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Events\AuthorizationRequestValidated;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerSettings;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\Attributes\TestWith;

class AuthorizationRequestListenerTest extends TestCase
{
    use VerifiesDoubles;

    public function testParValidatesIdentityParametersWithoutResolvingBrowserAuthentication(): void
    {
        $event = $this->event(['max_age' => '0', 'login_hint' => 'name@example.com']);
        $event->request->setRouteResolver(fn () => (new Route('POST', 'oauth/par', fn () => null))->name('passport.par'));
        $this->listener(new Client(['id' => 'client']), Double::for(AuthManager::class)->strict(), Double::for(AuthenticationContext::class)->strict())->handle($event);
        $this->assertSame([], $event->prompts);
        $this->assertFalse($event->request->attributes->has('oidc.authorization'));
    }

    #[TestWith([null, [], [], []])]
    #[TestWith([null, ['max_age' => '60'], [], ['login']])]
    #[TestWith([30, ['max_age' => '60'], [], []])]
    #[TestWith([61, ['max_age' => '60'], [], ['login']])]
    #[TestWith([0, ['max_age' => '0'], [], ['login']])]
    #[TestWith([null, [], ['require_auth_time' => true], ['login']])]
    #[TestWith([0, ['claims' => '{"id_token":{"acr":{"essential":true,"value":"urn:example:mfa"}}}'], [], ['login']])]
    #[TestWith([0, ['claims' => '{"id_token":{"sub":{"value":"another-user"}}}'], [], ['select_account']])]
    public function testAuthenticationRequirementsUseRecordedEvidence(?int $age, array $parameters, array $metadata, array $prompts): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $auth = $this->auth(new User(['id' => 42]));
        $context = new AuthenticationContext($auth, new Store('oidc', new ArraySessionHandler(120)));

        if ($age !== null) {
            $context->recordAuthentication('web', Date::now()->unix() - $age);
        }

        $event = $this->event(['login_hint' => 'name@example.com', ...$parameters]);
        $this->listener(new Client(['id' => 'client', ...$metadata]), $auth, $context)->handle($event);
        $this->assertSame($prompts, $event->prompts);
        $this->assertSame('name@example.com', $context->loginHint());
    }

    public function testGuestPreferencesAreAvailableOnTheLoginPageWithoutInventingEvidence(): void
    {
        $auth = $this->auth(null);
        $context = new AuthenticationContext($auth, new Store('oidc', new ArraySessionHandler(120)));
        $event = $this->event(['acr_values' => 'urn:example:mfa', 'login_hint' => 'name@example.com']);
        $this->listener(new Client(['id' => 'client']), $auth, $context)->handle($event);
        $this->assertSame(['urn:example:mfa'], $context->requestedAcrValues());
        $this->assertSame('name@example.com', $context->loginHint());
        $this->assertNull($context->authenticationTime('web'));
    }

    public function testOAuthOnlyRequestsDoNotResolveIdentityServices(): void
    {
        $event = $this->event([]);
        $event->authorizationRequest->setScopes([new Scope('email')]);
        $listener = new ValidateAuthorizationRequest(
            Double::for(AuthorizationRequestValidator::class)->strict(),
            Double::for(ClientRepository::class)->strict(),
            Double::for(ServerFactory::class)->strict(),
            Double::for(AuthManager::class)->strict(),
            new Repository,
            Double::for(AuthenticationContext::class)->strict(),
            Double::for(SubjectGenerator::class)->strict(),
            Double::for(ClaimResolver::class)->strict(),
        );
        $listener->handle($event);
        $this->assertSame([], $event->prompts);
    }

    protected function event(array $parameters): AuthorizationRequestValidated
    {
        $authorization = new AuthorizationRequest;
        $authorization->setClient(new BridgeClient('client'));
        $authorization->setScopes([new Scope('openid')]);

        return new AuthorizationRequestValidated(Request::create('/oauth/authorize'), $parameters + ['redirect_uri' => 'https://app.example/callback'], $authorization);
    }

    protected function auth(?User $user): AuthManager
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('user')->returns($user);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->allows('guard')->with('web')->returns($guard);
        $auth->allows('getUserProviderName')->with('web')->returns('users');

        return $auth;
    }

    protected function listener(Client $client, AuthManager $auth, AuthenticationContext $context): ValidateAuthorizationRequest
    {
        $clients = Double::for(ClientRepository::class)->strict();
        $clients->allows('findActive')->with('client')->returns($client);
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->allows('settings')->returns(new ServerSettings([], issuer: 'https://issuer.example.com'));
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $claims = new ClaimResolver($settings);

        return new ValidateAuthorizationRequest(
            new AuthorizationRequestValidator($claims, Double::for(IdTokenValidator::class)->strict(), Double::for(UrlGenerator::class)->strict(), Double::for(Router::class)->strict()),
            $clients,
            $servers,
            $auth,
            new Repository(['passport' => ['guard' => 'web']]),
            $context,
            new SubjectGenerator($settings),
            $claims,
        );
    }
}
