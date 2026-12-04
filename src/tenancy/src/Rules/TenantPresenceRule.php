<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Rules;

use BackedEnum;
use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Validation\ClosureValidationRule;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use stdClass;

abstract class TenantPresenceRule implements CompilableRules
{
    use Conditionable;

    /**
     * Create a new tenant-aware presence rule.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Exists|Unique $rule,
        protected Tenant|string|null $tenant = null,
    ) {
    }

    /**
     * Set a "where" constraint on the query.
     */
    public function where(Closure|string $column, mixed $value = null): static
    {
        $this->rule->where($column, $value);

        return $this;
    }

    /**
     * Set a "where not" constraint on the query.
     */
    public function whereNot(string $column, mixed $value): static
    {
        $this->rule->whereNot($column, $value);

        return $this;
    }

    /**
     * Set a "where null" constraint on the query.
     */
    public function whereNull(string $column): static
    {
        $this->rule->whereNull($column);

        return $this;
    }

    /**
     * Set a "where not null" constraint on the query.
     */
    public function whereNotNull(string $column): static
    {
        $this->rule->whereNotNull($column);

        return $this;
    }

    /**
     * Set a "where in" constraint on the query.
     */
    public function whereIn(
        string $column,
        array|Arrayable|BackedEnum $values,
    ): static {
        $this->rule->whereIn($column, $values);

        return $this;
    }

    /**
     * Set a "where not in" constraint on the query.
     */
    public function whereNotIn(
        string $column,
        array|Arrayable|BackedEnum $values,
    ): static {
        $this->rule->whereNotIn($column, $values);

        return $this;
    }

    /**
     * Ignore soft deleted models during the presence check.
     */
    public function withoutTrashed(string $deletedAtColumn = 'deleted_at'): static
    {
        $this->rule->withoutTrashed($deletedAtColumn);

        return $this;
    }

    /**
     * Only include soft deleted models during the presence check.
     */
    public function onlyTrashed(string $deletedAtColumn = 'deleted_at'): static
    {
        $this->rule->onlyTrashed($deletedAtColumn);

        return $this;
    }

    /**
     * Register a custom query callback.
     */
    public function using(Closure $callback): static
    {
        $this->rule->using($callback);

        return $this;
    }

    /**
     * Compile the rule against the tenant current at validation time.
     */
    public function compile(
        string $attribute,
        mixed $value,
        mixed $data = null,
        mixed $context = null,
    ): stdClass {
        $tenantKey = match (true) {
            $this->tenant instanceof Tenant => $this->tenant->getTenantKey(),
            is_string($this->tenant) => $this->tenant,
            default => $this->tenancy->tenantKey(),
        };

        if ($tenantKey === null) {
            $message = $this->validationMessage();

            $rule = new ClosureValidationRule(
                static function (
                    string $attribute,
                    mixed $value,
                    Closure $fail,
                ) use ($message): void {
                    $fail($message)->translate();
                },
            );
        } else {
            $rule = clone $this->rule;
            $rule->where('tenant_id', $tenantKey);
        }

        return (object) [
            'rules' => [$attribute => $rule],
            'implicitAttributes' => [],
        ];
    }

    /**
     * Get the validation message used when no tenant can be resolved.
     */
    abstract protected function validationMessage(): string;
}
