<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use DateInterval;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\RequestException;
use Hypervel\Oidc\Jobs\SendBackChannelLogout;
use Hypervel\Oidc\LogoutTokenFactory;
use Hypervel\Passport\Bridge\SigningCryptKey;
use Hypervel\Passport\Http\HttpsDestinationPolicy;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\ServerSettings;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Oidc\Fixtures\SigningKey;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

use function base64_decode;
use function explode;
use function json_decode;
use function openssl_verify;
use function strtr;

class BackChannelLogoutTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([408])]
    #[TestWith([429])]
    #[TestWith([503])]
    public function testRetriesSignFreshNotificationsWithTheSavedIdentity(int $status): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $key = SigningKey::get();
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->allows('settings')->returns(new ServerSettings([], issuer: 'https://issuer.example'));
        $servers->expects('signingKey')->times(2)->with(Argument::satisfies(fn (DateInterval $duration): bool => $duration->s === 120))
            ->returns(new SigningCryptKey($key));
        $tokens = new LogoutTokenFactory($servers);
        $http = new Factory;
        $http->fake(['https://rp.example/logout' => $http->sequence()->pushStatus($status)->pushStatus(200)]);
        $job = new SendBackChannelLogout('https://issuer.example', 'client', 'subject', 'session', 'https://rp.example/logout');

        try {
            $job->handle($tokens, $http, new HttpsDestinationPolicy);
            $this->fail('A temporary delivery error must reach the queue for retry.');
        } catch (RequestException $exception) {
            $this->assertSame($status, $exception->response->status());
        }

        Date::setTestNow(Date::now()->addMinute());
        $job->handle($tokens, $http, new HttpsDestinationPolicy);
        $requests = $http->recorded();
        $this->assertCount(2, $requests);
        $claims = [];

        foreach ($requests as [$request]) {
            $this->assertSame('POST', $request->method());
            $this->assertStringContainsString('application/x-www-form-urlencoded', $request->header('Content-Type')[0]);
            [$header, $payload, $signature] = explode('.', $request['logout_token']);
            $decode = static fn (string $value): string => base64_decode(strtr($value, '-_', '+/'), true);
            $this->assertSame('logout+jwt', json_decode($decode($header), true, flags: JSON_THROW_ON_ERROR)['typ']);
            $this->assertSame(1, openssl_verify($header . '.' . $payload, $decode($signature), $key->getPublicKey(), OPENSSL_ALGO_SHA256));
            $claim = json_decode($decode($payload), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('https://issuer.example', $claim['iss']);
            $this->assertSame('client', $claim['aud']);
            $this->assertSame('subject', $claim['sub']);
            $this->assertSame('session', $claim['sid']);
            $this->assertStringContainsString('"http://schemas.openid.net/event/backchannel-logout":{}', $decode($payload));
            $this->assertSame(120, $claim['exp'] - $claim['iat']);
            $this->assertArrayNotHasKey('nonce', $claim);
            $claims[] = $claim;
        }

        $this->assertNotSame($claims[0]['jti'], $claims[1]['jti']);
        $this->assertSame(60, $claims[1]['iat'] - $claims[0]['iat']);
    }

    #[TestWith([400])]
    #[TestWith([302])]
    public function testPermanentErrorsAndRedirectsFailWithoutRetry(int $status): void
    {
        $http = new Factory;
        $http->fake(['https://rp.example/logout' => $http->response('', $status, ['Location' => 'https://other.example/'])]);
        $tokens = Double::for(LogoutTokenFactory::class)->strict();
        $tokens->expects('make')->with('https://issuer.example', 'client', 'subject', 'session')->returns('signed.logout.token');
        $job = (new SendBackChannelLogout('https://issuer.example', 'client', 'subject', 'session', 'https://rp.example/logout'))->withFakeQueueInteractions();
        $job->handle($tokens, $http, new HttpsDestinationPolicy);
        $job->assertFailed();
        $job->assertNotReleased();
        $http->assertSentCount(1);
    }

    public function testMissingIssuerContextCannotFallBackToAnotherServersKeys(): void
    {
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->expects('settings')->returns(new ServerSettings([], issuer: 'https://other.example'));
        $servers->expects('signingKey')->never();
        $this->expectException(LogicException::class);
        (new LogoutTokenFactory($servers))->make('https://issuer.example', 'client', 'subject', 'session');
    }
}
