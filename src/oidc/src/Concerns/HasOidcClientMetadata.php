<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Concerns;

use Hypervel\Passport\Client;

/**
 * @mixin Client
 * @property string $subject_type
 * @property null|string $sector_identifier_uri
 * @property string $id_token_signed_response_alg
 * @property null|list<string> $post_logout_redirect_uris
 * @property null|string $backchannel_logout_uri
 * @property bool $backchannel_logout_session_required
 * @property bool $require_auth_time
 * @property null|int $default_max_age
 * @property null|list<string> $default_acr_values
 */
trait HasOidcClientMetadata
{
    /**
     * Initialize identity metadata while retaining application model defaults.
     */
    public function initializeHasOidcClientMetadata(): void
    {
        $this->attributes += [
            'subject_type' => 'public',
            'id_token_signed_response_alg' => 'RS256',
            'backchannel_logout_session_required' => false,
            'require_auth_time' => false,
        ];

        $this->mergeCasts([
            'post_logout_redirect_uris' => 'array',
            'backchannel_logout_session_required' => 'boolean',
            'require_auth_time' => 'boolean',
            'default_max_age' => 'integer',
            'default_acr_values' => 'array',
        ]);
    }
}
