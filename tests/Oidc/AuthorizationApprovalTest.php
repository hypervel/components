<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Http\Request;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\AuthorizationIdentity;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Listeners\ApproveAuthorizationIdentity;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\Enums\AuthorizationApproval;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerSettings;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

class AuthorizationApprovalTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([AuthorizationApproval::Prompt, true])]
    #[TestWith([AuthorizationApproval::Policy, true])]
    #[TestWith([AuthorizationApproval::Remembered, false])]
    public function testFinalClaimPermissionsAndOfflineApprovalGovernTheSavedIdentity(AuthorizationApproval $approval, bool $offline): void
    {
        $event = $this->event($approval);
        [$listener, $browsers, $sessions] = $this->listener();
        $browser = ['id' => 'browser', 'provider' => 'users', 'user_id' => '42', 'expires_at' => 9999999999];
        $browsers->expects('forUser')->with('web', 'users', '42')->returns($browser);
        $browsers->expects('sessionId')->with('browser', 'https://issuer.example', 'client')->returns('session');
        $sessions->expects('record')->with($browser, 'web', Argument::same($event->client), Argument::satisfies(fn (array $identity): bool => $identity['sid'] === 'session' && $identity['offline_access'] === $offline))
            ->returns(new ClientSession(['id' => 'participation']));
        $listener->handle($event);
        $this->assertSame(['name'], $event->attributes['oidc']['approved_claims']);
        $this->assertSame($offline, $event->attributes['oidc']['offline_access']);
        $this->assertSame('session', $event->attributes['oidc']['sid']);
        $this->assertSame('participation', $event->attributes['oidc']['client_session_id']);
        $this->assertSame($browser['expires_at'], $event->attributes['oidc']['sid_expires_at']);
        $this->assertSame('nonce', $event->attributes['oidc']['nonce']);
        $this->assertSame('organization', $event->attributes['organization_id']);
    }

    public function testDeviceApprovalDoesNotCreateBrowserParticipation(): void
    {
        $event = $this->event(AuthorizationApproval::Prompt, 'urn:ietf:params:oauth:grant-type:device_code');
        [$listener] = $this->listener();
        $listener->handle($event);
        $this->assertArrayNotHasKey('sid', $event->attributes['oidc']);
        $this->assertArrayNotHasKey('sid_expires_at', $event->attributes['oidc']);
        $this->assertTrue($event->attributes['oidc']['offline_access']);
    }

    public function testDecliningOpenidLeavesOrdinaryOAuthApprovalWithoutIdentityAttributes(): void
    {
        $event = $this->event(AuthorizationApproval::Prompt, scopes: ['email']);
        $authentication = Double::for(AuthenticationContext::class)->strict();
        $authentication->expects('forgetRequestedAuthentication');
        $listener = new ApproveAuthorizationIdentity(
            Double::for(AuthorizationIdentity::class)->strict(),
            Double::for(ClaimResolver::class)->strict(),
            $authentication,
            Double::for(BrowserSession::class)->strict(),
            Double::for(ClientSessionRepository::class)->strict(),
        );
        $listener->handle($event);
        $this->assertSame(['organization_id' => 'organization', 'oidc' => null], $event->attributes);
    }

    public function testChangedIdentityCannotApproveTheOldPresentation(): void
    {
        $event = $this->event(AuthorizationApproval::Prompt);
        $event->user->id = 99;
        [$listener] = $this->listener(clearPreferences: false);
        $this->expectException(OAuthServerException::class);
        $listener->handle($event);
    }

    protected function event(AuthorizationApproval $approval, string $grantType = 'authorization_code', array $scopes = ['openid', 'profile', 'email', 'offline_access']): AuthorizationApproved
    {
        $user = new User(['id' => 42]);

        return new AuthorizationApproved(
            Request::create('/oauth/authorize/consent', 'POST'),
            [],
            $user,
            'users',
            'web',
            new Client(['id' => 'client', 'grant_types' => ['authorization_code', 'refresh_token']]),
            $grantType,
            $approval,
            $scopes,
            ['oidc.claims' => ['name', 'removed_claim']],
            ['organization_id' => 'organization', 'oidc' => [
                'iss' => 'https://issuer.example', 'aud' => 'client', 'sub' => $user->getOidcSubject('users'),
                'nonce' => $grantType === 'authorization_code' ? 'nonce' : null,
                'claims' => ['id_token' => ['name' => [], 'removed_claim' => []]],
            ]],
        );
    }

    protected function listener(bool $clearPreferences = true): array
    {
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, ['openid' => [], 'profile' => ['name'], 'email' => ['email']], null));
        $claims = new ClaimResolver($settings);
        $authentication = Double::for(AuthenticationContext::class)->strict();
        $authentication->allows('evidence')->with('web')->returns(null);

        if ($clearPreferences) {
            $authentication->expects('forgetRequestedAuthentication');
        }

        $servers = Double::for(ServerFactory::class)->strict();
        $servers->allows('settings')->returns(new ServerSettings([], issuer: 'https://issuer.example'));
        $browsers = Double::for(BrowserSession::class)->strict();
        $sessions = Double::for(ClientSessionRepository::class)->strict();

        return [new ApproveAuthorizationIdentity(
            new AuthorizationIdentity($servers, new SubjectGenerator($settings), $authentication, $claims),
            $claims,
            $authentication,
            $browsers,
            $sessions,
        ), $browsers, $sessions];
    }
}
