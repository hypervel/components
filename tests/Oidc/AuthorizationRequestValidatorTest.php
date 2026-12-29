<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Oidc\AuthorizationRequestValidator;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\IdTokenValidator;
use Hypervel\Routing\Router;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

class AuthorizationRequestValidatorTest extends TestCase
{
    use VerifiesDoubles;

    public function testExplicitAuthenticationRequirementsReplaceClientDefaults(): void
    {
        $client = new Client(['default_max_age' => 300, 'default_acr_values' => ['urn:example:password']]);
        $validator = $this->validator();
        $defaults = $validator->validate(['redirect_uri' => 'https://app.example/callback'], $client);
        $this->assertSame(300, $defaults['max_age']);
        $this->assertSame(['urn:example:password'], $defaults['acr_values']);
        $request = $validator->validate([
            'redirect_uri' => 'https://app.example/callback',
            'max_age' => '0', 'acr_values' => 'urn:example:mfa urn:example:password',
            'nonce' => ' nonce ', 'login_hint' => ' name@example.com ',
        ], $client);
        $this->assertSame(0, $request['max_age']);
        $this->assertSame(['urn:example:mfa', 'urn:example:password'], $request['acr_values']);
        $this->assertSame(' nonce ', $request['nonce']);
        $this->assertSame(' name@example.com ', $request['login_hint']);

        $request = $validator->validate([
            'redirect_uri' => 'https://app.example/callback',
            'max_age' => '0060',
            'acr_values' => 'urn:example:password',
            'claims' => '{"id_token":{"acr":{"essential":true,"values":["urn:example:mfa"]}}}',
        ], $client);
        $this->assertSame(60, $request['max_age']);
        $this->assertSame(['urn:example:mfa'], $request['acr_values']);
        $this->assertTrue($request['claims']['id_token']['acr']['essential']);

        foreach (['null', '{"essential":true}'] as $acr) {
            $parameters = ['redirect_uri' => 'https://app.example/callback', 'claims' => '{"id_token":{"acr":' . $acr . '}}'];
            $this->assertSame(['urn:example:password'], $validator->validate($parameters, $client)['acr_values']);
            $this->assertSame(['urn:example:mfa'], $validator->validate([
                ...$parameters, 'acr_values' => 'urn:example:mfa',
            ], $client)['acr_values']);
        }
    }

    #[TestWith([['max_age' => '-1'], 'invalid_request'])]
    #[TestWith([['max_age' => 60], 'invalid_request'])]
    #[TestWith([['max_age' => '1.5'], 'invalid_request'])]
    #[TestWith([['max_age' => '99999999999999999999999999'], 'invalid_request'])]
    #[TestWith([['nonce' => ['array']], 'invalid_request'])]
    #[TestWith([['claims' => '{"id_token":{"acr":{"values":[false]}}}'], 'invalid_request'])]
    #[TestWith([['claims' => '{"userinfo":{"updated_at":{"value":1e400}}}'], 'invalid_request'])]
    #[TestWith([['request' => 'signed.request.object'], 'request_not_supported'])]
    #[TestWith([['claims' => '{"userinfo":{"email":null}}', 'resource' => ['https://api.example']], 'invalid_target'])]
    public function testInvalidIdentityParametersReturnProtocolErrors(array $parameters, string $error): void
    {
        try {
            $this->validator()->validate($parameters + ['redirect_uri' => 'https://app.example/callback'], new Client);
            $this->fail('Invalid identity parameters must be rejected.');
        } catch (OAuthServerException $exception) {
            $this->assertSame($error, $exception->getErrorType());
        }
    }

    /**
     * Parse real claim documents without resolving profile policy or verifying absent hints.
     */
    protected function validator(): AuthorizationRequestValidator
    {
        $router = Double::for(Router::class)->strict();
        $router->allows('has')->with('oidc.userinfo')->returns(false);

        return new AuthorizationRequestValidator(
            new ClaimResolver(Double::for(OidcSettingsResolver::class)->strict()),
            Double::for(IdTokenValidator::class)->strict(),
            Double::for(UrlGenerator::class)->strict(),
            $router,
        );
    }
}
