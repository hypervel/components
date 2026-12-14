<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use DateTimeImmutable;
use Hypervel\Oidc\IdTokenValidator;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\Bridge\RsaSigner;
use Hypervel\Passport\ServerEntry;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerKey;
use Hypervel\Passport\ServerSettings;
use Hypervel\Tests\Oidc\Fixtures\SigningKey;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Builder;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_diff_key;
use function array_flip;
use function base64_decode;
use function base64_encode;
use function explode;
use function json_decode;
use function json_encode;
use function rtrim;
use function strtr;

class IdTokenValidatorTest extends TestCase
{
    use VerifiesDoubles;

    public function testExpiredHintIsVerifiedWithARetainedPublicKey(): void
    {
        $token = $this->validator()->validateHint($this->token(), 'client');
        $this->assertSame('subject', $token->claims()->get('sub'));
        $this->assertSame(1577837100, $token->claims()->get('exp')->getTimestamp());
    }

    #[TestWith(['iss', 'https://other.example'])]
    #[TestWith(['aud', ['another-client']])]
    #[TestWith(['client_id', 'client'])]
    #[TestWith(['events', ['http://schemas.openid.net/event/backchannel-logout' => []]])]
    public function testOtherIssuersClientsAndTokenTypesCannotActAsIdentityHints(string $claim, mixed $value): void
    {
        $this->expectException(OAuthServerException::class);
        $this->validator()->validateHint($this->token([$claim => $value]), 'client');
    }

    public function testTamperingCannotReplaceTheHintIdentity(): void
    {
        [$header, $payload, $signature] = explode('.', $this->token());
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        $claims['sub'] = 'someone-else';
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $this->expectException(OAuthServerException::class);
        $this->validator()->validateHint($header . '.' . $payload . '.' . $signature, 'client');
    }

    public function testUnsignedIdentityHintsAreRejected(): void
    {
        [, $payload] = explode('.', $this->token());
        $header = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
        $this->expectException(OAuthServerException::class);
        $this->validator()->validateHint($header . '.' . $payload . '.', 'client');
    }

    /**
     * Create a validator with a retained verification-only key.
     */
    protected function validator(): IdTokenValidator
    {
        $key = SigningKey::get();
        $serverKey = new ServerKey($key->getPublicKey());
        $entry = new ServerEntry(new ServerSettings([$serverKey], issuer: 'https://issuer.example'), [$key->getKeyId() => $serverKey], [$key->getKeyId() => ParsedKey::fromPublicKey($key->getPublicKey())], []);
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->allows('entry')->returns($entry);

        return new IdTokenValidator($servers);
    }

    /**
     * Sign an expired identity token with optional claims from another protocol artifact.
     */
    protected function token(array $claims = []): string
    {
        $key = SigningKey::get();
        $builder = Builder::new(new JoseEncoder, ChainedFormatter::withUnixTimestampDates())
            ->withHeader('kid', $key->getKeyId())
            ->issuedBy($claims['iss'] ?? 'https://issuer.example')
            ->permittedFor(...($claims['aud'] ?? ['client']))
            ->relatedTo('subject')
            ->issuedAt(new DateTimeImmutable('@1577836800'))
            ->expiresAt(new DateTimeImmutable('@1577837100'));

        foreach (array_diff_key($claims, array_flip(['iss', 'aud'])) as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }

        return $builder->getToken(new RsaSigner, $key)->toString();
    }
}
