<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Closure;
use Hypervel\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Doctor\Diagnostics\ApplicationTrustedHostIsConfigured;
use Hypervel\Doctor\Results\Status;
use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Http\Middleware\TrustHosts;
use Hypervel\Routing\Middleware\ValidateSignature;
use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Doctor\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function array_values;
use function is_a;
use function is_string;

#[WithConfig('auth.providers.users.model', TrustedHostPlainUser::class)]
class ApplicationTrustedHostIsConfiguredTest extends TestCase
{
    /**
     * Start in production with no trusted hosts.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $kernel = $this->app->make(HttpKernel::class);
        $kernel->setGlobalMiddleware(array_values(array_filter(
            $kernel->getGlobalMiddleware(),
            static fn (mixed $middleware): bool => ! (is_string($middleware) && is_a($middleware, TrustHosts::class, true)),
        )));

        $this->app->detectEnvironment(fn (): string => 'production');
    }

    public function testSkipsOutsideProductionBecauseTrustedHostsAreNotCheckedThere(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        $this->addPasswordResetRoute();

        $result = $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check();

        $this->assertSame(Status::Skip, $result->status);
        $this->assertSame('Doctor only checks trusted hosts in production mode.', $result->summary);
    }

    public function testSkipsWhenNoPasswordResetEmailVerificationOrSignedRoutesExist(): void
    {
        $result = $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check();

        $this->assertSame(Status::Skip, $result->status);
        $this->assertSame('No password reset, email verification, or signed routes were found.', $result->summary);
    }

    public function testDoesNotTreatTheDefaultPasswordBrokerConfigAsPasswordResetUsage(): void
    {
        $this->assertNotNull(config('auth.passwords.users'));

        $this->assertSame(Status::Skip, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    public function testWarnsWhenAPasswordResetRouteExistsWithoutTrustedHosts(): void
    {
        $this->addPasswordResetRoute();

        $result = $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check();

        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('Trusted hosts are not configured while using password reset, email verification, or signed URLs.', $result->summary);
        $this->assertSame('https://hypervel.org/docs/requests#configuring-trusted-hosts', $result->links[0]->url);
    }

    public function testWarnsWhenTheUserModelImplementsMustVerifyEmail(): void
    {
        config(['auth.providers.users.model' => TrustedHostVerifiedUser::class]);

        $this->assertSame(Status::Warn, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    #[TestWith(['signed'], 'alias')]
    #[TestWith(['signed:relative'], 'relative alias')]
    #[TestWith([ValidateSignature::class], 'class')]
    #[TestWith([TrustedHostCustomValidateSignature::class], 'subclass')]
    #[TestWith(['signed-links'], 'group')]
    public function testWarnsWhenARouteUsesSignedMiddleware(string $middleware): void
    {
        Route::middlewareGroup('signed-links', ['signed']);
        Route::get('/signed', fn (): string => '')->middleware($middleware);

        $this->assertSame(Status::Warn, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    public function testIgnoresSignedMiddlewareTheRouteExcludes(): void
    {
        Route::get('/unsigned', fn (): string => '')->middleware('signed')->withoutMiddleware('signed');

        $this->assertSame(Status::Skip, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    #[DataProvider('trustedHosts')]
    public function testPassesWhenTrustedHostsAreConfigured(array|Closure $hosts): void
    {
        $this->addPasswordResetRoute();
        $this->enableTrustedHosts($hosts);

        $result = $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check();

        $this->assertSame(Status::Pass, $result->status);
        $this->assertSame('Trusted hosts are configured.', $result->summary);
    }

    /**
     * Supply trusted hosts as a list and as a callback.
     *
     * @return iterable<string, array{array<int, string>|Closure(): array<int, string>}>
     */
    public static function trustedHosts(): iterable
    {
        yield 'array' => [['example.com']];
        yield 'callable' => [fn (): array => ['example.com', 'another.com']];
    }

    public function testPassesWhenTheMiddlewareIsEnabledAndFallsBackToTheAppUrl(): void
    {
        $this->addPasswordResetRoute();
        config(['app.url' => 'https://example.com']);
        $this->enableTrustedHosts();

        $this->assertSame(Status::Pass, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    public function testPassesWhenASubclassOfTheTrustHostsMiddlewareIsRegistered(): void
    {
        $this->addPasswordResetRoute();
        $this->enableTrustedHosts(['example.com'], TrustedHostCustomTrustHosts::class);

        $this->assertSame(Status::Pass, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    public function testWarnsWhenHostsAreSetButTheMiddlewareIsNotRegistered(): void
    {
        $this->addPasswordResetRoute();
        TrustHosts::at(['example.com']);

        $this->assertSame(Status::Warn, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    public function testPassesWhenTheMiddlewareIsEnabledButNoHostPatternResolves(): void
    {
        $this->addPasswordResetRoute();
        config(['app.url' => '']);
        $this->enableTrustedHosts();

        $this->assertSame(Status::Pass, $this->app->makeTransient(ApplicationTrustedHostIsConfigured::class)->check()->status);
    }

    /**
     * Register the trusted hosts middleware.
     *
     * @param null|array<int, string>|Closure(): array<int, string> $hosts
     * @param class-string<TrustHosts> $middleware
     */
    private function enableTrustedHosts(array|Closure|null $hosts = null, string $middleware = TrustHosts::class): void
    {
        if ($hosts !== null) {
            TrustHosts::at($hosts);
        }

        $this->app->make(HttpKernel::class)->prependMiddleware($middleware);
    }

    /**
     * Register a password reset route.
     */
    private function addPasswordResetRoute(): void
    {
        Route::get('/reset/{token}', fn (): string => '')->name('password.reset');
        Route::getRoutes()->refreshNameLookups();
    }
}

class TrustedHostCustomTrustHosts extends TrustHosts
{
}

class TrustedHostCustomValidateSignature extends ValidateSignature
{
}

class TrustedHostPlainUser extends Authenticatable
{
}

class TrustedHostVerifiedUser extends Authenticatable implements MustVerifyEmail
{
    use MustVerifyEmailTrait;
}
