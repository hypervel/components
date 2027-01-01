<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Oidc\AuthCode;
use Hypervel\Oidc\Bridge\IdTokenResponse;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\DeviceCode;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\OidcServiceProvider;
use Hypervel\Oidc\RefreshToken;
use Hypervel\Oidc\RefreshTokenFamily;
use Hypervel\Oidc\Token;
use Hypervel\Passport\Bridge\BearerTokenResponse;
use Hypervel\Passport\Client as PassportClient;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Passport\Token as PassportToken;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use UnitEnum;

use function array_find;

class ServiceProviderTest extends TestCase
{
    protected ?string $invalidModel = null;

    protected bool $emptyAppKey = false;

    /**
     * Load identity integration after Passport.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [PassportServiceProvider::class, OidcServiceProvider::class];
    }

    /**
     * Keep an application's explicit model and inherited authorization attribute.
     */
    protected function defineEnvironment(Application $app): void
    {
        if ($this->emptyAppKey) {
            $app->make('config')->set('app.key', '');

            return;
        }

        $app->make('config')->set(['passport.cache.enabled' => true, 'passport.cache.store' => 'file']);
        Passport::useClientModel(ApplicationClient::class);
        Passport::inheritGrantAttributes(['organization_id']);
        Passport::tokensCan(['profile' => 'Application profile description', '123' => 'Numeric application scope']);
        Passport::issueRefreshTokensUsing(static fn (PassportToken $token): bool => $token->client_id !== 'blocked');
        Passport::useAuthorizationServerResponseType($app->make(ApplicationIdTokenResponse::class));

        match ($this->invalidModel) {
            'client' => Passport::useClientModel(ClientWithoutIdentityMetadata::class),
            'token' => Passport::useTokenModel(TokenWithoutIdentityContext::class),
            'session' => Oidc::useClientSessionModel(SessionOnAnotherConnection::class),
            'response' => Passport::useAuthorizationServerResponseType(new BearerTokenResponse),
            default => null,
        };
    }

    public function testDoctorIncludesTheBackChannelLogoutQueue(): void
    {
        config([
            'oidc.logout_connection' => 'logout',
            'queue.connections.logout' => ['driver' => 'redis', 'connection' => 'logout-jobs'],
        ]);

        $this->assertContains('logout-jobs', $this->app->make(RedisConnections::class)->names());
    }

    public function testCacheRestoresTheConfiguredPassportModels(): void
    {
        $store = $this->app->make(CacheManager::class)->build(['driver' => 'array', 'serialize' => true]);
        $store->put('client', Passport::client(), 60);
        $store->put('token', Passport::token(), 60);

        $this->assertInstanceOf(ApplicationClient::class, $store->get('client'));
        $this->assertInstanceOf(Token::class, $store->get('token'));
    }

    #[TestWith([null, '* * * * *'])]
    #[TestWith([true, '17 3 * * *'])]
    #[TestWith([false, null])]
    public function testPruningSchedule(?bool $enabled, ?string $expression): void
    {
        if ($enabled !== null) {
            config(['oidc.pruning.enabled' => $enabled, 'oidc.pruning.schedule' => '17 3 * * *']);
        }

        $event = array_find($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->command === 'oidc:prune');

        if ($expression === null) {
            $this->assertNull($event);
        } else {
            $this->assertSame($expression, $event?->expression);
            $this->assertTrue($event->runInBackground);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
        }
    }

    public function testDefaultsAreInstalledWithoutReplacingApplicationModelsOrAttributes(): void
    {
        $this->assertSame(ApplicationClient::class, Passport::clientModel());
        $this->assertSame(AuthCode::class, Passport::authCodeModel());
        $this->assertSame(DeviceCode::class, Passport::deviceCodeModel());
        $this->assertSame(Token::class, Passport::tokenModel());
        $this->assertSame(RefreshToken::class, Passport::refreshTokenModel());
        $this->assertSame(RefreshTokenFamily::class, Passport::refreshTokenFamilyModel());
        $this->assertSame(['organization_id', 'oidc'], Passport::$inheritedGrantAttributes);
        $this->assertSame('Application profile description', Passport::$scopes['profile']);
        $this->assertTrue(Passport::hasScope('123'));
        $this->assertInstanceOf(ApplicationIdTokenResponse::class, Passport::$authorizationServerResponseType);
        $refresh = Passport::$issueRefreshTokensCallback;
        $this->assertFalse($refresh(new Token(['client_id' => 'blocked', 'oidc' => ['offline_access' => true]])));
        $this->assertFalse($refresh(new Token(['client_id' => 'allowed', 'oidc' => ['offline_access' => false]])));
        $this->assertTrue($refresh(new Token(['client_id' => 'allowed', 'oidc' => ['offline_access' => true]])));
        $this->assertTrue($refresh(new Token(['client_id' => 'allowed'])));
    }

    #[TestWith(['client', 'must use HasOidcClientMetadata'])]
    #[TestWith(['token', 'must use HasOidcContext'])]
    #[TestWith(['session', 'same database connection'])]
    #[TestWith(['response', 'must extend IdTokenResponse'])]
    public function testInvalidModelCompositionFailsDuringApplicationBoot(string $model, string $message): void
    {
        $this->invalidModel = $model;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->refreshApplication();
    }

    public function testBootsWithoutApplicationKey(): void
    {
        $this->emptyAppKey = true;
        $this->refreshApplication();

        $this->assertInstanceOf(IdTokenResponse::class, Passport::$authorizationServerResponseType);
    }
}

class ApplicationClient extends Client
{
}

class ApplicationIdTokenResponse extends IdTokenResponse
{
}

class ClientWithoutIdentityMetadata extends PassportClient
{
}

class TokenWithoutIdentityContext extends PassportToken
{
}

class SessionOnAnotherConnection extends ClientSession
{
    protected string|UnitEnum|null $connection = 'another';
}
