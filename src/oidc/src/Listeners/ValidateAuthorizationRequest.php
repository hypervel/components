<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Auth\AuthManager;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\AuthorizationRequestValidator;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Events\AuthorizationRequestValidated;
use Hypervel\Passport\ServerFactory;
use Hypervel\Support\Facades\Date;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;

use function array_any;

class ValidateAuthorizationRequest
{
    /**
     * Apply identity requirements through Passport's existing browser interactions.
     */
    public function __construct(
        protected AuthorizationRequestValidator $requests,
        protected ClientRepository $clients,
        protected ServerFactory $servers,
        protected AuthManager $auth,
        protected Repository $config,
        protected AuthenticationContext $context,
        protected SubjectGenerator $subjects,
        protected ClaimResolver $claims,
    ) {
    }

    /**
     * Validate protocol syntax for PAR and require browser authentication only at authorization.
     */
    public function handle(AuthorizationRequestValidated $event): void
    {
        if (! array_any($event->authorizationRequest->getScopes(), static fn (ScopeEntityInterface $scope): bool => $scope->getIdentifier() === 'openid')) {
            return;
        }

        $client = $this->clients->findActive($event->authorizationRequest->getClient()->getIdentifier())
            ?? throw OAuthServerException::unauthorizedClient();
        $request = $this->requests->validate($event->parameters, $client);
        $issuer = $this->servers->settings()->issuer
            ?? throw new LogicException('OpenID Connect requires an authorization server issuer.');

        if ($event->request->routeIs('passport.par')) {
            return;
        }

        $guard = $this->config->nullableString('passport.guard') ?? $this->auth->getDefaultDriver();
        $provider = $this->auth->getUserProviderName($guard)
            ?? throw new LogicException('OpenID Connect requires an approving guard with a user provider.');
        $this->context->setRequestedAuthentication($request['acr_values'], $request['login_hint']);
        $event->request->attributes->set('oidc.authorization', $request);
        $user = $this->auth->guard($guard)->user();

        if ($user === null) {
            return;
        }

        if (! $user instanceof OidcAuthenticatable) {
            throw new LogicException('OpenID Connect users must implement OidcAuthenticatable.');
        }

        $subject = $this->subjects->generate($user, $provider, $client, $issuer);
        $requestedSubject = $request['claims']['id_token']['sub'] ?? [];

        if (($request['hint_sub'] !== null && $request['hint_sub'] !== $subject)
            || ! $this->claims->matches($subject, $requestedSubject)) {
            $event->prompts[] = 'select_account';
        }

        $evidence = $this->context->evidence($guard);
        $time = $evidence['auth_time'] ?? null;
        $maxAge = $request['max_age'];
        $requiresTime = $client->getAttribute('require_auth_time') || ($request['claims']['id_token']['auth_time']['essential'] ?? false);
        $acr = $request['claims']['id_token']['acr'] ?? [];

        if ($maxAge === 0 || ($maxAge !== null && ($time === null || Date::now()->unix() - $time > $maxAge))
            || ($requiresTime && $time === null)
            || (($acr['essential'] ?? false) && (($evidence['acr'] ?? null) === null || ! $this->claims->matches($evidence['acr'], $acr)))) {
            $event->prompts[] = 'login';
        }
    }
}
