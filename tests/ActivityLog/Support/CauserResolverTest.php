<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Facades\ActivityLog;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Auth\GenericUser;
use Hypervel\Support\Facades\Auth;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;
use RuntimeException;

class CauserResolverTest extends TestCase
{
    public function testCanResolveCurrentLoggedInUser(): void
    {
        $user = User::query()->firstOrFail();
        Auth::login($user);

        $causer = $this->resolver()->resolve();

        $this->assertInstanceOf(User::class, $causer);
        $this->assertSame($user->getKey(), $causer->getKey());
    }

    public function testReportsTheGuardWhenTheAuthenticatedUserIsNotAnEloquentModel(): void
    {
        Auth::login(new GenericUser([
            'id' => 1,
            'password' => null,
            'remember_token' => null,
        ]));

        $this->expectException(CouldNotLogActivity::class);
        $this->expectExceptionMessage(
            'The [web] auth guard returned [Hypervel\Auth\GenericUser]; activity causers must be Eloquent models.',
        );

        $this->resolver()->resolve();
    }

    public function testWillThrowAnExceptionIfItCannotResolveUserById(): void
    {
        $this->expectException(CouldNotLogActivity::class);

        $this->resolver()->resolve(9999);
    }

    public function testCanResolveUserFromPassedId(): void
    {
        $causer = $this->resolver()->resolve(1);

        $this->assertInstanceOf(User::class, $causer);
        $this->assertSame(1, $causer->getKey());
    }

    public function testWillResolveTheProvidedOverrideCallback(): void
    {
        $this->resolver()->resolveUsing(
            static fn (): Article => Article::query()->firstOrFail(),
        );

        $causer = $this->resolver()->resolve();

        $this->assertInstanceOf(Article::class, $causer);
        $this->assertSame(1, $causer->getKey());
    }

    public function testWillResolveAnyModel(): void
    {
        $article = Article::query()->firstOrFail();

        $causer = $this->resolver()->resolve($article);

        $this->assertInstanceOf(Article::class, $causer);
        $this->assertSame($article->getKey(), $causer->getKey());
    }

    public function testCanScopeACauserUsingWithCauser(): void
    {
        $user = User::query()->firstOrFail();
        $resolver = $this->resolver();

        $result = $resolver->withCauser(
            $user,
            static fn () => $resolver->resolve(),
        );

        $this->assertInstanceOf(User::class, $result);
        $this->assertSame($user->getKey(), $result->getKey());
    }

    public function testRestoresThePreviousCauserAfterWithCauser(): void
    {
        $first = User::query()->firstOrFail();
        $second = User::query()->findOrFail(2);
        $resolver = $this->resolver();

        $resolver->setCauser($first);

        $resolver->withCauser($second, function () use ($resolver, $second): void {
            $this->assertSame($second->getKey(), $resolver->resolve()?->getKey());
        });

        $this->assertSame($first->getKey(), $resolver->resolve()?->getKey());
    }

    public function testRestoresThePreviousCauserWhenWithCauserThrows(): void
    {
        $first = User::query()->firstOrFail();
        $second = User::query()->findOrFail(2);
        $resolver = $this->resolver();

        $resolver->setCauser($first);

        try {
            $resolver->withCauser($second, static function (): never {
                throw new RuntimeException('test');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('test', $exception->getMessage());
        }

        $this->assertSame($first->getKey(), $resolver->resolve()?->getKey());
    }

    public function testSetCauserTakesPriorityOverResolveUsing(): void
    {
        $user = User::query()->firstOrFail();
        $article = Article::query()->firstOrFail();
        $resolver = $this->resolver();

        $resolver->resolveUsing(static fn (): Article => $article);
        $resolver->setCauser($user);

        $causer = $resolver->resolve();

        $this->assertInstanceOf(User::class, $causer);
        $this->assertSame($user->getKey(), $causer->getKey());
    }

    public function testCanSetADefaultCauserViaTheFacade(): void
    {
        $user = User::query()->firstOrFail();

        ActivityLog::defaultCauser($user);

        activity()->log('test with default causer');

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
    }

    public function testCanScopeADefaultCauserViaTheFacadeWithACallback(): void
    {
        $user = User::query()->firstOrFail();

        ActivityLog::defaultCauser($user, static function (): void {
            activity()->log('scoped causer');
        });

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
    }

    public function testRestoresThePreviousCauserAfterTheFacadeCallback(): void
    {
        $first = User::query()->firstOrFail();
        $second = User::query()->findOrFail(2);

        ActivityLog::defaultCauser($first);

        ActivityLog::defaultCauser($second, static function (): void {
            activity()->log('inner');
        });

        activity()->log('outer');

        $activities = Activity::query()->orderBy('id')->get();

        $this->assertSame($second->getKey(), $activities[0]->causer?->getKey());
        $this->assertSame($first->getKey(), $activities[1]->causer?->getKey());
    }

    /**
     * Get the scoped causer resolver.
     */
    protected function resolver(): CauserResolver
    {
        return $this->app->make(CauserResolver::class);
    }
}
