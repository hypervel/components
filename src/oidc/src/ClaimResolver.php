<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Passport\Client;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Passport\Token;
use JsonException;
use League\OAuth2\Server\Exception\OAuthServerException;
use stdClass;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function json_decode;
use function json_encode;
use function property_exists;
use function strlen;

class ClaimResolver
{
    public const array PROTOCOL_CLAIMS = [
        'iss', 'sub', 'aud', 'exp', 'iat', 'nbf', 'jti', 'auth_time', 'nonce',
        'acr', 'amr', 'azp', 'at_hash', 'c_hash', 'sid', 'events', 'client_id', 'passport_client_id', 'scopes',
    ];

    /**
     * Create the claim release policy.
     */
    public function __construct(protected OidcSettingsResolver $settings)
    {
    }

    /**
     * Parse requested claim destinations and recognized qualifiers.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function parse(?string $encoded): array
    {
        if ($encoded === null) {
            return [];
        }

        if (strlen($encoded) > RequestParameters::MAX_ENCODED_LENGTH) {
            throw OAuthServerException::invalidRequest('claims', 'The claims request is too large.');
        }

        try {
            $document = json_decode($encoded, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw OAuthServerException::invalidRequest('claims', 'The claims request must be a JSON object.');
        }

        if (! $document instanceof stdClass) {
            throw OAuthServerException::invalidRequest('claims', 'The claims request must be a JSON object.');
        }

        $requested = [];

        foreach (['id_token', 'userinfo'] as $destination) {
            if (! property_exists($document, $destination)) {
                continue;
            }

            if (! $document->{$destination} instanceof stdClass) {
                throw OAuthServerException::invalidRequest('claims', 'Claim destinations must contain JSON objects.');
            }

            foreach (get_object_vars($document->{$destination}) as $claim => $options) {
                if ($options !== null && ! $options instanceof stdClass) {
                    throw OAuthServerException::invalidRequest('claims', 'A requested claim must be null or an object.');
                }

                $options = $options === null ? [] : get_object_vars($options);

                if ((array_key_exists('essential', $options) && ! is_bool($options['essential']))
                    || (array_key_exists('values', $options) && ! is_array($options['values']))) {
                    throw OAuthServerException::invalidRequest('claims', 'Claim qualifiers have an invalid type.');
                }

                $qualifiers = array_intersect_key($options, ['essential' => true]);

                // JSON text preserves object/list identity through session and model array casts.
                foreach (['value', 'values'] as $name) {
                    if (array_key_exists($name, $options)) {
                        $json = json_encode($options[$name]);

                        if ($json === false) {
                            throw OAuthServerException::invalidRequest('claims', 'A claim qualifier contains a number outside the supported range.');
                        }

                        $qualifiers[$name . '_json'] = $json;
                    }
                }

                $requested[$destination][$claim] = $qualifiers;
            }
        }

        return $requested;
    }

    /**
     * Combine scope-derived and explicitly requested claims under current client policy.
     *
     * @param array<int, string> $scopes
     * @param array<string, array<string, array<string, mixed>>> $explicit
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function requested(array $scopes, array $explicit, Client $client): array
    {
        $settings = $this->settings->resolve();
        $allowed = $settings->claimsForScopes(array_values(array_filter(
            array_keys($settings->scopeClaims),
            static fn (int|string $scope): bool => $client->hasScope((string) $scope),
        )));
        $requested = $explicit;

        // Code and device flows issue access tokens, so scope-derived profile claims belong in UserInfo.
        foreach ($settings->claimsForScopes($scopes) as $name) {
            $requested['userinfo'][$name] ??= [];
        }

        foreach ($requested as $destination => $claims) {
            $requested[$destination] = array_intersect_key($claims, array_flip($allowed));
        }

        return $requested;
    }

    /**
     * Return profile permission names without exposing package-owned protocol claims.
     *
     * @param array<string, array<string, array<string, mixed>>> $requested
     * @return list<string>
     */
    public function permissions(array $requested): array
    {
        $names = [];

        foreach ($requested as $claims) {
            foreach (array_keys($claims) as $name) {
                if (! in_array($name, self::PROTOCOL_CLAIMS, true)) {
                    $names[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Resolve only currently permitted, originally approved claims for a destination.
     *
     * @return array<string, mixed>
     */
    public function resolve(OidcAuthenticatable $user, Token $token, Client $client, string $destination): array
    {
        $context = $token->getAttribute('oidc');
        $requested = $this->requested($token->scopes ?? [], $context['claims'], $client)[$destination] ?? [];
        $requested = array_intersect_key($requested, array_flip($context['approved_claims']));
        $requested = array_diff_key($requested, array_flip(self::PROTOCOL_CLAIMS));

        if ($requested === []) {
            return [];
        }

        $available = $user->getOidcClaims($token);
        $claims = [];

        foreach ($requested as $name => $options) {
            if (array_key_exists($name, $available) && $available[$name] !== null && $this->matches($available[$name], $options)) {
                $claims[$name] = $available[$name];
            }
        }

        return $claims;
    }

    /**
     * Determine whether a claim satisfies its requested value constraints.
     *
     * @param array<string, mixed> $options
     */
    public function matches(mixed $value, array $options): bool
    {
        if (! isset($options['value_json']) && ! isset($options['values_json'])) {
            return true;
        }

        // Compare the emitted JSON, including application JsonSerializable claim values.
        $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

        if (isset($options['value_json']) && ! $this->equal($value, json_decode($options['value_json'], false, 32, JSON_THROW_ON_ERROR))) {
            return false;
        }

        return ! isset($options['values_json'])
            || array_any(json_decode($options['values_json'], false, 32, JSON_THROW_ON_ERROR), fn (mixed $candidate): bool => $this->equal($value, $candidate));
    }

    /**
     * Decode the requested values in preference order.
     *
     * @param array<string, mixed> $options
     * @return null|list<mixed>
     */
    public function requestedValues(array $options): ?array
    {
        if (isset($options['values_json'])) {
            return json_decode($options['values_json'], false, 32, JSON_THROW_ON_ERROR);
        }

        return isset($options['value_json'])
            ? [json_decode($options['value_json'], false, 32, JSON_THROW_ON_ERROR)]
            : null;
    }

    /**
     * Compare JSON values without coercing strings or depending on object-member order.
     */
    protected function equal(mixed $left, mixed $right): bool
    {
        if ($left instanceof stdClass || $right instanceof stdClass) {
            if (! $left instanceof stdClass || ! $right instanceof stdClass) {
                return false;
            }

            $left = get_object_vars($left);
            $right = get_object_vars($right);
        }

        if (is_array($left) && is_array($right)) {
            return count($left) === count($right) && array_all($left, fn (mixed $value, int|string $key): bool => array_key_exists($key, $right) && $this->equal($value, $right[$key]));
        }

        return $left === $right || ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right)) && $left == $right);
    }
}
