<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Fixtures\Conformance;

use Hypervel\Console\Command;
use Hypervel\Contracts\Hashing\Hasher;

class SeedCommand extends Command
{
    protected ?string $signature = 'conformance:seed';

    protected string $description = 'Create the isolated OpenID conformance user';

    /**
     * Seed the fixed test identity used by the suite browser scripts.
     */
    public function handle(Hasher $hasher): void
    {
        User::updateOrCreate(['email' => 'taylor@example.com'], [
            'name' => 'Taylor',
            'password' => $hasher->make('conformance-password'),
            'email_verified_at' => now(),
        ]);
        $this->info('Conformance user is ready.');
    }
}
