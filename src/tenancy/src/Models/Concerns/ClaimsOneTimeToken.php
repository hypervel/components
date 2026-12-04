<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Concerns;

use Hypervel\Support\CarbonImmutable;
use SensitiveParameter;

trait ClaimsOneTimeToken
{
    /**
     * Atomically claim an available one-time token.
     */
    public static function claim(
        #[SensitiveParameter]
        string $token,
    ): ?static {
        $digest = hash('sha256', $token);
        $consumedAt = CarbonImmutable::now();
        $model = new static;

        return $model->getConnection()->transaction(
            static function () use ($digest, $consumedAt): ?static {
                $updated = static::query()
                    ->where('token_hash', $digest)
                    ->whereNull('consumed_at')
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', $consumedAt)
                    ->update(['consumed_at' => $consumedAt]);

                if ($updated !== 1) {
                    return null;
                }

                return static::query()
                    ->where('token_hash', $digest)
                    ->first();
            },
        );
    }
}
