<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Auth\Authenticatable as AuthenticatableTrait;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Sanctum\Events\TokenAuthenticated;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumGuard;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Sanctum\TransientToken;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Sanctum\Fixtures\TestUser;
use Hypervel\Tests\Sanctum\Fixtures\User as SanctumTestUser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_filter;
use function count;
use function get_class;
use function hash;
use function Hypervel\Coroutine\parallel;
use function is_string;
use function password_hash;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function urlencode;
use function usleep;

class GuardTest extends TestCase
{
    use RefreshDatabase;

    protected bool $migrateRefresh = true;

    protected bool $tokenCacheEnabled = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createUsersTable();
        $this->defineTestRoutes();
    }

    protected function tearDown(): void
    {
        try {
            $this->app->make('cache')->store('sanctum-guard-file')->flush();
        } finally {
            parent::tearDown();
        }
    }

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            SanctumServiceProvider::class,
            GuardTestServiceProvider::class,
        ];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');

        $config->set([
            'cache.default' => 'sanctum-guard-file',
            'cache.serializable_classes' => false,
            'cache.stores.sanctum-guard-file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data/sanctum-guard'),
            ],
            'auth.guards.sanctum' => [
                'driver' => 'sanctum',
                'provider' => 'users',
                'session_guards' => ['web'],
                'passwords' => null,
                'password_timeout' => null,
            ],
            'auth.guards.web' => [
                'driver' => 'session',
                'provider' => 'users',
                'passwords' => 'users',
                'password_timeout' => null,
                'remember' => null,
            ],
            'auth.providers.users.model' => TestUser::class,
            'auth.providers.users.driver' => 'eloquent',
            'sanctum.cache.enabled' => $this->tokenCacheEnabled,
        ]);
    }

    protected function disableTokenCache(ApplicationContract $app): void
    {
        $this->tokenCacheEnabled = false;
    }

    protected function useCustomTrackingPersonalAccessTokenModel(ApplicationContract $app): void
    {
        $app->make('config')->set(
            'sanctum.testing_personal_access_token_model',
            CustomTrackingPersonalAccessToken::class,
        );
    }

    protected function useCustomLookupPersonalAccessTokenModel(ApplicationContract $app): void
    {
        $app->make('config')->set(
            'sanctum.testing_personal_access_token_model',
            CustomLookupPersonalAccessToken::class,
        );
    }

    /**
     * Get the migrations to run for the test.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--realpath' => true,
            '--path' => [
                __DIR__ . '/../../src/sanctum/database/migrations',
            ],
        ];
    }

    /**
     * Create the users table for testing.
     */
    protected function createUsersTable(): void
    {
        $this->app->make('db')->connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    /**
     * Create the alternate users table for provider matching tests.
     */
    protected function createSanctumTestUsersTable(): void
    {
        $this->app->make('db')->connection()->getSchemaBuilder()->create('sanctum_test_users', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    /**
     * Define test routes.
     */
    protected function defineTestRoutes(): void
    {
        Route::get('/test/user', function () {
            $user = auth('sanctum')->user();
            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
                'user_email' => $user?->email,
                'token_id' => $user?->currentAccessToken()?->id ?? null,
                'token_class' => $user?->currentAccessToken() ? get_class($user->currentAccessToken()) : null,
                'can_foo' => $user?->tokenCan('foo'),
            ]);
        });

        Route::get('/test/custom-header', function () {
            $user = auth('sanctum')->user();
            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
            ]);
        });

        Route::post('/test/input-token', function () {
            $user = auth('sanctum')->user();

            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
            ]);
        });

        Route::get('/test/last-used-at', function () {
            $user = auth('sanctum')->user();
            $token = $user?->currentAccessToken();
            return response()->json([
                'authenticated' => $user !== null,
                'last_used_at' => $token?->last_used_at?->toISOString(),
            ]);
        });
    }

    /**
     * Helper method to create a user with a token.
     */
    protected function createUserWithToken(array $abilities = ['*'], ?string $plainTextToken = 'test'): array
    {
        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $token = $user->tokens()->create([
            'name' => 'Test Token',
            'token' => hash('sha256', $plainTextToken),
            'abilities' => $abilities,
        ]);

        return [$user, $token, $token->id . '|' . $plainTextToken];
    }

    /**
     * Count logged select queries for a table.
     */
    protected function countQueriesForTable(string $table): int
    {
        return count(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_starts_with(strtolower($query['query'] ?? ''), 'select')
                && str_contains($query['query'] ?? '', $table)
        ));
    }

    /**
     * Expect the invalid session guards configuration exception.
     */
    protected function expectInvalidSessionGuardsConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Auth guard [sanctum] uses the sanctum driver but does not declare a valid session guards list. '
            . 'Set auth.guards.sanctum.session_guards to an array of session guard names, or [] to disable stateful session authentication.'
        );
    }

    public function testAuthenticationIsAttemptedWithWebMiddleware(): void
    {
        // Create a user in the database
        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        // Set the user on the web guard
        $authManager = $this->app->make('auth');
        $authManager->guard('web')->setUser($user);

        // Make request without token - should use web guard
        $response = $this->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'user_email' => $user->email,
                'token_class' => TransientToken::class,
                'can_foo' => true,
            ]);
    }

    public function testAuthenticationWithTokenIfNoSessionPresent(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'user_email' => $user->email,
                'token_id' => $token->id,
            ]);

        $this->assertAuthenticated('sanctum');
    }

    public function testAuthenticationUsesTheRequestBearerParser(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Basic ignored, bEaReR ' . $plainToken . ',ignored',
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_id' => $token->id,
            ]);
    }

    public function testAuthenticationDoesNotReadTokensFromTheQueryString(): void
    {
        [, $token, $plainToken] = $this->createUserWithToken();

        $this->getJson('/test/user?token=' . urlencode($plainToken))
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testAuthenticationDoesNotReadTokensFromRequestInput(): void
    {
        [, $token, $plainToken] = $this->createUserWithToken();

        $this->postJson('/test/input-token', ['token' => $plainToken])
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    #[DefineEnvironment('useCustomLookupPersonalAccessTokenModel')]
    public function testConfiguredTokenModelOwnsTokenLookupValidation(): void
    {
        [$user] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer custom-token',
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);
    }

    public function testTokenAuthenticationRefillsAfterLastUsedUpdateThenStaysHot(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        DB::enableQueryLog();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_id' => $token->id,
            ]);

        $this->assertSame(1, $this->countQueriesForTable('personal_access_tokens'));
        $this->assertSame(1, $this->countQueriesForTable('users'));

        DB::flushQueryLog();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_id' => $token->id,
            ]);

        $this->assertSame(1, $this->countQueriesForTable('personal_access_tokens'));
        $this->assertSame(0, $this->countQueriesForTable('users'));

        DB::flushQueryLog();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_id' => $token->id,
            ]);

        $this->assertSame(0, $this->countQueriesForTable('personal_access_tokens'));
        $this->assertSame(0, $this->countQueriesForTable('users'));
    }

    public function testProviderValidationCallbackAndAuthenticatedUserShareTokenableInstance(): void
    {
        $callbackTokenable = null;
        $authenticatedUser = null;
        $eventToken = null;

        Sanctum::authenticateAccessTokensUsing(
            function (PersonalAccessToken $accessToken, bool $isValid) use (&$callbackTokenable): bool {
                $callbackTokenable = $accessToken->getRelation('tokenable');

                return $isValid;
            }
        );

        $this->app->make(Dispatcher::class)->listen(
            TokenAuthenticated::class,
            function (TokenAuthenticated $event) use (&$eventToken): void {
                $eventToken = $event->token;
            }
        );

        Route::get('/test/tokenable-identity', function () use (&$authenticatedUser) {
            $authenticatedUser = auth('sanctum')->user();

            return response()->noContent();
        });

        [$user, $token, $plainToken] = $this->createUserWithToken();

        DB::enableQueryLog();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->get('/test/tokenable-identity')->assertNoContent();

        $this->assertInstanceOf(TestUser::class, $callbackTokenable);
        $this->assertSame($callbackTokenable, $authenticatedUser);
        $this->assertInstanceOf(PersonalAccessToken::class, $eventToken);
        $this->assertSame($eventToken, $authenticatedUser->currentAccessToken());
        $this->assertSame($callbackTokenable, $eventToken->getRelation('tokenable'));
        $this->assertSame($user->id, $authenticatedUser->id);
        $this->assertSame($token->id, $eventToken->id);
        $this->assertSame(1, $this->countQueriesForTable('users'));
    }

    public function testCachedUsersAreIndependentAcrossTokenAuthentications(): void
    {
        [$user, $firstToken, $firstPlainToken] = $this->createUserWithToken(
            plainTextToken: 'first-token'
        );
        $secondToken = $user->tokens()->create([
            'name' => 'Second Token',
            'token' => hash('sha256', 'second-token'),
            'abilities' => ['*'],
        ]);
        $authenticatedUsers = [];

        Route::get('/test/cached-user-identity', function () use (&$authenticatedUsers) {
            $authenticatedUsers[] = auth('sanctum')->user();

            return response()->noContent();
        });

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $firstPlainToken,
        ])->get('/test/cached-user-identity')->assertNoContent();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $secondToken->id . '|second-token',
        ])->get('/test/cached-user-identity')->assertNoContent();

        $this->assertCount(2, $authenticatedUsers);
        $this->assertNotSame($authenticatedUsers[0], $authenticatedUsers[1]);
        $this->assertSame($firstToken->id, $authenticatedUsers[0]->currentAccessToken()->id);
        $this->assertSame($secondToken->id, $authenticatedUsers[1]->currentAccessToken()->id);
    }

    public function testExplicitUserOverridesAnUnrelatedBearerTokenAndForgetRestoresTokenAuthentication(): void
    {
        [$tokenUser, , $plainToken] = $this->createUserWithToken();
        $explicitUser = TestUser::create([
            'name' => 'Explicit User',
            'email' => 'explicit@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $guard = $this->app->make('auth')->guard('sanctum');

        RequestContext::set(Request::create('/', server: [
            'HTTP_AUTHORIZATION' => 'Bearer unrelated-token',
        ]));
        $guard->setUser($explicitUser);

        $this->assertTrue($guard->hasUser());
        $this->assertSame($explicitUser, $guard->user());

        RequestContext::set(Request::create('/', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $plainToken,
        ]));
        $guard->forgetUser();

        $this->assertFalse($guard->hasUser());
        $this->assertTrue($tokenUser->is($guard->user()));
    }

    public function testExplicitUsersAreIsolatedByGuardAndCoroutine(): void
    {
        $provider = $this->app->make('auth')->createUserProvider('users');
        $this->assertNotNull($provider);
        $firstGuard = new SanctumGuard('first', $provider, $this->app, []);
        $secondGuard = new SanctumGuard('second', $provider, $this->app, []);
        $firstUser = TestUser::forceCreate([
            'name' => 'First User',
            'email' => 'first@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $secondUser = TestUser::forceCreate([
            'name' => 'Second User',
            'email' => 'second@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $firstGuard->setUser($firstUser);
        $secondGuard->setUser($secondUser);

        $this->assertSame($firstUser, $firstGuard->user());
        $this->assertSame($secondUser, $secondGuard->user());

        [$firstId, $secondId] = parallel([
            function () use ($firstGuard, $firstUser): mixed {
                $firstGuard->setUser($firstUser);
                usleep(5000);

                return $firstGuard->id();
            },
            function () use ($firstGuard, $secondUser): mixed {
                $firstGuard->setUser($secondUser);
                usleep(5000);

                return $firstGuard->id();
            },
        ]);

        $this->assertSame([$firstUser->id, $secondUser->id], [$firstId, $secondId]);
        $this->assertSame($firstUser, $firstGuard->user());
    }

    public function testNewGuardWithTheSameNameStartsWithoutThePreviousGuardsUsers(): void
    {
        [$tokenUser, $token, $plainToken] = $this->createUserWithToken();
        $provider = $this->app->make('auth')->createUserProvider('users');
        $this->assertNotNull($provider);
        RequestContext::set(Request::create('/', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $plainToken,
        ]));
        $previousGuard = new SanctumGuard('sanctum', $provider, $this->app, []);
        $this->assertTrue($tokenUser->is($previousGuard->user()));
        $previousGuard->setUser($tokenUser);
        $token->delete();

        $guard = new SanctumGuard('sanctum', $provider, $this->app, []);

        $this->assertFalse($guard->hasUser());
        $this->assertNull($guard->user());
    }

    public function testAuthContextKeysIncludeOnlyDurableExplicitState(): void
    {
        $provider = $this->app->make('auth')->createUserProvider('users');
        $this->assertNotNull($provider);
        $guard = new SanctumGuard('sanctum', $provider, $this->app, []);
        RequestContext::set(Request::create('/', server: [
            'HTTP_AUTHORIZATION' => 'Bearer request-token',
        ]));

        $this->assertSame([
            (fn (): string => $this->getExplicitUserContextKey())->call($guard),
        ], $guard->getAuthContextKeys());
    }

    public function testEmptySessionGuardsIsTokenOnly(): void
    {
        $this->app->make('config')->set('auth.guards.sanctum.session_guards', []);

        $sessionUser = TestUser::create([
            'name' => 'Session User',
            'email' => 'session@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $this->app->make('auth')->guard('web')->setUser($sessionUser);

        $this->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        [$tokenUser, $token, $plainToken] = $this->createUserWithToken(plainTextToken: 'token-only');

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $tokenUser->id,
                'token_id' => $token->id,
            ]);
    }

    public function testMissingSessionGuardsThrowsInstructiveError(): void
    {
        $this->app->make('config')->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $this->app->make('auth')->forgetGuards();

        $this->expectInvalidSessionGuardsConfiguration();

        $this->app->make('auth')->guard('sanctum');
    }

    public function testNonArraySessionGuardsThrowsInstructiveError(): void
    {
        $this->app->make('config')->set('auth.guards.sanctum.session_guards', 'web');
        $this->app->make('auth')->forgetGuards();

        $this->expectInvalidSessionGuardsConfiguration();

        $this->app->make('auth')->guard('sanctum');
    }

    #[DataProvider('invalidSessionGuardsDataProvider')]
    public function testInvalidSessionGuardEntriesThrowInstructiveError(array $sessionGuards): void
    {
        $this->app->make('config')->set('auth.guards.sanctum.session_guards', $sessionGuards);
        $this->app->make('auth')->forgetGuards();

        $this->expectInvalidSessionGuardsConfiguration();

        $this->app->make('auth')->guard('sanctum');
    }

    public static function invalidSessionGuardsDataProvider(): array
    {
        return [
            [[123]],
            [['']],
        ];
    }

    public function testNonStatefulSessionGuardThrows(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.sanctum.session_guards', ['other-sanctum']);
        $config->set('auth.guards.other-sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => [],
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $this->app->make('auth')->forgetGuards();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Auth guard [sanctum] lists [other-sanctum] in session_guards, but that guard is not a stateful guard.');

        $this->withoutExceptionHandling()->getJson('/test/user');
    }

    public function testStatefulUserMustMatchProvider(): void
    {
        $this->createSanctumTestUsersTable();

        $config = $this->app->make('config');
        $config->set('auth.providers.admins', [
            'driver' => 'eloquent',
            'model' => SanctumTestUser::class,
            'cache' => [
                'enabled' => false,
                'store' => null,
                'ttl' => 300,
                'prefix' => EloquentUserProvider::DEFAULT_CACHE_PREFIX,
                'tags' => null,
            ],
        ]);
        $config->set('auth.guards.web.provider', 'admins');
        $this->app->make('auth')->forgetGuards();

        $sessionUser = SanctumTestUser::create([
            'name' => 'Session User',
            'email' => 'session@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $this->app->make('auth')->guard('web')->setUser($sessionUser);

        [$tokenUser, $token, $plainToken] = $this->createUserWithToken(plainTextToken: 'provider-match');

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $tokenUser->id,
                'token_id' => $token->id,
            ]);
    }

    public function testSecondListedSessionGuardIsTried(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.admin', [
            'driver' => 'session',
            'provider' => 'users',
            'passwords' => 'users',
            'password_timeout' => null,
            'remember' => null,
        ]);
        $config->set('auth.guards.sanctum.session_guards', ['admin', 'web']);
        $this->app->make('auth')->forgetGuards();

        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test-second@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $this->app->make('auth')->guard('web')->setUser($user);

        $this->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_class' => TransientToken::class,
            ]);
    }

    public function testNullUserFromStatefulGuardFallsThroughToLaterSessionGuard(): void
    {
        $auth = $this->app->make('auth');
        $auth->extend('null-stateful', fn () => new NullUserStatefulGuard);

        $config = $this->app->make('config');
        $config->set('auth.guards.null-stateful', [
            'driver' => 'null-stateful',
            'provider' => 'users',
        ]);
        $config->set('auth.guards.sanctum.session_guards', ['null-stateful', 'web']);
        $auth->forgetGuards();

        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test-null-stateful@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $auth->guard('web')->setUser($user);

        $this->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_class' => TransientToken::class,
            ]);
    }

    public function testNullUserFromStatefulGuardFallsThroughToBearerToken(): void
    {
        $auth = $this->app->make('auth');
        $auth->extend('null-stateful', fn () => new NullUserStatefulGuard);

        $config = $this->app->make('config');
        $config->set('auth.guards.null-stateful', [
            'driver' => 'null-stateful',
            'provider' => 'users',
        ]);
        $config->set('auth.guards.sanctum.session_guards', ['null-stateful']);
        $auth->forgetGuards();

        [$user, $token, $plainToken] = $this->createUserWithToken(plainTextToken: 'null-stateful-token');

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'token_id' => $token->id,
            ]);
    }

    public function testAuthenticationWithTokenFailsIfConfiguredExpirationHasPassed(): void
    {
        $this->app->make('config')->set('sanctum.expiration', 60);
        [$user, $token, $plainToken] = $this->createUserWithToken();
        $token->forceFill(['created_at' => now()->subMinutes(61)])->save();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testAuthenticationWithTokenFailsIfExpiresAtHasPassed(): void
    {
        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        $token = $user->tokens()->create([
            'name' => 'Test',
            'token' => hash('sha256', 'test'),
            'abilities' => ['*'],
            'expires_at' => now()->subMinutes(60),
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token->id . '|test',
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testAuthenticationWithBadTokenHashDoesNotUpdateLastUsedAt(): void
    {
        [$user, $token] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token->id . '|wrong',
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testProviderMismatchDoesNotUpdateLastUsedAt(): void
    {
        $this->createSanctumTestUsersTable();

        $user = SanctumTestUser::create([
            'name' => 'Other User',
            'email' => 'other@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $token = $user->tokens()->create([
            'name' => 'Other Token',
            'token' => hash('sha256', 'provider-mismatch'),
            'abilities' => ['*'],
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token->id . '|provider-mismatch',
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testMissingTokenableDoesNotUpdateLastUsedAt(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();
        $user->delete();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testTokenableWithoutApiTokensDoesNotUpdateLastUsedAt(): void
    {
        $this->app->make('config')->set('auth.providers.users.model', TokenlessUser::class);
        $this->app->make('auth')->forgetGuards();

        $user = TokenlessUser::create([
            'name' => 'Tokenless User',
            'email' => 'tokenless@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);
        $token = PersonalAccessToken::forceCreate([
            'tokenable_type' => TokenlessUser::class,
            'tokenable_id' => $user->getKey(),
            'name' => 'Tokenless Token',
            'token' => hash('sha256', 'tokenless'),
            'abilities' => ['*'],
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token->id . '|tokenless',
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testAuthenticationWithTokenSucceedsIfExpiresAtNotPassed(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        // Update token to have future expiration
        $token->update(['expires_at' => now()->addMinutes(60)]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'user_email' => $user->email,
                'token_id' => $token->id,
            ]);

        // Check that last_used_at was updated
        $response2 = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/last-used-at');

        $response2->assertOk();
        $data = $response2->json();
        $this->assertNotNull($data['last_used_at']);
    }

    public function testLastUsedAtIsTrackedWhenEnabled(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);

        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function testCancelledLastUsedAtUpdateDoesNotFailAuthentication(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        PersonalAccessToken::updating(static fn (): false => false);

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/last-used-at')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'last_used_at' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testLastUsedAtIsNotTrackedWhenDisabled(): void
    {
        $this->app->make('config')->set('sanctum.last_used_at', false);
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    #[DefineEnvironment('disableTokenCache')]
    public function testSuccessfulAuthenticationWritesLastUsedAtOnEachRequestWhenCachingIsDisabled(): void
    {
        $this->freezeTime();
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')->assertOk();

        $firstLastUsedAt = $token->fresh()->last_used_at;

        $this->travel(1)->second();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')->assertOk();

        $this->assertTrue($token->fresh()->last_used_at->isAfter($firstLastUsedAt));
    }

    public function testTokenAuthenticationDispatchesEvent(): void
    {
        $tokenAuthenticatedFired = false;
        $lastUsedAtDuringEvent = true;

        $this->app->make(Dispatcher::class)->listen(TokenAuthenticated::class, function (TokenAuthenticated $event) use (&$tokenAuthenticatedFired, &$lastUsedAtDuringEvent) {
            $tokenAuthenticatedFired = true;
            $lastUsedAtDuringEvent = $event->token->last_used_at;
        });

        [$user, $token, $plainToken] = $this->createUserWithToken();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);

        $this->assertTrue($tokenAuthenticatedFired, 'TokenAuthenticated event was not fired');
        $this->assertNull($lastUsedAtDuringEvent);
        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function testThrowingTokenAuthenticatedListenerDoesNotUpdateLastUsedAt(): void
    {
        $this->app->make(Dispatcher::class)->listen(
            TokenAuthenticated::class,
            static function (): never {
                throw new RuntimeException('Listener failed.');
            }
        );

        [$user, $token, $plainToken] = $this->createUserWithToken();
        $this->withoutExceptionHandling();

        try {
            $this->withHeaders([
                'Authorization' => 'Bearer ' . $plainToken,
            ])->getJson('/test/user');
            $this->fail('Expected listener exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Listener failed.', $exception->getMessage());
        }

        $this->assertNull($token->fresh()->last_used_at);
    }

    #[DefineEnvironment('useCustomTrackingPersonalAccessTokenModel')]
    public function testCustomTokenModelCanOverrideLastUsedAtUpdate(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user')
            ->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);

        $token = $token->fresh();

        $this->assertSame('Tracked by custom model', $token->name);
        $this->assertNull($token->last_used_at);
    }

    #[DataProvider('invalidTokenDataProvider')]
    public function testAuthenticationFailsWithInvalidTokenFormat(string $invalidToken): void
    {
        $headers = $invalidToken ? ['Authorization' => $invalidToken] : [];

        $response = $this->withHeaders($headers)->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);
    }

    public static function invalidTokenDataProvider(): array
    {
        return [
            [''],
            ['Bearer'],
            ['Bearer '],
            ['Bearer |test'],
            ['Bearer 1ABC|test'],
            ['Bearer 1ABC|'],
            ['Bearer 1,2|test'],
            ['InvalidBearer 1|test'],
            ['1|test'], // Missing Bearer prefix
        ];
    }

    public function testAuthenticationFailsIfCallbackReturnsFalse(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        // Set callback that returns false
        Sanctum::authenticateAccessTokensUsing(function ($accessToken, bool $isValid) {
            return false;
        });

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);

        $this->assertNull($token->fresh()->last_used_at);
    }

    public function testCopiedRequestsRecheckTheAuthenticationCallbackForTheSameToken(): void
    {
        [$user, , $plainToken] = $this->createUserWithToken();
        $hosts = [];
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid) use (&$hosts): bool {
            $hosts[] = $host = request()->getHost();

            return $isValid && $host === 'first.example';
        });
        RequestContext::set(Request::create('https://first.example/test/user', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $plainToken,
        ]));
        $this->assertSame($user->getKey(), auth('sanctum')->user()->getKey());

        $this->withToken($plainToken)->getJson('https://second.example/test/user')
            ->assertOk()->assertJson(['authenticated' => false, 'user_id' => null]);

        $this->assertSame(['first.example', 'second.example'], $hosts);
    }

    public function testAuthenticationWithCustomTokenHeader(): void
    {
        [$user, $token, $plainToken] = $this->createUserWithToken();

        // Set custom token retrieval callback
        Sanctum::getAccessTokenFromRequestUsing(function ($request) {
            return $request->header('X-Auth-Token');
        });

        // Define a route that uses the custom header
        Route::get('/test/custom-auth', function () {
            $user = auth('sanctum')->user();
            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
            ]);
        });

        $response = $this->withHeaders([
            'X-Auth-Token' => $plainToken,
        ])->getJson('/test/custom-auth');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
            ]);
    }

    public function testAuthenticationFailsWhenCustomHeaderNotPresent(): void
    {
        // Set custom token retrieval callback
        Sanctum::getAccessTokenFromRequestUsing(function ($request) {
            return $request->header('X-Auth-Token');
        });

        $response = $this->getJson('/test/user');

        $response->assertOk()
            ->assertJson([
                'authenticated' => false,
                'user_id' => null,
            ]);
    }

    public function testActingAsUserAuthentication(): void
    {
        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        // Use Sanctum::actingAs
        Sanctum::actingAs($user, ['read', 'write']);

        // Test route that checks abilities
        Route::get('/test/abilities', function () {
            $user = auth('sanctum')->user();
            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
                'can_read' => $user?->tokenCan('read'),
                'can_write' => $user?->tokenCan('write'),
                'can_delete' => $user?->tokenCan('delete'),
            ]);
        });

        $response = $this->getJson('/test/abilities');

        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'can_read' => true,
                'can_write' => true,
                'can_delete' => false,
            ]);
    }
}

class GuardTestServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the test service provider.
     */
    public function boot(): void
    {
        $model = $this->app->make('config')->get('sanctum.testing_personal_access_token_model');

        if (is_string($model)) {
            Sanctum::usePersonalAccessTokenModel($model);
        }
    }
}

class CustomTrackingPersonalAccessToken extends PersonalAccessToken
{
    public function updateLastUsedAt(): void
    {
        $this->forceFill(['name' => 'Tracked by custom model'])->save();
    }
}

class CustomLookupPersonalAccessToken extends PersonalAccessToken
{
    /**
     * Find the token instance matching the given token.
     */
    public static function findToken(string $token): ?static
    {
        return $token === 'custom-token' ? static::query()->first() : null;
    }
}

class NullUserStatefulGuard implements StatefulGuard
{
    public function attempt(array $credentials = [], bool $remember = false): bool
    {
        return false;
    }

    public function attemptWhen(array $credentials = [], array|callable|null $callbacks = null, bool $remember = false): bool
    {
        return false;
    }

    public function once(array $credentials = []): bool
    {
        return false;
    }

    public function login(Authenticatable $user, bool $remember = false): void
    {
    }

    public function loginUsingId(mixed $id, bool $remember = false): Authenticatable|false
    {
        return false;
    }

    public function onceUsingId(mixed $id): Authenticatable|false
    {
        return false;
    }

    public function viaRemember(): bool
    {
        return false;
    }

    public function getRecallerName(): string
    {
        return 'remember_test';
    }

    public function hashPasswordForCookie(?string $passwordHash): string
    {
        return (string) $passwordHash;
    }

    public function logout(): void
    {
    }

    public function logoutCurrentDevice(): void
    {
    }

    public function logoutOtherDevices(string $password): void
    {
    }

    public function authenticate(): Authenticatable
    {
        throw new AuthenticationException;
    }

    public function check(): bool
    {
        return true;
    }

    public function guest(): bool
    {
        return false;
    }

    public function user(): ?Authenticatable
    {
        return null;
    }

    public function id(): int|string|null
    {
        return null;
    }

    public function validate(array $credentials = []): bool
    {
        return false;
    }

    public function hasUser(): bool
    {
        return false;
    }

    public function setUser(Authenticatable $user): static
    {
        return $this;
    }

    public function forgetUser(): static
    {
        return $this;
    }

    public function getProvider(): ?UserProvider
    {
        return null;
    }
}

class TokenlessUser extends Model implements Authenticatable
{
    use AuthenticatableTrait;

    protected ?string $table = 'users';

    protected array $fillable = ['name', 'email', 'password'];
}
