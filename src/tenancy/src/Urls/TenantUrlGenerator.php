<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Urls;

use BackedEnum;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Routing\Route;
use Hypervel\Support\Arr;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Exceptions\TenantUrlUnavailableException;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\TenantRepository;
use InvalidArgumentException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

use function array_key_exists;
use function in_array;
use function is_string;
use function ltrim;
use function parse_url;

class TenantUrlGenerator
{
    /**
     * Create the tenant URL generator.
     */
    public function __construct(
        protected Repository $config,
        protected TenantRepository $tenants,
        protected DomainRoleRegistry $roles,
        protected SurfaceMatcher $surfaces,
        protected TenantOriginGenerator $origins,
        protected TenantBindingFieldFormatter $formatter,
        protected Registrar $router,
        protected UrlGenerator $urls,
    ) {
    }

    /**
     * Generate a URL on a named tenant surface.
     */
    public function url(
        Tenant|string $tenant,
        string $role,
        string $path = '/',
    ): string {
        $tenant = $this->resolveTenant($tenant);
        $origin = $this->origin($tenant, $this->roles->get($role));

        if ($path === '') {
            return $origin;
        }

        return $origin . '/' . ltrim($path, '/');
    }

    /**
     * Generate a named route on a tenant surface.
     */
    public function route(
        Tenant|string $tenant,
        string $role,
        BackedEnum|string $route,
        mixed $parameters = [],
        bool $absolute = true,
    ): string {
        if ($route instanceof BackedEnum && ! is_string($route = $route->value)) {
            throw new InvalidArgumentException('Attribute [name] expects a string backed enum.');
        }

        $tenant = $this->resolveTenant($tenant);
        $role = $this->roles->get($role);
        // Relative links still name a surface and must fail when the tenant cannot serve it.
        $origin = $this->origin($tenant, $role);
        $routeDefinition = $this->router->getRoutes()->getByName($route);

        if (! $routeDefinition instanceof Route) {
            throw new RouteNotFoundException("Route [{$route}] not defined.");
        }

        $parameters = $this->routeParameters(
            $tenant,
            $routeDefinition,
            Arr::wrap($parameters),
        );
        $previousOrigin = $this->urls->getForcedOrigin();
        $this->urls->useOrigin($origin);
        try {
            $relative = $this->urls->route($route, $parameters, false);
            $this->ensureDeclaredOriginMatches($route, $routeDefinition, $parameters, $role, $origin);
        } finally {
            $this->urls->useOrigin($previousOrigin);
        }

        return $absolute ? $origin . $relative : $relative;
    }

    /**
     * Resolve a tenant model from an API argument.
     */
    protected function resolveTenant(Tenant|string $tenant): Tenant&Model
    {
        if ($tenant instanceof Model) {
            return $tenant;
        }

        $key = is_string($tenant)
            ? $tenant
            : $tenant->getTenantKey();

        return $this->tenants->findByKey($key)
            ?? throw TenantNotFoundException::forKey($key);
    }

    /**
     * Resolve the canonical origin for a tenant and role.
     */
    protected function origin(Tenant&Model $tenant, DomainRole $role): string
    {
        if ($tenant->isLandlord() !== $role->isLandlord()) {
            throw TenantUrlUnavailableException::roleNotAvailableToTenant(
                $tenant->getTenantKey(),
                $role->name,
            );
        }

        if ($tenant->isLandlord()) {
            $hostname = $this->surfaces->landlordHostname();

            if ($hostname === null) {
                throw TenantUrlUnavailableException::forLandlordHost();
            }

            return $this->origins->generate($hostname, $role);
        }

        $hostname = $this->tenants->primaryHostname(
            $tenant->getTenantKey(),
            $role->name,
        );

        if ($hostname === null) {
            throw TenantUrlUnavailableException::noServingDomain(
                $tenant->getTenantKey(),
                $role->name,
            );
        }

        return $this->origins->generate($hostname, $role);
    }

    /**
     * Build route parameters for a tenant without selecting a serving origin.
     *
     * @param array<int|string, mixed> $parameters
     * @return array<int|string, mixed>
     */
    public function routeParameters(
        Tenant|string $tenant,
        Route|string $route,
        array $parameters = [],
    ): array {
        $tenant = $this->resolveTenant($tenant);

        if (is_string($route)) {
            $route = $this->router->getRoutes()->getByName($route)
                ?? throw new RouteNotFoundException("Route [{$route}] not defined.");
        }

        $parameter = $this->config->string(
            'tenancy.resolvers.path.parameter',
        );

        if (
            ! in_array($parameter, $route->parameterNames(), true)
            || array_key_exists($parameter, $parameters)
        ) {
            return $parameters;
        }

        $routeBindingField = $route->bindingFieldFor($parameter);
        $field = $this->formatter->resolveField($routeBindingField);

        try {
            $parameters[$parameter] = $this->formatter->format(
                $tenant,
                $field,
            );
        } catch (MisconfigurationException $exception) {
            $placeholder = $routeBindingField === null
                ? $parameter
                : "{$parameter}:{$field}";

            throw MisconfigurationException::because(
                "tenant path binding field [{$field}] for [{{$placeholder}}] on route [{$route->getName()}] is not URL-serializable. Use a string, integer, backed enum, or stringable attribute, or configure another binding field.",
                $exception,
            );
        }

        return $parameters;
    }

    /**
     * Ensure a declared route domain belongs to the selected tenant role.
     *
     * @param array<int|string, mixed> $parameters
     */
    protected function ensureDeclaredOriginMatches(
        string $routeName,
        Route $route,
        array $parameters,
        DomainRole $role,
        string $origin,
    ): void {
        $routePort = $route->getPort();
        $hasDomain = $route->getDomain() !== null;
        if (! $hasDomain && $routePort === null && ! $route->httpOnly() && ! $route->httpsOnly()) {
            return;
        }

        $scheme = $this->urls->formatScheme();
        $defaultPort = $scheme === 'https://' ? 443 : 80;
        $actualPort = $role->port ?? $defaultPort;
        $mismatch = ($route->httpOnly() && $scheme !== 'http://')
            || ($route->httpsOnly() && $scheme !== 'https://')
            || ($routePort !== null && $routePort !== $actualPort);

        if (! $hasDomain) {
            if ($mismatch) {
                throw TenantUrlUnavailableException::incompatibleTransport($routeName, $origin);
            }

            return;
        }

        $absolute = $this->urls->route($routeName, $parameters);
        $hostname = parse_url($absolute, PHP_URL_HOST);
        if ($mismatch || ! is_string($hostname) || $this->origins->generate($hostname, $role) !== $origin) {
            throw TenantUrlUnavailableException::declaredDomainMismatch(
                $routeName,
                $this->declaredOrigin($absolute, $routePort),
                $role->name,
            );
        }
    }

    /**
     * Extract a declared route origin for diagnostics.
     */
    protected function declaredOrigin(
        string $url,
        ?int $routePort,
    ): string {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $hostname = parse_url($url, PHP_URL_HOST);

        if (! is_string($scheme) || ! is_string($hostname)) {
            return $url;
        }

        return $scheme
            . '://'
            . $hostname
            . ($routePort === null ? '' : ":{$routePort}");
    }
}
