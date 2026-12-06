<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Contracts\Validation\Factory;
use Hypervel\Http\Client\HttpClientException;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\SubjectGenerator;
use Hypervel\Passport\ClientMetadataValidator;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Exceptions\InvalidClientMetadataException;
use Hypervel\Passport\Http\HttpsDestinationPolicy;
use Hypervel\Passport\RemoteDocumentFetcher;
use Hypervel\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use LengthException;
use UnexpectedValueException;

use function array_any;
use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_unique;
use function count;
use function is_string;
use function parse_url;

class ValidateClientMetadata
{
    /**
     * Extend Passport's complete metadata validation with identity-provider fields.
     */
    public function __construct(
        protected Factory $validation,
        protected ClientMetadataValidator $metadata,
        protected RemoteDocumentFetcher $documents,
        protected HttpsDestinationPolicy $destinations,
        protected SubjectGenerator $subjects,
        protected OidcSettingsResolver $settings,
    ) {
    }

    /**
     * Validate identity metadata and add it to the client's saved extensions.
     */
    public function handle(ClientMetadataValidated $event): void
    {
        foreach ([
            'id_token_encrypted_response_alg', 'id_token_encrypted_response_enc',
            'userinfo_signed_response_alg', 'userinfo_encrypted_response_alg', 'userinfo_encrypted_response_enc',
            'request_object_signing_alg', 'request_object_encryption_alg', 'request_object_encryption_enc',
        ] as $unsupported) {
            if (array_key_exists($unsupported, $event->submitted)) {
                throw InvalidClientMetadataException::invalidClientMetadata("The {$unsupported} metadata is not supported.");
            }
        }

        $validator = $this->validation->make($event->submitted, [
            'subject_type' => ['sometimes', 'required', Rule::in(['public', 'pairwise'])],
            'sector_identifier_uri' => ['sometimes', 'nullable', 'string'],
            'id_token_signed_response_alg' => ['sometimes', 'required', Rule::in(['RS256'])],
            'post_logout_redirect_uris' => ['sometimes', 'nullable', 'array', 'list'],
            'backchannel_logout_uri' => ['sometimes', 'nullable', 'string'],
            'backchannel_logout_session_required' => ['sometimes', 'boolean:strict'],
            'require_auth_time' => ['sometimes', 'boolean:strict'],
            'default_max_age' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'default_acr_values' => ['sometimes', 'nullable', 'array', 'list'],
        ])->stopOnFirstFailure();

        if ($validator->fails()) {
            throw InvalidClientMetadataException::invalidClientMetadata($validator->errors()->first());
        }

        $validated = $validator->validated();

        // Validate members after their containers, without expanding wildcard rules over untrusted input.
        foreach (['post_logout_redirect_uris', 'default_acr_values'] as $name) {
            $values = $validated[$name] ?? [];
            if (array_any($values, static fn (mixed $value): bool => ! is_string($value) || $value === '')) {
                throw InvalidClientMetadataException::invalidClientMetadata("The {$name} metadata must contain nonempty strings.");
            }
        }

        $redirects = $validated['post_logout_redirect_uris'] ?? [];

        if (count($redirects) !== count(array_unique($redirects, SORT_STRING))) {
            throw InvalidClientMetadataException::invalidClientMetadata('The post_logout_redirect_uris metadata must contain distinct strings.');
        }

        $validated += [
            'subject_type' => 'public',
            'id_token_signed_response_alg' => 'RS256',
            'backchannel_logout_session_required' => false,
            'require_auth_time' => false,
            'sector_identifier_uri' => null,
            'post_logout_redirect_uris' => null,
            'backchannel_logout_uri' => null,
            'default_max_age' => null,
            'default_acr_values' => null,
        ];

        foreach ($validated['post_logout_redirect_uris'] ?? [] as $uri) {
            try {
                $this->metadata->validateRedirectUri($uri, $event->validated['application_type']);
            } catch (InvalidClientMetadataException $exception) {
                throw InvalidClientMetadataException::invalidClientMetadata('Invalid post-logout redirect URI: ' . $exception->getMessage());
            }
        }

        $this->validateDestinations($validated, $event->validated['redirect_uris']);
        $event->extensions += $validated;
    }

    /**
     * Validate server-to-server destinations and pairwise sectors during registration only.
     *
     * @param array<string, mixed> $metadata
     * @param list<string> $redirectUris
     */
    protected function validateDestinations(array $metadata, array $redirectUris): void
    {
        // Configuration failures belong to the server, not the client's registration response.
        if ($metadata['subject_type'] === 'pairwise' && $this->settings->resolve()->pairwiseSecret === null) {
            throw InvalidClientMetadataException::invalidClientMetadata('Pairwise subjects are not configured on this server.');
        }

        try {
            if (isset($metadata['backchannel_logout_uri'])) {
                $this->destinations->validate($metadata['backchannel_logout_uri']);

                if (parse_url($metadata['backchannel_logout_uri'], PHP_URL_FRAGMENT) !== null) {
                    throw InvalidClientMetadataException::invalidClientMetadata('The back-channel logout URI cannot contain a fragment.');
                }
            }

            $sectorUri = $metadata['sector_identifier_uri'] ?? null;

            if ($sectorUri !== null) {
                $document = $this->documents->fetch($sectorUri);

                if (! array_is_list($document) || array_any($document, static fn (mixed $uri): bool => ! is_string($uri))
                    || array_diff($redirectUris, $document) !== []) {
                    throw InvalidClientMetadataException::invalidClientMetadata('The sector identifier document must list every registered redirect URI.');
                }
            }

            if ($metadata['subject_type'] === 'pairwise') {
                $this->subjects->sector($redirectUris, $sectorUri);
            }
        } catch (InvalidArgumentException|UnexpectedValueException|LengthException|HttpClientException|JsonException $exception) {
            throw InvalidClientMetadataException::invalidClientMetadata($exception->getMessage());
        }
    }
}
