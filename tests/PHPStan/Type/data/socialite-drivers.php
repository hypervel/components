<?php

declare(strict_types=1);

namespace SocialiteDrivers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Socialite\AbstractProvider;
use Hypervel\Socialite\Contracts\Factory;
use Hypervel\Socialite\Contracts\Provider;
use Hypervel\Socialite\Contracts\User as UserContract;
use Hypervel\Socialite\Socialite;
use Hypervel\Socialite\SocialiteManager;
use Hypervel\Socialite\Testing\SocialiteFake;
use Hypervel\Socialite\Two\GithubProvider;
use Hypervel\Socialite\Two\LinkedInOpenIdProvider;
use Hypervel\Socialite\Two\SlackProvider;
use Hypervel\Socialite\Two\User;

use function PHPStan\Testing\assertType;

class SamlProvider extends AbstractProvider implements Provider
{
    public function redirect(): RedirectResponse
    {
        return new RedirectResponse('https://idp.example.com/sso');
    }

    public function user(): UserContract
    {
        return new User;
    }
}

class TenantSocialiteManager extends SocialiteManager
{
}

function test(
    Factory $factory,
    SocialiteManager $manager,
    TenantSocialiteManager $tenantManager,
    SocialiteFake $fake,
    string $driver,
): void {
    // Built-in drivers (plain and hyphenated) resolve through the facade, Factory, SocialiteManager and with().
    assertType(GithubProvider::class, Socialite::driver('github'));
    assertType(LinkedInOpenIdProvider::class, Socialite::driver('linkedin-openid'));
    assertType(GithubProvider::class, Socialite::with('github'));
    assertType(GithubProvider::class, $factory->driver('github'));
    assertType(GithubProvider::class, $manager->driver('github'));
    assertType(GithubProvider::class, $manager->with('github'));

    // Chained documented provider methods and OAuth2 user types work without casts.
    assertType(User::class, Socialite::driver('github')->stateless()->user());
    assertType(SlackProvider::class, Socialite::driver('slack')->asBotUser());

    // Custom extend() drivers use their declared return type; untyped creators keep Provider.
    assertType(SamlProvider::class, Socialite::driver('saml'));
    assertType(Provider::class, Socialite::driver('untyped'));

    // Unknown, dynamic or omitted drivers keep Provider.
    assertType(Provider::class, Socialite::driver('missing'));
    assertType(Provider::class, Socialite::driver($driver));
    assertType(Provider::class, Socialite::driver());

    // SocialiteFake and unbound manager subclasses resolve drivers in their own way.
    assertType(Provider::class, $fake->driver('github'));
    assertType(Provider::class, $tenantManager->driver('github'));
}
