<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Closure;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Hypervel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Session\Store;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Fortify\Fixtures\Admin;
use Hypervel\Tests\Fortify\Fixtures\UserWithTwoFactor;
use Hypervel\Validation\ValidationException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NullSessionHandler;

use function json_encode;
use function touch;

class TwoFactorLoginRequestTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create fixture tables after refreshing the database.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        $this->createAuthenticatableTable('users');
        $this->createAuthenticatableTable('admins');
    }

    public function testChallengedUserMustUseTheGuardThatStartedTheChallenge(): void
    {
        UserWithTwoFactor::forceCreate([
            'id' => 1,
            'email' => 'user@example.test',
        ]);

        Admin::forceCreate([
            'id' => 1,
            'email' => 'admin@example.test',
        ]);

        $request = TwoFactorLoginRequest::create('/two-factor-challenge', 'POST');
        $request->setHypervelSession($session = new Store('fortify', new NullSessionHandler));

        $session->put([
            'login.id' => 1,
            'login.guard' => 'admin',
            'login.remember' => true,
        ]);

        /** @var AuthFactory $auth */
        $auth = $this->app->make(AuthFactory::class);

        $auth->shouldUse('web');
        $this->assertFalse($request->hasChallengedUser());

        $auth->shouldUse('admin');
        $this->assertTrue($request->hasChallengedUser());
        $this->assertInstanceOf(Admin::class, $request->challengedUser());
    }

    #[TestWith(['hasChallengedUser'])]
    #[TestWith(['challengedUser'])]
    public function testChallengeRejectsAReadOnlyConnection(string $method): void
    {
        $request = TwoFactorLoginRequest::create('/two-factor-challenge', 'POST');
        $request->setHypervelSession($session = new Store('fortify', new NullSessionHandler));
        $session->put(['login.id' => 1, 'login.guard' => 'web']);
        $this->app->make(AuthFactory::class)->shouldUse('web');

        // In-memory SQLite shares one connection across both roles.
        $file = ParallelTesting::tempDir('fortify-challenge.sqlite');
        touch($file);
        try {
            config(['database.connections.challenge' => ['driver' => 'sqlite', 'database' => $file]]);
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('[challenge::read] cannot be used here');
            DB::usingConnection('challenge::read', fn () => $request->{$method}());
        } finally {
            DB::purge('challenge::read');
            unlink($file);
        }
    }

    public function testBothChallengeChecksIgnoreADeletedUserOnTheReplica(): void
    {
        config(['database.connections.challenge' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::usingConnection('challenge', function (): void {
            $connection = DB::connection();
            $connection->statement('create table users (id integer primary key)');
            $reader = new PDO('sqlite::memory:');
            $reader->exec('create table users (id integer primary key)');
            $reader->exec('insert into users values (1)');
            $connection->setReadPdo($reader);
            $this->assertTrue($connection->table('users')->where('id', 1)->exists());

            $request = TwoFactorLoginRequest::create('/two-factor-challenge', 'POST');
            $request->setHypervelSession($session = new Store('fortify', new NullSessionHandler));
            $session->put(['login.id' => 1, 'login.guard' => 'web']);
            $this->assertFalse($request->hasChallengedUser());
            $this->expectException(ValidationException::class);
            $request->challengedUser();
        });
    }

    public function testTwoFactorChallengeStoresPrimaryKeyWhenAuthIdentifierDiffers(): void
    {
        config(['auth.providers.users.model' => AlternateIdentifierUser::class]);

        $this->createAuthenticatableTable('alternate_identifier_users');

        $user = AlternateIdentifierUser::forceCreate([
            'id' => 42,
            'email' => 'alternate@example.test',
        ]);

        $request = Request::create('/login', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setHypervelSession($session = new Store('fortify', new NullSessionHandler));

        $action = new TwoFactorChallengeWriter(
            $this->app->make(LoginRateLimiter::class),
            $this->app->make(Config::class),
        );

        $action->challenge($request, $user);

        $this->assertSame(42, $session->get('login.id'));

        $challengeRequest = TwoFactorLoginRequest::create('/two-factor-challenge', 'POST');
        $challengeRequest->setHypervelSession($session);

        /** @var AuthFactory $auth */
        $auth = $this->app->make(AuthFactory::class);
        $auth->shouldUse('web');

        $this->assertTrue($challengeRequest->hasChallengedUser());
        $this->assertTrue($challengeRequest->challengedUser()->is($user));
    }

    public function testValidRecoveryCodeIsAReadOnlyCheck(): void
    {
        config(['auth.providers.users.model' => UserWithTwoFactor::class]);

        $user = UserWithTwoFactor::forceCreate([
            'id' => 1,
            'email' => 'user@example.test',
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code'], JSON_THROW_ON_ERROR)),
        ]);

        $request = TwoFactorLoginRequest::create('/two-factor-challenge', 'POST', [
            'recovery_code' => 'valid-code',
        ]);
        $request->setHypervelSession($session = new Store('fortify', new NullSessionHandler));

        $session->put([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => true,
        ]);

        $this->assertSame('valid-code', $request->validRecoveryCode());
        $this->assertSame($user->id, $session->get('login.id'));
        $this->assertSame('web', $session->get('login.guard'));
        $this->assertContains('valid-code', $user->fresh()->recoveryCodes());
    }

    /**
     * Create a minimal authenticatable fixture table.
     */
    private function createAuthenticatableTable(string $table): void
    {
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }
}

class AlternateIdentifierUser extends UserWithTwoFactor
{
    protected ?string $table = 'alternate_identifier_users';

    public function getAuthIdentifierName(): string
    {
        return 'email';
    }
}

class TwoFactorChallengeWriter extends RedirectIfTwoFactorAuthenticatable
{
    public function challenge(Request $request, Authenticatable&Model $user): Response
    {
        return $this->twoFactorChallengeResponse($request, $user);
    }

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
