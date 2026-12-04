<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

class PathResolver implements TenantResolver
{
    /**
     * Create the path tenant resolver.
     */
    public function __construct(
        protected Repository $config,
        protected TenantRepository $repository,
        protected TenantBindingFieldFormatter $formatter,
        protected UrlGenerator $urls,
    ) {
    }

    /**
     * Resolve the configured route parameter to a tenant.
     */
    public function resolve(Request $request): ResolverResult
    {
        $parameter = $this->config->string(
            'tenancy.resolvers.path.parameter',
        );
        $value = $request->route($parameter);

        if ($value === null) {
            return ResolverResult::notApplicable();
        }

        if (! is_string($value) || $value === '') {
            return ResolverResult::invalid();
        }

        $route = $request->route();
        $routeBindingField = $route instanceof Route
            ? $route->bindingFieldFor($parameter)
            : null;
        $field = $this->formatter->resolveField($routeBindingField);

        $placeholder = $routeBindingField === null
            ? $parameter
            : "{$parameter}:{$routeBindingField}";

        try {
            $tenant = match ($field) {
                'id' => $value === Tenant::LANDLORD_KEY
                    ? null
                    : $this->repository->findByKey($value),
                'short_key' => $this->findByShortKey($value),
                'slug' => strtolower($value) === Tenant::LANDLORD_SLUG
                    ? null
                    : $this->repository->findBySlug($value),
                default => $this->repository->findByColumn($field, $value),
            };
        } catch (MisconfigurationException $exception) {
            throw $this->unserializableBindingField(
                $field,
                $placeholder,
                $exception,
            );
        }

        if (
            $tenant === null
            || $tenant->isLandlord()
            || ! $tenant->isActive()
        ) {
            return ResolverResult::invalid();
        }

        if ($route instanceof Route) {
            $route->forgetParameter($parameter);
        }

        try {
            $default = $this->formatter->format($tenant, $field);
        } catch (MisconfigurationException $exception) {
            throw $this->unserializableBindingField(
                $field,
                $placeholder,
                $exception,
            );
        }

        $this->urls->defaults([
            $placeholder => $default,
        ]);

        return ResolverResult::resolved($tenant);
    }

    /**
     * Resolve a compact tenant key through the canonical primary-key path.
     */
    protected function findByShortKey(
        string $shortKey,
    ): (TenantContract&Model)|null {
        $key = Tenant::keyFromShortKey($shortKey);

        return $key === null || $key === Tenant::LANDLORD_KEY
            ? null
            : $this->repository->findByKey($key);
    }

    /**
     * Create an exception for a binding field that cannot fill its route.
     */
    protected function unserializableBindingField(
        string $field,
        string $placeholder,
        MisconfigurationException $previous,
    ): MisconfigurationException {
        return MisconfigurationException::because(
            "tenant path binding field [{$field}] for [{{$placeholder}}] is not URL-serializable. Use a string, integer, backed enum, or stringable attribute, or configure another binding field.",
            $previous,
        );
    }
}
