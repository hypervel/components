<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\Token;
use Hypervel\Oidc\UserResolver;
use Hypervel\Tests\Oidc\Fixtures\User;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class UserResolverTest extends TestCase
{
    use VerifiesDoubles;

    public function testUsesTheRecordedProviderAndReturnsTheIdentityCallbackResult(): void
    {
        $user = new User(['id' => 42]);
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveById')->with(42)->returns($user);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('createUserProvider')->with('staff')->returns($provider);
        $token = new Token(['provider' => 'staff', 'user_id' => 42]);

        $this->assertSame('result', (new UserResolver($auth))->withUser($token, function (User $resolved) use ($user): string {
            $this->assertSame($user, $resolved);

            return 'result';
        }));
    }

    #[TestWith([null, 42])]
    #[TestWith(['users', null])]
    public function testMissingRecordedIdentityDoesNotFallBackToAnotherProvider(?string $provider, ?int $userId): void
    {
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('createUserProvider')->never();
        $this->expectException(IdentityUnavailableException::class);

        (new UserResolver($auth))->withUser(new Token(['provider' => $provider, 'user_id' => $userId]), fn () => $this->fail('Unavailable identity reached the callback.'));
    }

    public function testDeletedUserCannotReachTheIdentityCallback(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveById')->with(42)->returns(null);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('createUserProvider')->with('users')->returns($provider);
        $this->expectException(IdentityUnavailableException::class);

        (new UserResolver($auth))->withUser(new Token(['provider' => 'users', 'user_id' => 42]), fn () => $this->fail('Unavailable identity reached the callback.'));
    }
}
