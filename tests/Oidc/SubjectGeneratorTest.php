<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\Token;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class SubjectGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testPublicSubjectsAreStableAndSeparateProviders(): void
    {
        $user = new User(['id' => 42]);
        $client = new Client;
        $generator = $this->generator();

        $this->assertSame('iT-faaztqD6aHqIsRgvCMBfq1rrde2BB6buU2fonEQo', $generator->generate($user, 'users', $client, 'https://issuer.example'));
        $this->assertNotSame($user->getOidcSubject('users'), $user->getOidcSubject('staff'));
        $user->email = 'new@example.com';
        $this->assertSame('iT-faaztqD6aHqIsRgvCMBfq1rrde2BB6buU2fonEQo', $user->getOidcSubject('users'));
    }

    public function testPairwiseSubjectsShareASectorButSeparateIssuersAndUsers(): void
    {
        $generator = $this->generator();
        $user = new User(['id' => 42]);
        $client = new Client(['subject_type' => 'pairwise', 'redirect_uris' => ['https://app.example/callback']]);
        $subject = $generator->generate($user, 'users', $client, 'https://issuer.example');
        $this->assertSame('l-XHFuD8ZeIzFCDz5h1n-hqEzaX2S1Vc5XHhzlrdWe4', $subject);
        $client->redirect_uris = ['https://APP.example/other'];

        $this->assertSame($subject, $generator->generate($user, 'users', $client, 'https://issuer.example'));
        $this->assertNotSame($subject, $user->getOidcSubject('users'));
        $this->assertNotSame($subject, $generator->generate($user, 'users', $client, 'https://other.example'));
        $this->assertNotSame($subject, $generator->generate(new User(['id' => 43]), 'users', $client, 'https://issuer.example'));
        $client->sector_identifier_uri = 'https://sector.example/redirects.json';
        $this->assertNotSame($subject, $generator->generate($user, 'users', $client, 'https://issuer.example'));
    }

    #[TestWith([[]])]
    #[TestWith([['https://first.example/callback', 'https://second.example/callback']])]
    #[TestWith([['com.example.app:/callback']])]
    public function testPairwiseClientsNeedAnUnambiguousSector(array $redirectUris): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sector_identifier_uri');
        $this->generator()->sector($redirectUris, null);
    }

    #[TestWith([null])]
    #[TestWith(['short'])]
    public function testPairwiseSubjectsRequireADurableSecret(?string $secret): void
    {
        $client = new Client(['subject_type' => 'pairwise', 'redirect_uris' => ['https://app.example/callback']]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('secret of at least 32 bytes');
        $this->generator($secret)->generate(new User(['id' => 42]), 'users', $client, 'https://issuer.example');
    }

    #[TestWith([''])]
    #[TestWith(['é'])]
    public function testInvalidCustomSubjectsAreRejected(string $subject): void
    {
        $user = Double::for(OidcAuthenticatable::class)->strict();
        $user->expects('getOidcSubject')->with('users')->returns($subject);
        $this->expectException(InvalidArgumentException::class);
        $this->generator()->generate($user, 'users', new Client, 'https://issuer.example');
    }

    public function testDefaultProfileUsesTheEmailVerificationContract(): void
    {
        $attributes = ['name' => 'Taylor', 'email' => 'taylor@example.com', 'email_verified_at' => '2026-01-01', 'password' => 'private'];
        $this->assertSame(['name' => 'Taylor', 'email' => 'taylor@example.com'], (new User($attributes))->getOidcClaims(new Token));
        $verified = new VerifiedOidcUser($attributes);
        $this->assertSame(['name' => 'Taylor', 'email' => 'taylor@example.com', 'email_verified' => true], $verified->getOidcClaims(new Token));
        $verified->email_verified_at = null;
        $this->assertFalse($verified->getOidcClaims(new Token)['email_verified']);
    }

    /**
     * Create a generator with an explicit pairwise policy.
     */
    protected function generator(?string $secret = '0123456789abcdef0123456789abcdef'): SubjectGenerator
    {
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, [], $secret));

        return new SubjectGenerator($settings);
    }
}

class VerifiedOidcUser extends User implements MustVerifyEmail
{
}
