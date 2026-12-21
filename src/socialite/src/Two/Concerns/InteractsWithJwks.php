<?php

declare(strict_types=1);

namespace Hypervel\Socialite\Two\Concerns;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Hypervel\Socialite\Two\AbstractProvider;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use UnexpectedValueException;

use function array_pad;
use function compact;
use function ctype_digit;
use function explode;
use function filter_var;
use function is_array;
use function json_decode;
use function ltrim;
use function min;
use function str_contains;
use function strtolower;
use function time;
use function trim;

/**
 * @phpstan-require-extends AbstractProvider
 */
trait InteractsWithJwks
{
    /**
     * The parsed JSON Web Key Set for the current URI.
     *
     * @var null|array{url: string, algorithm: string, keys: array<array-key, Key>, expiresAt: int}
     */
    protected ?array $jwks = null;

    /**
     * The last forced refresh attempt.
     *
     * @var null|array{url: string, algorithm: string, attemptedAt: int}
     */
    protected ?array $jwksRefreshAttempt = null;

    /**
     * The minimum seconds between forced JWKS refreshes.
     */
    protected int $jwksRefreshCooldownSeconds = 10;

    /**
     * The fallback lifetime for JWKS responses without cache directives.
     */
    protected int $jwksDefaultTtlSeconds = 300;

    /**
     * Get the JSON Web Key Set URI for the provider.
     */
    abstract protected function getJwksUri(bool $refresh = false): string;

    /**
     * Decode a token using the provider's JSON Web Key Set.
     *
     * @return array<array-key, mixed>
     */
    protected function decodeUsingJwks(#[SensitiveParameter] string $token): array
    {
        try {
            return (array) JWT::decode($token, $this->getJwks());
        } catch (SignatureInvalidException) {
            return (array) JWT::decode($token, $this->getJwks(refresh: true));
        } catch (UnexpectedValueException $exception) {
            if (! str_contains($exception->getMessage(), '"kid" invalid')) {
                throw $exception;
            }

            return (array) JWT::decode($token, $this->getJwks(refresh: true));
        }
    }

    /**
     * Get the parsed JSON Web Key Set for the provider.
     *
     * @return array<array-key, Key>
     */
    private function getJwks(bool $refresh = false): array
    {
        $url = $this->getJwksUri();
        /** @var string $algorithm */
        $algorithm = $this->getConfig('id_token_alg', 'RS256');
        $now = time();

        if (! $refresh
            && ($this->jwks['url'] ?? null) === $url
            && ($this->jwks['algorithm'] ?? null) === $algorithm
            && $now < $this->jwks['expiresAt']) {
            return $this->jwks['keys'];
        }

        if ($refresh) {
            if (($this->jwks['url'] ?? null) === $url
                && ($this->jwks['algorithm'] ?? null) === $algorithm
                && ($this->jwksRefreshAttempt['url'] ?? null) === $url
                && ($this->jwksRefreshAttempt['algorithm'] ?? null) === $algorithm
                && ($now - $this->jwksRefreshAttempt['attemptedAt']) < $this->jwksRefreshCooldownSeconds) {
                return $this->jwks['keys'];
            }

            $this->jwksRefreshAttempt = compact('url', 'algorithm') + ['attemptedAt' => $now];

            $refreshedUrl = $this->getJwksUri(refresh: true);

            if ($refreshedUrl !== $url) {
                $url = $refreshedUrl;
                $this->jwksRefreshAttempt['url'] = $url;
            }
        }

        $response = $this->getHttpClient()->get($url);
        $keySet = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($keySet)) {
            throw new UnexpectedValueException('The JWKS response must be a JSON object.');
        }

        $keys = JWK::parseKeySet($keySet, $algorithm);
        $expiresAt = $this->getJwksExpiresAt($response, $now);

        $this->jwks = compact('url', 'algorithm', 'keys', 'expiresAt');

        return $this->jwks['keys'];
    }

    /**
     * Get the expiration timestamp from the response cache directives.
     */
    private function getJwksExpiresAt(ResponseInterface $response, int $now): int
    {
        $maxAge = null;

        foreach ($response->getHeader('Cache-Control') as $header) {
            foreach (explode(',', $header) as $directive) {
                [$name, $value] = array_pad(explode('=', trim($directive), 2), 2, null);
                $name = strtolower(trim($name));

                if ($name === 'no-cache' || $name === 'no-store') {
                    return $now;
                }

                if ($name !== 'max-age' || $value === null) {
                    continue;
                }

                $value = trim($value);

                if (! ctype_digit($value)) {
                    continue;
                }

                $normalized = ltrim($value, '0');
                $seconds = filter_var($normalized === '' ? '0' : $normalized, FILTER_VALIDATE_INT);

                if ($seconds === false || $seconds > PHP_INT_MAX - $now) {
                    continue;
                }

                $maxAge = $maxAge === null ? $seconds : min($maxAge, $seconds);
            }
        }

        return $now + ($maxAge ?? $this->jwksDefaultTtlSeconds);
    }
}
