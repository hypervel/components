<?php

declare(strict_types=1);

namespace Hypervel\Passport;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Auth\AuthManager;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Http\Request;
use Hypervel\Passport\Bridge\AccessToken as AccessTokenEntity;
use Hypervel\Passport\Contracts\AccountSelectionViewResponse;
use Hypervel\Passport\Contracts\AuthorizationViewResponse;
use Hypervel\Passport\Contracts\DeviceAuthorizationViewResponse;
use Hypervel\Passport\Contracts\DeviceUserCodeViewResponse;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Http\Responses\SimpleViewResponse;
use Hypervel\Passport\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Tenancy\TenancyManager;
use League\OAuth2\Server\ResourceServer;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use LogicException;
use Mockery;
use Psr\Http\Message\ServerRequestInterface;

use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_unique;
use function array_values;
use function explode;
use function func_num_args;
use function implode;
use function in_array;
use function is_array;
use function is_callable;
use function is_null;
use function ltrim;
use function rtrim;
use function str_ends_with;

class Passport
{
    public const string DEFAULT_GUARD = 'passport';

    public const string DEFAULT_COOKIE = 'hypervel_token';

    public const int DEFAULT_CACHE_TTL = 300;

    public const string DEFAULT_CACHE_PREFIX = 'passport';

    public const string REGISTRATION_SCOPE = 'passport:register';

    protected const bool DEFAULT_VALIDATE_KEY_PERMISSIONS = true;

    protected const bool DEFAULT_REVOKE_REFRESH_TOKEN_AFTER_USE = true;

    protected const bool DEFAULT_DEVICE_CODE_GRANT_ENABLED = true;

    protected const string DEFAULT_SCOPE = '';

    protected const array DEFAULT_SCOPES = [];

    protected const array DEFAULT_RESOURCES = [];

    protected const bool DEFAULT_IGNORE_CSRF_TOKEN = false;

    /** @var class-string<AccessTokenEntity> */
    protected const string DEFAULT_ACCESS_TOKEN_ENTITY = AccessTokenEntity::class;

    /** @var class-string<AuthCode> */
    protected const string DEFAULT_AUTH_CODE_MODEL = AuthCode::class;

    /** @var class-string<PushedAuthorizationRequest> */
    protected const string DEFAULT_PUSHED_AUTHORIZATION_REQUEST_MODEL = PushedAuthorizationRequest::class;

    /** @var class-string<DeviceCode> */
    protected const string DEFAULT_DEVICE_CODE_MODEL = DeviceCode::class;

    /** @var class-string<Client> */
    protected const string DEFAULT_CLIENT_MODEL = Client::class;

    /** @var class-string<Consent> */
    protected const string DEFAULT_CONSENT_MODEL = Consent::class;

    /** @var class-string<Token> */
    protected const string DEFAULT_TOKEN_MODEL = Token::class;

    /** @var class-string<RefreshToken> */
    protected const string DEFAULT_REFRESH_TOKEN_MODEL = RefreshToken::class;

    /** @var class-string<RefreshTokenFamily> */
    protected const string DEFAULT_REFRESH_TOKEN_FAMILY_MODEL = RefreshTokenFamily::class;

    /** @var class-string<SigningKey> */
    protected const string DEFAULT_SIGNING_KEY_MODEL = SigningKey::class;

    protected const bool DEFAULT_UNSERIALIZES_COOKIES = false;

    protected const bool DEFAULT_DECRYPTS_COOKIES = true;

    protected const bool DEFAULT_WITH_INHERITED_SCOPES = false;

    protected const bool DEFAULT_REGISTERS_ROUTES = true;

    protected const bool DEFAULT_DYNAMIC_CLIENT_REGISTRATION_ENABLED = false;

    protected const array DEFAULT_INHERITED_GRANT_ATTRIBUTES = [];

    /**
     * Indicates if Passport should validate the permissions of its encryption keys.
     */
    public static bool $validateKeyPermissions = self::DEFAULT_VALIDATE_KEY_PERMISSIONS;

    /**
     * Indicates if the refresh token should be revoked after use.
     */
    public static bool $revokeRefreshTokenAfterUse = self::DEFAULT_REVOKE_REFRESH_TOKEN_AFTER_USE;

    /**
     * Indicates if the device authorization grant type is enabled.
     */
    public static bool $deviceCodeGrantEnabled = self::DEFAULT_DEVICE_CODE_GRANT_ENABLED;

    // Implicit and password grants are omitted; use authorization code with PKCE or device authorization.

    /**
     * The default scope.
     */
    public static string $defaultScope = self::DEFAULT_SCOPE;

    /**
     * All of the scopes defined for the application.
     *
     * @var array<string, string>
     */
    public static array $scopes = self::DEFAULT_SCOPES;

    /** @var array<string, string> */
    protected static array $resources = self::DEFAULT_RESOURCES;

    /**
     * The interval when access tokens expire.
     */
    public static ?DateInterval $tokensExpireIn = null;

    /**
     * The date when refresh tokens expire.
     */
    public static ?DateInterval $refreshTokensExpireIn = null;

    /**
     * The date when personal access tokens expire.
     */
    public static ?DateInterval $personalAccessTokensExpireIn = null;

    /**
     * The interval when client credentials tokens expire.
     */
    public static ?DateInterval $clientCredentialsTokensExpireIn = null;

    /** The lifetime of an unapproved stateless client. */
    public static ?DateInterval $statelessClientsExpireIn = null;

    /**
     * The maximum lifetime of proof-bound access tokens.
     */
    public static ?DateInterval $dpopTokensExpireIn = null;

    /**
     * The interval for remembering user approval, or null for indefinite approval.
     */
    public static ?DateInterval $rememberConsentFor = null;

    /**
     * The name for API token cookies.
     */
    public static string $cookie = self::DEFAULT_COOKIE;

    /**
     * Indicates if Passport should ignore incoming CSRF tokens.
     */
    public static bool $ignoreCsrfToken = self::DEFAULT_IGNORE_CSRF_TOKEN;

    /**
     * The storage location of the encryption keys.
     */
    public static ?string $keyPath = null;

    /**
     * The access token entity class name.
     *
     * @var class-string<AccessTokenEntity>
     */
    public static string $accessTokenEntity = self::DEFAULT_ACCESS_TOKEN_ENTITY;

    /**
     * The auth code model class name.
     *
     * @var class-string<AuthCode>
     */
    public static string $authCodeModel = self::DEFAULT_AUTH_CODE_MODEL;

    /**
     * The device code model class name.
     *
     * @var class-string<DeviceCode>
     */
    public static string $deviceCodeModel = self::DEFAULT_DEVICE_CODE_MODEL;

    /**
     * The client model class name.
     *
     * @var class-string<Client>
     */
    public static string $clientModel = self::DEFAULT_CLIENT_MODEL;

    /**
     * The consent model class name.
     *
     * @var class-string<Consent>
     */
    public static string $consentModel = self::DEFAULT_CONSENT_MODEL;

    /**
     * The pushed authorization request model class name.
     *
     * @var class-string<PushedAuthorizationRequest>
     */
    public static string $pushedAuthorizationRequestModel = self::DEFAULT_PUSHED_AUTHORIZATION_REQUEST_MODEL;

    // Client IDs always use UUIDs; the pre-13 integer-ID toggle is omitted.

    /**
     * The token model class name.
     *
     * @var class-string<Token>
     */
    public static string $tokenModel = self::DEFAULT_TOKEN_MODEL;

    /**
     * The refresh token model class name.
     *
     * @var class-string<RefreshToken>
     */
    public static string $refreshTokenModel = self::DEFAULT_REFRESH_TOKEN_MODEL;

    /**
     * The refresh token family model class name.
     *
     * @var class-string<RefreshTokenFamily>
     */
    public static string $refreshTokenFamilyModel = self::DEFAULT_REFRESH_TOKEN_FAMILY_MODEL;

    /**
     * The signing key model class name.
     *
     * @var class-string<SigningKey>
     */
    public static string $signingKeyModel = self::DEFAULT_SIGNING_KEY_MODEL;

    /**
     * Indicate if Passport should unserialize cookies.
     */
    public static bool $unserializesCookies = self::DEFAULT_UNSERIALIZES_COOKIES;

    /**
     * Indicates if Passport should decrypt cookies.
     */
    public static bool $decryptsCookies = self::DEFAULT_DECRYPTS_COOKIES;

    /**
     * The callback that should be used to generate JWT encryption keys.
     *
     * @var null|(Closure(Encrypter): string)
     */
    public static ?Closure $tokenEncryptionKeyCallback = null;

    /** @var null|(Closure(string, ?Client): ?Client) */
    public static ?Closure $clientResolver = null;

    /**
     * Indicates the scope should inherit its parent scope.
     */
    public static bool $withInheritedScopes = self::DEFAULT_WITH_INHERITED_SCOPES;

    /**
     * The authorization server response type.
     */
    public static ?ResponseTypeInterface $authorizationServerResponseType = null;

    /**
     * Indicates if Passport routes will be registered.
     */
    public static bool $registersRoutes = self::DEFAULT_REGISTERS_ROUTES;

    /**
     * Indicates if the dynamic client registration endpoint is enabled.
     */
    public static bool $dynamicClientRegistrationEnabled = self::DEFAULT_DYNAMIC_CLIENT_REGISTRATION_ENABLED;

    // Deprecated JSON API routes are omitted; applications define their own management routes.

    /**
     * The callback used to authenticate access tokens.
     *
     * @var null|(Closure(Token, bool): bool)
     */
    public static ?Closure $accessTokenAuthenticationCallback = null;

    /**
     * The callback used to authenticate clients.
     *
     * @var null|(Closure(Client): bool)
     */
    public static ?Closure $clientAuthenticationCallback = null;

    /**
     * The callback authorizing another client to inspect an access token.
     *
     * @var null|(Closure(Client, Token): bool)
     */
    public static ?Closure $introspectionAuthorizationCallback = null;

    /**
     * The callback resolving protected-resource discovery for an authentication challenge.
     *
     * @var null|(Closure(Request): ?string)
     */
    public static ?Closure $resourceMetadataCallback = null;

    /**
     * The grant attributes inherited by issued credentials.
     *
     * @var list<string>
     */
    public static array $inheritedGrantAttributes = self::DEFAULT_INHERITED_GRANT_ATTRIBUTES;

    /**
     * The callback used to bind API cookies to the current request.
     *
     * @var null|(Closure(Request): ?string)
     */
    public static ?Closure $cookieBindingCallback = null;

    /**
     * The callback used to add access token claims.
     *
     * @var null|(Closure(Token): array<string, mixed>)
     */
    public static ?Closure $accessTokenClaimsCallback = null;

    /**
     * The callback used to determine whether a refresh token may be issued.
     *
     * @var null|(Closure(Token): bool)
     */
    public static ?Closure $issueRefreshTokensCallback = null;

    /**
     * The active tenancy integration for this worker, when Tenancy is enabled.
     *
     * @internal
     */
    protected static ?TenancyIntegration $tenancy = null;

    // The deprecated setDefaultScope() alias is omitted; use defaultScopes().

    /**
     * Set or get the default scopes.
     *
     * Given scopes persist for the worker lifetime and affect every request.
     *
     * @param null|string|string[] $scopes
     * @return string[]
     */
    #[BootOnly(whenNotDefault: 'scopes')]
    public static function defaultScopes(array|string|null $scopes = null): array
    {
        if (! is_null($scopes)) {
            static::$defaultScope = is_array($scopes) ? implode(' ', $scopes) : $scopes;
        }

        return static::$defaultScope ? explode(' ', static::$defaultScope) : [];
    }

    /**
     * Return the scopes in the given list that are actually defined scopes for the application.
     *
     * @param string[] $scopes
     * @return string[]
     */
    public static function validScopes(array $scopes): array
    {
        return array_values(array_unique(array_intersect($scopes, array_keys(static::configuredScopes()))));
    }

    /**
     * Get all of the defined scope IDs.
     *
     * @return string[]
     */
    public static function scopeIds(): array
    {
        return static::scopes()->pluck('id')->values()->all();
    }

    /**
     * Determine if the given scope has been defined.
     */
    public static function hasScope(string $id): bool
    {
        return $id === '*' || array_key_exists($id, static::configuredScopes());
    }

    /**
     * Get all of the scopes defined for the application.
     *
     * @return Collection<int, Scope>
     */
    public static function scopes(): Collection
    {
        return collect(static::configuredScopes())->map(
            fn (string $description, string $id): Scope => new Scope($id, $description)
        )->values();
    }

    /**
     * Get all of the scopes matching the given IDs.
     *
     * @param string[] $ids
     * @return list<Scope>
     */
    public static function scopesFor(array $ids): array
    {
        $scopes = static::configuredScopes();

        return collect($ids)->map(
            fn (string $id): ?Scope => isset($scopes[$id]) ? new Scope($id, $scopes[$id]) : null
        )->filter()->values()->all();
    }

    /**
     * Get the global scopes and any scopes belonging to the current server.
     *
     * @return array<string, string>
     */
    protected static function configuredScopes(): array
    {
        // Scope names may be numeric; array unpacking would renumber their keys.
        return app()->bound(ServerSettingsResolver::class)
            ? array_replace(static::$scopes, app(ServerFactory::class)->settings()->scopes)
            : static::$scopes;
    }

    /**
     * Define the scopes for the application.
     *
     * The catalog persists in a static property and affects every request on the worker.
     *
     * @param array<string, string> $scopes
     */
    #[BootOnly]
    public static function tokensCan(array $scopes): void
    {
        static::$scopes = $scopes;
    }

    /**
     * Define the resources tokens may access.
     *
     * The catalog persists in a static property and affects every request on the worker.
     *
     * @param array<string, string> $resources
     */
    #[BootOnly]
    public static function tokensCanAccess(array $resources): void
    {
        ProtectedResource::validateIdentifiers($resources);
        static::$resources = $resources;
    }

    /**
     * Determine whether a resource has been defined.
     */
    public static function hasResource(string $identifier): bool
    {
        return array_key_exists($identifier, static::configuredResources());
    }

    /**
     * Get the resources matching the given identifiers.
     *
     * @param list<string> $identifiers
     * @return list<ProtectedResource>
     */
    public static function resourcesFor(array $identifiers): array
    {
        $resources = static::configuredResources();
        $matched = [];

        foreach ($identifiers as $identifier) {
            if (isset($resources[$identifier])) {
                $matched[] = new ProtectedResource($identifier, $resources[$identifier]);
            }
        }

        return $matched;
    }

    /**
     * Get the global resources and those belonging to the current server.
     *
     * @return array<string, string>
     */
    protected static function configuredResources(): array
    {
        return app()->bound(ServerSettingsResolver::class)
            ? [...static::$resources, ...app(ServerFactory::class)->settings()->resources]
            : static::$resources;
    }

    /**
     * Get or set how long user approval is remembered.
     *
     * A given duration, including null, persists for every subsequent request on the worker.
     */
    #[BootOnly(whenProvided: 'duration')]
    public static function rememberConsentFor(DateTimeInterface|DateInterval|null $duration = null): ?DateInterval
    {
        if (func_num_args() === 0) {
            return static::$rememberConsentFor;
        }

        return static::$rememberConsentFor = $duration instanceof DateTimeInterface
            ? Date::now()->diff($duration)
            : $duration;
    }

    /**
     * Get or set when access tokens expire.
     *
     * Cached servers retain a given lifetime across requests.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function tokensExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if (is_null($date)) {
            return static::$tokensExpireIn ??= new DateInterval('P1Y');
        }

        return static::$tokensExpireIn = $date instanceof DateTimeInterface
            ? Date::now()->diff($date)
            : $date;
    }

    /**
     * Get or set when refresh tokens expire.
     *
     * Cached servers retain a given lifetime across requests.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function refreshTokensExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if (is_null($date)) {
            return static::$refreshTokensExpireIn ??= new DateInterval('P1Y');
        }

        return static::$refreshTokensExpireIn = $date instanceof DateTimeInterface
            ? Date::now()->diff($date)
            : $date;
    }

    /**
     * Get or set when personal access tokens expire.
     *
     * Cached servers retain a given lifetime across requests.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function personalAccessTokensExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if (is_null($date)) {
            return static::$personalAccessTokensExpireIn ??= new DateInterval('P1Y');
        }

        return static::$personalAccessTokensExpireIn = $date instanceof DateTimeInterface
            ? Date::now()->diff($date)
            : $date;
    }

    /**
     * Get or set when client credentials grant tokens expire.
     *
     * Cached servers retain a given lifetime across requests.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function clientCredentialsTokensExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if (is_null($date)) {
            return static::$clientCredentialsTokensExpireIn ?? static::tokensExpireIn();
        }

        return static::$clientCredentialsTokensExpireIn = $date instanceof DateTimeInterface
            ? Date::now()->diff($date)
            : $date;
    }

    /**
     * Get or set the lifetime of unapproved stateless clients for this worker.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function statelessClientsExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if ($date === null) {
            return static::$statelessClientsExpireIn ??= new DateInterval('P30D');
        }

        return static::$statelessClientsExpireIn = $date instanceof DateTimeInterface ? Date::now()->diff($date) : $date;
    }

    /**
     * Get or set the maximum lifetime of proof-bound access tokens.
     *
     * A given lifetime persists for every subsequent request on the worker.
     */
    #[BootOnly(whenNotDefault: 'date')]
    public static function dpopTokensExpireIn(DateTimeInterface|DateInterval|null $date = null): DateInterval
    {
        if (is_null($date)) {
            return static::$dpopTokensExpireIn ??= new DateInterval('PT5M');
        }

        return static::$dpopTokensExpireIn = $date instanceof DateTimeInterface
            ? Date::now()->diff($date)
            : $date;
    }

    /**
     * Get or set the name for API token cookies.
     *
     * A given name persists in a static property and affects every request on the worker.
     */
    #[BootOnly(whenNotDefault: 'cookie')]
    public static function cookie(?string $cookie = null): string
    {
        if (is_null($cookie)) {
            return static::$cookie;
        }

        return static::$cookie = $cookie;
    }

    /**
     * Indicate that Passport should ignore incoming CSRF tokens.
     *
     * This policy persists in a static property and affects every request on the worker.
     */
    #[BootOnly]
    public static function ignoreCsrfToken(bool $ignoreCsrfToken = true): void
    {
        static::$ignoreCsrfToken = $ignoreCsrfToken;
    }

    /**
     * Set the current user for the application with the given scopes.
     *
     * This replaces the coroutine's authenticated user and default guard with test state.
     *
     * @param OAuthenticatable $user
     * @param string[] $scopes
     * @param list<string> $resources
     * @return OAuthenticatable
     */
    #[TestsOnly]
    public static function actingAs(
        Authenticatable $user,
        array $scopes = [],
        ?string $guard = self::DEFAULT_GUARD,
        ?Client $client = null,
        array $resources = [],
    ): Authenticatable {
        $token = new AccessToken([
            'oauth_client_id' => $client?->getKey(),
            'oauth_audiences' => $resources ?: ($client === null ? [] : [(string) $client->getKey()]),
            'oauth_user_id' => $user->getAuthIdentifier(),
            'user_id' => $user->getAuthIdentifier(),
            'oauth_scopes' => $scopes,
        ]);

        $user->withAccessToken($token);

        if (isset($user->wasRecentlyCreated) && $user->wasRecentlyCreated) {
            $user->wasRecentlyCreated = false;
        }

        app('auth')->guard($guard)->setUser($user);

        app('auth')->shouldUse($guard);

        return $user;
    }

    /**
     * Set the current client for the application with the given scopes.
     *
     * This installs a resource-server mock and authenticated client in the coroutine's context.
     *
     * @param string[] $scopes
     * @param list<string> $resources
     */
    #[TestsOnly]
    public static function actingAsClient(Client $client, array $scopes = [], ?string $guard = self::DEFAULT_GUARD, array $resources = []): Client
    {
        $mock = Mockery::mock(ResourceServer::class);
        $mock->shouldReceive('validateAuthenticatedRequest')->andReturnUsing(
            fn (ServerRequestInterface $request) => $request
                ->withAttribute('oauth_client_id', (string) $client->getKey())
                ->withAttribute('oauth_audiences', $resources ?: [(string) $client->getKey()])
                ->withAttribute('oauth_scopes', $scopes)
                ->withAttribute('oauth_user_id', (string) $client->getKey())
        );

        CoroutineContext::set(ServerFactory::RESOURCE_SERVER_CONTEXT_KEY, $mock);

        /** @var TokenGuard $passportGuard */
        $passportGuard = app('auth')->guard($guard);

        $passportGuard->setClient($client);

        app('auth')->shouldUse($guard);

        return $client;
    }

    /**
     * Get the provider for personal access clients without an explicit provider.
     */
    public static function defaultProvider(): ?string
    {
        return app(AuthManager::class)->getUserProviderName(static::DEFAULT_GUARD);
    }

    /**
     * Set the storage location of the encryption keys.
     *
     * Cached servers retain their loaded keys for the worker lifetime.
     */
    #[BootOnly]
    public static function loadKeysFrom(string $path): void
    {
        static::$keyPath = $path;
    }

    /**
     * Get the location of the encryption keys.
     */
    public static function keyPath(string $file): string
    {
        $file = ltrim($file, '/');

        return isset(static::$keyPath)
            ? rtrim(static::$keyPath, '/') . DIRECTORY_SEPARATOR . $file
            : storage_path($file);
    }

    /**
     * Set the access token entity class name.
     *
     * The entity class persists in a static property and affects every issuance on the worker.
     *
     * @param class-string<AccessTokenEntity> $accessTokenEntity
     */
    #[BootOnly]
    public static function useAccessTokenEntity(string $accessTokenEntity): void
    {
        static::$accessTokenEntity = $accessTokenEntity;
    }

    /**
     * Set the consent model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<Consent> $consentModel
     */
    #[BootOnly]
    public static function useConsentModel(string $consentModel): void
    {
        static::$consentModel = $consentModel;
    }

    /**
     * Get the consent model class name.
     *
     * @return class-string<Consent>
     */
    public static function consentModel(): string
    {
        return static::$consentModel;
    }

    /**
     * Get a new consent model instance.
     */
    public static function consent(): Consent
    {
        return new static::$consentModel;
    }

    /**
     * Set the auth code model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<AuthCode> $authCodeModel
     */
    #[BootOnly]
    public static function useAuthCodeModel(string $authCodeModel): void
    {
        static::$authCodeModel = $authCodeModel;
    }

    /**
     * Get the auth code model class name.
     *
     * @return class-string<AuthCode>
     */
    public static function authCodeModel(): string
    {
        return static::$authCodeModel;
    }

    /**
     * Get a new auth code model instance.
     */
    public static function authCode(): AuthCode
    {
        return new static::$authCodeModel;
    }

    /**
     * Set the pushed authorization request model class name.
     *
     * The model class persists for the worker lifetime and affects every request.
     *
     * @param class-string<PushedAuthorizationRequest> $pushedAuthorizationRequestModel
     */
    #[BootOnly]
    public static function usePushedAuthorizationRequestModel(string $pushedAuthorizationRequestModel): void
    {
        static::$pushedAuthorizationRequestModel = $pushedAuthorizationRequestModel;
    }

    /**
     * Get the pushed authorization request model class name.
     *
     * @return class-string<PushedAuthorizationRequest>
     */
    public static function pushedAuthorizationRequestModel(): string
    {
        return static::$pushedAuthorizationRequestModel;
    }

    /**
     * Get a new pushed authorization request model instance.
     */
    public static function pushedAuthorizationRequest(): PushedAuthorizationRequest
    {
        return new static::$pushedAuthorizationRequestModel;
    }

    /**
     * Set the default ResponseType that should be used by the authorization server.
     *
     * Cached servers retain this response prototype for the worker lifetime.
     */
    #[BootOnly]
    public static function useAuthorizationServerResponseType(?ResponseTypeInterface $authorizationServerResponseType): void
    {
        static::$authorizationServerResponseType = $authorizationServerResponseType;
    }

    /**
     * Set the device code model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<DeviceCode> $deviceCodeModel
     */
    #[BootOnly]
    public static function useDeviceCodeModel(string $deviceCodeModel): void
    {
        static::$deviceCodeModel = $deviceCodeModel;
    }

    /**
     * Get the device code model class name.
     *
     * @return class-string<DeviceCode>
     */
    public static function deviceCodeModel(): string
    {
        return static::$deviceCodeModel;
    }

    /**
     * Get a new device code model instance.
     */
    public static function deviceCode(): DeviceCode
    {
        return new static::$deviceCodeModel;
    }

    /**
     * Set the client model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<Client> $clientModel
     */
    #[BootOnly]
    public static function useClientModel(string $clientModel): void
    {
        static::$clientModel = $clientModel;
    }

    /**
     * Get the client model class name.
     *
     * @return class-string<Client>
     */
    public static function clientModel(): string
    {
        return static::$clientModel;
    }

    /**
     * Get a new client model instance.
     */
    public static function client(): Client
    {
        return new static::$clientModel;
    }

    /**
     * Set the token model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<Token> $tokenModel
     */
    #[BootOnly]
    public static function useTokenModel(string $tokenModel): void
    {
        static::$tokenModel = $tokenModel;
    }

    /**
     * Get the token model class name.
     *
     * @return class-string<Token>
     */
    public static function tokenModel(): string
    {
        return static::$tokenModel;
    }

    /**
     * Get a new access token model instance.
     */
    public static function token(): Token
    {
        return new static::$tokenModel;
    }

    /**
     * Set the refresh token model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<RefreshToken> $refreshTokenModel
     */
    #[BootOnly]
    public static function useRefreshTokenModel(string $refreshTokenModel): void
    {
        static::$refreshTokenModel = $refreshTokenModel;
    }

    /**
     * Get the refresh token model class name.
     *
     * @return class-string<RefreshToken>
     */
    public static function refreshTokenModel(): string
    {
        return static::$refreshTokenModel;
    }

    /**
     * Get a new refresh token model instance.
     */
    public static function refreshToken(): RefreshToken
    {
        return new static::$refreshTokenModel;
    }

    /**
     * Set the refresh token family model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<RefreshTokenFamily> $refreshTokenFamilyModel
     */
    #[BootOnly]
    public static function useRefreshTokenFamilyModel(string $refreshTokenFamilyModel): void
    {
        static::$refreshTokenFamilyModel = $refreshTokenFamilyModel;
    }

    /**
     * Get the refresh token family model class name.
     *
     * @return class-string<RefreshTokenFamily>
     */
    public static function refreshTokenFamilyModel(): string
    {
        return static::$refreshTokenFamilyModel;
    }

    /**
     * Get a new refresh token family model instance.
     */
    public static function refreshTokenFamily(): RefreshTokenFamily
    {
        return new static::$refreshTokenFamilyModel;
    }

    /**
     * Set the signing key model class name.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<SigningKey> $signingKeyModel
     */
    #[BootOnly]
    public static function useSigningKeyModel(string $signingKeyModel): void
    {
        static::$signingKeyModel = $signingKeyModel;
    }

    /**
     * Get the signing key model class name.
     *
     * @return class-string<SigningKey>
     */
    public static function signingKeyModel(): string
    {
        return static::$signingKeyModel;
    }

    /**
     * Get a new signing key model instance.
     */
    public static function signingKey(): SigningKey
    {
        return new static::$signingKeyModel;
    }

    /**
     * Specify an additional access token authentication check.
     *
     * The callback persists in a static property and runs for every bearer authentication.
     *
     * @param Closure(Token, bool): bool $callback
     */
    #[BootOnly]
    public static function authenticateAccessTokensUsing(Closure $callback): void
    {
        static::$accessTokenAuthenticationCallback = $callback;
    }

    /**
     * Specify an additional client authentication check.
     *
     * The callback persists in a static property and runs for every client authentication.
     *
     * @param Closure(Client): bool $callback
     */
    #[BootOnly]
    public static function authenticateClientsUsing(Closure $callback): void
    {
        static::$clientAuthenticationCallback = $callback;
    }

    /**
     * Authorize resource-server clients to inspect another client's access token.
     *
     * The callback persists in a static property and affects every introspection request.
     *
     * @param Closure(Client, Token): bool $callback
     */
    #[BootOnly]
    public static function authorizeIntrospectionUsing(Closure $callback): void
    {
        static::$introspectionAuthorizationCallback = $callback;
    }

    /**
     * Specify the callback resolving protected-resource metadata for authentication challenges.
     *
     * The callback persists in a static property and affects every authentication challenge on the worker.
     *
     * @param null|(Closure(Request): ?string) $callback
     */
    #[BootOnly]
    public static function resolveResourceMetadataUsing(?Closure $callback): void
    {
        static::$resourceMetadataCallback = $callback;
    }

    /**
     * Specify grant attributes to carry into issued tokens.
     *
     * The attribute list persists in a static property and affects every issuance on the worker.
     *
     * @param list<string> $attributes
     */
    #[BootOnly]
    public static function inheritGrantAttributes(array $attributes): void
    {
        static::$inheritedGrantAttributes = $attributes;
    }

    /**
     * Get the grant attributes carried into issued tokens.
     *
     * @return list<string>
     */
    public static function inheritedGrantAttributes(): array
    {
        if (static::$tenancy === null || in_array('tenant_id', static::$inheritedGrantAttributes, true)) {
            return static::$inheritedGrantAttributes;
        }

        return ['tenant_id', ...static::$inheritedGrantAttributes];
    }

    /**
     * Specify the binding included in and checked against API cookies.
     *
     * The callback persists in a static property and affects cookies across all requests.
     *
     * @param Closure(Request): ?string $callback
     */
    #[BootOnly]
    public static function bindCookiesUsing(Closure $callback): void
    {
        static::$cookieBindingCallback = $callback;
    }

    /**
     * Determine whether API cookies include a request binding claim.
     *
     * @internal
     */
    public static function hasCookieBinding(): bool
    {
        return static::$cookieBindingCallback !== null || static::$tenancy !== null;
    }

    /**
     * Compute the binding value included in and checked against API cookies.
     *
     * @internal
     */
    public static function cookieBinding(Request $request): ?string
    {
        if (static::$tenancy !== null) {
            return static::$tenancy->cookieBinding($request, static::$cookieBindingCallback);
        }

        return static::$cookieBindingCallback !== null
            ? (static::$cookieBindingCallback)($request)
            : null;
    }

    /**
     * Register the active tenancy integration for this worker.
     *
     * The integration persists in a static property and enforces tenant policy across Passport.
     *
     * @internal
     */
    #[BootOnly]
    public static function useTenancyIntegration(?TenancyIntegration $integration): void
    {
        static::$tenancy = $integration;
    }

    /**
     * Get the active tenancy integration for this worker, when enabled.
     *
     * @internal
     */
    public static function tenancyIntegration(): ?TenancyIntegration
    {
        return static::$tenancy;
    }

    /**
     * Specify additional claims for issued access tokens.
     *
     * The callback persists in a static property and affects every issuance on the worker.
     *
     * @param Closure(Token): array<string, mixed> $callback
     */
    #[BootOnly]
    public static function accessTokenClaimsUsing(Closure $callback): void
    {
        static::$accessTokenClaimsCallback = $callback;
    }

    /**
     * Specify whether an access token may receive a refresh token.
     *
     * The callback persists in a static property and affects every issuance on the worker.
     *
     * @param Closure(Token): bool $callback
     */
    #[BootOnly]
    public static function issueRefreshTokensUsing(Closure $callback): void
    {
        static::$issueRefreshTokensCallback = $callback;
    }

    /**
     * Specify the callback that should be invoked to generate encryption keys for encrypting JWT tokens.
     *
     * The callback supplies random key material that cached servers retain for the worker lifetime.
     *
     * @param null|(Closure(Encrypter): string) $callback
     */
    #[BootOnly]
    public static function encryptTokensUsing(?Closure $callback): void
    {
        static::$tokenEncryptionKeyCallback = $callback;
    }

    /**
     * Set the worker's callback for resolving clients by their protocol identifier.
     *
     * @param null|(Closure(string, ?Client): ?Client) $callback
     */
    #[BootOnly]
    public static function resolveClientsUsing(?Closure $callback): void
    {
        // @phpstan-ignore assign.propertyType (@TODO: Remove once PHPStan preserves nullable parameters in nullable closures.)
        static::$clientResolver = $callback;
    }

    /**
     * Generate an encryption key for encrypting JWT tokens.
     */
    public static function tokenEncryptionKey(Encrypter $encrypter): string
    {
        return is_callable(static::$tokenEncryptionKeyCallback)
            ? (static::$tokenEncryptionKeyCallback)($encrypter)
            : $encrypter->getKey();
    }

    /**
     * Determine if token and client caching is enabled.
     */
    public static function cacheEnabled(ConfigRepository $config): bool
    {
        return $config->boolean('passport.cache.enabled', false);
    }

    /**
     * Register the views for Passport using conventional names under the given namespace.
     *
     * The response bindings persist in the worker's container and affect subsequent requests.
     */
    #[BootOnly]
    public static function viewNamespace(string $namespace): void
    {
        static::viewPrefix($namespace . '::');
    }

    /**
     * Register the views for Passport using conventional names under the given prefix.
     *
     * The response bindings persist in the worker's container and affect subsequent requests.
     */
    #[BootOnly]
    public static function viewPrefix(string $prefix): void
    {
        $prefix = str_ends_with($prefix, '::') ? $prefix : rtrim($prefix, '.') . '.';

        static::authorizationView($prefix . 'authorize');
        static::deviceAuthorizationView($prefix . 'device.authorize');
        static::deviceUserCodeView($prefix . 'device.user-code');
    }

    /**
     * Specify which view should be used as the authorization view.
     *
     * The response binding persists in the worker's container and affects subsequent requests.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    #[BootOnly]
    public static function authorizationView(Closure|string $view): void
    {
        // withParameters() stores consent data, so each resolution needs its own response.
        app()->bind(AuthorizationViewResponse::class, fn () => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used to select the approving account.
     *
     * The response binding persists in the worker's container and affects subsequent requests.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    #[BootOnly]
    public static function accountSelectionView(Closure|string $view): void
    {
        app()->bind(AccountSelectionViewResponse::class, fn () => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the device authorization view.
     *
     * The response binding persists in the worker's container and affects subsequent requests.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    #[BootOnly]
    public static function deviceAuthorizationView(Closure|string $view): void
    {
        app()->bind(DeviceAuthorizationViewResponse::class, fn () => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the device user code view.
     *
     * The response binding persists in the worker's container and affects subsequent requests.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    #[BootOnly]
    public static function deviceUserCodeView(Closure|string $view): void
    {
        app()->bind(DeviceUserCodeViewResponse::class, fn () => new SimpleViewResponse($view));
    }

    /**
     * Configure Passport to not register its routes.
     *
     * This changes route registration for the worker's application.
     */
    #[BootOnly]
    public static function ignoreRoutes(): void
    {
        static::$registersRoutes = false;
    }

    /**
     * Register Passport's standard OAuth routes.
     *
     * @param null|array<int, mixed> $middleware
     */
    public static function routes(?string $path = null, ?array $middleware = null): void
    {
        Container::getInstance()->make(RouteRegistrar::class)->register($path, $middleware);
    }

    /**
     * Register Passport's shared authorization server routes for path-resolved tenant browser flows.
     */
    public static function sharedServerRoutes(
        string $role = 'oauth',
        ?string $path = null,
        ?string $tenantPrefix = null,
    ): void {
        if (! Container::getInstance()->bound(TenancyManager::class)) {
            throw new LogicException('Passport shared server routes require Tenancy to be enabled.');
        }

        TenancyIntegration::registerSharedServerRoutes(
            role: $role,
            path: $path,
            tenantPrefix: $tenantPrefix,
        );
    }

    /**
     * Enable the dynamic client registration endpoint.
     *
     * Call during provider registration, before Passport registers routes for the worker.
     */
    #[BootOnly]
    public static function enableDynamicClientRegistration(): void
    {
        static::$dynamicClientRegistrationEnabled = true;
    }

    /**
     * Instruct Passport to enable cookie serialization.
     *
     * The policy persists in a static property and affects every request on the worker.
     */
    #[BootOnly]
    public static function withCookieSerialization(): void
    {
        static::$unserializesCookies = true;
    }

    /**
     * Instruct Passport to disable cookie serialization.
     *
     * The policy persists in a static property and affects every request on the worker.
     */
    #[BootOnly]
    public static function withoutCookieSerialization(): void
    {
        static::$unserializesCookies = false;
    }

    /**
     * Instruct Passport to enable cookie encryption.
     *
     * The policy persists in a static property and affects every request on the worker.
     */
    #[BootOnly]
    public static function withCookieEncryption(): void
    {
        static::$decryptsCookies = true;
    }

    /**
     * Instruct Passport to disable cookie encryption.
     *
     * The policy persists in a static property and affects every request on the worker.
     */
    #[BootOnly]
    public static function withoutCookieEncryption(): void
    {
        static::$decryptsCookies = false;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$validateKeyPermissions = self::DEFAULT_VALIDATE_KEY_PERMISSIONS;
        static::$revokeRefreshTokenAfterUse = self::DEFAULT_REVOKE_REFRESH_TOKEN_AFTER_USE;
        static::$deviceCodeGrantEnabled = self::DEFAULT_DEVICE_CODE_GRANT_ENABLED;
        static::$defaultScope = self::DEFAULT_SCOPE;
        static::$scopes = self::DEFAULT_SCOPES;
        static::$resources = self::DEFAULT_RESOURCES;
        static::$tokensExpireIn = null;
        static::$refreshTokensExpireIn = null;
        static::$personalAccessTokensExpireIn = null;
        static::$clientCredentialsTokensExpireIn = null;
        static::$statelessClientsExpireIn = null;
        static::$dpopTokensExpireIn = null;
        static::$rememberConsentFor = null;
        static::$cookie = self::DEFAULT_COOKIE;
        static::$ignoreCsrfToken = self::DEFAULT_IGNORE_CSRF_TOKEN;
        static::$keyPath = null;
        static::$accessTokenEntity = self::DEFAULT_ACCESS_TOKEN_ENTITY;
        static::$authCodeModel = self::DEFAULT_AUTH_CODE_MODEL;
        static::$deviceCodeModel = self::DEFAULT_DEVICE_CODE_MODEL;
        static::$clientModel = self::DEFAULT_CLIENT_MODEL;
        static::$consentModel = self::DEFAULT_CONSENT_MODEL;
        static::$pushedAuthorizationRequestModel = self::DEFAULT_PUSHED_AUTHORIZATION_REQUEST_MODEL;
        static::$tokenModel = self::DEFAULT_TOKEN_MODEL;
        static::$refreshTokenModel = self::DEFAULT_REFRESH_TOKEN_MODEL;
        static::$refreshTokenFamilyModel = self::DEFAULT_REFRESH_TOKEN_FAMILY_MODEL;
        static::$signingKeyModel = self::DEFAULT_SIGNING_KEY_MODEL;
        static::$unserializesCookies = self::DEFAULT_UNSERIALIZES_COOKIES;
        static::$decryptsCookies = self::DEFAULT_DECRYPTS_COOKIES;
        static::$tokenEncryptionKeyCallback = null;
        static::$clientResolver = null;
        static::$withInheritedScopes = self::DEFAULT_WITH_INHERITED_SCOPES;
        static::$authorizationServerResponseType = null;
        static::$registersRoutes = self::DEFAULT_REGISTERS_ROUTES;
        static::$dynamicClientRegistrationEnabled = self::DEFAULT_DYNAMIC_CLIENT_REGISTRATION_ENABLED;
        static::$accessTokenAuthenticationCallback = null;
        static::$clientAuthenticationCallback = null;
        static::$introspectionAuthorizationCallback = null;
        static::$resourceMetadataCallback = null;
        static::$inheritedGrantAttributes = self::DEFAULT_INHERITED_GRANT_ATTRIBUTES;
        static::$cookieBindingCallback = null;
        static::$accessTokenClaimsCallback = null;
        static::$issueRefreshTokensCallback = null;
        static::$tenancy = null;
    }
}
