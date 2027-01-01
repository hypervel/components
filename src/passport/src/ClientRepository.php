<?php

declare(strict_types=1);

namespace Hypervel\Passport;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Encryption\StringEncrypter;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Str;
use ReflectionMethod;
use RuntimeException;

use function array_values;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function json_decode;
use function json_encode;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;

class ClientRepository
{
    public const string STATELESS_PREFIX = 'passport_sc_';

    protected const string STATELESS_CONTEXT_KEY_PREFIX = '__passport.stateless.';

    protected const string COLUMNS_CONTEXT_KEY_PREFIX = '__passport.columns.';

    protected const string STATELESS_NAMESPACE = 'e62ba4a3-dafc-4450-8638-0e73b8a9aed1';

    protected const string RESOLVED_NAMESPACE = '7f3c1b0e-5a2d-4c8e-9b61-2d4f8a6e0c13';

    /**
     * Get a client by the given ID.
     */
    public function find(string|int $id): ?Client
    {
        if ($this->isStatelessIdentifier($id)) {
            return $this->findStateless((string) $id);
        }

        if ($this->isResolvableIdentifier($id)) {
            return $this->findResolved((string) $id);
        }

        return $this->findStored($id);
    }

    /**
     * Look up a stored client by its database key.
     */
    protected function findStored(string|int $id): ?Client
    {
        $model = Passport::clientModel();

        return app(PassportCache::class)->findClient($model, $id, static function () use ($model, $id): ?Client {
            $client = new $model;

            if (in_array($client->getKeyName(), $client->uniqueIds(), true)
                && ! (fn () => $this->isValidUniqueId($id))->call($client)) {
                return null;
            }

            // Authentication must observe client revocation and secret changes without replica lag.
            return $client->newQuery()->requireWriter()->find($id)?->unsetRelations();
        });
    }

    /**
     * Determine if the given identifier should be passed to the client resolver.
     */
    public function isResolvableIdentifier(string|int $id): bool
    {
        if (Passport::$clientResolver === null || $this->isStatelessIdentifier($id)) {
            return false;
        }

        if (Passport::clientModel() === Client::class) {
            return ! Str::isUuid((string) $id);
        }

        $client = Passport::client();

        return ! in_array($client->getKeyName(), $client->uniqueIds(), true)
            || ! (fn () => $this->isValidUniqueId($id))->call($client);
    }

    /**
     * Get the client for the given identifier using the client resolver.
     */
    protected function findResolved(string $id): ?Client
    {
        $key = Passport::client()->registrationIdFor(static::RESOLVED_NAMESPACE, $id);
        $resolver = Passport::$clientResolver;
        $cache = app(PassportCache::class);
        // @phpstan-ignore argument.type (called only for an identifier the resolver handles)
        $client = $cache->rememberResolverDecision($key, $resolver, function () use ($resolver, $id, $cache, $key): ?Client {
            $stored = $cache->findRegistration($key);
            // @phpstan-ignore callable.nonCallable (called only for an identifier the resolver handles)
            $client = $resolver($id, $stored);
            if ($client === null || (! $client->exists && $stored !== null)) {
                return null;
            }

            $client = clone $client;

            return $client->exists ? $client : $this->prepareResolved($client, $id, $key);
        });

        if ($client?->exists) {
            $stored = $this->findStored($client->getKey());

            return $client->is($stored) ? $stored : null;
        }

        return $cache->findRegistration($key) ?? ($client === null ? null : clone $client);
    }

    /**
     * Restrict an unsaved resolved client to public authorization.
     */
    protected function prepareResolved(Client $client, string $id, string $key): ?Client
    {
        $name = $client->name ?? $id;
        $redirects = $client->redirect_uris ?? [];
        $revoked = (bool) $client->revoked;
        $columns = $this->clientColumns($client, filterAttributes: true);
        $client->setRawAttributes(Arr::only($client->getAttributes(), $columns));

        return $this->preparePublicClient($client, $key, $name, $redirects, $revoked, $columns);
    }

    /**
     * Get an active client by the given ID.
     */
    public function findActive(string|int $id): ?Client
    {
        $client = $this->find($id);

        return $client && ! $client->revoked && $this->allowsClient($client) ? $client : null;
    }

    /**
     * Determine whether the current request may use the client.
     */
    protected function allowsClient(Client $client): bool
    {
        if (Passport::$clientAuthenticationCallback !== null
            && ! (Passport::$clientAuthenticationCallback)($client)) {
            return false;
        }

        return Passport::tenancyIntegration()?->allowsClient($client) ?? true;
    }

    // Deprecated user lookup helpers are omitted; use the user's oauthApps() relation.

    /**
     * Get the latest active personal access client for the given user provider.
     *
     * @throws RuntimeException
     */
    public function personalAccessClient(string $provider): Client
    {
        return Passport::client()
            ->newQuery()
            ->requireWriter()
            ->where('revoked', false)
            ->whereJsonContains('grant_types', 'personal_access')
            ->where(function (Builder $query) use ($provider): void {
                $query->when($provider === Passport::defaultProvider(), function (Builder $query): void {
                    $query->orWhereNull('provider');
                })->orWhere('provider', $provider);
            })
            ->latest()
            ->lazy(100)
            ->first(fn (Client $client): bool => $this->allowsClient($client))
            ?? throw new RuntimeException(
                "Personal access client not found for '{$provider}' user provider. Please create one."
            );
    }

    /**
     * Store a new client.
     *
     * @param string[] $grantTypes
     * @param string[] $redirectUris
     * @param null|OAuthenticatable $user
     */
    protected function create(
        string $name,
        array $grantTypes,
        array $redirectUris = [],
        ?string $provider = null,
        bool $confidential = true,
        ?Authenticatable $user = null
    ): Client {
        $client = Passport::client();

        $attributes = [
            'name' => $name,
            'secret' => $confidential ? Str::random(40) : null,
            'provider' => $provider,
            'revoked' => false,
            ...$this->redirectAndGrantAttributes($this->clientColumns($client), $grantTypes, $redirectUris),
        ];

        return match (true) {
            ! is_null($user) => $user->oauthApps()->forceCreate($attributes),
            default => $client->newQuery()->forceCreate($attributes),
        };
    }

    /**
     * Get the redirect URI and grant type attributes for the given columns.
     *
     * @param string[] $columns
     * @param string[] $grantTypes
     * @param string[] $redirectUris
     * @return array<string, mixed>
     */
    protected function redirectAndGrantAttributes(array $columns, array $grantTypes, array $redirectUris): array
    {
        return ['redirect_uris' => $redirectUris, 'grant_types' => $grantTypes];
    }

    /**
     * Read the schema only when filtering extra attributes or a repository override needs it.
     *
     * @return list<string>
     */
    private function clientColumns(Client $client, bool $filterAttributes = false): array
    {
        // The base repository always uses the modern schema. Overrides receive the actual table columns.
        if (! $filterAttributes && (static::class === self::class
            || (new ReflectionMethod($this, 'redirectAndGrantAttributes'))->class === self::class)) {
            return [];
        }

        $connection = $client->getConnection();
        $table = $client->getTable();

        return RequestContext::getOrSetValue(
            static::COLUMNS_CONTEXT_KEY_PREFIX . json_encode([$connection->getName(), $connection->getTablePrefix(), $table], JSON_THROW_ON_ERROR),
            static fn (): array => $connection->getSchemaBuilder()->getColumnListing($table),
        );
    }

    /**
     * Store a new personal access token client.
     */
    public function createPersonalAccessGrantClient(string $name, ?string $provider = null): Client
    {
        return $this->create($name, ['personal_access'], [], $provider);
    }

    // Password-grant clients are omitted; use authorization code with PKCE or device authorization.

    /**
     * Store a new client credentials grant client.
     */
    public function createClientCredentialsGrantClient(string $name): Client
    {
        return $this->create($name, ['client_credentials']);
    }

    // Implicit-grant clients are omitted; use authorization code with PKCE.

    /**
     * Store a new device authorization grant client.
     *
     * @param null|OAuthenticatable $user
     */
    public function createDeviceAuthorizationGrantClient(
        string $name,
        bool $confidential = true,
        ?Authenticatable $user = null
    ): Client {
        return $this->create(
            $name,
            ['urn:ietf:params:oauth:grant-type:device_code', 'refresh_token'],
            [],
            null,
            $confidential,
            $user
        );
    }

    /**
     * Store a new authorization code grant client.
     *
     * @param string[] $redirectUris
     * @param null|OAuthenticatable $user
     */
    public function createAuthorizationCodeGrantClient(
        string $name,
        array $redirectUris,
        bool $confidential = true,
        ?Authenticatable $user = null,
        bool $enableDeviceFlow = false
    ): Client {
        $grantTypes = ['authorization_code', 'refresh_token'];

        if ($enableDeviceFlow) {
            $grantTypes[] = 'urn:ietf:params:oauth:grant-type:device_code';
        }

        return $this->create($name, $grantTypes, $redirectUris, null, $confidential, $user);
    }

    /**
     * Create a stateless authorization code grant client and get its identifier.
     *
     * @param string[] $redirectUris
     * @param array<string, mixed> $attributes
     */
    public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
    {
        $payload = $this->encrypter()->encryptString(json_encode([
            'typ' => 'passport_client',
            'jti' => Str::random(40),
            'name' => $name,
            'redirect_uris' => array_values($redirectUris),
            'attributes' => $attributes,
            'iat' => Date::now()->getTimestamp(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return static::STATELESS_PREFIX . rtrim(strtr($payload, '+/', '-_'), '=');
    }

    /**
     * Determine if the given identifier belongs to a stateless client.
     */
    public function isStatelessIdentifier(string|int $id): bool
    {
        return is_string($id) && str_starts_with($id, static::STATELESS_PREFIX);
    }

    /**
     * Get the stored or unsaved client for the given stateless identifier.
     */
    protected function findStateless(string $id): ?Client
    {
        $payload = RequestContext::getOrSetValue(static::STATELESS_CONTEXT_KEY_PREFIX . $id, fn () => $this->decodeStatelessIdentifier($id));
        if ($payload === null) {
            return null;
        }

        $client = Passport::client();
        $key = $client->registrationIdFor(static::STATELESS_NAMESPACE, $payload['jti']);
        if ($stored = app(PassportCache::class)->findRegistration($key)) {
            return $stored;
        }

        if (Date::createFromTimestamp($payload['iat'])->add(Passport::statelessClientsExpireIn())->isPast()) {
            return null;
        }

        $columns = $this->clientColumns($client, $payload['attributes'] !== []);
        if ($payload['attributes'] !== []) {
            $client->forceFill(Arr::only($payload['attributes'], $columns));
        }

        return $this->preparePublicClient($client, $key, $payload['name'], $payload['redirect_uris'], false, $columns);
    }

    /**
     * Prepare a public registration for persistence on first approval.
     *
     * @param string[] $redirectUris
     * @param list<string> $columns
     */
    private function preparePublicClient(Client $client, string $key, string $name, array $redirectUris, bool $revoked, array $columns): Client
    {
        return $client->forceFill([
            $client->getKeyName() => null,
            'registration_id' => $key,
            'name' => $name,
            ...$this->redirectAndGrantAttributes($columns, ['authorization_code', 'refresh_token'], $redirectUris),
            'owner_type' => null,
            'owner_id' => null,
            'third_party' => true,
            'token_endpoint_auth_method' => null,
            'provider' => null,
            'secret' => null,
            'revoked' => $revoked,
        ]);
    }

    /**
     * Decode the payload of the given stateless identifier.
     *
     * @return null|array{jti: string, name: string, redirect_uris: string[], attributes: array<string, mixed>, iat: int}
     */
    protected function decodeStatelessIdentifier(string $id): ?array
    {
        try {
            $payload = json_decode($this->encrypter()->decryptString(
                strtr(substr($id, strlen(static::STATELESS_PREFIX)), '-_', '+/')
            ), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($payload) || ($payload['typ'] ?? null) !== 'passport_client'
            || ! is_string($payload['jti'] ?? null) || $payload['jti'] === ''
            || ! is_string($payload['name'] ?? null) || ! is_array($payload['redirect_uris'] ?? null)
            || ! is_array($payload['attributes'] ?? null) || ! is_int($payload['iat'] ?? null)) {
            return null;
        }

        return $payload;
    }

    /**
     * Get the encrypter used for stateless client identifiers.
     */
    protected function encrypter(): StringEncrypter
    {
        return app('encrypter');
    }

    // The deprecated update() helper is omitted; update the client model directly.

    /**
     * Regenerate the client secret.
     */
    public function regenerateSecret(Client $client): bool
    {
        return $client->forceFill([
            'secret' => Str::random(40),
        ])->save();
    }

    // The deprecated delete() helper is omitted; use Client::revoke().
}
