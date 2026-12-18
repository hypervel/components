<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use InvalidArgumentException;

use function array_column;
use function array_keys;
use function implode;
use function is_bool;
use function is_int;
use function is_string;

class DomainRoleRegistry
{
    /**
     * The roles hydrated for this worker.
     *
     * @var array<string, DomainRole>
     */
    protected array $roles = [];

    /**
     * Create the domain-role registry.
     */
    public function __construct(
        protected Repository $config,
    ) {
    }

    /**
     * Return a configured domain role.
     */
    public function get(string $name): DomainRole
    {
        return $this->roles[$name] ??= $this->hydrate($name);
    }

    /**
     * Return every configured domain role.
     *
     * @return array<string, DomainRole>
     */
    public function all(): array
    {
        $roles = [];

        foreach (array_keys($this->config->array('tenancy.roles')) as $name) {
            if (! is_string($name) || $name === '') {
                throw MisconfigurationException::because(
                    'roles must map non-empty role names to option arrays.',
                );
            }

            $roles[$name] = $this->get($name);
        }

        return $roles;
    }

    /**
     * Determine whether a role binds sessions to one tenant.
     */
    public function bindsTenantSession(DomainRole $role): bool
    {
        return $role->session === 'isolated'
            || (
                $role->session === 'platform'
                && $this->config->string('tenancy.session.mode') === 'strict'
            );
    }

    /**
     * Hydrate one role from configuration.
     */
    protected function hydrate(string $name): DomainRole
    {
        $key = "tenancy.roles.{$name}";

        if (! $this->config->has($key)) {
            throw MisconfigurationException::because(
                "tenant role [{$name}] is absent from [tenancy.roles]. Add the role or run [tenancy:schema:check] to find live tenant_domains rows that still reference it.",
            );
        }

        try {
            $attributes = $this->config->array($key);
        } catch (InvalidArgumentException $exception) {
            throw MisconfigurationException::because(
                "tenant role [{$name}] in [tenancy.roles] must be an array.",
                $exception,
            );
        }

        $canonicalDefault = DomainCanonicalBehavior::tryFrom(
            $this->string($attributes, 'canonical_default', $name),
        ) ?? throw MisconfigurationException::because(
            "role [{$name}] canonical_default must be ["
            . implode(', ', array_column(DomainCanonicalBehavior::cases(), 'value'))
            . '].',
        );

        return new DomainRole(
            name: $name,
            guard: $this->string($attributes, 'guard', $name),
            requiresTenant: $this->boolean(
                $attributes,
                'requires_tenant',
                $name,
            ),
            session: $this->nullableString($attributes, 'session', $name),
            resolver: $this->string($attributes, 'resolver', $name),
            port: $this->nullableInteger($attributes, 'port', $name),
            onUnresolved: $this->string(
                $attributes,
                'on_unresolved',
                $name,
            ),
            canonicalDefault: $canonicalDefault,
        );
    }

    /**
     * Return a required string role option.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function string(
        array $attributes,
        string $key,
        string $role,
    ): string {
        $value = $attributes[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw MisconfigurationException::because(
                "tenant role [{$role}] must define a non-empty [{$key}] string.",
            );
        }

        return $value;
    }

    /**
     * Return a required boolean role option.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function boolean(
        array $attributes,
        string $key,
        string $role,
    ): bool {
        $value = $attributes[$key] ?? null;

        if (! is_bool($value)) {
            throw MisconfigurationException::because(
                "tenant role [{$role}] must define [{$key}] as a boolean.",
            );
        }

        return $value;
    }

    /**
     * Return an optional integer role option.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function nullableInteger(
        array $attributes,
        string $key,
        string $role,
    ): ?int {
        $value = $attributes[$key] ?? null;

        if ($value !== null && ! is_int($value)) {
            throw MisconfigurationException::because(
                "tenant role [{$role}] must define [{$key}] as null or an integer.",
            );
        }

        return $value;
    }

    /**
     * Return an optional string role option.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function nullableString(
        array $attributes,
        string $key,
        string $role,
    ): ?string {
        $value = $attributes[$key] ?? null;

        if ($value !== null && (! is_string($value) || $value === '')) {
            throw MisconfigurationException::because(
                "tenant role [{$role}] must define [{$key}] as null or a non-empty string.",
            );
        }

        return $value;
    }
}
