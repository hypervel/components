<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Routing\Router;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Tests\Sanctum\Fixtures\TestUser;

use function hash;
use function password_hash;

class SimpleGuardTest extends DatabaseTestCase
{
    /**
     * Register the authentication endpoint for each application.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->get('/test-sanctum-auth', function () {
            $user = auth('sanctum')->user();
            return response()->json([
                'authenticated' => $user !== null,
                'user_id' => $user?->id,
                'user_email' => $user?->email,
                'token_id' => $user?->currentAccessToken()?->id,
            ]);
        });
    }

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            SanctumServiceProvider::class,
        ];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'auth.guards.sanctum' => [
                'driver' => 'sanctum',
                'provider' => 'users',
                'session_guards' => ['web'],
                'passwords' => null,
                'password_timeout' => null,
            ],
            'auth.providers.users.model' => TestUser::class,
            'auth.providers.users.driver' => 'eloquent',
        ]);
    }

    public function testAuthenticationWithTokenIfNoSessionPresent(): void
    {
        // Create a user
        $user = TestUser::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
        ]);

        // Create token using relationship
        $token = $user->tokens()->create([
            'name' => 'Test Token',
            'token' => hash('sha256', 'test'),
            'abilities' => ['*'],
        ]);

        $plainToken = $token->id . '|test';

        // Make request with authorization header
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $plainToken,
        ])->getJson('/test-sanctum-auth');

        // Assert the response
        $response->assertOk()
            ->assertJson([
                'authenticated' => true,
                'user_id' => $user->id,
                'user_email' => $user->email,
                'token_id' => $token->id,
            ]);
    }
}
