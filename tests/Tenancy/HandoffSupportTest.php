<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\AuthManager;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Support\RelativePathValidator;
use Hypervel\Tenancy\Support\StatefulGuardResolver;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class HandoffSupportTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the guard resolver returns the configured stateful tuple.
     */
    public function testResolvesStatefulGuardAndProvider(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('nullableArray')
            ->with('auth.guards.web', null)
            ->returns(['driver' => 'session', 'provider' => 'users']);
        $guard = Double::for(StatefulGuard::class)->strict();
        $users = Double::for(UserProvider::class)->strict();
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('guard')->with('web')->returns($guard);
        $auth->expects('createUserProvider')
            ->with('users')
            ->returns($users);

        $this->assertSame(
            [
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ],
            (new StatefulGuardResolver($auth, $config))->resolve(
                'web',
                'users',
            ),
        );
    }

    /**
     * Assert a stored provider mismatch is rejected before guard resolution.
     */
    public function testRejectsUnexpectedProviderWithoutResolvingGuard(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('nullableArray')
            ->with('auth.guards.web', null)
            ->returns(['driver' => 'session', 'provider' => 'members']);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('guard')->never();
        $auth->expects('createUserProvider')->never();

        $this->assertNull(
            (new StatefulGuardResolver($auth, $config))->resolve(
                'web',
                'users',
            ),
        );
    }

    /**
     * Assert malformed guard configuration is rejected before resolution.
     */
    public function testRejectsMissingGuardDriverWithoutResolvingGuard(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('nullableArray')
            ->with('auth.guards.web', null)
            ->returns(['provider' => 'users']);
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('guard')->never();
        $auth->expects('createUserProvider')->never();

        $this->assertNull(
            (new StatefulGuardResolver($auth, $config))->resolve('web'),
        );
    }

    /**
     * Assert root-relative paths preserve their exact safe spelling.
     */
    public function testValidatesRootRelativePaths(): void
    {
        $validator = new RelativePathValidator;

        $this->assertSame('/', $validator->validate(null));
        $this->assertSame(
            '/billing?tab=invoices#latest',
            $validator->validate('/billing?tab=invoices#latest'),
        );
    }

    /**
     * Assert unsafe redirect paths are rejected.
     */
    #[DataProvider('invalidPaths')]
    public function testRejectsUnsafePaths(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RelativePathValidator)->validate($path);
    }

    /**
     * Provide unsafe redirect paths.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['dashboard'];
        yield 'scheme relative' => ['//evil.example'];
        yield 'backslash' => ['/safe\evil'];
        yield 'control character' => ["/safe\nevil"];
    }
}
