<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\Route;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Events\SessionHandoffConsumed;
use Hypervel\Tenancy\Events\SessionHandoffIssued;
use Hypervel\Tenancy\Events\SessionHandoffRejected;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\SessionHandoffException;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Support\Concerns\ValidatesAuthenticatableIdentifiers;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\Support\RelativePathValidator;
use Hypervel\Tenancy\Support\StatefulGuardResolver;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function bin2hex;
use function hash;
use function random_bytes;

class TenantSessionHandoff
{
    use ValidatesAuthenticatableIdentifiers;

    public const string ROUTE_NAME = 'tenancy.handoff.consume';

    /**
     * Create the tenant session-handoff service.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantImpersonation $impersonation,
        protected TenantRepository $tenants,
        protected DomainNormalizer $domains,
        protected DomainRoleRegistry $roles,
        protected StatefulGuardResolver $guards,
        protected RelativePathValidator $paths,
        protected TenantOriginGenerator $origins,
        protected Registrar $router,
        protected UrlGenerator $urls,
        protected Redirector $redirector,
        protected Repository $config,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Issue a one-time session handoff to another tenant host.
     */
    public function issue(
        string $targetHost,
        ?string $returnPath = null,
    ): string {
        $tenant = $this->tenancy->tenant();
        $role = $this->tenancy->currentRole();
        $resolution = $this->tenancy->resolution();

        if (
            ! $tenant instanceof Model
            || ! $tenant->isActive()
            || $tenant->isLandlord()
            || $role === null
            || $role->isLandlord()
            || $resolution?->domain === null
        ) {
            throw SessionHandoffException::because(
                'the source must be an active customer tenant resolved from a serving domain.',
            );
        }

        if ($this->impersonation->current() !== null) {
            throw SessionHandoffException::because('an impersonated session cannot issue a handoff.');
        }

        $source = $this->guards->resolve($role->guard)
            ?? throw $this->invalidGuard($role->guard);
        $user = $source['guard']->user();
        $userId = $this->canonicalIdentifier($user);

        if (
            ! $user instanceof HasTenantAccess
            || $userId === null
            || ! $user->belongsToTenant($tenant)
        ) {
            throw SessionHandoffException::because(
                'the source guard must authenticate a user with a canonical integer, lowercase UUID, or lowercase ULID identifier that still belongs to the current tenant.',
            );
        }

        try {
            $normalizedTarget = $this->domains->normalize($targetHost);
        } catch (InvalidDomainException $exception) {
            throw SessionHandoffException::because(
                'the target host must be a valid serving tenant hostname.',
                $exception,
            );
        }

        $targetRecord = $this->tenants->findByHostname(
            $normalizedTarget->hostname,
        );

        if (
            $targetRecord === null
            || $targetRecord->redirectsToPrimary()
            || $targetRecord->tenantKey !== $tenant->getTenantKey()
        ) {
            throw SessionHandoffException::because(
                'the target host must be a serving domain of the current tenant.',
            );
        }

        $targetRole = $this->roles->get($targetRecord->role);

        if ($targetRole->isLandlord()) {
            throw SessionHandoffException::because(
                'the target must be an active customer tenant surface.',
            );
        }

        if (! $this->roles->bindsTenantSession($targetRole)) {
            throw SessionHandoffException::because(
                "tenant role [{$targetRole->name}] must use an isolated session or a platform session with [tenancy.session.mode] set to [strict] for session handoff.",
            );
        }

        $target = $this->guards->resolve($targetRole->guard)
            ?? throw $this->invalidGuard($targetRole->guard);

        if (
            $targetRole->guard !== $role->guard
            || $target['provider'] !== $source['provider']
        ) {
            throw SessionHandoffException::because(
                'the source and target roles must use the same guard and provider.',
            );
        }

        $resolvedUser = $target['users']->retrieveById($userId);
        $resolvedUserId = $this->canonicalIdentifier($resolvedUser);

        if (
            ! $resolvedUser instanceof HasTenantAccess
            || $resolvedUserId === null
            || ! $this->identifiersMatch($resolvedUserId, $userId)
            || ! $resolvedUser->belongsToTenant($tenant)
        ) {
            throw SessionHandoffException::because(
                'the target provider must resolve the same tenant-accessible user.',
            );
        }

        try {
            $returnPath = $this->paths->validate($returnPath);
        } catch (InvalidArgumentException $exception) {
            throw SessionHandoffException::because(
                $exception->getMessage(),
                $exception,
            );
        }

        $token = bin2hex(random_bytes(32));
        $url = $this->consumeUrl(
            $token,
            $targetRecord->hostname,
            $targetRole,
        );
        $handoff = SessionHandoffToken::query()->make([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->getTenantKey(),
            'source_host' => $resolution->domain->hostname,
            'target_host' => $targetRecord->hostname,
            'guard' => $targetRole->guard,
            'provider' => $target['provider'],
            'user_id' => $userId,
            'return_path' => $returnPath,
            'expires_at' => CarbonImmutable::now()->addSeconds(
                $this->config->integer('tenancy.handoff.ttl_seconds'),
            ),
        ]);
        ModelPersistence::save($handoff);

        if ($this->events->hasListeners(SessionHandoffIssued::class)) {
            $this->events->dispatch(new SessionHandoffIssued(
                tokenId: $handoff->id,
                tenantKey: $handoff->tenant_id,
                userId: (string) $userId,
                sourceHost: $handoff->source_host,
                targetHost: $handoff->target_host,
            ));
        }

        return $url;
    }

    /**
     * Consume a one-time session handoff.
     */
    public function consume(
        Request $request,
        #[SensitiveParameter]
        string $token,
    ): RedirectResponse {
        $handoff = SessionHandoffToken::claim($token);

        if ($handoff === null) {
            $this->reject($request, null, 'token_unavailable');
        }

        if ($this->impersonation->current() !== null) {
            $this->reject($request, $handoff->id, 'impersonation_active');
        }

        $resolution = $this->tenancy->resolution();
        $tenant = $this->tenancy->tenant();

        if (
            ! $tenant instanceof Model
            || $tenant->isLandlord()
            || $resolution?->domain === null
            || $handoff->tenant_id !== $tenant->getTenantKey()
        ) {
            $this->reject($request, $handoff->id, 'tenant_mismatch');
        }

        if ($handoff->target_host !== $resolution->domain->hostname) {
            $this->reject($request, $handoff->id, 'host_mismatch');
        }

        $currentRole = $this->tenancy->currentRole();

        if (
            $currentRole === null
            || ! $this->roles->bindsTenantSession($currentRole)
        ) {
            $this->reject(
                $request,
                $handoff->id,
                'role_session_unbound',
            );
        }

        if ($currentRole->guard !== $handoff->guard) {
            $this->reject(
                $request,
                $handoff->id,
                'role_guard_mismatch',
            );
        }

        $target = $this->guards->resolve(
            $handoff->guard,
            $handoff->provider,
        );

        if ($target === null) {
            $this->reject($request, $handoff->id, 'guard_unavailable');
        }

        $storedUserId = $this->normalizeIdentifier($handoff->user_id);

        if ($storedUserId === null) {
            $this->reject($request, $handoff->id, 'user_unavailable');
        }

        $user = $target['users']->retrieveById($storedUserId);
        $resolvedUserId = $this->canonicalIdentifier($user);

        if (
            ! $user instanceof HasTenantAccess
            || $resolvedUserId === null
            || ! $this->identifiersMatch($resolvedUserId, $storedUserId)
            || ! $user->belongsToTenant($tenant)
        ) {
            $this->reject($request, $handoff->id, 'user_unavailable');
        }

        try {
            $returnPath = $this->paths->validate($handoff->return_path);
        } catch (InvalidArgumentException) {
            $this->reject($request, $handoff->id, 'return_path_invalid');
        }

        $target['guard']->login($user);

        if ($this->events->hasListeners(SessionHandoffConsumed::class)) {
            $this->events->dispatch(new SessionHandoffConsumed(
                tokenId: $handoff->id,
                tenantKey: $handoff->tenant_id,
                userId: (string) $storedUserId,
            ));
        }

        return $this->redirector->to($returnPath);
    }

    /**
     * Build a complete consume URL before storing its credential.
     */
    protected function consumeUrl(
        #[SensitiveParameter]
        string $token,
        string $targetHost,
        DomainRole $role,
    ): string {
        $route = $this->router->getRoutes()->getByName(self::ROUTE_NAME);

        if (! $route instanceof Route) {
            throw SessionHandoffException::because(
                'route [tenancy.handoff.consume] is not defined. Include routes/handoff.php inside the target resolved route group.',
            );
        }

        if ($route->getDomain() !== null) {
            throw SessionHandoffException::because(
                'route [tenancy.handoff.consume] must be host-neutral so the exact serving target host can consume the link.',
            );
        }

        $path = $this->urls->route(
            self::ROUTE_NAME,
            ['token' => $token],
            false,
        );

        return $this->origins->generate($targetHost, $role) . $path;
    }

    /**
     * Create an actionable stateful-guard exception.
     */
    protected function invalidGuard(string $guard): SessionHandoffException
    {
        return SessionHandoffException::because(
            "guard [{$guard}] must exist in [auth.guards], implement StatefulGuard, and declare a configured provider. Configure a stateful session guard and provider for the role.",
        );
    }

    /**
     * Reject a consume attempt without disclosing its reason.
     */
    protected function reject(
        Request $request,
        ?string $tokenId,
        string $reason,
    ): never {
        $this->events->dispatch(new SessionHandoffRejected(
            tokenId: $tokenId,
            currentTenantKey: $this->tenancy->tenantKey(),
            currentHost: $request->getHost(),
            reason: $reason,
        ));

        throw new NotFoundHttpException;
    }
}
