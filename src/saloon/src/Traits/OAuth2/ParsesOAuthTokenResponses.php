<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Traits\OAuth2;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Response;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use SensitiveParameter;
use UnexpectedValueException;

use function array_filter;
use function array_values;
use function explode;
use function filter_var;
use function floor;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;

/**
 * @phpstan-require-extends Connector
 * @phpstan-ignore trait.unused (user-facing OAuth 2 trait)
 */
trait ParsesOAuthTokenResponses
{
    /**
     * Parse the access token, expiry and data of a token response.
     *
     * @return array{string, ?CarbonImmutable, array<array-key, mixed>}
     */
    protected function parseOAuthTokenResponse(#[SensitiveParameter] Response $response): array
    {
        $data = $response->json();
        $accessToken = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! is_array($data) || ! is_string($accessToken) || $accessToken === '') {
            throw new UnexpectedValueException('The OAuth token response does not contain a valid access token.');
        }

        return [$accessToken, $this->resolveOAuthExpiry($data['expires_in'] ?? null), $data];
    }

    /**
     * Resolve the scopes reported by the provider.
     *
     * @return null|list<string>
     */
    protected function resolveOAuthScopes(mixed $scopes): ?array
    {
        if ($scopes === null || $scopes === '') {
            return null;
        }

        if (! is_string($scopes)) {
            throw new UnexpectedValueException('The OAuth token response contains invalid scopes.');
        }

        $resolved = array_values(array_filter(explode(' ', $scopes), static fn (string $scope): bool => $scope !== ''));

        return $resolved === [] ? null : $resolved;
    }

    /**
     * Resolve an OAuth token expiry.
     */
    protected function resolveOAuthExpiry(mixed $expiresIn): ?CarbonImmutable
    {
        if ($expiresIn === null) {
            return null;
        }

        if (is_string($expiresIn) && preg_match('/^(0|[1-9][0-9]*)$/D', $expiresIn) === 1) {
            $expiresIn = filter_var($expiresIn, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        }

        if (is_float($expiresIn)
            && is_finite($expiresIn)
            && floor($expiresIn) === $expiresIn
            && $expiresIn < PHP_INT_MAX) {
            $expiresIn = (int) $expiresIn;
        }

        if (! is_int($expiresIn) || $expiresIn < 0) {
            throw new UnexpectedValueException('The OAuth token response contains an invalid expiry duration.');
        }

        // The application clock may use a different immutable Carbon class.
        $now = CarbonImmutable::instance(Date::now());

        if ($now->getTimestamp() > PHP_INT_MAX - $expiresIn) {
            throw new UnexpectedValueException('The OAuth token response contains an invalid expiry duration.');
        }

        return $now->addSeconds($expiresIn);
    }
}
