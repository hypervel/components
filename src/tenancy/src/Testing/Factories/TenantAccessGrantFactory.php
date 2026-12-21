<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Models\TenantAccessGrant;

/**
 * @extends Factory<TenantAccessGrant>
 */
class TenantAccessGrantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'grant_type' => null,
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the access grant is active.
     */
    public function active(): static
    {
        return $this->state([
            'is_active' => true,
        ]);
    }

    /**
     * Indicate that the access grant is inactive.
     */
    public function inactive(): static
    {
        return $this->state([
            'is_active' => false,
        ]);
    }

    /**
     * Set the access-grant type.
     */
    public function type(string $type): static
    {
        return $this->state([
            'grant_type' => $type,
        ]);
    }

    /**
     * Set the access-grant subject.
     *
     * @param Factory<*>|Model $subject
     */
    public function forSubject(Factory|Model $subject): static
    {
        return $this->for($subject, 'subject');
    }
}
