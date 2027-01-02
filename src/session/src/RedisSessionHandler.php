<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisConnection;
use Hypervel\Session\Concerns\ValidatesUserSessionArguments;
use Hypervel\Session\Contracts\CanManageUserSessions;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\InteractsWithTime;
use JsonException;
use Redis;
use RuntimeException;
use SessionHandlerInterface;
use Throwable;
use UnexpectedValueException;

use function array_fill_keys;
use function array_key_exists;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_convert_encoding;
use function mb_substr;
use function preg_match;
use function property_exists;
use function session_create_id;
use function spl_object_id;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function usort;

class RedisSessionHandler implements CanManageUserSessions, SessionHandlerInterface
{
    use InteractsWithTime;
    use ValidatesUserSessionArguments;

    /**
     * Envelope values mirrored by the Lua ownership parser below.
     */
    protected const string ENVELOPE_FAMILY = "\0HVS";

    protected const string ENVELOPE_VERSION = "\0HVS1";

    protected const int OWNER_DIGEST_LENGTH = 32;

    protected const int ENVELOPE_HEADER_LENGTH = 37;

    /**
     * User-index fragments mirrored where Lua constructs dynamic owner keys.
     */
    protected const string USER_INDEX_PREFIX = '_users:';

    protected const string USER_INDEX_SUFFIX = ':sessions';

    /**
     * Context key prefix for owners observed from Redis Cluster payloads.
     */
    protected const string REDIS_OWNER_CONTEXT_KEY_PREFIX = '__session.redis.owner.';

    protected const string LUA_OWNER_OF = <<<'LUA'
        -- Mirrors RedisSessionHandler's envelope constants.
        local family = string.char(0) .. 'HVS'
        local version = family .. '1'

        local function ownerOf(value)
            if not value or string.sub(value, 1, 4) ~= family then
                return nil
            end

            if string.sub(value, 1, 5) ~= version or string.len(value) < 37 then
                return nil
            end

            local owner = string.sub(value, 6, 37)

            if string.len(owner) ~= 32 or not string.match(owner, '^[0-9a-f]+$') then
                return nil
            end

            return owner
        end
        LUA;

    protected const string LUA_VALID_METADATA = <<<'LUA'
        local function validMetadata(value)
            if not value then
                return nil
            end

            local decoded, metadata = pcall(cjson.decode, value)

            if not decoded or type(metadata) ~= 'table' then
                return nil
            end

            local ipAddress = metadata['ip_address']
            local userAgent = metadata['user_agent']
            local lastActivity = metadata['last_activity']

            if (ipAddress ~= cjson.null and type(ipAddress) ~= 'string')
                or (userAgent ~= cjson.null and type(userAgent) ~= 'string')
                or type(lastActivity) ~= 'number'
                or lastActivity < 0
                or lastActivity ~= math.floor(lastActivity) then
                return nil
            end

            return metadata
        end
        LUA;

    protected const string WRITE_SCRIPT = self::LUA_OWNER_OF . "\n" . self::LUA_VALID_METADATA . "\n" . <<<'LUA'
        local payloadKey = KEYS[1]
        local expiresAt = ARGV[1]
        local sessionId = ARGV[2]
        local physicalPrefix = ARGV[3]
        local identityState = ARGV[4]
        local resolvedOwner = ARGV[5]
        local payload = ARGV[6]
        local metadata = ARGV[7]
        local hasFreshMetadata = ARGV[8] == '1'
        local lastActivity = tonumber(ARGV[9])
        local oldOwner = ownerOf(redis.call('GET', payloadKey))
        local newOwner = nil

        if identityState == 'resolved' then
            newOwner = resolvedOwner
        elseif identityState == 'unresolved' then
            newOwner = oldOwner
        elseif identityState ~= 'unowned' then
            return redis.error_reply('Invalid session identity state')
        end

        -- Write the resulting index before the authoritative payload and remove
        -- the obsolete index last, so partial failures leave only index drift
        -- that ownership-aware deletion rechecks against the payload.
        if newOwner then
            local indexKey = physicalPrefix .. '_users:' .. newOwner .. ':sessions'

            if not hasFreshMetadata then
                local previousMetadata = validMetadata(redis.call('HGET', indexKey, sessionId))

                if previousMetadata then
                    previousMetadata['last_activity'] = lastActivity
                    metadata = cjson.encode(previousMetadata)
                end
            end

            redis.call('HSETEX', indexKey, 'EXAT', expiresAt, 'FIELDS', 1, sessionId, metadata)
            redis.call('SET', payloadKey, version .. newOwner .. payload, 'EXAT', expiresAt)
        else
            redis.call('SET', payloadKey, payload, 'EXAT', expiresAt)
        end

        if oldOwner and oldOwner ~= newOwner then
            local oldIndexKey = physicalPrefix .. '_users:' .. oldOwner .. ':sessions'
            redis.call('HDEL', oldIndexKey, sessionId)
        end

        return 1
        LUA;

    protected const string DESTROY_SCRIPT = self::LUA_OWNER_OF . "\n" . <<<'LUA'
        local payloadKey = KEYS[1]
        local sessionId = ARGV[1]
        local physicalPrefix = ARGV[2]
        local owner = ownerOf(redis.call('GET', payloadKey))
        local deleted = redis.call('DEL', payloadKey)

        if owner then
            redis.call('HDEL', physicalPrefix .. '_users:' .. owner .. ':sessions', sessionId)
        end

        return deleted
        LUA;

    protected const string DESTROY_USER_SESSION_SCRIPT = self::LUA_OWNER_OF . "\n" . <<<'LUA'
        local payloadKey = KEYS[1]
        local userIndexKey = KEYS[2]
        local requestedOwner = ARGV[1]
        local sessionId = ARGV[2]

        -- Same-slot execution makes index-first cleanup safe and prevents an
        -- index type error from deleting the payload before ownership is proven.
        redis.call('HDEL', userIndexKey, sessionId)

        if ownerOf(redis.call('GET', payloadKey)) == requestedOwner then
            return redis.call('DEL', payloadKey)
        end

        return 0
        LUA;

    protected const string DESTROY_USER_SESSIONS_SCRIPT = self::LUA_OWNER_OF . "\n" . <<<'LUA'
        local userIndexKey = KEYS[1]
        local requestedOwner = ARGV[1]
        local physicalPrefix = ARGV[2]
        local exceptions = {}
        local deleted = 0

        for index = 3, #ARGV do
            exceptions[ARGV[index]] = true
        end

        for _, sessionId in ipairs(redis.call('HKEYS', userIndexKey)) do
            if not exceptions[sessionId] then
                -- Mirrors Hypervel\Session\SessionId before a dynamic key is derived.
                local validSessionId = string.len(sessionId) == 40
                    and string.match(sessionId, '^[A-Za-z0-9]+$')

                if validSessionId then
                    local payloadKey = physicalPrefix .. sessionId

                    if ownerOf(redis.call('GET', payloadKey)) == requestedOwner then
                        deleted = deleted + redis.call('DEL', payloadKey)
                    end
                end

                redis.call('HDEL', userIndexKey, sessionId)
            end
        end

        return deleted
        LUA;

    protected const string CLUSTER_WRITE_SCRIPT = self::LUA_OWNER_OF . "\n" . <<<'LUA'
        local payloadKey = KEYS[1]
        local expiresAt = ARGV[1]
        local identityState = ARGV[2]
        local resolvedOwner = ARGV[3]
        local expectedOwner = ARGV[4]
        local payload = ARGV[5]
        local oldOwner = ownerOf(redis.call('GET', payloadKey))
        local newOwner = nil

        if identityState == 'resolved' then
            newOwner = resolvedOwner
        elseif identityState == 'unresolved' then
            -- Cross-slot writes pre-index the expected owner, so refuse to
            -- commit a payload whose actual owner was not indexed here.
            if (oldOwner or '') ~= expectedOwner then
                return {0, oldOwner or '', ''}
            end

            newOwner = oldOwner
        elseif identityState ~= 'unowned' then
            return redis.error_reply('Invalid session identity state')
        end

        if newOwner then
            redis.call('SET', payloadKey, version .. newOwner .. payload, 'EXAT', expiresAt)
        else
            redis.call('SET', payloadKey, payload, 'EXAT', expiresAt)
        end

        return {1, oldOwner or '', newOwner or ''}
        LUA;

    protected const string CLUSTER_UPDATE_INDEX_SCRIPT = self::LUA_VALID_METADATA . "\n" . <<<'LUA'
        local userIndexKey = KEYS[1]
        local sessionId = ARGV[1]
        local expiresAt = ARGV[2]
        local metadata = ARGV[3]
        local previousMetadata = validMetadata(redis.call('HGET', userIndexKey, sessionId))

        if previousMetadata then
            previousMetadata['last_activity'] = tonumber(ARGV[4])
            metadata = cjson.encode(previousMetadata)
        end

        redis.call('HSETEX', userIndexKey, 'EXAT', expiresAt, 'FIELDS', 1, sessionId, metadata)

        return 1
        LUA;

    protected const string CLUSTER_DESTROY_SCRIPT = self::LUA_OWNER_OF . "\n" . <<<'LUA'
        local payloadKey = KEYS[1]
        local requestedOwner = ARGV[1]
        local owner = ownerOf(redis.call('GET', payloadKey))
        local deleted = 0

        if requestedOwner == '' or owner == requestedOwner then
            deleted = redis.call('DEL', payloadKey)
        end

        return {deleted, owner or ''}
        LUA;

    /**
     * Create a new Redis session handler instance.
     */
    public function __construct(
        protected RedisFactory $redis,
        protected string $connection,
        protected string $prefix,
        protected int $minutes,
        protected bool $trackUserSessions = false,
        protected ?Container $container = null,
    ) {
        $this->forgetOwnerObservations();
    }

    /**
     * Open the session.
     */
    public function open(string $savePath, string $sessionName): bool
    {
        return true;
    }

    /**
     * Close the session.
     */
    public function close(): bool
    {
        return true;
    }

    /**
     * Create a new session ID.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new RuntimeException('Unable to create a session ID.');
    }

    /**
     * Determine if the session ID exists.
     */
    public function validateId(string $id): bool
    {
        return $this->withConnection(
            fn (RedisConnection $connection): bool => $connection->exists($this->payloadKey($id)) > 0,
        );
    }

    /**
     * Read the session data.
     */
    public function read(string $sessionId): string
    {
        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use ($sessionId): string {
            $value = $connection->get($this->payloadKey($sessionId));

            if ($value !== false && ! is_string($value)) {
                throw new UnexpectedValueException('Redis returned an invalid session payload.');
            }

            if ($this->trackUserSessions && $cluster) {
                $this->rememberOwner(
                    $sessionId,
                    $value === false ? '' : $this->ownerFromStoredValue($value),
                );
            }

            return $value === false ? '' : $this->payloadFromStoredValue($value);
        });
    }

    /**
     * Write the session data.
     */
    public function write(string $sessionId, string $data): bool
    {
        if (! $this->trackUserSessions) {
            return $this->withConnection(
                fn (RedisConnection $connection): bool => $connection->setex(
                    $this->payloadKey($sessionId),
                    $this->lifetimeInSeconds(),
                    $data,
                ) === true,
            );
        }

        $identity = UserSessionIdentity::resolve($this->container, $sessionId);
        $identityState = $identity->isResolved()
            ? 'resolved'
            : ($identity->isUnowned() ? 'unowned' : 'unresolved');
        $resolvedOwner = $identity->authProvider === null || $identity->userId === null
            ? ''
            : $this->ownerDigest($identity->authProvider, $identity->userId);
        $lastActivity = $this->currentTime();
        $expiresAt = $lastActivity + $this->lifetimeInSeconds();
        // No request means preserve prior metadata; fresh nulls are real values.
        $hasFreshMetadata = $this->container !== null && RequestContext::has();
        $metadata = $this->encodeMetadata($lastActivity, $hasFreshMetadata);

        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use (
            $sessionId,
            $data,
            $identityState,
            $resolvedOwner,
            $lastActivity,
            $expiresAt,
            $hasFreshMetadata,
            $metadata,
        ): bool {
            if ($cluster) {
                return $this->writeCluster(
                    $connection,
                    $sessionId,
                    $data,
                    $identityState,
                    $resolvedOwner,
                    $lastActivity,
                    $expiresAt,
                    $hasFreshMetadata,
                    $metadata,
                );
            }

            return $connection->evalWithShaCache(
                self::WRITE_SCRIPT,
                [$this->payloadKey($sessionId)],
                [
                    (string) $expiresAt,
                    $sessionId,
                    $this->physicalPrefix($connection),
                    $identityState,
                    $resolvedOwner,
                    $data,
                    $metadata,
                    $hasFreshMetadata ? '1' : '0',
                    (string) $lastActivity,
                ],
            ) === 1;
        });
    }

    /**
     * Write a tracked session to Redis Cluster.
     */
    protected function writeCluster(
        RedisConnection $connection,
        string $sessionId,
        string $data,
        string $identityState,
        string $resolvedOwner,
        int $lastActivity,
        int $expiresAt,
        bool $hasFreshMetadata,
        string $metadata,
    ): bool {
        $expectedOwner = match ($identityState) {
            'resolved' => $resolvedOwner,
            'unresolved' => $this->observedOwner($sessionId)
                ?? $this->probeOwner($connection, $sessionId),
            default => '',
        };

        // An owner-tagged payload cannot be committed safely until its resulting
        // index exists. Unowned writes have no resulting index and stay payload-first.
        if ($expectedOwner !== ''
            && ! $this->updateClusterIndex(
                $connection,
                $expectedOwner,
                $sessionId,
                $expiresAt,
                $lastActivity,
                $hasFreshMetadata,
                $metadata,
            )) {
            return false;
        }

        $transition = $connection->evalWithShaCache(
            self::CLUSTER_WRITE_SCRIPT,
            [$this->payloadKey($sessionId)],
            [
                (string) $expiresAt,
                $identityState,
                $resolvedOwner,
                $expectedOwner,
                $data,
            ],
        );
        [$status, $oldOwner, $newOwner] = $this->parseOwnerTransition($transition);

        if ($status === 0) {
            $this->rememberOwner($sessionId, $oldOwner);

            return false;
        }

        $this->rememberOwner($sessionId, $newOwner);

        if ($oldOwner !== '' && $oldOwner !== $newOwner) {
            $result = $connection->hdel($this->userIndexKey($oldOwner), $sessionId);

            if ($result === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Update a session field in a Redis Cluster user index.
     */
    protected function updateClusterIndex(
        RedisConnection $connection,
        string $owner,
        string $sessionId,
        int $expiresAt,
        int $lastActivity,
        bool $hasFreshMetadata,
        string $metadata,
    ): bool {
        $result = $hasFreshMetadata
            ? $connection->hsetex(
                $this->userIndexKey($owner),
                [$sessionId => $metadata],
                ['EXAT' => $expiresAt],
            )
            : $connection->evalWithShaCache(
                self::CLUSTER_UPDATE_INDEX_SCRIPT,
                [$this->userIndexKey($owner)],
                [
                    $sessionId,
                    (string) $expiresAt,
                    $metadata,
                    (string) $lastActivity,
                ],
            );

        return $result === 1;
    }

    /**
     * Destroy the given session.
     */
    public function destroy(string $sessionId): bool
    {
        if (! $this->trackUserSessions) {
            return $this->withConnection(
                fn (RedisConnection $connection): bool => $connection->del($this->payloadKey($sessionId)) === 1,
            );
        }

        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use ($sessionId): bool {
            if (! $cluster) {
                return $connection->evalWithShaCache(
                    self::DESTROY_SCRIPT,
                    [$this->payloadKey($sessionId)],
                    [$sessionId, $this->physicalPrefix($connection)],
                ) === 1;
            }

            [$deleted, $owner] = $this->parseDestroyResult(
                $connection->evalWithShaCache(
                    self::CLUSTER_DESTROY_SCRIPT,
                    [$this->payloadKey($sessionId)],
                    [''],
                ),
            );

            $this->rememberOwner($sessionId, '');

            // Payload-first ordering is required across slots: stale index
            // drift is safe, while leaving a live payload after deletion is not.
            if ($owner !== '') {
                $result = $connection->hdel($this->userIndexKey($owner), $sessionId);

                if ($result === false) {
                    throw new UnexpectedValueException('Redis failed to clean the user session index.');
                }
            }

            return $deleted === 1;
        });
    }

    /**
     * Perform session garbage collection.
     */
    public function gc(int $lifetime): int
    {
        return 0;
    }

    /**
     * Determine if the handler supports user session management.
     */
    public function supportsUserSessionManagement(): bool
    {
        return $this->trackUserSessions;
    }

    /**
     * Get the active sessions for the given user.
     *
     * @return Collection<int, UserSession>
     */
    public function userSessions(string $authProvider, int|string $userId): Collection
    {
        $this->validateAuthProvider($authProvider);
        $owner = $this->ownerDigest($authProvider, UserSessionIdentity::normalize($userId));

        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use ($owner): Collection {
            $entries = $connection->hGetAll($this->userIndexKey($owner));

            if (! is_array($entries)) {
                throw new UnexpectedValueException('Redis returned an invalid user session index.');
            }

            $sessions = [];

            foreach ($entries as $sessionId => $value) {
                $sessionId = (string) $sessionId;
                $metadata = is_string($value) ? $this->decodeMetadata($value) : null;

                if (! SessionId::isValid($sessionId) || $metadata === null) {
                    continue;
                }

                if ($cluster) {
                    // ownerFromStoredValue() reads only this fixed header, so the range
                    // gives the full-value ownership verdict without transferring session data.
                    // A non-string response cannot prove ownership and is omitted like a miss.
                    $header = $connection->getRange(
                        $this->payloadKey($sessionId),
                        0,
                        self::ENVELOPE_HEADER_LENGTH - 1,
                    );

                    if (! is_string($header) || $this->ownerFromStoredValue($header) !== $owner) {
                        continue;
                    }
                }

                $lastActivity = CarbonImmutable::createFromTimestampUTC($metadata['last_activity']);
                $sessions[] = new UserSession(
                    $sessionId,
                    $metadata['ip_address'],
                    $metadata['user_agent'],
                    $lastActivity,
                    $lastActivity->addMinutes($this->minutes),
                );
            }

            usort($sessions, static function (UserSession $first, UserSession $second): int {
                return $second->lastActivity->getTimestamp() <=> $first->lastActivity->getTimestamp()
                    ?: $first->id <=> $second->id;
            });

            return new Collection($sessions);
        });
    }

    /**
     * Destroy an active session belonging to the given user.
     */
    public function destroyUserSession(
        string $authProvider,
        int|string $userId,
        string $sessionId,
    ): bool {
        $this->validateAuthProvider($authProvider);
        $owner = $this->ownerDigest($authProvider, UserSessionIdentity::normalize($userId));
        SessionId::validate($sessionId);

        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use ($owner, $sessionId): bool {
            if (! $cluster) {
                return $connection->evalWithShaCache(
                    self::DESTROY_USER_SESSION_SCRIPT,
                    [$this->payloadKey($sessionId), $this->userIndexKey($owner)],
                    [$owner, $sessionId],
                ) === 1;
            }

            [$deleted, $actualOwner] = $this->parseDestroyResult(
                $connection->evalWithShaCache(
                    self::CLUSTER_DESTROY_SCRIPT,
                    [$this->payloadKey($sessionId)],
                    [$owner],
                ),
            );

            $this->rememberOwner($sessionId, $deleted === 1 ? '' : $actualOwner);

            // The payload script has already proved or rejected ownership.
            // Cross-slot index cleanup follows so drift cannot authorize deletion.
            $result = $connection->hdel($this->userIndexKey($owner), $sessionId);

            if ($result === false) {
                throw new UnexpectedValueException('Redis failed to clean the user session index.');
            }

            return $deleted === 1;
        });
    }

    /**
     * Destroy the active sessions belonging to the given user.
     *
     * @param list<string> $except
     */
    public function destroyUserSessions(
        string $authProvider,
        int|string $userId,
        array $except = [],
    ): int {
        $this->validateAuthProvider($authProvider);
        $owner = $this->ownerDigest($authProvider, UserSessionIdentity::normalize($userId));
        $except = $this->normalizeSessionIds($except);

        return $this->withConnection(function (RedisConnection $connection, bool $cluster) use ($owner, $except): int {
            if (! $cluster) {
                $result = $connection->evalWithShaCache(
                    self::DESTROY_USER_SESSIONS_SCRIPT,
                    [$this->userIndexKey($owner)],
                    [$owner, $this->physicalPrefix($connection), ...$except],
                );

                if (! is_int($result) || $result < 0) {
                    throw new UnexpectedValueException('Redis returned an invalid bulk session deletion result.');
                }

                return $result;
            }

            return $this->destroyUserSessionsInCluster($connection, $owner, $except);
        });
    }

    /**
     * Destroy user sessions across Redis Cluster slots.
     *
     * @param list<string> $except
     */
    protected function destroyUserSessionsInCluster(
        RedisConnection $connection,
        string $owner,
        array $except,
    ): int {
        $this->forgetOwnerObservations();

        $sessionIds = $connection->hKeys($this->userIndexKey($owner));

        if (! is_array($sessionIds)) {
            throw new UnexpectedValueException('Redis returned an invalid user session index.');
        }

        $exceptions = array_fill_keys($except, true);
        $cleanupSessionIds = [];
        $deleted = 0;

        foreach ($sessionIds as $sessionId) {
            $sessionId = (string) $sessionId;

            if (isset($exceptions[$sessionId])) {
                continue;
            }

            if (! SessionId::isValid($sessionId)) {
                $cleanupSessionIds[] = $sessionId;

                continue;
            }

            try {
                [$wasDeleted] = $this->parseDestroyResult(
                    $connection->evalWithShaCache(
                        self::CLUSTER_DESTROY_SCRIPT,
                        [$this->payloadKey($sessionId)],
                        [$owner],
                    ),
                );
            } catch (Throwable $payloadFailure) {
                try {
                    $this->cleanUserIndex($connection, $owner, $cleanupSessionIds);
                } catch (Throwable $cleanupFailure) {
                    if (Coroutine::causedByCancellation($payloadFailure)) {
                        throw $payloadFailure;
                    }

                    throw new RuntimeException(
                        sprintf(
                            'Redis session payload deletion failed with %s: %s',
                            $payloadFailure::class,
                            $payloadFailure->getMessage(),
                        ),
                        previous: $cleanupFailure,
                    );
                }

                throw $payloadFailure;
            }

            $deleted += $wasDeleted;
            $cleanupSessionIds[] = $sessionId;
        }

        $this->cleanUserIndex($connection, $owner, $cleanupSessionIds);

        return $deleted;
    }

    /**
     * Clean fields from a user's session index.
     *
     * @param list<string> $sessionIds
     */
    protected function cleanUserIndex(
        RedisConnection $connection,
        string $owner,
        array $sessionIds,
    ): void {
        if ($sessionIds === []) {
            return;
        }

        if ($connection->hdel($this->userIndexKey($owner), ...$sessionIds) === false) {
            throw new UnexpectedValueException('Redis failed to clean the user session index.');
        }
    }

    /**
     * Get a payload key.
     */
    protected function payloadKey(string $sessionId): string
    {
        return $this->prefix . $sessionId;
    }

    /**
     * Get a user session index key.
     */
    protected function userIndexKey(string $owner): string
    {
        return $this->prefix . self::USER_INDEX_PREFIX . $owner . self::USER_INDEX_SUFFIX;
    }

    /**
     * Get the full physical prefix used for dynamically constructed Lua keys.
     */
    protected function physicalPrefix(RedisConnection $connection): string
    {
        return (string) $connection->getOption(Redis::OPT_PREFIX) . $this->prefix;
    }

    /**
     * Get the configured session lifetime in seconds.
     */
    protected function lifetimeInSeconds(): int
    {
        return $this->minutes * 60;
    }

    /**
     * Hash a provider-qualified user identifier for use in Redis keys and envelopes.
     */
    protected function ownerDigest(string $authProvider, string $userId): string
    {
        // This digest is an ownership proof, so a forged collision would
        // allow cross-account session access; the usual internal xxh128 is unsafe here.
        return substr(
            hash('sha256', strlen($authProvider) . ':' . $authProvider . ':' . $userId),
            0,
            self::OWNER_DIGEST_LENGTH,
        );
    }

    /**
     * Get the proven owner from a stored session value.
     */
    protected function ownerFromStoredValue(string $value): string
    {
        if (strlen($value) < self::ENVELOPE_HEADER_LENGTH
            || ! str_starts_with($value, self::ENVELOPE_VERSION)) {
            return '';
        }

        $owner = substr($value, strlen(self::ENVELOPE_VERSION), self::OWNER_DIGEST_LENGTH);

        return $this->validOwnerDigest($owner) ? $owner : '';
    }

    /**
     * Strip a valid ownership envelope from a stored session payload.
     */
    protected function payloadFromStoredValue(string $value): string
    {
        if (! str_starts_with($value, self::ENVELOPE_FAMILY)) {
            return $value;
        }

        if ($this->ownerFromStoredValue($value) === '') {
            return '';
        }

        return substr($value, self::ENVELOPE_HEADER_LENGTH);
    }

    /**
     * Determine if a value is a valid owner digest.
     */
    protected function validOwnerDigest(string $owner): bool
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $owner) === 1;
    }

    /**
     * Probe and remember the owner of a Redis Cluster session payload.
     */
    protected function probeOwner(RedisConnection $connection, string $sessionId): string
    {
        $value = $connection->get($this->payloadKey($sessionId));

        if ($value !== false && ! is_string($value)) {
            throw new UnexpectedValueException('Redis returned an invalid session payload.');
        }

        $owner = $value === false ? '' : $this->ownerFromStoredValue($value);
        $this->rememberOwner($sessionId, $owner);

        return $owner;
    }

    /**
     * Get an owner observed for a Redis Cluster session.
     */
    protected function observedOwner(string $sessionId): ?string
    {
        $owners = $this->ownerObservations();

        return array_key_exists($sessionId, $owners) ? $owners[$sessionId] : null;
    }

    /**
     * Remember a Redis Cluster session owner for the current coroutine.
     */
    protected function rememberOwner(string $sessionId, string $owner): void
    {
        $owners = $this->ownerObservations();
        $owners[$sessionId] = $owner;

        CoroutineContext::set($this->ownerContextKey(), $owners);
    }

    /**
     * Get this handler's Redis Cluster owner observations.
     *
     * @return array<string, string>
     */
    protected function ownerObservations(): array
    {
        return CoroutineContext::get($this->ownerContextKey(), []);
    }

    /**
     * Forget this handler's Redis Cluster owner observations.
     */
    protected function forgetOwnerObservations(): void
    {
        CoroutineContext::forget($this->ownerContextKey());
    }

    /**
     * Get this handler's Redis Cluster owner context key.
     */
    protected function ownerContextKey(): string
    {
        return self::REDIS_OWNER_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }

    /**
     * Encode metadata for a tracked session write.
     *
     * @throws JsonException
     */
    protected function encodeMetadata(int $lastActivity, bool $hasFreshMetadata): string
    {
        return json_encode([
            'ip_address' => $hasFreshMetadata ? $this->ipAddress() : null,
            'user_agent' => $hasFreshMetadata ? $this->userAgent() : null,
            'last_activity' => $lastActivity,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Decode and validate tracked session metadata.
     *
     * @return null|array{ip_address: null|string, user_agent: null|string, last_activity: int}
     */
    protected function decodeMetadata(string $value): ?array
    {
        try {
            $metadata = json_decode($value, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_object($metadata)
            || ! property_exists($metadata, 'ip_address')
            || ! property_exists($metadata, 'user_agent')
            || ! property_exists($metadata, 'last_activity')
            || (! is_string($metadata->ip_address) && $metadata->ip_address !== null)
            || (! is_string($metadata->user_agent) && $metadata->user_agent !== null)
            || ! is_int($metadata->last_activity)
            || $metadata->last_activity < 0) {
            return null;
        }

        return [
            'ip_address' => $metadata->ip_address,
            'user_agent' => $metadata->user_agent,
            'last_activity' => $metadata->last_activity,
        ];
    }

    /**
     * Get the current request IP address.
     */
    protected function ipAddress(): ?string
    {
        // @phpstan-ignore method.nonObject (called only when a container is set)
        return $this->container->make('request')->ip();
    }

    /**
     * Get the current request user agent.
     */
    protected function userAgent(): string
    {
        return mb_substr(
            // @phpstan-ignore method.nonObject (called only when a container is set)
            mb_convert_encoding((string) $this->container->make('request')->header('User-Agent'), 'UTF-8'),
            0,
            500,
        );
    }

    /**
     * Parse the ownership transition returned by the cluster write script.
     *
     * A status of zero means the second element is the actual current owner
     * and the third element is empty because no payload mutation occurred.
     *
     * @return array{0|1, string, string}
     */
    protected function parseOwnerTransition(mixed $value): array
    {
        if (! is_array($value)
            || count($value) !== 3
            || ! is_int($value[0] ?? null)
            || ! in_array($value[0], [0, 1], true)
            || ! is_string($value[1] ?? null)
            || ! is_string($value[2] ?? null)
            || ($value[1] !== '' && ! $this->validOwnerDigest($value[1]))
            || ($value[2] !== '' && ! $this->validOwnerDigest($value[2]))
            || ($value[0] === 0 && $value[2] !== '')) {
            throw new UnexpectedValueException('Redis returned an invalid session ownership transition.');
        }

        return [$value[0], $value[1], $value[2]];
    }

    /**
     * Parse a cluster payload deletion result.
     *
     * @return array{0|1, string}
     */
    protected function parseDestroyResult(mixed $value): array
    {
        if (! is_array($value)
            || count($value) !== 2
            || ! is_int($value[0] ?? null)
            || ! in_array($value[0], [0, 1], true)
            || ! is_string($value[1] ?? null)
            || ($value[1] !== '' && ! $this->validOwnerDigest($value[1]))) {
            throw new UnexpectedValueException('Redis returned an invalid session deletion result.');
        }

        return [$value[0], $value[1]];
    }

    /**
     * Execute an operation on a pinned raw Redis connection.
     *
     * @param Closure(RedisConnection, bool): mixed $callback
     */
    protected function withConnection(Closure $callback): mixed
    {
        $redis = $this->redis->connection($this->connection)->ensurePrimaryReads('Sessions')->ensureNotQueueing();
        $cluster = $redis->isCluster();

        return $redis->withConnection(
            static fn (RedisConnection $connection): mixed => $connection->withoutSerializationOrCompression(
                static fn (): mixed => $callback($connection, $cluster),
            ),
            transform: false,
        );
    }

    /**
     * Reset this handler's observed owners when it is cloned.
     *
     * PHP reuses freed object IDs, so a clone can land on a released handler's
     * ID and must not inherit its owner observations.
     */
    public function __clone(): void
    {
        $this->forgetOwnerObservations();
    }
}
