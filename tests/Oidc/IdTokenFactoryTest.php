<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use DateInterval;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\IdTokenFactory;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\Token;
use Hypervel\Passport\Bridge\SigningCryptKey;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerSettings;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\SigningKey;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;

use function base64_decode;
use function base64_encode;
use function explode;
use function hash;
use function json_decode;
use function openssl_verify;
use function rtrim;
use function strtr;
use function substr;

class IdTokenFactoryTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([false, ['pwd', 'otp']])]
    #[TestWith([true, ['pwd', 'otp']])]
    #[TestWith([false, []])]
    public function testSignsSavedIdentityWithNumericTimesAndTheExactAccessTokenHash(bool $refresh, array $amr): void
    {
        Date::setTestNow('2026-01-01 12:00:00');
        $key = SigningKey::get();
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->expects('settings')->returns(new ServerSettings([], issuer: 'https://issuer.example'));
        $servers->expects('signingKey')->with(Argument::satisfies(fn (DateInterval $lifetime): bool => $lifetime->s === 300))->returns(new SigningCryptKey($key));
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, ['profile' => ['name']], null));
        $token = new Token([
            'scopes' => ['openid', 'profile'],
            'audience' => ['https://api.example'],
            'oidc' => [
                'iss' => 'https://issuer.example', 'sub' => 'original-subject', 'aud' => 'client',
                'auth_time' => 1767268700, 'nonce' => 'nonce', 'acr' => 'urn:example:mfa',
                'amr' => $amr, 'sid' => 'session',
                'claims' => ['id_token' => ['name' => []]], 'approved_claims' => ['name'],
            ],
        ]);

        $encoded = (new IdTokenFactory($servers, $settings, new ClaimResolver($settings)))->make(
            $token,
            new User(['id' => 42, 'name' => 'Taylor']),
            new Client(['id' => 'client']),
            'exact.access.token',
            $refresh,
        );
        [$header, $payload, $signature] = explode('.', $encoded);
        $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'), true);
        $claims = json_decode($decode($payload), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, openssl_verify($header . '.' . $payload, $decode($signature), $key->getPublicKey(), OPENSSL_ALGO_SHA256));
        $this->assertSame(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $key->getKeyId()], json_decode($decode($header), true));
        $this->assertSame('https://issuer.example', $claims['iss']);
        $this->assertSame('client', $claims['aud']);
        $this->assertSame('original-subject', $claims['sub']);
        $this->assertSame(Date::now()->unix(), $claims['iat']);
        $this->assertSame(Date::now()->unix() + 300, $claims['exp']);
        $this->assertSame(1767268700, $claims['auth_time']);
        $this->assertSame('urn:example:mfa', $claims['acr']);
        $this->assertSame($amr === [] ? null : $amr, $claims['amr'] ?? null);
        $this->assertSame('session', $claims['sid']);
        $this->assertSame('Taylor', $claims['name']);
        $this->assertSame(rtrim(strtr(base64_encode(substr(hash('sha256', 'exact.access.token', true), 0, 16)), '+/', '-_'), '='), $claims['at_hash']);
        $this->assertSame($refresh ? null : 'nonce', $claims['nonce'] ?? null);
    }

    #[TestWith(['https://other.example', 'client'])]
    #[TestWith(['https://issuer.example', 'other-client'])]
    public function testCannotMoveASavedIdentityToAnotherIssuerOrClient(string $issuer, string $clientId): void
    {
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->expects('settings')->returns(new ServerSettings([], issuer: $issuer));
        $servers->expects('signingKey')->never();
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $token = new Token(['oidc' => ['iss' => 'https://issuer.example', 'aud' => 'client']]);
        $this->expectException(IdentityUnavailableException::class);

        (new IdTokenFactory($servers, $settings, new ClaimResolver($settings)))->make($token, new User, new Client(['id' => $clientId]), 'access');
    }
}
