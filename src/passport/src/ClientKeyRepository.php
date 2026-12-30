<?php

declare(strict_types=1);

namespace Hypervel\Passport;

use Firebase\JWT\Key;
use Hypervel\Contracts\Cache\Factory;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Config\Repository;
use LogicException;
use UnexpectedValueException;

use function array_is_list;
use function array_key_exists;
use function hash;
use function is_array;
use function is_string;
use function json_encode;

class ClientKeyRepository
{
    protected const int REFRESH_LOCK_SECONDS = 30;

    /**
     * Create the client public-key repository.
     */
    public function __construct(
        protected Factory $cache,
        protected Repository $config,
        protected RemoteDocumentFetcher $documents,
        protected JwkValidator $keys,
    ) {
    }

    /**
     * Find the public key registered for a client assertion.
     */
    public function find(Client $client, ?string $identifier, string $algorithm): ?Key
    {
        if ($client->jwks !== null) {
            $key = $this->select($client->jwks, $identifier, $algorithm);

            return $key === null ? null : $this->keys->validate($key, $algorithm);
        }

        $jwksUri = $client->jwks_uri;

        if ($jwksUri === null) {
            return null;
        }

        $name = $this->config->nullableString('passport.cache.store', null);
        $cache = $this->cache->store($name === '' ? null : $name);
        $cacheKey = $this->config->string('passport.cache.prefix', Passport::DEFAULT_CACHE_PREFIX) . ':client-keys:' . hash('sha256', json_encode([
            $client->getKey(), $jwksUri, $algorithm,
        ], JSON_THROW_ON_ERROR));
        $document = $cache->get($cacheKey);

        if ($document !== null && ($key = $this->select($document, $identifier, $algorithm)) !== null) {
            return $this->keys->validate($key, $algorithm);
        }

        $store = $cache->getStore();

        if (! $store instanceof LockProvider || ! $store->supportsLocks()) {
            throw new LogicException('Passport remote client keys require a cache store with atomic locks.');
        }

        // One lock and cooldown per client/key declaration, never per attacker-supplied kid.
        // Redirects can outlast one HTTP timeout; both the lease and wait cover the complete fetch.
        $document = $store->lock($cacheKey . ':lock', self::REFRESH_LOCK_SECONDS)->block(self::REFRESH_LOCK_SECONDS, function () use ($cache, $cacheKey, $jwksUri, $identifier, $algorithm): ?array {
            $document = $cache->get($cacheKey);

            if ($document !== null && $this->select($document, $identifier, $algorithm) !== null) {
                return $document;
            }

            if (! $cache->add($cacheKey . ':refresh', true, $this->config->integer('passport.client_keys.refresh_interval'))) {
                return $document;
            }

            $document = $this->documents->fetch($jwksUri);
            $this->validate($document, $algorithm);
            $cache->tryPut($cacheKey, $document, $this->config->integer('passport.client_keys.ttl'));

            return $document;
        });
        $key = $document === null ? null : $this->select($document, $identifier, $algorithm);

        return $key === null ? null : $this->keys->validate($key, $algorithm);
    }

    /**
     * Validate a public key set before registering or caching it.
     *
     * @param array<array-key, mixed> $document
     */
    public function validate(array $document, string $algorithm): void
    {
        $identifiers = [];
        $signers = 0;

        foreach ($this->keySet($document) as $key) {
            $this->keys->ensurePublic($key);

            // A shared JWKS may also publish encryption keys or other signing algorithms.
            if (! $this->keys->permits($key, $algorithm)) {
                continue;
            }

            if (array_key_exists('kid', $key)) {
                if (! is_string($key['kid']) || $key['kid'] === '' || isset($identifiers[$key['kid']])) {
                    throw new UnexpectedValueException('Public key identifiers must be nonempty and unique.');
                }

                $identifiers[$key['kid']] = true;
            }

            $this->keys->validate($key, $algorithm);
            ++$signers;
        }

        if ($signers === 0) {
            throw new UnexpectedValueException('The public key set contains no key for the selected signature algorithm.');
        }

        if ($signers > 1 && $identifiers === []) {
            throw new UnexpectedValueException('A public key set with multiple signing keys needs a key identifier for selection.');
        }
    }

    /**
     * Select exactly one matching key without trying signatures against every key.
     *
     * @param array<array-key, mixed> $document
     * @return null|array<string, mixed>
     */
    protected function select(array $document, ?string $identifier, string $algorithm): ?array
    {
        $selected = null;

        foreach ($this->keySet($document) as $key) {
            if (($identifier !== null && ($key['kid'] ?? null) !== $identifier)
                || ! $this->keys->permits($key, $algorithm)) {
                continue;
            }

            if ($selected !== null) {
                return null;
            }

            $selected = $key;
        }

        return $selected;
    }

    /**
     * Read the keys from a JSON Web Key Set.
     *
     * @param array<array-key, mixed> $document
     * @return list<array<string, mixed>>
     */
    protected function keySet(array $document): array
    {
        $keys = $document['keys'] ?? null;

        if (! is_array($keys) || ! array_is_list($keys) || $keys === []) {
            throw new UnexpectedValueException('The public key set must contain a nonempty keys array.');
        }

        foreach ($keys as $key) {
            if (! is_array($key)) {
                throw new UnexpectedValueException('Each public key must be a JSON object.');
            }
        }

        return $keys;
    }
}
