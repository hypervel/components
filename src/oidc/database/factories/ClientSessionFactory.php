<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Database\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Support\Facades\Date;

use function base64_encode;
use function bin2hex;
use function random_bytes;
use function rtrim;
use function strtr;

/**
 * @extends Factory<ClientSession>
 */
class ClientSessionFactory extends Factory
{
    /**
     * Get the registered session model.
     *
     * @return class-string<ClientSession>
     */
    public function modelName(): string
    {
        return $this->model ?? Oidc::clientSessionModel();
    }

    /**
     * Define relying-party participation in a browser session.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'browser_id' => bin2hex(random_bytes(32)),
            'sid' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'client_id' => ClientFactory::new(),
            'audience' => static fn (array $attributes): string => (string) $attributes['client_id'],
            'guard' => 'web',
            'provider' => 'users',
            // @phpstan-ignore method.nonObject (the package's factories need Faker)
            'user_id' => $this->faker->uuid(),
            // @phpstan-ignore method.nonObject (the package's factories need Faker)
            'subject' => $this->faker->uuid(),
            'issuer' => 'https://issuer.example',
            'expires_at' => Date::now()->addDays(30),
        ];
    }
}
