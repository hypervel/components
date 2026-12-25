<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use DateTimeImmutable;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\Bridge\RsaSigner;
use Hypervel\Passport\ServerFactory;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use League\OAuth2\Server\Exception\OAuthServerException;
use SensitiveParameter;

use function array_any;
use function array_is_list;
use function count;
use function is_array;
use function is_string;

class IdTokenValidator
{
    /**
     * Verify identity hints with the authorization server's retained parsed keys.
     */
    public function __construct(protected ServerFactory $servers)
    {
    }

    /**
     * Validate an ID-token hint without treating its age as current authentication evidence.
     */
    public function validateHint(#[SensitiveParameter] string $encoded, ?string $clientId = null): UnencryptedToken
    {
        try {
            // @phpstan-ignore argument.type (the parser rejects an empty hint)
            $token = (new Parser(new JoseEncoder))->parse($encoded);
        } catch (Exception $exception) {
            throw OAuthServerException::invalidRequest('id_token_hint', 'The identity hint is not a valid signed ID token.', $exception);
        }

        if (! $token instanceof UnencryptedToken || $token->headers()->get('alg') !== 'RS256') {
            throw OAuthServerException::invalidRequest('id_token_hint', 'The identity hint must be signed with RS256.');
        }

        $entry = $this->servers->entry();
        $keys = $entry->verificationKeys;

        if ($token->headers()->has('kid')) {
            $kid = $token->headers()->get('kid');
            $keys = is_string($kid) && isset($keys[$kid]) ? [$keys[$kid]] : [];
        }

        $signer = new RsaSigner;

        if (! array_any($keys, static fn (ParsedKey $key): bool => $signer->verify($token->signature()->hash(), $token->payload(), $key))) {
            throw OAuthServerException::invalidRequest('id_token_hint', 'The identity hint signature could not be verified.');
        }

        $claims = $token->claims();
        $audience = $claims->get('aud');

        // Access and logout tokens share signing keys, but are not ID-token hints.
        if ($claims->get('iss') !== $entry->settings->issuer
            || ! is_string($claims->get('sub')) || $claims->get('sub') === ''
            || ! is_array($audience) || ! array_is_list($audience) || count($audience) !== 1 || ! is_string($audience[0]) || $audience[0] === ''
            || ($clientId !== null && $audience !== [$clientId])
            || ! $claims->get('iat') instanceof DateTimeImmutable || ! $claims->get('exp') instanceof DateTimeImmutable
            || $claims->has('client_id') || $claims->has('scopes') || $claims->has('events')) {
            throw OAuthServerException::invalidRequest('id_token_hint', 'The identity hint does not identify this issuer and client.');
        }

        return $token;
    }
}
