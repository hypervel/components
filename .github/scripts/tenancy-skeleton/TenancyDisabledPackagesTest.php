<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Storage\DatabaseConversationStore;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Head\Tags\Canonical;
use Hypervel\Horizon\JobPayload;
use Hypervel\Http\Request;
use Hypervel\Jwt\JwtManager;
use Hypervel\Mcp\Server\Middleware\ValidateOrigin;
use Hypervel\Notifications\DatabaseNotification;
use Hypervel\Oidc\Client as OidcClient;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Passport\Passport;
use Hypervel\Pennant\Feature;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Saloon\OAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Validator;
use Hypervel\Tenancy\TenancyManager;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class TenancyDisabledPackagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_packages_operate_without_tenancy_installed(): void
    {
        $this->assertFalse(class_exists(TenancyManager::class));

        $user = User::factory()->create(['email' => 'alice@example.test']);

        $this->assertTrue(
            Validator::make(['email' => 'alice@example.test'], ['email' => 'unique:users,email'])->fails(),
        );
        $this->assertFalse(
            Validator::make(['email' => 'bob@example.test'], ['email' => 'unique:users,email'])->fails(),
        );

        $this->assertSame(
            'https://example.test/docs',
            Canonical::make()->render(Request::create('https://example.test/docs')),
        );

        Broadcast::channel('orders.{id}', static fn (): bool => true);

        $this->assertSame(DatabaseNotification::class, DatabaseNotification::model());

        Feature::driver('array')->define('billing', static fn (): bool => true);
        $this->assertTrue(Feature::driver('array')->active('billing'));

        $this->assertNull($this->app->make(PermissionRegistrar::class)->resolvePartition());
        $this->assertSame(PersonalAccessToken::class, Sanctum::$personalAccessTokenModel);
        $this->assertSame(OidcClient::class, Passport::clientModel());
        $this->assertSame(OAuthAccount::class, OAuthAccounts::accountModel());

        $token = auth('jwt')->fromUser($user);
        $claims = $this->app->make(JwtManager::class)->decode($token);
        $this->assertSame((string) $user->getAuthIdentifier(), (string) ($claims['sub'] ?? ''));
        $this->assertArrayNotHasKey('tid', $claims);

        $appUrl = rtrim((string) config('app.url'), '/');
        $this->assertSame(parse_url($appUrl, PHP_URL_HOST), Passkeys::relyingPartyId());
        $this->assertSame([$appUrl], Passkeys::allowedOrigins());
        $this->assertFalse(Passkeys::hasRequestAwareAllowedOrigins());

        $this->assertTrue((new Activity)->getIncrementing());
        $this->assertInstanceOf(DatabaseConversationStore::class, $this->app->make(ConversationStore::class));

        $payload = (new JobPayload(json_encode([
            'uuid' => '00000000-0000-4000-8000-000000000001',
        ], JSON_THROW_ON_ERROR)))->prepareForQueueing(new stdClass);
        $this->assertSame([], $payload->tags());

        $validateOrigin = $this->app->make(ValidateOrigin::class);
        $allowedResponse = $validateOrigin->handle(
            Request::create('/mcp', 'POST', server: ['HTTP_ORIGIN' => $appUrl]),
            static fn (): Response => response('ok'),
        );
        $deniedResponse = $validateOrigin->handle(
            Request::create('/mcp', 'POST', server: ['HTTP_ORIGIN' => 'https://untrusted.example.test']),
            static fn (): Response => response('ok'),
        );
        $this->assertSame(200, $allowedResponse->getStatusCode());
        $this->assertSame(403, $deniedResponse->getStatusCode());
    }
}
