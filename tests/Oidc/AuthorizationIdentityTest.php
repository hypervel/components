<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Http\Request;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\AuthorizationIdentity;
use Hypervel\Oidc\AuthorizationRequestValidator;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\IdTokenValidator;
use Hypervel\Oidc\Listeners\CaptureAuthorizationIdentity;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\Bridge\DeviceCode;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Scope;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerSettings;
use Hypervel\Routing\Router;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\Attributes\TestWith;

class AuthorizationIdentityTest extends TestCase
{
    use VerifiesDoubles;

    public function testCapturesIdentityAndClaimPermissionsWithoutLoadingTheProfile(): void
    {
        $event = $this->event([
            'nonce' => 'exact nonce ',
            'max_age' => '0',
            'claims' => '{"id_token":{"name":null,"acr":{"essential":true,"value":"urn:example:mfa"}}}',
        ]);
        $event->attributes = ['organization_id' => 123];
        $event->permissions = ['example' => ['read']];
        $this->listener(['auth_time' => 100, 'acr' => 'urn:example:mfa', 'amr' => ['pwd', 'otp']])->handle($event);

        // Freshness was satisfied by Passport's interaction; consent may finish much later.
        $this->assertSame(100, $event->attributes['oidc']['auth_time']);
        $this->assertSame('exact nonce ', $event->attributes['oidc']['nonce']);
        $this->assertSame('urn:example:mfa', $event->attributes['oidc']['acr']);
        $this->assertSame($event->user->getOidcSubject('users'), $event->attributes['oidc']['sub']);
        $this->assertSame(123, $event->attributes['organization_id']);
        $this->assertSame(['name', 'email'], $event->permissions['oidc.claims']);
        $this->assertSame(['read'], $event->permissions['example']);
    }

    public function testDeviceApprovalIgnoresBrowserIdentityParametersAndClientFreshnessDefaults(): void
    {
        $event = $this->event([
            'nonce' => ['malformed'], 'max_age' => '0', 'id_token_hint' => 'forged',
            'claims' => '{"id_token":{"name":null}}',
        ], device: true);
        $event->client->default_max_age = 0;
        $event->client->default_acr_values = ['urn:example:mfa'];
        $this->listener(null)->handle($event);
        $this->assertNull($event->attributes['oidc']['nonce']);
        $this->assertNull($event->attributes['oidc']['auth_time']);
        $this->assertSame([], $event->attributes['oidc']['claims']);
        $this->assertSame(['email'], $event->permissions['oidc.claims']);
        $this->assertArrayNotHasKey('sid', $event->attributes['oidc']);
    }

    #[TestWith(['{"id_token":{"sub":{"value":"someone-else"}}}', ['auth_time' => 100, 'acr' => null, 'amr' => []]])]
    #[TestWith(['{"id_token":{"acr":{"essential":true,"value":"urn:example:mfa"}}}', ['auth_time' => 100, 'acr' => 'urn:example:password', 'amr' => ['pwd']]])]
    #[TestWith(['{"id_token":{"auth_time":{"essential":true}}}', null])]
    public function testUnmetIdentityRequirementsRejectApproval(string $claims, ?array $evidence): void
    {
        $event = $this->event(['claims' => $claims]);
        $this->expectException(OAuthServerException::class);
        $this->listener($evidence)->handle($event);
    }

    #[TestWith(['auth_time', '{"value":101}', null, false, null])]
    #[TestWith(['auth_time', '{"value":100}', null, false, 100])]
    #[TestWith(['auth_time', '{"values":[99,100]}', null, false, 100])]
    #[TestWith(['auth_time', '{"essential":true,"value":101}', null, false, 100])]
    #[TestWith(['auth_time', '{"value":101}', '0', false, 100])]
    #[TestWith(['auth_time', '{"value":101}', null, true, 100])]
    #[TestWith(['amr', '{"value":["otp"]}', null, false, []])]
    #[TestWith(['amr', '{"essential":true,"value":["otp"]}', null, false, []])]
    #[TestWith(['amr', '{"values":[["otp"],["pwd"]]}', null, false, ['pwd']])]
    public function testAuthenticationClaimConstraintsPreserveRequiredTime(string $claim, string $options, ?string $maxAge, bool $requiresTime, mixed $expected): void
    {
        $parameters = ['claims' => '{"id_token":{"' . $claim . '":' . $options . '}}'];

        if ($maxAge !== null) {
            $parameters['max_age'] = $maxAge;
        }

        $event = $this->event($parameters);
        $event->client->require_auth_time = $requiresTime;
        $this->listener(['auth_time' => 100, 'acr' => null, 'amr' => ['pwd']])->handle($event);

        $this->assertSame($expected, $event->attributes['oidc'][$claim]);
    }

    protected function event(array $parameters, bool $device = false): AuthorizationUserResolved
    {
        $user = Double::for(User::class)->passthru();
        $user->id = 42;
        $user->expects('getOidcClaims')->never();
        $client = new Client(['id' => 'client']);
        $request = Request::create('/oauth/authorize');

        if (! $device) {
            $validator = new AuthorizationRequestValidator(
                new ClaimResolver(Double::for(OidcSettingsResolver::class)->strict()),
                Double::for(IdTokenValidator::class)->strict(),
                Double::for(UrlGenerator::class)->strict(),
                Double::for(Router::class)->strict(),
            );
            $request->attributes->set('oidc.authorization', $validator->validate($parameters + ['redirect_uri' => 'https://app.example/callback'], $client));
        }

        return new AuthorizationUserResolved(
            $request,
            $parameters,
            $user,
            'users',
            'web',
            $client,
            [new Scope('openid', 'Identity'), new Scope('email', 'Email')],
            $device ? new DeviceCode : new AuthorizationRequest,
        );
    }

    protected function listener(?array $evidence): CaptureAuthorizationIdentity
    {
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, ['openid' => [], 'profile' => ['name'], 'email' => ['email']], null));
        $claims = new ClaimResolver($settings);
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->allows('settings')->returns(new ServerSettings([], issuer: 'https://issuer.example.com'));
        $authentication = Double::for(AuthenticationContext::class)->strict();
        $authentication->allows('evidence')->with('web')->returns($evidence);

        return new CaptureAuthorizationIdentity(
            new AuthorizationIdentity($servers, new SubjectGenerator($settings), $authentication, $claims),
            $claims,
        );
    }
}
