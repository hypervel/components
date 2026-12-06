<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Oidc\Client;
use Hypervel\Oidc\IdTokenFactory;
use Hypervel\Oidc\Token;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\ServerSettings;
use Hypervel\Passport\SigningKey;
use Hypervel\Passport\StoredServerKey;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;
use Hypervel\Tests\Oidc\Fixtures\SigningKey as FixtureSigningKey;
use Hypervel\Tests\Oidc\Fixtures\User;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use PHPUnit\Framework\Attributes\TestWith;

use function max;

class IdTokenRetentionTest extends FeatureTestCase
{
    use VerifiesDoubles;

    #[TestWith([2505600])]
    #[TestWith([-1])]
    #[TestWith([null])]
    public function testRetainsHintKeysForTheSavedSessionWithoutExtendingTokenExpiry(?int $remaining): void
    {
        Date::setTestNow('2026-01-02 12:00:00');
        config(['oidc.session_lifetime' => 86400]);
        $material = FixtureSigningKey::get();
        $key = SigningKey::create([
            'public_key' => $material->getPublicKey(), 'private_key' => $material->contents(),
            'activates_at' => Date::now(), 'max_token_lifetime' => 0,
        ]);
        $resolver = Double::for(ServerSettingsResolver::class)->strict();
        $resolver->allows('current')->returns('retention');
        $resolver->allows('resolve')->with('retention')->returns(new ServerSettings([
            new StoredServerKey($key->id, 0, $key->public_key, $key->private_key, $key->activates_at),
        ], issuer: 'https://issuer.example'));
        $this->app->instance(ServerSettingsResolver::class, $resolver);
        $context = ['iss' => 'https://issuer.example', 'sub' => 'subject', 'aud' => 'client', 'claims' => [], 'approved_claims' => []];

        if ($remaining !== null) {
            $context += ['sid' => 'session', 'sid_expires_at' => Date::now()->unix() + $remaining];
        }

        $encoded = $this->app->make(IdTokenFactory::class)->make(
            new Token(['scopes' => ['openid'], 'oidc' => $context]),
            new User(['id' => 42]),
            new Client(['id' => 'client']),
            'access-token',
            refresh: true,
        );
        $identity = (new Parser(new JoseEncoder))->parse($encoded);
        $this->assertSame(Date::now()->unix() + 300, $identity->claims()->get('exp')->getTimestamp());
        $this->assertSame(max(300, $remaining ?? 0), $key->fresh()->max_token_lifetime);
        $this->assertFalse($identity->claims()->has('sid_expires_at'));
    }
}
