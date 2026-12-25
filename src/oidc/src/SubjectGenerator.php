<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Passport\Client;
use InvalidArgumentException;

use function array_unique;
use function array_values;
use function base64_encode;
use function count;
use function hash_hmac;
use function is_string;
use function json_encode;
use function parse_url;
use function preg_match;
use function rtrim;
use function strlen;
use function strtolower;
use function strtr;

class SubjectGenerator
{
    /**
     * Create the subject generator.
     */
    public function __construct(protected OidcSettingsResolver $settings)
    {
    }

    /**
     * Derive the client's public or pairwise subject for an authenticated user.
     */
    public function generate(OidcAuthenticatable $user, string $provider, Client $client, string $issuer): string
    {
        $subject = $user->getOidcSubject($provider);

        if ($subject === '' || strlen($subject) > 255 || preg_match('/[^\x00-\x7F]/', $subject) === 1) {
            throw new InvalidArgumentException('OIDC subjects must contain between 1 and 255 ASCII characters.');
        }

        if ($client->getAttribute('subject_type') === 'public') {
            return $subject;
        }

        if ($client->getAttribute('subject_type') !== 'pairwise') {
            throw new InvalidArgumentException('The OIDC client subject type must be public or pairwise.');
        }

        $secret = $this->settings->resolve()->pairwiseSecret;

        if ($secret === null) {
            throw new InvalidArgumentException('Pairwise subjects require a durable OIDC secret of at least 32 bytes.');
        }

        $sector = $this->sector($client->redirect_uris, $client->getAttribute('sector_identifier_uri'));

        // JSON preserves tuple boundaries even when an application supplies its own subject format.
        return rtrim(strtr(base64_encode(hash_hmac(
            'sha256',
            json_encode([$issuer, $sector, $subject], JSON_THROW_ON_ERROR),
            $secret,
            true,
        )), '+/', '-_'), '=');
    }

    /**
     * Resolve a sector from validated registration URLs without fetching them.
     *
     * @param array<int, string> $redirectUris
     */
    public function sector(array $redirectUris, ?string $sectorUri): string
    {
        $hosts = [];

        foreach ($sectorUri === null ? $redirectUris : [$sectorUri] as $uri) {
            $host = parse_url($uri, PHP_URL_HOST);

            if (! is_string($host) || $host === '') {
                throw new InvalidArgumentException('Pairwise clients without a redirect hostname must register a sector_identifier_uri.');
            }

            $hosts[] = strtolower($host);
        }

        $hosts = array_values(array_unique($hosts));

        if (count($hosts) !== 1) {
            throw new InvalidArgumentException('Pairwise clients with multiple redirect hosts or no redirects must register a sector_identifier_uri.');
        }

        return $hosts[0];
    }
}
