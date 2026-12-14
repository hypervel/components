<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use BackedEnum;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Stringable;

use function implode;
use function in_array;
use function is_int;
use function is_string;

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
     * Build defaults for plain and field-qualified tenant route parameters.
     *
     * @return array<string, string>
     */
    public function routeDefaults(Tenant&Model $tenant, string $parameter): array
    {
        $default = $this->config->string('tenancy.resolvers.path.binding_field');
        $defaults = [];
        foreach ($this->config->array('tenancy.resolvers.path.allowed_binding_fields') as $field) {
            $attribute = $field === 'short_key' ? $tenant->shortKey() : $tenant->getAttribute($field);
            if ($attribute === null) {
                continue;
            }

            $value = $this->formatValue($field, $attribute);
            $defaults["{$parameter}:{$field}"] = $value;
            if ($field === $default) {
                $defaults[$parameter] = $value;
            }
        }

        return $defaults;
    }

    /**
     * Format a tenant binding field for URLs and cache keys.
     */
    public function format(Tenant&Model $tenant, string $field): string
    {
        if ($field === 'short_key') {
            return $tenant->shortKey();
        }

        return $this->formatValue($field, $tenant->getAttribute($field));
    }

    /**
     * Convert a supported attribute value to its URL representation.
     */
    protected function formatValue(string $field, mixed $value): string
    {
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
