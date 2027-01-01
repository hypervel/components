<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Closure;
use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Http\Middleware\TrustHosts;
use Hypervel\Routing\Middleware\ValidateSignature;
use Hypervel\Routing\Router;
use Hypervel\Support\Str;

use function array_any;
use function is_a;
use function is_string;
use function is_subclass_of;

#[DiagnosticMetadata(group: 'security', name: 'Trusted host is configured')]
final class ApplicationTrustedHostIsConfigured extends Diagnostic
{
    /**
     * @param Closure(): HttpKernel $httpKernel Resolved only when checked, because building the kernel registers its middleware on the router
     */
    public function __construct(
        private readonly Configured $configured,
        private readonly Router $router,
        private readonly Closure $httpKernel,
        private readonly EnvironmentMode $mode,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'configured' => 'Trusted hosts are configured.',
            'not-production' => 'Doctor only checks trusted hosts in production mode.',
            'not-required' => 'No password reset, email verification, or signed routes were found.',
            'not-configured' => Message::make(
                summary: 'Trusted hosts are not configured while using password reset, email verification, or signed URLs.',
                remediation: 'Make sure your web server only accepts your application\'s hostnames, or call $middleware->trustHosts() in bootstrap/app.php.',
            )->link(Link::docs('requests', 'configuring-trusted-hosts')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (! $this->mode->isProduction()) {
            return $this->skip('not-production');
        }

        if (! $this->usesPasswordReset() && ! $this->usesEmailVerification() && ! $this->usesSignedRoutes()) {
            return $this->skip('not-required');
        }

        if ($this->trustedHostsAreConfigured()) {
            return $this->pass('configured');
        }

        // Most hosts filter the Host header at the web server, which we cannot see, so this is a warning.
        return $this->warn('not-configured');
    }

    /**
     * Determine if the TrustHosts middleware is registered.
     *
     * Hypervel rejects every host when no pattern resolves, so registering it is enough.
     */
    private function trustedHostsAreConfigured(): bool
    {
        return array_any(
            ($this->httpKernel)()->getGlobalMiddleware(),
            static fn (mixed $middleware): bool => is_string($middleware) && is_a($middleware, TrustHosts::class, true),
        );
    }

    /**
     * Determine if the application registers a password reset route.
     */
    private function usesPasswordReset(): bool
    {
        return $this->router->has('password.reset');
    }

    /**
     * Determine if the user model opts in to email verification.
     */
    private function usesEmailVerification(): bool
    {
        $model = $this->configured->string('auth.providers.users.model');

        return $model !== null && is_subclass_of($model, MustVerifyEmail::class);
    }

    /**
     * Determine if any route validates URL signatures.
     */
    private function usesSignedRoutes(): bool
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
                if (is_string($middleware) && is_a(Str::before($middleware, ':'), ValidateSignature::class, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
