<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Oidc\BackChannelLogoutDispatcher;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Oidc\Token;
use Hypervel\Passport\ClientRepository;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;
use Hypervel\Tests\Oidc\Fixtures\User;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;

use function str_repeat;

class ClientSessionRepositoryTest extends FeatureTestCase
{
    use VerifiesDoubles;

    public function testRepeatedAuthorizationReusesParticipationAndUpdatesOnlyTheSubject(): void
    {
        Schema::table('oidc_client_sessions', static fn (Blueprint $table) => $table->renameColumn('id', 'participation_id'));
        Oidc::useClientSessionModel(CustomKeyClientSession::class);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback'], confidential: false);
        $client = Client::findOrFail($client->id);
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, [], str_repeat('s', 32)));
        $subjects = new SubjectGenerator($settings);
        $user = new User(['id' => 42]);
        $browser = ['id' => str_repeat('b', 64), 'provider' => 'users', 'user_id' => '42', 'expires_at' => Date::now()->addDay()->unix()];
        $identity = ['sid' => str_repeat('s', 43), 'iss' => 'https://issuer.example', 'aud' => $client->id, 'sub' => $subjects->generate($user, 'users', $client, 'https://issuer.example')];
        $repository = $this->app->make(ClientSessionRepository::class);
        $session = $repository->record($browser, 'web', $client, $identity);
        $initialSubject = $session->subject;
        $this->assertSame($session->getKey(), $repository->record($browser, 'web', $client, $identity)->getKey());

        $client->subject_type = 'pairwise';
        $client->save();
        $identity['sub'] = $subjects->generate($user, 'users', $client, $identity['iss']);
        $updated = $repository->record($browser, 'web', $client, $identity);
        $this->assertSame($session->getKey(), $updated->getKey());
        $this->assertNotSame($initialSubject, $updated->subject);
        $this->assertSame($identity['sub'], $updated->subject);
        $this->assertSame($browser['expires_at'], $updated->expires_at->unix());
        $this->assertSame(1, ClientSession::count());

        $token = new Token(['client_id' => $client->id, 'oidc' => $identity + ['client_session_id' => $updated->getKey()]]);
        $repository->ensureActive($token);
        $updated->delete();
        $this->assertNotSame($updated->getKey(), $repository->record($browser, 'web', $client, $identity)->getKey());
        $this->expectException(IdentityUnavailableException::class);
        $repository->ensureActive($token);
    }

    public function testLogoutRejectsAReaderBeforeOpeningTheTransaction(): void
    {
        $connection = Oidc::clientSession()->getConnection();
        $connection->setReadWriteType('read');
        $connection->beforeStartingTransaction(fn () => $this->fail('Logout started a transaction on a reader.'));
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('::read]');
            $this->app->make(ClientSessionRepository::class)->endBrowser('unknown', 'web');
        } finally {
            $connection->setReadWriteType(null);
        }
    }

    public function testExpiredParticipationCannotAuthorizeCodeRedemption(): void
    {
        $session = ClientSession::factory()->create(['expires_at' => Date::now()->subSecond()]);
        $this->expectException(IdentityUnavailableException::class);
        $this->app->make(ClientSessionRepository::class)->ensureActive(new Token(['client_id' => $session->client_id, 'oidc' => ['client_session_id' => $session->id]]));
    }

    public function testCanceledCreationCannotBeMistakenForRecordedParticipation(): void
    {
        ClientSession::creating(static fn (): bool => false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OIDC client session persistence was canceled.');
        $this->app->make(ClientSessionRepository::class)->record(
            ['id' => str_repeat('b', 64), 'provider' => 'users', 'user_id' => '42', 'expires_at' => Date::now()->addDay()->unix()],
            'web',
            new Client(['id' => 'client']),
            ['sid' => str_repeat('s', 43), 'iss' => 'https://issuer.example', 'aud' => 'client', 'sub' => 'subject'],
        );
    }

    public function testLogoutEndsOnlyTheSelectedBrowserAndExpiryUsesTheSameDeliveryPath(): void
    {
        $current = ClientSession::factory()->create();
        $other = ClientSession::factory()->create(['provider' => $current->provider, 'user_id' => $current->user_id]);
        $differentGuard = ClientSession::factory()->create(['browser_id' => $current->browser_id, 'guard' => 'staff']);
        $expired = ClientSession::factory()->create(['expires_at' => Date::now()->subSecond()]);
        $logout = Double::for(BackChannelLogoutDispatcher::class)->strict();
        $logout->expects('dispatch')->with(Argument::satisfies(fn (ClientSession $session): bool => $session->id === $other->id));
        $repository = new ClientSessionRepository($logout);
        $this->assertSame(1, $repository->endOtherBrowsers($current->provider, $current->user_id, 'web', $current->browser_id));
        $this->assertTrue($current->fresh()->exists);

        $logout->expects('dispatch')->with(Argument::satisfies(fn (ClientSession $session): bool => $session->id === $current->id));
        $this->assertSame(1, $repository->endBrowser($current->browser_id, 'web'));
        $this->assertSame(0, $repository->endBrowser($current->browser_id, 'web'));
        $this->assertTrue($differentGuard->fresh()->exists);

        $logout->expects('dispatch')->with(Argument::satisfies(fn (ClientSession $session): bool => $session->id === $expired->id));
        $this->assertSame(1, $repository->prune());
        $this->assertSame([$differentGuard->id], ClientSession::pluck('id')->all());
    }
}

class CustomKeyClientSession extends ClientSession
{
    protected ?string $primaryKey = 'participation_id';
}
