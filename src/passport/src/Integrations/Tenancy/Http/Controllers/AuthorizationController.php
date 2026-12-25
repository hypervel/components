<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Http\Controllers;

use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Passport\AuthorizationRequestResolver;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\Controllers\HandlesOAuthErrors;
use Hypervel\Passport\Http\Middleware\SetAuthorizationResponseHeaders;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Passport\PushedAuthorizationRequestRepository;
use Hypervel\Routing\Attributes\Controllers\Middleware;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionFailureHandler;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

use function explode;
use function in_array;
use function trim;

#[Middleware(SetAuthorizationResponseHeaders::class)]
class AuthorizationController
{
    use HandlesOAuthErrors;

    /**
     * Create the shared-server authorization entry point.
     */
    public function __construct(
        protected AuthorizationRequestResolver $authorizations,
        protected PushedAuthorizationRequestRepository $pushed,
        protected ClientRepository $clients,
        protected TenantRepository $tenants,
        protected DomainRoleRegistry $roles,
        protected ResolutionFailureHandler $failures,
        protected UrlGenerator $urls,
        protected TenantUrlGenerator $tenantUrls,
    ) {
    }

    /**
     * Validate a request before directing the browser to its tenant's authorization flow.
     */
    public function __invoke(Request $request, ServerRequestInterface $psrRequest, string $role): mixed
    {
        if ($this->roles->get($role)->resolver !== 'path') {
            throw MisconfigurationException::because(
                "The shared authorization entry requires a path-resolved browser role [{$role}]. Keep tenant browser interactions on the shared login host.",
            );
        }

        $parameters = $this->withErrorHandling(fn (): array => $request->isMethod('POST')
            ? RequestParameters::fromForm($request)
            : RequestParameters::fromRequest($request));
        $forward = $parameters;

        if (isset($parameters['request_uri']) && $this->pushed->isPushedRequestUri($parameters['request_uri'])) {
            $pushed = $this->withErrorHandling(function () use ($parameters) {
                if (! isset($parameters['client_id'])) {
                    throw OAuthServerException::invalidRequest('client_id');
                }

                $record = $this->pushed->find($parameters['request_uri'], $parameters['client_id']);

                if ($record === null) {
                    throw new OAuthServerException('The pushed authorization request is invalid or expired.', 9, 'invalid_request_uri', 400);
                }

                return $record;
            });
            $authorization = $this->authorizations->resolve([
                ...$pushed->only(['client_id', 'registration_id', 'parameters', 'scopes', 'redirect_uri']), 'pushed' => true,
            ], $psrRequest);
            // @phpstan-ignore offsetAccess.notFound (the pushed request lookup above required the client ID)
            $forward = ['client_id' => $parameters['client_id'], 'request_uri' => $parameters['request_uri']];
            $parameters = [...$pushed->parameters, 'redirect_uri' => $pushed->redirect_uri];
        } else {
            $authorization = $this->authorizations->validate($psrRequest->withMethod('GET')->withQueryParams($parameters));
        }

        $client = $this->clients->findActive($authorization->getClient()->getIdentifier());

        if ($client === null) {
            return $this->authorizations->error(OAuthServerException::invalidClient($psrRequest), $parameters);
        }

        $owner = $client::hasGlobalScope(TenantCredentialScope::class) ? $client->getAttribute('tenant_id') : null;
        $tenant = $owner === null ? null : $this->tenants->findByKey($owner);

        if (($owner !== null && $tenant === null)
            || ($tenant !== null && (! $tenant->isActive() || $tenant->isLandlord()))) {
            return $this->authorizations->error(OAuthServerException::accessDenied(), $parameters);
        }

        if ($tenant === null) {
            if (in_array('none', explode(' ', trim($parameters['prompt'] ?? '')), true)) {
                return $this->authorizations->error(new OAuthServerException(
                    'Select an organization to continue.',
                    9,
                    'interaction_required',
                    400,
                ), $parameters);
            }

            // Cross-site protocol forms need a top-level GET before an application renders a session-backed chooser.
            if ($request->isMethod('POST')) {
                return new RedirectResponse($this->urls->route('passport.authorizations.authorize')
                    . '?' . RequestParameters::toQuery($forward), 303);
            }

            return $this->failures->handle($request, $this->roles->get($role), 'passport');
        }

        $name = 'tenancy.passport.authorizations.authorize';
        $url = $this->urls->route($name, $this->tenantUrls->routeParameters($tenant, $name));

        return new RedirectResponse($url . '?' . RequestParameters::toQuery($forward), 303);
    }
}
