<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use InvalidArgumentException;
use SensitiveParameter;

use function array_any;
use function array_is_list;
use function array_unique;
use function array_values;
use function is_array;
use function is_string;
use function strlen;

readonly class OidcSettings
{
    /**
     * Define identity-token lifetime and claim release policy for one server.
     *
     * @param array<int|string, list<string>> $scopeClaims
     */
    public function __construct(
        public int $idTokenLifetime,
        public array $scopeClaims,
        #[SensitiveParameter]
        public ?string $pairwiseSecret,
    ) {
        if ($idTokenLifetime <= 0) {
            throw new InvalidArgumentException('The OIDC ID-token lifetime must be positive.');
        }

        if ($pairwiseSecret !== null && strlen($pairwiseSecret) < 32) {
            throw new InvalidArgumentException('Pairwise subjects require a durable OIDC secret of at least 32 bytes.');
        }

        foreach ($scopeClaims as $scope => $claims) {
            if ($scope === '' || ! is_array($claims) || ! array_is_list($claims)
                || array_any($claims, static fn (mixed $claim): bool => ! is_string($claim) || $claim === '')) {
                throw new InvalidArgumentException('OIDC scope claims must map scope names to lists of claim names.');
            }
        }
    }

    /**
     * Return the profile claims associated with the supplied scopes.
     *
     * @param array<int, int|string> $scopes
     * @return list<string>
     */
    public function claimsForScopes(array $scopes): array
    {
        $claims = [];

        foreach ($scopes as $scope) {
            foreach ($this->scopeClaims[$scope] ?? [] as $claim) {
                $claims[] = $claim;
            }
        }

        return array_values(array_unique($claims));
    }
}
