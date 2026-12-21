<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\Jobs\SendBackChannelLogout;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\Client;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Bus;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;
use Hypervel\Tests\Oidc\Fixtures\User;
use PHPUnit\Framework\Attributes\TestWith;

use function http_build_query;
use function parse_str;
use function parse_url;
use function urlencode;

class LogoutFlowTest extends FeatureTestCase
{
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testMatchingHintEndsBothRelyingPartySessionsEvenAfterApplicationSessionExpiry(bool $expired, bool $revoked): void
    {
        Bus::fake();
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        $this->actingAs($user, 'web');
        $client = $this->client();
        $clientId = 'https://rp.example/client.json';
        Passport::resolveClientsUsing(static fn (string $id) => $id === $clientId ? $client : null);
        $identity = $this->authorize($client, $clientId);
        $other = $this->client();
        $this->authorize($other);
        $this->assertSame(2, ClientSession::count());
        $this->assertSame(1, ClientSession::query()->distinct()->count('browser_id'));
        $this->assertSame(2, ClientSession::query()->distinct()->count('sid'));

        if ($revoked) {
            $client->forceFill(['revoked' => true])->save();
        }

        if ($expired) {
            $guard = $this->app->make(AuthManager::class)->guard('web');
            $this->app->make('session')->forget($guard->getName());
            $guard->forgetUser();
        }

        $response = $this->get('/oidc/logout?' . http_build_query([
            'id_token_hint' => $identity,
            'client_id' => $clientId,
            'post_logout_redirect_uri' => 'https://rp.example/logged-out?from=app',
            'state' => ' exact state ',
        ]))->assertRedirect('https://rp.example/logged-out?from=app&state=+exact+state+');
        $this->assertSame(0, ClientSession::count());
        $this->assertGuest('web');
        Bus::assertDispatched(SendBackChannelLogout::class, 2);
        Bus::assertDispatched(SendBackChannelLogout::class, fn (SendBackChannelLogout $job): bool => $job->clientId === $clientId && $job->afterCommit === true);
        Bus::assertDispatched(SendBackChannelLogout::class, fn (SendBackChannelLogout $job): bool => $job->clientId === $other->id);
        $response->assertCookieExpired($this->app->make(BrowserSession::class)->cookieName('web'));

        $authorization = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $other->id, 'redirect_uri' => $other->redirect_uris[0],
            'response_type' => 'code', 'scope' => 'openid', 'prompt' => 'none',
        ]))->assertRedirect();
        parse_str(parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('login_required', $parameters['error']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConfirmationRevalidatesTheOriginalRequestAndInvalidHintsNeverRedirect(bool $invalidHint): void
    {
        $this->app->bind(PreventRequestForgery::class, LogoutForgeryMiddleware::class);
        Oidc::logoutView(static fn (array $parameters): array => ['parameters' => $parameters['parameters'], 'error' => $parameters['error']]);
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]), 'web');
        $client = $this->client();
        $parameters = ['client_id' => $client->id, 'post_logout_redirect_uri' => 'https://rp.example/logged-out?from=app'];

        if ($invalidHint) {
            $parameters['id_token_hint'] = 'invalid.hint.signature';
        }

        $view = $this->getJson('/oidc/logout?' . http_build_query($parameters))->assertOk();
        $this->assertAuthenticated('web');
        $view->assertJsonPath('parameters', $parameters)->assertJsonPath('error', $invalidHint ? 'invalid_request' : null);
        $this->post('/oidc/logout/confirm', $view->json('parameters'))->assertStatus(419);
        $this->assertAuthenticated('web');
        $response = $this->post('/oidc/logout/confirm', [...$view->json('parameters'), '_token' => session()->token()]);

        if ($invalidHint) {
            $response->assertOk()->assertContent('You have been logged out.');
            $this->assertFalse($response->headers->has('Location'));
        } else {
            $response->assertRedirect('https://rp.example/logged-out?from=app');
        }

        $this->assertGuest('web');
    }

    public function testDeletedClientHintCanEndGuestParticipationWithoutGrantingARedirect(): void
    {
        Bus::fake();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $client = $this->client();
        $clientId = 'https://rp.example/client.json';
        Passport::resolveClientsUsing(static fn (string $id) => $id === $clientId ? $client : null);
        $hint = $this->authorize($client, $clientId);
        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId, 'redirect_uri' => $client->redirect_uris[0], 'response_type' => 'code',
            'scope' => 'openid', 'prompt' => 'consent', 'id_token_hint' => $hint,
        ]))->assertOk()->assertJsonStructure(['authToken']);
        $other = $this->client();
        $this->authorize($other);
        $client->delete();
        $guard = $this->app->make(AuthManager::class)->guard('web');
        $this->app->make('session')->forget($guard->getName());
        $guard->forgetUser();

        $url = '/oidc/logout?' . http_build_query(['id_token_hint' => $hint]);
        $withRedirect = $url . '&post_logout_redirect_uri=' . urlencode('https://rp.example/logged-out?from=app');
        $this->get($withRedirect)->assertHeaderMissing('Location');
        Passport::resolveClientsUsing(static fn (string $id) => $id === $clientId ? $other : null);
        $this->get($withRedirect)->assertHeaderMissing('Location');
        $this->assertTrue(ClientSession::query()->where('client_id', $other->id)->exists());

        $this->get($url)->assertSuccessful()->assertHeaderMissing('Location');
        $this->assertSame(0, ClientSession::count());
        Bus::assertDispatched(SendBackChannelLogout::class, fn (SendBackChannelLogout $job): bool => $job->clientId === $other->id);
    }

    public function testProtocolPostRedirectsToGetBeforeReadingBrowserAuthentication(): void
    {
        $response = $this->call(
            'POST',
            '/oidc/logout',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query(['client_id' => 'client', 'state' => ' exact state '])
        );
        $response->assertStatus(303);
        $this->assertStringEndsWith('/oidc/logout?client_id=client&state=+exact+state+', $response->headers->get('Location'));
        $this->assertSame([], $response->headers->getCookies());
    }

    #[TestWith([null])]
    #[TestWith(['invalid.hint.signature'])]
    public function testGuestLogoutWithoutAValidHintDoesNotEndBrowserParticipation(?string $hint): void
    {
        Bus::fake();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $client = $this->client();
        $this->authorize($client);
        $guard = $this->app->make(AuthManager::class)->guard('web');
        $this->app->make('session')->forget($guard->getName());
        $guard->forgetUser();

        $parameters = ['client_id' => $client->id];

        if ($hint !== null) {
            $parameters['id_token_hint'] = $hint;
        }

        $this->get('/oidc/logout?' . http_build_query($parameters))->assertOk();
        $this->assertSame(1, ClientSession::count());
        Bus::assertNothingDispatched();
    }

    protected function client(): Client
    {
        return ClientFactory::new()->create([
            'post_logout_redirect_uris' => ['https://rp.example/logged-out?from=app'],
            'backchannel_logout_uri' => 'https://rp.example/backchannel',
        ]);
    }

    protected function authorize(Client $client, ?string $clientId = null): string
    {
        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId ?? $client->id, 'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code', 'scope' => 'openid',
        ]))->assertOk()->json('authToken');
        $approval = $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        $cookieName = $this->app->make(BrowserSession::class)->cookieName('web');

        if (($cookie = $approval->getCookie($cookieName, decrypt: false)) !== null) {
            $this->withUnencryptedCookie($cookieName, $cookie->getValue());
        }

        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $parameters);

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId ?? $client->id,
            'client_secret' => $client->plainSecret, 'redirect_uri' => $client->redirect_uris[0],
            'code' => $parameters['code'],
        ])->assertOk()->json('id_token');
    }
}

class LogoutForgeryMiddleware extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
