<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use BackedEnum;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Stringable;

class TenantBindingFieldFormatter
{
    /**
     * Create the tenant binding-field formatter.
     */
    public function __construct(
        protected Repository $config,
    ) {
    }

    /**
     * Resolve an allowed route binding field.
     */
    public function resolveField(?string $routeBindingField): string
    {
        $field = $routeBindingField
            ?? $this->config->string(
                'tenancy.resolvers.path.binding_field',
            );
        $allowed = $this->config->array(
            'tenancy.resolvers.path.allowed_binding_fields',
        );

        if (! in_array($field, $allowed, true)) {
            throw MisconfigurationException::because(
                "tenant path binding field [{$field}] is not listed in [tenancy.resolvers.path.allowed_binding_fields]. Add it to that list, or use one of [" . implode(', ', $allowed) . '].',
            );
        }

        return $field;
    }

    /**
     * Format a tenant binding field for URLs and cache keys.
     */
    public function format(Tenant&Model $tenant, string $field): string
    {
        if ($field === 'short_key') {
            return $tenant->shortKey();
        }

        $value = $tenant->getAttribute($field);

        return match (true) {
            is_string($value), is_int($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw MisconfigurationException::because(
                "tenant binding field [{$field}] must resolve to a string, integer, backed enum, or stringable value. Use a URL-serializable attribute or configure another binding field.",
            ),
        };
    }
}
