<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Aws\Configuration\ConfigurationResolver;
use Aws\Credentials\CredentialProvider;
use Aws\Credentials\EcsCredentialProvider;
use Aws\Credentials\InstanceProfileProvider;
use Aws\Middleware;
use Aws\Sqs\SqsClient;
use Hypervel\Container\Container;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Queue\AwsCredentialCache;
use Hypervel\Queue\Queue;
use Hypervel\Queue\SqsQueue;
use Hypervel\Support\Arr;
use Hypervel\Support\Aws\SerializedCredentialProvider;
use InvalidArgumentException;
use SensitiveParameter;

use function array_key_exists;
use function getenv;
use function gethostname;
use function hash;
use function in_array;
use function is_array;
use function is_callable;
use function is_string;
use function json_encode;
use function strcasecmp;

class SqsConnector implements ConnectorInterface
{
    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        $config = $this->withCredentials(
            $this->getDefaultConfiguration($config)
        );

        $client = new SqsClient($this->clientConfiguration($config));
        $client->getHandlerList()->prependInit(
            Middleware::tap(ConnectionResolver::releaseIdleConnections(...)),
            'release_idle_database_connections',
        );

        return new SqsQueue(
            $client,
            $config['queue'],
            $config['prefix'],
            $config['suffix'],
            $config['after_commit'],
            $config['overflow'],
        );
    }

    /**
     * Get the default configuration for SQS.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function getDefaultConfiguration(#[SensitiveParameter] array $config): array
    {
        return [
            'key' => null,
            'secret' => null,
            'token' => null,
            'credentials' => null,
            'after_commit' => true,
            'overflow' => [],
            'version' => 'latest',
            ...$config,
            // Shipped env-backed values may be null, while SqsQueue requires strings.
            'prefix' => $config['prefix'] ?? '',
            'suffix' => $config['suffix'] ?? '',
            'http' => [
                'timeout' => 60,
                'connect_timeout' => 60,
                ...($config['http'] ?? []),
            ],
            'credential_cache' => self::credentialCacheConfiguration($config),
        ];
    }

    /**
     * @internal
     * @param array<array-key, mixed> $config
     * @return array{store: ?string, fallback_store: ?string, enabled: bool}
     */
    public static function credentialCacheConfiguration(#[SensitiveParameter] array $config, string $key = 'credential_cache'): array
    {
        $cache = $config['credential_cache'] ?? null;
        if ($cache !== null && ! is_array($cache)) {
            throw new InvalidArgumentException("{$key} must be an array or null.");
        }

        if ($cache === null || ! array_key_exists('enabled', $cache) || $cache['enabled'] === false) {
            return ['store' => null, 'fallback_store' => null, 'enabled' => false];
        }

        if ($cache['enabled'] !== true) {
            throw new InvalidArgumentException("{$key}.enabled must be a boolean.");
        }

        $credentials = $config['credentials'] ?? null;
        $provider = self::credentialProvider($credentials);

        return [
            'store' => self::credentialCacheStore($cache['store'] ?? null, "{$key}.store"),
            'fallback_store' => self::credentialCacheStore($cache['fallback_store'] ?? null, "{$key}.fallback_store"),
            'enabled' => $credentials === null
                ? empty($config['key']) && empty($config['secret'])
                : ! is_callable($provider) && in_array($provider, ['ecs', 'instance'], true),
        ];
    }

    private static function credentialCacheStore(mixed $name, string $key): ?string
    {
        if ($name !== null && (! is_string($name) || $name === '')) {
            throw new InvalidArgumentException("{$key} must be a non-empty string or null.");
        }

        return $name;
    }

    /**
     * Get the AWS client configuration for the given connection config.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function clientConfiguration(#[SensitiveParameter] array $config): array
    {
        // The queue token is an AWS session credential, while the SDK's
        // top-level token option is an unrelated bearer token.
        return Arr::except($config, [
            'driver',
            'queue',
            'prefix',
            'suffix',
            'after_commit',
            'outbox',
            'key',
            'secret',
            'token',
            'overflow',
            'credential_cache',
        ]);
    }

    /**
     * Configure the credentials for the given connection config.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    protected function withCredentials(#[SensitiveParameter] array $config): array
    {
        $credentials = $config['credentials'];

        if (($resolvedCredentials = $this->resolveCredentialProvider($config)) !== null) {
            $config['credentials'] = $resolvedCredentials;
        } elseif ($credentials === null && empty($config['key']) !== empty($config['secret'])) {
            throw new InvalidArgumentException('The SQS access key and secret must be configured together.');
        } elseif ($credentials === null && ! empty($config['key']) && ! empty($config['secret'])) {
            $config['credentials'] = Arr::only($config, ['key', 'secret']);

            if (! empty($config['token'])) {
                $config['credentials']['token'] = $config['token'];
            }
        } elseif ($credentials === null && $this->credentialCachingEnabled($config)) {
            // The SDK builds its default chain from the client arguments, so
            // the cached chain receives the same configuration.
            $config['credentials'] = CredentialProvider::memoize(
                $this->cachedCredentialProvider(
                    CredentialProvider::defaultProvider($this->clientConfiguration($config)),
                    $config,
                )
            );
        }

        return $config;
    }

    private static function credentialProvider(#[SensitiveParameter] mixed $credentials): mixed
    {
        return is_array($credentials) && ! is_callable($credentials)
            ? ($credentials['provider'] ?? null)
            : $credentials;
    }

    /**
     * Resolve a credential provider from the given config.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException
     */
    protected function resolveCredentialProvider(#[SensitiveParameter] array $config): mixed
    {
        $credentials = $config['credentials'];
        $provider = self::credentialProvider($credentials);

        if (is_callable($provider)) {
            return new SerializedCredentialProvider($provider);
        }

        if (! is_string($provider)) {
            return $provider;
        }

        $options = is_array($credentials) ? Arr::except($credentials, ['provider']) : [];

        $resolved = match ($provider) {
            'ecs' => CredentialProvider::ecsCredentials($options),
            'instance' => CredentialProvider::instanceProfile($options),
            default => throw new InvalidArgumentException(
                "Invalid credential provider [{$provider}]."
            ),
        };

        if ($this->credentialCachingEnabled($config)) {
            $resolved = $this->cachedCredentialProvider($resolved, $config);
        }

        return CredentialProvider::memoize($resolved);
    }

    /**
     * Wrap the given credential provider so the credentials it resolves are shared across processes via the cache.
     *
     * @param array<string, mixed> $config
     */
    protected function cachedCredentialProvider(callable $provider, #[SensitiveParameter] array $config): callable
    {
        [$store, $fallbackStore] = [
            $config['credential_cache']['store'],
            $config['credential_cache']['fallback_store'],
        ];

        $cache = new AwsCredentialCache(
            fn () => Container::getInstance()->make('cache')->store($store),
            $fallbackStore !== null ? fn () => Container::getInstance()->make('cache')->store($fallbackStore) : null,
        );

        return fn () => $cache->resolve(static::credentialsCacheKey($config), $provider);
    }

    /**
     * Get the cache key for the connection's shared credentials.
     *
     * The key is scoped to this host or container, because the role behind
     * instance and container credentials is only known after fetching them,
     * so identical settings on different machines may resolve different
     * roles. Within that scope it separates the configured provider and the
     * environment and configuration values that select its credentials.
     * Secret values are hashed before they reach the key.
     *
     * @param array<string, mixed> $config
     */
    public static function credentialsCacheKey(#[SensitiveParameter] array $config): string
    {
        $credentials = $config['credentials'] ?? null;

        $provider = is_array($credentials) ? ($credentials['provider'] ?? null) : $credentials;
        $provider = is_string($provider) ? $provider : 'default';

        // Named providers read their own options; the default chain reads the client configuration.
        $options = is_array($credentials) ? $credentials : $config;

        $identity = [
            'host' => gethostname(),
            'provider' => $provider,
            'region' => $config['region'] ?? null,
            'prefix' => $config['prefix'] ?? null,
            'suffix' => $config['suffix'] ?? null,
        ];

        if ($provider !== 'instance') {
            // The SDK falls back to $_SERVER only when getenv() has no value.
            $containerUri = fn (string $name): mixed => ($value = getenv($name)) !== false ? $value : ($_SERVER[$name] ?? '');

            $identity['container'] = [
                'relative_uri' => $containerUri(EcsCredentialProvider::ENV_URI),
                'full_uri' => $containerUri(EcsCredentialProvider::ENV_FULL_URI),
                'token_file' => getenv(EcsCredentialProvider::ENV_AUTH_TOKEN_FILE),
                'token' => hash('sha256', (string) getenv(EcsCredentialProvider::ENV_AUTH_TOKEN)),
            ];
        }

        if ($provider !== 'ecs') {
            $identity['instance'] = [
                'options' => Arr::only($options, [
                    'profile',
                    InstanceProfileProvider::CFG_EC2_METADATA_SERVICE_ENDPOINT,
                    InstanceProfileProvider::CFG_EC2_METADATA_SERVICE_ENDPOINT_MODE,
                ]),
                'endpoint' => ConfigurationResolver::env(InstanceProfileProvider::CFG_EC2_METADATA_SERVICE_ENDPOINT),
                'endpoint_mode' => ConfigurationResolver::env(InstanceProfileProvider::CFG_EC2_METADATA_SERVICE_ENDPOINT_MODE),
                // Matches the SDK's check before each metadata request.
                'disabled' => strcasecmp((string) getenv(InstanceProfileProvider::ENV_DISABLE), 'true') === 0,
            ];

            $identity['shared_config'] = [
                'enabled' => $options['use_aws_shared_config_files'] ?? null,
                'profile' => getenv(CredentialProvider::ENV_PROFILE) ?: 'default',
                'config_file' => CredentialProvider::getConfigFileName(),
            ];
        }

        if ($provider === 'default') {
            $identity['default'] = [
                'environment' => hash('sha256', json_encode([
                    getenv(CredentialProvider::ENV_KEY),
                    getenv(CredentialProvider::ENV_SECRET),
                    getenv(CredentialProvider::ENV_SESSION),
                    getenv(CredentialProvider::ENV_ACCOUNT_ID),
                ], JSON_THROW_ON_ERROR)),
                'credentials_file' => CredentialProvider::getCredentialsFileName(null),
                'web_identity' => [
                    getenv(CredentialProvider::ENV_ARN),
                    getenv(CredentialProvider::ENV_TOKEN_FILE),
                    getenv(CredentialProvider::ENV_ROLE_SESSION_NAME),
                ],
                'config' => Arr::only($config, ['filename', 'preferStaticCredentials', 'disableAssumeRole']),
            ];
        }

        return 'aws:sqs:credentials:' . hash('xxh128', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /**
     * Determine if resolved credentials should be shared across processes via the cache.
     *
     * @param array<string, mixed> $config
     */
    protected function credentialCachingEnabled(#[SensitiveParameter] array $config): bool
    {
        return $config['credential_cache']['enabled'];
    }
}
