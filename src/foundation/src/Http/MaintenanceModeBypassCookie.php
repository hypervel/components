<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http;

use Hypervel\Support\CarbonImmutable;
use Symfony\Component\HttpFoundation\Cookie;

use function base64_decode;
use function base64_encode;
use function hash_equals;
use function hash_hmac;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;

class MaintenanceModeBypassCookie
{
    /**
     * Create a new maintenance mode bypass cookie.
     */
    public static function create(string $key): Cookie
    {
        $expiresAt = CarbonImmutable::now()->addHours(12);

        return new Cookie('hypervel_maintenance', base64_encode(json_encode([
            'expires_at' => $expiresAt->getTimestamp(),
            'mac' => hash_hmac('sha256', (string) $expiresAt->getTimestamp(), $key),
        ], JSON_THROW_ON_ERROR)), $expiresAt, config()->string('session.path'), config()->nullableString('session.domain'));
    }

    /**
     * Determine if the given maintenance mode bypass cookie is valid.
     */
    public static function isValid(string $cookie, string $key): bool
    {
        $payload = json_decode(base64_decode($cookie), true);

        return is_array($payload)
            && is_numeric($payload['expires_at'] ?? null)
            && is_string($payload['mac'] ?? null)
            && hash_equals(hash_hmac('sha256', (string) $payload['expires_at'], $key), $payload['mac'])
            && (int) $payload['expires_at'] >= CarbonImmutable::now()->getTimestamp();
    }
}
