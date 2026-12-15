<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\Route;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Events\ImpersonationEnded;
use Hypervel\Tenancy\Events\ImpersonationRejected;
use Hypervel\Tenancy\Events\ImpersonationStarted;
use Hypervel\Tenancy\Exceptions\ImpersonationException;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\TenantUrlUnavailableException;
use Hypervel\Tenancy\Models\ImpersonationToken;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Support\Concerns\ValidatesAuthenticatableIdentifiers;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\Support\RelativePathValidator;
use Hypervel\Tenancy\Support\StatefulGuardResolver;
use Hypervel\Tenancy\Support\TenantSession;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

use function bin2hex;
use function hash;
use function is_array;
use function is_string;
use function random_bytes;

class TenantImpersonation
{
    use ValidatesAuthenticatableIdentifiers;

    public const string ROUTE_NAME = 'tenancy.impersonation.consume';

    private const string SESSION_KEY = '_tenancy.impersonation.v1';

    /**
     * The optional callback used to authorize landlord-to-tenant impersonation.
     *
     * @var null|Closure(Authenticatable, Authenticatable&HasTenantAccess, Tenant): bool
     */
    protected static ?Closure $authorizeCallback = null;

    /**
     * Create the tenant impersonation service.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected DomainNormalizer $domains,
        protected DomainRoleRegistry $roles,
        protected SurfaceMatcher $surfaces,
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
     * Issue a one-time landlord-to-tenant impersonation.
     */
    public function issue(
        string $targetHost,
        Authenticatable&HasTenantAccess $user,
        ?string $returnPath = null,
    ): string {
        $request = RequestContext::getOrNull()
            ?? throw ImpersonationException::because(
                'a current HTTP request is required.',
            );
        $landlord = $this->tenancy->tenant();
        $sourceRole = $this->tenancy->currentRole();

        if (
            ! $landlord instanceof Model
            || ! $landlord->isLandlord()
            || ! $landlord->isActive()
            || $sourceRole === null
            || ! $sourceRole->isLandlord()
        ) {
            throw ImpersonationException::because(
                'the source must be the active landlord tenant resolved on the landlord surface.',
            );
        }

        $sourceSurface = $this->surfaces->match($request->getHost());

        if ($sourceSurface === null || ! $sourceSurface->isLandlord()) {
            throw ImpersonationException::because(
                'the source must be the active landlord tenant resolved on the landlord surface.',
            );
        }

        $source = $this->guards->resolve($sourceRole->guard)
            ?? throw $this->invalidGuard($sourceRole->guard);
        $actor = $source['guard']->user();
        $actorId = $actor instanceof Model ? $this->canonicalModelKey($actor) : null;

        if (
            ! $actor instanceof Model
            || ! $actor instanceof HasTenantAccess
            || $actorId === null
            || ! $actor->belongsToTenant($landlord)
        ) {
            throw ImpersonationException::because(
                'the landlord guard must authenticate an Eloquent actor with a canonical integer, lowercase UUID, or lowercase ULID primary key that belongs to the landlord.',
            );
        }

        $userId = $this->canonicalIdentifier($user);

        if ($userId === null) {
            throw ImpersonationException::because(
                'the target user must have a canonical integer, lowercase UUID, or lowercase ULID authentication identifier.',
            );
        }

        try {
            $normalizedTarget = $this->domains->normalize($targetHost);
        } catch (InvalidDomainException $exception) {
            throw ImpersonationException::because(
                'the target host must be a valid serving tenant hostname.',
                $exception,
            );
        }

        $targetRecord = $this->tenants->findByHostname(
            $normalizedTarget->hostname,
        );
        $targetTenant = $targetRecord === null
            ? null
            : $this->tenants->findByKey($targetRecord->tenantKey);

        if (
            $targetRecord === null
            || $targetRecord->redirectsToPrimary()
            || $targetTenant === null
            || ! $targetTenant->isActive()
            || $targetTenant->isLandlord()
        ) {
            throw ImpersonationException::because(
                'the target host must be a serving domain of an active customer tenant.',
            );
        }

        $targetRole = $this->roles->get($targetRecord->role);

        if ($targetRole->isLandlord()) {
            throw ImpersonationException::because(
                'the target role must be a customer-tenant role.',
            );
        }

        if (! $this->roles->bindsTenantSession($targetRole)) {
            throw ImpersonationException::because(
                "tenant role [{$targetRole->name}] must use an isolated session or a platform session with [tenancy.session.mode] set to [strict] for impersonation.",
            );
        }

        $target = $this->guards->resolve($targetRole->guard)
            ?? throw $this->invalidGuard($targetRole->guard);
        $resolvedUser = $this->tenancy->forTenant($targetTenant, fn () => $target['users']->retrieveById($userId));
        $resolvedUserId = $this->canonicalIdentifier($resolvedUser);

        if (
            ! $resolvedUser instanceof HasTenantAccess
            || $resolvedUserId === null
            || ! $this->identifiersMatch($resolvedUserId, $userId)
            || ! $user->belongsToTenant($targetTenant)
            || ! $resolvedUser->belongsToTenant($targetTenant)
        ) {
            throw ImpersonationException::because(
                'the target provider must resolve the same tenant-accessible user.',
            );
        }

        if (! $this->authorize($actor, $user, $targetTenant)) {
            $this->events->dispatch(new ImpersonationRejected(
                tokenId: null,
                currentTenantKey: $landlord->getTenantKey(),
                currentHost: $request->getHost(),
                reason: 'authorization_denied',
            ));

            throw ImpersonationException::because(
                'the application denied this landlord actor and target user.',
            );
        }

        try {
            $returnPath = $this->paths->validate($returnPath);
        } catch (InvalidArgumentException $exception) {
            throw ImpersonationException::because(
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

        $impersonation = ImpersonationToken::query()->make([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $targetTenant->getTenantKey(),
            'source_actor_type' => $actor->getMorphClass(),
            'source_actor_id' => $actorId,
            'source_guard' => $sourceRole->guard,
            'source_host' => $sourceSurface->hostname,
            'target_host' => $targetRecord->hostname,
            'target_guard' => $targetRole->guard,
            'target_provider' => $target['provider'],
            'user_id' => $userId,
            'return_path' => $returnPath,
            'expires_at' => CarbonImmutable::now()->addSeconds(
                $this->config->integer(
                    'tenancy.impersonation.ttl_seconds',
                ),
            ),
        ]);
        $this->tenancy->forTenant($targetTenant, static function () use ($impersonation): void {
            ModelPersistence::save($impersonation);
        });

        return $url;
    }

    /**
     * Consume a one-time tenant impersonation.
     */
    public function consume(
        Request $request,
        #[SensitiveParameter]
        string $token,
    ): RedirectResponse {
        $impersonation = ImpersonationToken::claim($token);

        if ($impersonation === null) {
            $this->reject($request, null, 'token_unavailable');
        }

        $resolution = $this->tenancy->resolution();
        $tenant = $this->tenancy->tenant();

        if (
            ! $tenant instanceof Model
            || $tenant->isLandlord()
            || $resolution?->domain === null
            || $impersonation->tenant_id !== $tenant->getTenantKey()
        ) {
            $this->reject(
                $request,
                $impersonation->id,
                'tenant_mismatch',
            );
        }

        if ($impersonation->target_host !== $resolution->domain->hostname) {
            $this->reject($request, $impersonation->id, 'host_mismatch');
        }

        $currentRole = $this->tenancy->currentRole();

        if (
            $currentRole === null
            || ! $this->roles->bindsTenantSession($currentRole)
        ) {
            $this->reject(
                $request,
                $impersonation->id,
                'role_session_unbound',
            );
        }

        if ($currentRole->guard !== $impersonation->target_guard) {
            $this->reject(
                $request,
                $impersonation->id,
                'role_guard_mismatch',
            );
        }

        $target = $this->guards->resolve(
            $impersonation->target_guard,
            $impersonation->target_provider,
        );

        if ($target === null) {
            $this->reject(
                $request,
                $impersonation->id,
                'guard_unavailable',
            );
        }

        $storedUserId = $this->normalizeIdentifier($impersonation->user_id);
        $storedActorId = $this->normalizeIdentifier($impersonation->source_actor_id);

        if ($storedUserId === null || $storedActorId === null) {
            $this->reject(
                $request,
                $impersonation->id,
                'user_unavailable',
            );
        }

        $user = $target['users']->retrieveById($storedUserId);
        $resolvedUserId = $this->canonicalIdentifier($user);

        if (
            ! $user instanceof HasTenantAccess
            || $resolvedUserId === null
            || ! $this->identifiersMatch($resolvedUserId, $storedUserId)
            || ! $user->belongsToTenant($tenant)
        ) {
            $this->reject(
                $request,
                $impersonation->id,
                'user_unavailable',
            );
        }

        $sourceActorId = (string) $storedActorId;
        $userId = (string) $storedUserId;
        $session = $request->session();
        $session->put(self::SESSION_KEY, [
            'source_actor_type' => $impersonation->source_actor_type,
            'source_actor_id' => $sourceActorId,
            'token_id' => $impersonation->id,
        ]);

        try {
            $target['guard']->login($user);
        } catch (Throwable $exception) {
            try {
                TenantSession::terminate($session, static fn (): StatefulGuard => $target['guard']);
            } catch (Throwable $cleanup) {
                throw Coroutine::preferCancellation($exception, $cleanup);
            }

            throw $exception;
        }

        if ($this->events->hasListeners(ImpersonationStarted::class)) {
            $this->events->dispatch(new ImpersonationStarted(
                tokenId: $impersonation->id,
                tenantKey: $impersonation->tenant_id,
                sourceActorType: $impersonation->source_actor_type,
                sourceActorId: $sourceActorId,
                userId: $userId,
            ));
        }

        return $this->redirector->to('/');
    }

    /**
     * Return the current impersonation context.
     */
    public function current(): ?ImpersonationContext
    {
        $request = RequestContext::getOrNull();

        if ($request === null || ! $request->hasSession()) {
            return null;
        }

        $value = $request->session()->get(self::SESSION_KEY);

        if (
            ! is_array($value)
            || ! is_string($value['source_actor_type'] ?? null)
            || $value['source_actor_type'] === ''
            || ! is_string($value['source_actor_id'] ?? null)
            || ! is_string($value['token_id'] ?? null)
        ) {
            return null;
        }

        return new ImpersonationContext(
            sourceActorType: $value['source_actor_type'],
            sourceActorId: $value['source_actor_id'],
            tokenId: $value['token_id'],
        );
    }

    /**
     * End the current tenant impersonation.
     */
    public function end(): RedirectResponse
    {
        $request = RequestContext::getOrNull()
            ?? throw ImpersonationException::notActive();
        $context = $this->current()
            ?? throw ImpersonationException::notActive();
        $tenant = $this->tenancy->tenant();
        $role = $this->tenancy->currentRole();

        if (
            $tenant === null
            || $tenant->isLandlord()
            || $role === null
            || $role->isLandlord()
            || ! $request->hasSession()
        ) {
            throw ImpersonationException::notActive();
        }

        $returnPath = '/';

        try {
            $row = ImpersonationToken::query()->find($context->tokenId);

            if ($row !== null) {
                try {
                    $returnPath = $this->paths->validate($row->return_path);
                } catch (InvalidArgumentException) {
                    $returnPath = '/';
                }
            }
        } finally {
            TenantSession::terminate(
                $request->session(),
                fn (): ?StatefulGuard => $this->guards->resolve($role->guard)['guard'] ?? null,
            );
        }

        if ($this->events->hasListeners(ImpersonationEnded::class)) {
            $this->events->dispatch(new ImpersonationEnded(
                tokenId: $context->tokenId,
                tenantKey: $tenant->getTenantKey(),
                sourceActorType: $context->sourceActorType,
                sourceActorId: $context->sourceActorId,
            ));
        }

        $landlordHost = $this->surfaces->landlordHostname()
            ?? throw TenantUrlUnavailableException::forLandlordHost();
        $landlordRole = $this->roles->get(DomainRole::LANDLORD_NAME);

        return $this->redirector->away(
            $this->origins->generate($landlordHost, $landlordRole)
            . $returnPath,
        );
    }

    /**
     * Register a callback that authorizes landlord-to-tenant impersonation.
     *
     * The callback persists for the worker lifetime and applies to every subsequent issue.
     *
     * @param null|Closure(Authenticatable, Authenticatable&HasTenantAccess, Tenant): bool $callback
     */
    #[BootOnly]
    public static function authorizeUsing(?Closure $callback): void
    {
        static::$authorizeCallback = $callback;
    }

    /**
     * Authorize an otherwise valid landlord-to-tenant impersonation.
     */
    protected function authorize(
        Authenticatable $actor,
        Authenticatable&HasTenantAccess $target,
        Tenant $tenant,
    ): bool {
        return static::$authorizeCallback === null
            || (static::$authorizeCallback)($actor, $target, $tenant);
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
            throw ImpersonationException::because(
                'route [tenancy.impersonation.consume] is not defined. Include routes/impersonation.php inside the target resolved route group.',
            );
        }

        if ($route->getDomain() !== null) {
            throw ImpersonationException::because(
                'route [tenancy.impersonation.consume] must be host-neutral so the exact serving target host can consume the link.',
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
    protected function invalidGuard(string $guard): ImpersonationException
    {
        return ImpersonationException::because(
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
        $this->events->dispatch(new ImpersonationRejected(
            tokenId: $tokenId,
            currentTenantKey: $this->tenancy->tenantKey(),
            currentHost: $request->getHost(),
            reason: $reason,
        ));

        throw new NotFoundHttpException;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$authorizeCallback = null;
    }
}
