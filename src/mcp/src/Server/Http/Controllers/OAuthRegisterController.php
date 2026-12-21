<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Http\Controllers;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Events\Dispatcher;
use Hypervel\Events\NullDispatcher;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Mcp\Server\Registrar;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Passport;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use Throwable;

use function array_column;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_unique;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rtrim;
use function strtolower;
use function trim;

class OAuthRegisterController
{
    protected const string COLUMNS_CONTEXT_KEY_PREFIX = '__mcp.oauth_client_columns.';

    /**
     * Register a new OAuth client for a third-party application.
     *
     * @throws BindingResolutionException
     */
    public function __invoke(Request $request): JsonResponse
    {
        // Redirect errors take precedence, including errors in individual list members.
        $redirectValidator = Validator::make($request->only('redirect_uris'), [
            'redirect_uris' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'redirect_uris.*' => ['bail', 'required', 'string', 'max:1024', function (string $attribute, string $value, Closure $fail): void {
                if (! $this->isValidRedirectUri($value)) {
                    $fail($attribute . ' is not a valid URL.');

                    return;
                }

                if (! in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)) {
                    return;
                }

                if (in_array('*', config()->array('mcp.redirect_domains'), true)
                    && (parse_url($value, PHP_URL_SCHEME) === 'https' || $this->isLocalhostUrl($value))) {
                    return;
                }

                if ($this->hasLocalhostDomain() && $this->isLocalhostUrl($value)) {
                    return;
                }

                if (! $this->matchesRedirectDomain($value)) {
                    $fail($attribute . ' is not a permitted redirect domain.');
                }
            }],
        ])->stopOnFirstFailure();

        if ($redirectValidator->fails()) {
            return response()->json([
                'error' => 'invalid_redirect_uri',
                'error_description' => $redirectValidator->errors()->first(),
            ], 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }

        $validator = Validator::make($request->except('redirect_uris'), [
            'client_name' => ['nullable', 'string', 'min:1', 'max:255'],
            'name' => ['nullable', 'string', 'min:1', 'max:255'],
            'logo_uri' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'client_uri' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'token_endpoint_auth_method' => ['nullable', 'string'],
        ])->stopOnFirstFailure();

        if ($validator->fails()) {
            return response()->json([
                'error' => 'invalid_client_metadata',
                'error_description' => $validator->errors()->first(),
            ], 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }

        $validated = $redirectValidator->validated() + $validator->validated();

        $clients = Container::getInstance()->make(ClientRepository::class);

        $authMethod = in_array($validated['token_endpoint_auth_method'] ?? null, ['client_secret_basic', 'client_secret_post'], true)
            ? $validated['token_endpoint_auth_method']
            : 'none';
        $confidential = $authMethod !== 'none';

        try {
            $statelessClient = $confidential ? null : $this->statelessClientModel($clients);

            if ($statelessClient instanceof Client) {
                return $this->registerStatelessClient($clients, $statelessClient, $validated);
            }

            [$client, $secret, $metadata] = Passport::client()->getConnection()->transaction(function () use ($clients, $validated, $authMethod, $confidential): array {
                $client = $clients->createAuthorizationCodeGrantClient(
                    name: $this->resolveClientName($validated),
                    redirectUris: $validated['redirect_uris'],
                    confidential: $confidential,
                    enableDeviceFlow: false,
                );

                $secret = $client->plainSecret;

                if ($confidential && (! is_string($secret) || $secret === '')) {
                    throw new RuntimeException('The client repository did not return a plain client secret.');
                }

                // Commit registration only after the client is classified as untrusted.
                $attributes = ['third_party' => true];

                if ($confidential) {
                    $attributes['token_endpoint_auth_method'] = $authMethod;
                }

                if (! $client->forceFill($attributes)->save()) {
                    throw new RuntimeException('The client trust classification could not be saved.');
                }

                $this->grantMcpScope($client);

                return [$client, $secret, $this->persistClientMetadata($client, $validated)];
            });
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            report($throwable);

            return response()->json([
                'error' => 'server_error',
                'error_description' => 'The client could not be registered.',
            ], 500, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }

        return response()->json([
            'client_id' => (string) $client->id,
            'client_name' => $client->name,
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            'redirect_uris' => $client->redirect_uris,
            ...($client->scopes === null ? [] : ['scope' => implode(' ', $client->scopes)]),
            'token_endpoint_auth_method' => $authMethod,
            ...($confidential ? ['client_secret' => $secret, 'client_secret_expires_at' => 0] : []),
            ...$metadata,
        ], 201, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /**
     * Resolve the client model when stateless registration applies.
     */
    protected function statelessClientModel(mixed $clients): ?Client
    {
        if (! config()->boolean('mcp.stateless_clients')
            || ! $clients instanceof ClientRepository
            || $this->customizesClientCreation($clients)
            || $this->customizesRegistration()) {
            return null;
        }

        $client = Passport::client();
        $columns = $this->clientColumns($client);

        if (! isset($columns['grant_types'], $columns['registration_id'], $columns['scopes'], $columns['third_party'])
            || $this->hasDefaultClientScopes($client, $columns['scopes']['default'] ?? null)
            || $this->hasClientCreationListeners($client)) {
            return null;
        }

        return $client;
    }

    /**
     * Register a stateless OAuth client without storing it immediately.
     *
     * @param array<string, mixed> $validated
     */
    protected function registerStatelessClient(ClientRepository $clients, Client $client, array $validated): JsonResponse
    {
        $supported = $this->supportedMetadataColumns($client);
        $name = $this->resolveClientName($validated);
        $metadata = array_filter(Arr::only($validated, $supported));
        $scopes = $this->resolveAnonymousScopes();

        // Encode Hypervel's explicit anonymous scope ceiling into the stateless client payload.
        $clientId = $clients->createStatelessAuthorizationCodeGrantClient(
            $name,
            $validated['redirect_uris'],
            [...$metadata, 'scopes' => $scopes],
        );

        $client->forceFill(['name' => $name, ...$metadata]);

        return response()->json([
            'client_id' => $clientId,
            'client_name' => $client->name,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'redirect_uris' => $validated['redirect_uris'],
            'scope' => implode(' ', $scopes),
            'token_endpoint_auth_method' => 'none',
            ...array_filter($client->only($supported)),
        ], 201, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /**
     * Determine whether the client repository overrides client creation.
     */
    protected function customizesClientCreation(ClientRepository $clients): bool
    {
        if ($clients::class === ClientRepository::class) {
            return false;
        }

        foreach (['createAuthorizationCodeGrantClient', 'create', 'redirectAndGrantAttributes'] as $method) {
            if ((new ReflectionMethod($clients, $method))->class !== ClientRepository::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a subclass customizes stored registration persistence.
     */
    protected function customizesRegistration(): bool
    {
        if (static::class === self::class) {
            return false;
        }

        return (new ReflectionMethod($this, 'grantMcpScope'))->class !== self::class
            || (new ReflectionMethod($this, 'persistClientMetadata'))->class !== self::class;
    }

    /**
     * Determine whether the client model or schema defines default scopes.
     */
    protected function hasDefaultClientScopes(Client $client, mixed $default): bool
    {
        if (($client->getAttributes()['scopes'] ?? null) !== null) {
            return true;
        }

        if (! is_string($default)) {
            return false;
        }

        return ! in_array(strtolower(Str::before(trim($default, " \t\n\r()"), '::')), ['', 'null'], true);
    }

    /**
     * Determine whether the client model has custom creation listeners.
     */
    protected function hasClientCreationListeners(Client $client): bool
    {
        $dispatcher = $client::getEventDispatcher();

        if ($dispatcher === null || $dispatcher instanceof NullDispatcher) {
            return false;
        }

        $mapped = $client->dispatchesEvents();
        $listeners = $dispatcher instanceof Dispatcher ? $dispatcher->getRawListeners() : [];

        foreach (['creating', 'created', 'saving', 'saved'] as $event) {
            if (isset($mapped[$event])) {
                return true;
            }

            foreach ($listeners["eloquent.{$event}: " . $client::class] ?? [] as $listener) {
                // Client::boot() registers a created listener only to clear request-local cache memos.
                if ($event === 'created'
                    && $listener instanceof Closure
                    && (new ReflectionFunction($listener))->getClosureScopeClass()?->name === Client::class) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Grant the MCP scope within the anonymous registration policy.
     */
    protected function grantMcpScope(Client $client): void
    {
        $scopes = $this->resolveAnonymousScopes($client->refresh()->scopes);

        if (! $client->forceFill(['scopes' => $scopes])->save()) {
            throw new RuntimeException('The client scopes could not be saved.');
        }
    }

    /**
     * Resolve the effective scope ceiling for an anonymous registration.
     *
     * @param null|array<int, string> $initialScopes
     * @return list<string>
     */
    protected function resolveAnonymousScopes(?array $initialScopes = null): array
    {
        $scopes = $initialScopes ?? config()->array('passport.registration.scopes');

        // Model defaults must not grant anonymous clients wildcard or provisioning authority.
        return array_values(array_diff(array_unique([...$scopes, Registrar::OAUTH_SCOPE]), ['*', Passport::REGISTRATION_SCOPE]));
    }

    /**
     * Persist supported client metadata.
     *
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    protected function persistClientMetadata(Client $client, array $validated): array
    {
        $supported = $this->supportedMetadataColumns($client);
        $metadata = array_filter(Arr::only($validated, $supported));

        if ($metadata !== [] && ! $client->forceFill($metadata)->save()) {
            throw new RuntimeException('The client metadata could not be saved.');
        }

        return array_filter($client->only($supported));
    }

    /**
     * Get the metadata columns supported by the clients table.
     *
     * @return list<string>
     */
    protected function supportedMetadataColumns(Client $client): array
    {
        return array_values(array_intersect(['logo_uri', 'client_uri'], array_keys($this->clientColumns($client))));
    }

    /**
     * Get the client table columns indexed by column name for the current request.
     *
     * @return array<string, array<string, mixed>>
     */
    private function clientColumns(Client $client): array
    {
        $connection = $client->getConnection();
        $table = $client->getTable();

        return RequestContext::getOrSetValue(
            static::COLUMNS_CONTEXT_KEY_PREFIX . json_encode([$connection->getName(), $connection->getTablePrefix(), $table], JSON_THROW_ON_ERROR),
            static fn (): array => array_column($connection->getSchemaBuilder()->getColumns($table), null, 'name'),
        );
    }

    /**
     * Resolve the client name, falling back to the redirect host or a default.
     *
     * @param array<string, mixed> $validated
     */
    protected function resolveClientName(array $validated): string
    {
        return $validated['client_name']
            ?? $validated['name']
            ?? (parse_url((string) ($validated['redirect_uris'][0] ?? ''), PHP_URL_HOST) ?: 'MCP Client');
    }

    /**
     * Determine whether the redirect URI uses an allowed scheme and format.
     */
    protected function isValidRedirectUri(string $value): bool
    {
        $scheme = parse_url($value, PHP_URL_SCHEME);

        if (! is_string($scheme)) {
            return false;
        }

        if (parse_url($value, PHP_URL_USER) !== null
            || parse_url($value, PHP_URL_PASS) !== null
            || parse_url($value, PHP_URL_FRAGMENT) !== null) {
            return false;
        }

        if (in_array($scheme, ['http', 'https'], true)) {
            return Str::isUrl($value, ['http', 'https']);
        }

        /** @var array<int, string> */
        $allowedSchemes = config()->array('mcp.custom_schemes');
        $host = parse_url($value, PHP_URL_HOST);

        return in_array($scheme, $allowedSchemes, true) && is_string($host) && $host !== '';
    }

    /**
     * Determine whether the URL is an HTTP loopback callback.
     */
    protected function isLocalhostUrl(string $url): bool
    {
        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'http' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * Get the allowed redirect domains.
     *
     * @return array<int, string>
     */
    protected function allowedDomains(): array
    {
        /** @var array<int, string> */
        $allowedDomains = config()->array('mcp.redirect_domains');

        return collect($allowedDomains)
            ->map(
                fn (string $domain): string => Str::contains($domain, '*') || Str::endsWith($domain, '/')
                ? $domain
                : "{$domain}/"
            )
            ->all();
    }

    /**
     * Determine whether the redirect URI matches a permitted redirect domain or wildcard pattern.
     */
    private function matchesRedirectDomain(string $value): bool
    {
        $redirect = parse_url($value);

        if (! is_array($redirect)) {
            return false;
        }

        foreach ($this->allowedDomains() as $domain) {
            if (! Str::contains($domain, '*')) {
                if (Str::startsWith($value, $domain) || Str::before($value, '?') . '/' === $domain) {
                    return true;
                }

                continue;
            }

            $pattern = parse_url($domain);

            if (! is_array($pattern) || ! isset($pattern['host'], $redirect['host'])) {
                continue;
            }

            $path = $redirect['path'] ?? '';

            if (Str::is($pattern['host'], $redirect['host'], ignoreCase: true)
                && Str::is($pattern['path'] ?? '*', $path)
                && Str::is($pattern['query'] ?? '*', $redirect['query'] ?? '')
                && preg_match('#(^|[/\\\])\.\.?([/\\\]|$)#', rawurldecode($path)) === 0
                && Arr::except($pattern, ['host', 'path', 'query']) === Arr::except($redirect, ['host', 'path', 'query'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the configured domains include a loopback host.
     */
    private function hasLocalhostDomain(): bool
    {
        /** @var array<int, string> */
        $domains = config()->array('mcp.redirect_domains');

        return collect($domains)->contains(fn (string $domain): bool => in_array(
            rtrim(Str::after($domain, '://'), '/'),
            ['localhost', '127.0.0.1', '[::1]'],
            true,
        ));
    }
}
