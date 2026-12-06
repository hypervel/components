<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Concerns;

use Hypervel\Support\CarbonImmutable;
use LogicException;
use SensitiveParameter;

use function hash;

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

        // The destination session can outlive a rollback of the caller's transaction.
        if ($model->hasApplicableTransaction()) {
            throw new LogicException('One-time login tokens cannot be consumed inside an application transaction.');
        }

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
