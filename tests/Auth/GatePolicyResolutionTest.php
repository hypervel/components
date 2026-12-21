<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth\GatePolicyResolutionTest;

use Hypervel\Auth\Access\Events\GateEvaluated;
use Hypervel\Auth\Access\Gate as AccessGate;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Attributes\UsePolicy;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Gate;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Models\Invoice;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post as BlogPost;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Policies\PostPolicy as BlogPostPolicy;
use Hypervel\Tests\Integration\Auth\Fixtures\AuthTestUser;
use Hypervel\Tests\Integration\Auth\Fixtures\Models\AuthTestUser as ModelAuthTestUser;
use Hypervel\Tests\Integration\Auth\Fixtures\Models\Nested\SubTestUser;
use Hypervel\Tests\Integration\Auth\Fixtures\Models\Nested\TopTestUser;
use Hypervel\Tests\Integration\Auth\Fixtures\Models\Policies\Nested\SubTestUserPolicy;
use Hypervel\Tests\Integration\Auth\Fixtures\Policies\AuthTestUserPolicy;
use Hypervel\Tests\Integration\Auth\Fixtures\Policies\Nested\TopTestUserPolicy;

use function class_alias;
use function class_exists;
use function str_replace;
use function strtolower;

class GatePolicyResolutionTest extends TestCase
{
    public function testGateEvaluationEventIsFired(): void
    {
        Event::fake();

        Gate::check('foo');

        Event::assertDispatched(GateEvaluated::class);
    }

    public function testPolicyCanBeGuessedUsingClassConventions(): void
    {
        $this->assertInstanceOf(
            AuthTestUserPolicy::class,
            Gate::getPolicyFor(AuthTestUser::class)
        );

        $this->assertInstanceOf(
            AuthTestUserPolicy::class,
            Gate::getPolicyFor(ModelAuthTestUser::class)
        );

        $this->assertNull(
            Gate::getPolicyFor(static::class)
        );
    }

    public function testGuessedPoliciesReuseTheDeclaredClassBinding(): void
    {
        $policy = new AuthTestUserPolicy;
        $this->app->instance(AuthTestUserPolicy::class, $policy);

        foreach ([
            ModelAuthTestUser::class,
            strtolower(ModelAuthTestUser::class),
            '\\' . ModelAuthTestUser::class,
            str_replace('Models\AuthTestUser', 'Unmapped\aUtHtEsTuSeR', ModelAuthTestUser::class),
        ] as $class) {
            $this->assertSame($policy, Gate::getPolicyFor($class));
        }
    }

    public function testGuessedPolicyAliasesHonorContainerExtenders(): void
    {
        $alias = __NAMESPACE__ . '\ConfiguredPolicyAlias';

        if (! class_exists($alias, false)) {
            class_alias(AuthTestUserPolicy::class, $alias);
        }

        $policy = new AuthTestUserPolicy;
        $this->app->extend($alias, fn (): AuthTestUserPolicy => $policy);
        Gate::guessPolicyNamesUsing(fn (): string => $alias);

        $this->assertSame($policy, Gate::getPolicyFor(ModelAuthTestUser::class));
    }

    public function testPolicyCacheDoesNotRetainAlternativeClassSpellings(): void
    {
        $received = [];
        Gate::guessPolicyNamesUsing(function (string $class) use (&$received): string {
            $received[] = $class;

            return $class === ModelAuthTestUser::class ? PostPolicy::class : AudioPostPolicy::class;
        });

        $variant = strtolower(ModelAuthTestUser::class);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->assertInstanceOf(PostPolicy::class, Gate::getPolicyFor(ModelAuthTestUser::class));
            $this->assertInstanceOf(AudioPostPolicy::class, Gate::getPolicyFor($variant));
        }

        $this->assertSame([ModelAuthTestUser::class, $variant, $variant], $received);
    }

    public function testPolicyCanBeGuessedForParallelClassHierarchies(): void
    {
        $this->assertInstanceOf(
            TopTestUserPolicy::class,
            Gate::getPolicyFor(TopTestUser::class)
        );

        $this->assertInstanceOf(
            SubTestUserPolicy::class,
            Gate::getPolicyFor(SubTestUser::class)
        );
    }

    public function testPolicyCanBeGuessedUsingCallback(): void
    {
        Gate::guessPolicyNamesUsing(function () {
            return AuthTestUserPolicy::class;
        });

        $this->assertInstanceOf(
            AuthTestUserPolicy::class,
            Gate::getPolicyFor(AuthTestUser::class)
        );
    }

    public function testPolicyCanBeGuessedMultipleTimes(): void
    {
        Gate::guessPolicyNamesUsing(function () {
            return [
                'App\Policies\TestUserPolicy',
                AuthTestUserPolicy::class,
            ];
        });

        $this->assertInstanceOf(
            AuthTestUserPolicy::class,
            Gate::getPolicyFor(AuthTestUser::class)
        );
    }

    public function testPolicyIsGuessedInsideTheModuleOfTheClass(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());

        $this->assertInstanceOf(BlogPostPolicy::class, Gate::getPolicyFor(BlogPost::class));
    }

    public function testModuleClassIsNotGivenAPolicyFromAboveItsModule(): void
    {
        $this->aliasPolicyAboveTheModules();

        // Without a module registry the guess reaches above the module, as it does in Laravel.
        $gate = new AccessGate(new Container, fn () => null);
        $this->assertInstanceOf(AuthTestUserPolicy::class, $gate->getPolicyFor(Invoice::class));

        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());

        $this->assertNull(Gate::getPolicyFor(Invoice::class));
    }

    public function testPolicyGuessCallbackStillAppliesToModuleClasses(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());

        Gate::guessPolicyNamesUsing(fn () => AuthTestUserPolicy::class);

        $this->assertInstanceOf(AuthTestUserPolicy::class, Gate::getPolicyFor(Invoice::class));
    }

    public function testPolicyCanBeGivenByAttribute(): void
    {
        Gate::guessPolicyNamesUsing(fn () => [AuthTestUserPolicy::class]);

        $this->assertInstanceOf(PostPolicy::class, Gate::getPolicyFor(Post::class));
    }

    public function testPolicyGivenByAttributeIsInheritedByChildClasses(): void
    {
        $this->assertInstanceOf(PostPolicy::class, Gate::getPolicyFor(ChildPost::class));
        $this->assertInstanceOf(PostPolicy::class, Gate::getPolicyFor(GrandchildPost::class));
    }

    public function testPolicyGivenByAttributeOnChildClassOverridesParentAttribute(): void
    {
        $this->assertInstanceOf(AudioPostPolicy::class, Gate::getPolicyFor(AudioPost::class));
    }

    public function testRegisteredPolicyTakesPrecedenceOverInheritedAttribute(): void
    {
        Gate::policy(ChildPost::class, AudioPostPolicy::class);

        $this->assertInstanceOf(AudioPostPolicy::class, Gate::getPolicyFor(ChildPost::class));
    }

    public function testGuessedPolicyTakesPrecedenceOverInheritedAttribute(): void
    {
        Gate::guessPolicyNamesUsing(fn () => [AuthTestUserPolicy::class]);

        $this->assertInstanceOf(AuthTestUserPolicy::class, Gate::getPolicyFor(ChildPost::class));
    }

    /**
     * Give the namespace above the fixture modules a policy named after the billing module's Invoice model.
     */
    private function aliasPolicyAboveTheModules(): void
    {
        $alias = 'Hypervel\Tests\Foundation\Fixtures\Modules\Policies\InvoicePolicy';

        if (! class_exists($alias, false)) {
            class_alias(AuthTestUserPolicy::class, $alias);
        }
    }
}

#[UsePolicy(PostPolicy::class)]
class Post extends Model
{
}

class ChildPost extends Post
{
}

class GrandchildPost extends ChildPost
{
}

#[UsePolicy(AudioPostPolicy::class)]
class AudioPost extends Post
{
}

class PostPolicy
{
}

class AudioPostPolicy
{
}
