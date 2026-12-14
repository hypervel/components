<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Http\Controllers;

use Hypervel\Auth\AuthManager;
use Hypervel\Auth\PasswordConfirmation;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\Contracts\LoggedOutResponse;
use Hypervel\Oidc\Contracts\LogoutViewResponse;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\LogoutRequestValidator;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Support\Facades\Date;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

use function array_flip;
use function array_intersect_key;
use function http_build_query;
use function str_contains;

class LogoutController
{
    /**
     * Coordinate relying-party logout with the approving guard's browser session.
     */
    public function __construct(
        protected LogoutRequestValidator $requests,
        protected AuthManager $auth,
        protected Repository $config,
        protected BrowserSession $browsers,
        protected SubjectGenerator $subjects,
        protected UrlGenerator $urls,
        protected Container $container,
        protected LoggedOutResponse $loggedOut,
    ) {
    }

    /**
     * Allow cross-site form initiation without relying on cookies on that POST.
     */
    public function store(Request $request): Response
    {
        try {
            $parameters = array_intersect_key(RequestParameters::fromForm($request), array_flip(LogoutRequestValidator::PARAMETERS));

            return new RedirectResponse($this->urls->route('oidc.logout') . '?' . RequestParameters::toQuery($parameters), 303, [
                'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
            ]);
        } catch (OAuthServerException $exception) {
            return new JsonResponse($exception->getPayload(), 400, ['Cache-Control' => 'no-store']);
        }
    }

    /**
     * End a bound session or present the application's logout confirmation.
     */
    public function show(Request $request): Response
    {
        return $this->respond($request, false);
    }

    /**
     * Complete the browser's CSRF-protected logout decision.
     */
    public function confirm(Request $request): Response
    {
        return $this->respond($request, true);
    }

    /**
     * Revalidate each decision without introducing a second pending interaction store.
     */
    protected function respond(Request $request, bool $confirmed): Response
    {
        $parameters = [];
        $error = null;

        try {
            $parameters = array_intersect_key(RequestParameters::fromRequest($request), array_flip(LogoutRequestValidator::PARAMETERS));
            $validated = $this->requests->validate($parameters);
        } catch (OAuthServerException $exception) {
            $error = $exception->getErrorType();
            $validated = ['client' => null, 'hint' => null, 'redirect_uri' => null];
        }

        $guardName = $this->config->nullableString('passport.guard') ?? $this->auth->getDefaultDriver();
        $guard = $this->auth->guard($guardName);

        if (! $guard instanceof StatefulGuard) {
            throw new LogicException('OpenID logout requires a stateful approving guard.');
        }

        $user = $guard->user();
        $browser = $this->browsers->get($guardName);
        $hint = $validated['hint'];
        $matches = $hint !== null && $browser !== null && $browser['expires_at'] > Date::now()->unix()
            && $hint->claims()->get('sid') === $this->browsers->sessionId($browser['id'], $hint->claims()->get('iss'), $hint->claims()->get('aud')[0]);

        if ($matches && $user !== null) {
            $provider = $this->auth->getUserProviderName($guardName);
            $matches = $user instanceof OidcAuthenticatable && $provider !== null && $validated['client'] !== null
                && $browser['provider'] === $provider && $browser['user_id'] === (string) $user->getAuthIdentifier()
                && $hint->claims()->get('sub') === $this->subjects->generate($user, $provider, $validated['client'], $hint->claims()->get('iss'));
        }

        if ($user !== null && ! $confirmed && ! $matches) {
            if (! $this->container->bound(LogoutViewResponse::class)) {
                throw new LogicException('Register a logout confirmation view with Oidc::logoutView().');
            }

            $response = $this->container->make(LogoutViewResponse::class)->withParameters([
                'user' => $user, 'client' => $validated['client'], 'parameters' => $parameters,
                'error' => $error, 'request' => $request,
            ])->toResponse($request);
        } else {
            if ($user !== null || $matches) {
                $this->browsers->end($guardName);
                $guard->logout();
                $request->session()->forget(PasswordConfirmation::sessionKey($guardName));
                // Rotate the shared session identifier and CSRF token without logging out unrelated guards.
                $request->session()->regenerate(true);
            }

            $redirect = $validated['redirect_uri'];

            if ($redirect !== null) {
                if (isset($parameters['state'])) {
                    $redirect .= (str_contains($redirect, '?') ? '&' : '?') . http_build_query(['state' => $parameters['state']]);
                }

                $response = new RedirectResponse($redirect);
            } else {
                $response = $this->loggedOut->toResponse($request);
            }
        }

        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
