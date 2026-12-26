<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use BadMethodCallException;
use ErrorException;
use Generator;
use Hypervel\ConnectionPool\Connection as BaseConnection;
use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Waiter;
use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
use Hypervel\Redis\Exceptions\LuaScriptException;
use Hypervel\Redis\Operations\FlushByPattern;
use Hypervel\Redis\Operations\SafeScan;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\Macroable;
use Psr\Log\LogLevel;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_is_list;
use function array_map;
use function array_merge;
use function array_pop;
use function array_replace;
use function array_values;
use function count;
use function defined;
use function end;
use function explode;
use function hrtime;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function max;
use function method_exists;
use function phpversion;
use function sha1;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function swoole_clear_error;
use function swoole_last_error;
use function ucfirst;
use function version_compare;

/**
 * Abstract base class for pooled Redis connections with Laravel-style method transformations.
 *
 * @method mixed get(string $key) Get the value of a key
 * @method mixed set(string $key, mixed $value, mixed $expireResolution = null, int|null $expireTTL = null, string|null $flag = null) Set the value of a key
 * @method array<int, mixed>|false|Redis|RedisCluster mget(array<int, string> $keys) Get the values of multiple keys
 * @method bool|int|Redis|RedisCluster setnx(string $key, mixed $value) Set key if not exists
 * @method array<array-key, mixed>|false|Redis|RedisCluster hmget(string $key, array<int, int|string>|int|string $fields, int|string ...$other_fields) Get hash field values
 * @method bool|Redis|RedisCluster hmset(string $key, array<array-key, mixed>|int|string $fieldValues, mixed ...$other_values) Set hash field values
 * @method bool|int|Redis|RedisCluster hsetnx(string $hash, string $key, mixed $value) Set hash field if not exists
 * @method mixed hget(string $key, string $member) Get hash field value
 * @method false|int|Redis|RedisCluster hset(string $key, mixed ...$fields_and_vals) Set hash field values
 * @method false|int|Redis|RedisCluster lrem(string $key, int $count, mixed $value) Remove list elements
 * @method false|int<0, max>|Redis|RedisCluster llen(string $key) Get list length
 * @method null|array<int, mixed>|false|Redis|RedisCluster blpop(array<int, string>|string $key_or_keys, float|int|string $timeout_or_key, mixed ...$extra_args) Blocking left pop from list
 * @method null|array<int, mixed>|false|Redis|RedisCluster brpop(array<int, string>|string $key_or_keys, float|int|string $timeout_or_key, mixed ...$extra_args) Blocking right pop from list
 * @method mixed spop(string $key, int $count = 0) Remove and return random set member
 * @method false|int|Redis|RedisCluster sRem(string $key, mixed $value, mixed ...$other_values) Remove members from set
 * @method false|float|int|Redis|RedisCluster zadd(string $key, array<array-key, mixed>|float|string $score_or_options, mixed ...$more_scores_and_mems) Add members to sorted set
 * @method false|int|Redis|RedisCluster zcard(string $key) Get sorted set cardinality
 * @method false|int|Redis|RedisCluster zcount(string $key, float|int|string $start, float|int|string $end) Count sorted set members by score range
 * @method array<array-key, mixed>|false|Redis|RedisCluster zrangebyscore(string $key, float|int|string $min, float|int|string $max, array<array-key, mixed> $options = []) Get sorted set members by score range
 * @method array<array-key, mixed>|false|Redis|RedisCluster zrevrangebyscore(string $key, float|int|string $max, float|int|string $min, array<array-key, mixed> $options = []) Get sorted set members by score range (reverse)
 * @method false|int|Redis|RedisCluster zinterstore(string $output, array<int, string> $keys, array<string, mixed> $options = []) Intersect sorted sets
 * @method false|int|Redis|RedisCluster zunionstore(string $output, array<int, string> $keys, array<string, mixed> $options = []) Union sorted sets
 * @method mixed eval(string $script, int $numberOfKeys, mixed ...$arguments) Evaluate Lua script
 * @method mixed evalsha(string $script, int $numkeys, mixed ...$arguments) Evaluate Lua script by SHA1
 * @method mixed flushdb(mixed ...$arguments) Flush database
 * @method mixed executeRaw(array<int, mixed> $parameters) Execute raw Redis command
 * @method Redis pipeline() Execute commands in a pipeline
 * @method array<int, mixed>|false|Redis|RedisCluster smembers(string $key) Get all set members
 * @method false|int|Redis|RedisCluster hdel(string $key, int|string $field, int|string ...$other_fields) Delete hash fields
 * @method false|int|Redis|RedisCluster zrem(mixed $key, mixed $member, mixed ...$other_members) Remove sorted set members
 * @method false|int|Redis|RedisCluster hlen(string $key) Get number of hash fields
 * @method array<int, string>|false|Redis|RedisCluster hkeys(string $key) Get all hash field names
 * @method string _serialize(mixed $value) Serialize a value using configured serializer
 * @method string _digest(mixed $value)
 * @method string _pack(mixed $value)
 * @method mixed _unpack(string $value)
 * @method mixed acl(string $subcmd, string ...$args)
 * @method false|int|Redis|RedisCluster append(string $key, mixed $value)
 * @method bool|Redis auth(mixed $credentials)
 * @method bool|Redis|RedisCluster bgSave()
 * @method bool|Redis|RedisCluster bgrewriteaof()
 * @method array<int, int>|false|Redis|RedisCluster waitaof(int $numlocal, int $numreplicas, int $timeout)
 * @method false|int|Redis|RedisCluster bitcount(string $key, int $start = 0, int $end = -1, bool $bybit = false)
 * @method false|int|Redis|RedisCluster bitop(string $operation, string $deskey, string $srckey, string ...$other_keys)
 * @method false|int|Redis|RedisCluster bitpos(string $key, bool $bit, int $start = 0, int $end = -1, bool $bybit = false)
 * @method false|Redis|RedisCluster|string brpoplpush(string $src, string $dst, float|int $timeout)
 * @method array<int, mixed>|false|Redis|RedisCluster bzPopMax(array<int, string>|string $key, int|string $timeout_or_key, mixed ...$extra_args)
 * @method array<int, mixed>|false|Redis|RedisCluster bzPopMin(array<int, string>|string $key, int|string $timeout_or_key, mixed ...$extra_args)
 * @method null|array<array-key, mixed>|false|Redis|RedisCluster bzmpop(float $timeout, array<int, string> $keys, string $from, int $count = 1)
 * @method null|array<array-key, mixed>|false|Redis|RedisCluster zmpop(array<int, string> $keys, string $from, int $count = 1)
 * @method null|array<array-key, mixed>|false|Redis|RedisCluster blmpop(float $timeout, array<int, string> $keys, string $from, int $count = 1)
 * @method null|array<array-key, mixed>|false|Redis|RedisCluster lmpop(array<int, string> $keys, string $from, int $count = 1)
 * @method bool clearLastError()
 * @method mixed command(string|null $opt = null, mixed ...$args)
 * @method mixed config(string $operation, array<array-key, mixed>|string|null $key_or_settings = null, string|null $value = null)
 * @method bool connect(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array<string, mixed>|null $context = null)
 * @method bool|Redis|RedisCluster copy(string $src, string $dst, array<array-key, mixed>|null $options = null)
 * @method false|int|Redis|RedisCluster dbSize()
 * @method Redis|string debug(string $key)
 * @method false|int|Redis|RedisCluster decr(string $key, int $by = 1)
 * @method false|int|Redis|RedisCluster decrBy(string $key, int $value)
 * @method false|int|Redis|RedisCluster del(array<int, string>|string $key, string ...$other_keys)
 * @method false|int|Redis|RedisCluster delex(string $key, array<array-key, mixed>|null $options = null)
 * @method false|int|Redis|RedisCluster delifeq(string $key, mixed $value)
 * @method false|Redis|RedisCluster|string digest(string $key)
 * @method false|Redis|RedisCluster|string dump(string $key)
 * @method false|Redis|RedisCluster|string echo(string $str)
 * @method mixed eval_ro(string $script_sha, array<int, mixed> $args = [], int $num_keys = 0)
 * @method mixed evalsha_ro(string $sha1, array<int, mixed> $args = [], int $num_keys = 0)
 * @method array<int, mixed>|false|Redis exec()
 * @method bool|int|Redis|RedisCluster exists(mixed $key, mixed ...$other_keys)
 * @method bool|Redis|RedisCluster expire(string $key, int $timeout, string|null $mode = null)
 * @method bool|Redis|RedisCluster expireAt(string $key, int $timestamp, string|null $mode = null)
 * @method bool|Redis failover(array<array-key, mixed>|null $to = null, bool $abort = false, int $timeout = 0)
 * @method false|int|Redis|RedisCluster expiretime(string $key)
 * @method false|int|Redis|RedisCluster pexpiretime(string $key)
 * @method mixed fcall(string $fn, array<int, string> $keys = [], array<int, mixed> $args = [])
 * @method mixed fcall_ro(string $fn, array<int, string> $keys = [], array<int, mixed> $args = [])
 * @method bool|Redis|RedisCluster flushAll(bool|null $sync = null)
 * @method array<array-key, mixed>|bool|Redis|string function(string $operation, mixed ...$args)
 * @method false|int|Redis|RedisCluster geoadd(string $key, float $lng, float $lat, string $member, mixed ...$other_triples_and_options)
 * @method false|float|Redis|RedisCluster geodist(string $key, string $src, string $dst, string|null $unit = null)
 * @method array<int, mixed>|false|Redis|RedisCluster geohash(string $key, string $member, string ...$other_members)
 * @method array<int, mixed>|false|Redis|RedisCluster geopos(string $key, string $member, string ...$other_members)
 * @method mixed georadius(string $key, float $lng, float $lat, float $radius, string $unit, array<array-key, mixed> $options = [])
 * @method mixed georadius_ro(string $key, float $lng, float $lat, float $radius, string $unit, array<array-key, mixed> $options = [])
 * @method mixed georadiusbymember(string $key, string $member, float $radius, string $unit, array<array-key, mixed> $options = [])
 * @method mixed georadiusbymember_ro(string $key, string $member, float $radius, string $unit, array<array-key, mixed> $options = [])
 * @method array<array-key, mixed>|false|Redis|RedisCluster geosearch(string $key, array<int, float|int>|string $position, array<int, float|int>|int|float $shape, string $unit, array<array-key, mixed> $options = [])
 * @method array<int, mixed>|false|int|Redis|RedisCluster geosearchstore(string $dst, string $src, array<int, float|int>|string $position, array<int, float|int>|int|float $shape, string $unit, array<array-key, mixed> $options = [])
 * @method mixed getAuth()
 * @method false|int|Redis|RedisCluster getBit(string $key, int $idx)
 * @method bool|Redis|RedisCluster|string getEx(string $key, array<array-key, mixed> $options = [])
 * @method int getDBNum()
 * @method bool|Redis|RedisCluster|string getDel(string $key)
 * @method string getHost()
 * @method null|string getLastError()
 * @method int getMode()
 * @method mixed getOption(int $option)
 * @method null|string getPersistentID()
 * @method int getPort()
 * @method false|Redis|RedisCluster|string getRange(string $key, int $start, int $end)
 * @method array<int, mixed>|false|int|Redis|RedisCluster|string lcs(string $key1, string $key2, array<array-key, mixed>|null $options = null)
 * @method float getReadTimeout()
 * @method false|Redis|RedisCluster|string getset(string $key, mixed $value)
 * @method false|float getTimeout()
 * @method array<int, int> getTransferredBytes()
 * @method void clearTransferredBytes()
 * @method array<array-key, mixed>|false|Redis|RedisCluster getWithMeta(string $key)
 * @method array<int, int>|false|Redis|RedisCluster hexpire(string $key, int $ttl, array<int, int|string> $fields, string|null $mode = null)
 * @method array<int, int>|false|Redis|RedisCluster hpexpire(string $key, int $ttl, array<int, int|string> $fields, string|null $mode = null)
 * @method array<int, int>|false|Redis|RedisCluster hexpireat(string $key, int $time, array<int, int|string> $fields, string|null $mode = null)
 * @method array<int, int>|false|Redis|RedisCluster hpexpireat(string $key, int $mstime, array<int, int|string> $fields, string|null $mode = null)
 * @method array<int, int>|false|Redis|RedisCluster httl(string $key, array<int, int|string> $fields)
 * @method array<int, int>|false|Redis|RedisCluster hpttl(string $key, array<int, int|string> $fields)
 * @method array<int, int>|false|Redis|RedisCluster hexpiretime(string $key, array<int, int|string> $fields)
 * @method array<int, int>|false|Redis|RedisCluster hpexpiretime(string $key, array<int, int|string> $fields)
 * @method array<int, int>|false|Redis|RedisCluster hpersist(string $key, array<int, int|string> $fields)
 * @method bool|Redis|RedisCluster hExists(string $key, string $field)
 * @method array<array-key, mixed>|false|Redis|RedisCluster hGetAll(string $key)
 * @method mixed hGetWithMeta(string $key, string $member)
 * @method array<array-key, mixed>|false|Redis|RedisCluster hgetdel(string $key, array<int, int|string> $fields)
 * @method array<array-key, mixed>|false|Redis|RedisCluster hgetex(string $key, array<int, int|string> $fields, string|array<array-key, mixed>|null $expiry = null)
 * @method false|int|Redis|RedisCluster hIncrBy(string $key, string $field, int $value)
 * @method false|float|Redis|RedisCluster hIncrByFloat(string $key, string $field, float $value)
 * @method array<array-key, mixed>|false|Redis|RedisCluster|string hRandField(string $key, array<array-key, mixed> $options = [])
 * @method false|int|Redis|RedisCluster hsetex(string $key, array<array-key, mixed> $fields, array<array-key, mixed>|null $expiry = null)
 * @method false|int|Redis|RedisCluster hStrLen(string $key, string $field)
 * @method array<int, mixed>|false|Redis|RedisCluster hVals(string $key)
 * @method false|int|Redis|RedisCluster incr(string $key, int $by = 1)
 * @method false|int|Redis|RedisCluster incrBy(string $key, int $value)
 * @method false|float|Redis|RedisCluster incrByFloat(string $key, float $value)
 * @method array<string, mixed>|false|Redis|RedisCluster info(string ...$sections)
 * @method bool isConnected()
 * @method array<int, string>|false|Redis|RedisCluster keys(string $pattern)
 * @method false|int|Redis|RedisCluster lInsert(string $key, string $pos, mixed $pivot, mixed $value)
 * @method false|Redis|RedisCluster|string lMove(string $src, string $dst, string $wherefrom, string $whereto)
 * @method false|Redis|RedisCluster|string blmove(string $src, string $dst, string $wherefrom, string $whereto, float $timeout)
 * @method ($count is positive-int ? null|false|list<mixed>|Redis|RedisCluster : mixed) lPop(string $key, int $count = 0)
 * @method null|array<int, int>|bool|int|Redis|RedisCluster lPos(string $key, mixed $value, array<string, mixed> $options = [])
 * @method false|int|Redis|RedisCluster lPush(string $key, mixed ...$elements)
 * @method false|int|Redis|RedisCluster rPush(string $key, mixed ...$elements)
 * @method false|int|Redis|RedisCluster lPushx(string $key, mixed $value)
 * @method false|int|Redis|RedisCluster rPushx(string $key, mixed $value)
 * @method bool|Redis|RedisCluster lSet(string $key, int $index, mixed $value)
 * @method false|int|Redis|RedisCluster lastSave()
 * @method mixed lindex(string $key, int $index)
 * @method array<int, mixed>|false|Redis|RedisCluster lrange(string $key, int $start, int $end)
 * @method bool|Redis|RedisCluster ltrim(string $key, int $start, int $end)
 * @method bool|Redis migrate(string $host, int $port, array<int, string>|string $key, int $dstdb, int $timeout, bool $copy = false, bool $replace = false, mixed $credentials = null)
 * @method bool|Redis move(string $key, int $index)
 * @method bool|Redis|RedisCluster mset(array<array-key, mixed> $key_values)
 * @method false|int|Redis|RedisCluster msetex(array<array-key, mixed> $key_values, int|float|array<array-key, mixed>|null $expiry = null)
 * @method bool|Redis|RedisCluster msetnx(array<array-key, mixed> $key_values)
 * @method bool|Redis|RedisCluster multi(int $value = 1)
 * @method false|int|Redis|RedisCluster|string object(string $subcommand, string $key)
 * @method bool pconnect(string $host, int $port = 6379, float $timeout = 0, string|null $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, array<string, mixed>|null $context = null)
 * @method bool|Redis|RedisCluster persist(string $key)
 * @method bool|Redis|RedisCluster pexpire(string $key, int $timeout, string|null $mode = null)
 * @method bool|Redis|RedisCluster pexpireAt(string $key, int $timestamp, string|null $mode = null)
 * @method int|Redis|RedisCluster pfadd(string $key, array<int, mixed> $elements)
 * @method false|int|Redis|RedisCluster pfcount(array<int, string>|string $key_or_keys)
 * @method bool|Redis|RedisCluster pfmerge(string $dst, array<int, string> $srckeys)
 * @method bool|Redis|RedisCluster|string ping(string|null $message = null)
 * @method bool|Redis|RedisCluster psetex(string $key, int $expire, mixed $value)
 * @method false|int|Redis|RedisCluster pttl(string $key)
 * @method false|int|Redis|RedisCluster publish(string $channel, string $message)
 * @method mixed pubsub(string $command, mixed $arg = null)
 * @method array<array-key, mixed>|bool|Redis punsubscribe(array<int, string> $patterns)
 * @method ($count is positive-int ? null|false|list<mixed>|Redis|RedisCluster : mixed) rPop(string $key, int $count = 0)
 * @method false|Redis|RedisCluster|string randomKey()
 * @method mixed rawcommand(string $command, mixed ...$args)
 * @method bool|Redis|RedisCluster rename(string $old_name, string $new_name)
 * @method bool|Redis|RedisCluster renameNx(string $key_src, string $key_dst)
 * @method bool|Redis|RedisCluster restore(string $key, int $ttl, string $value, array<array-key, mixed>|null $options = null)
 * @method mixed role()
 * @method false|Redis|RedisCluster|string rpoplpush(string $srckey, string $dstkey)
 * @method false|int|Redis|RedisCluster sAdd(string $key, mixed $value, mixed ...$other_values)
 * @method false|int|Redis|RedisCluster sAddArray(string $key, array<int, mixed> $values)
 * @method array<int, mixed>|false|Redis|RedisCluster sDiff(string $key, string ...$other_keys)
 * @method false|int|Redis|RedisCluster sDiffStore(string $dst, string $key, string ...$other_keys)
 * @method array<int, mixed>|false|Redis|RedisCluster sInter(array<int, string>|string $key, string ...$other_keys)
 * @method false|int|Redis|RedisCluster sintercard(array<int, string> $keys, int $limit = -1)
 * @method false|int|Redis|RedisCluster sInterStore(array<int, string>|string $key, string ...$other_keys)
 * @method array<int, int>|false|Redis|RedisCluster sMisMember(string $key, string $member, string ...$other_members)
 * @method bool|Redis|RedisCluster sMove(string $src, string $dst, mixed $value)
 * @method mixed sRandMember(string $key, int $count = 0)
 * @method array<int, mixed>|false|Redis|RedisCluster sUnion(string $key, string ...$other_keys)
 * @method false|int|Redis|RedisCluster sUnionStore(string $dst, string $key, string ...$other_keys)
 * @method bool|Redis|RedisCluster save()
 * @method false|int|Redis|RedisCluster scard(string $key)
 * @method mixed script(string $command, mixed ...$args)
 * @method bool|Redis select(int $db)
 * @method false|string serverName()
 * @method false|string serverVersion()
 * @method false|int|Redis|RedisCluster setBit(string $key, int $idx, bool $value)
 * @method false|int|Redis|RedisCluster setRange(string $key, int $index, string $value)
 * @method bool setOption(int $option, mixed $value)
 * @method bool|Redis|RedisCluster setex(string $key, int $expire, mixed $value)
 * @method bool|Redis|RedisCluster sismember(string $key, mixed $value)
 * @method bool|Redis replicaof(string|null $host = null, int $port = 6379)
 * @method false|int|Redis|RedisCluster touch(array<int, string>|string $key_or_array, string ...$more_keys)
 * @method mixed slowlog(string $operation, int $length = 0)
 * @method mixed sort(string $key, array<array-key, mixed> $options = [])
 * @method mixed sort_ro(string $key, array<array-key, mixed> $options = [])
 * @method false|int|Redis|RedisCluster strlen(string $key)
 * @method array<array-key, mixed>|bool|Redis sunsubscribe(array<int, string> $channels)
 * @method bool|Redis swapdb(int $src, int $dst)
 * @method array<int, string>|Redis|RedisCluster time()
 * @method false|int|Redis|RedisCluster ttl(string $key)
 * @method false|int|Redis|RedisCluster type(string $key)
 * @method false|int|Redis|RedisCluster unlink(array<int, string>|string $key, string ...$other_keys)
 * @method array<array-key, mixed>|bool|Redis unsubscribe(array<int, string> $channels)
 * @method null|bool|Redis unwatch()
 * @method false|int|Redis|RedisCluster vadd(string $key, array<int, float|int> $values, mixed $element, array<array-key, mixed>|null $options = null)
 * @method false|int|Redis|RedisCluster vcard(string $key)
 * @method false|int|Redis|RedisCluster vdim(string $key)
 * @method array<int, mixed>|false|Redis|RedisCluster vemb(string $key, mixed $member, bool $raw = false)
 * @method array<array-key, mixed>|false|Redis|RedisCluster|string vgetattr(string $key, mixed $member, bool $decode = true)
 * @method array<string, mixed>|false|Redis|RedisCluster vinfo(string $key)
 * @method bool|Redis|RedisCluster vismember(string $key, mixed $member)
 * @method array<array-key, mixed>|false|Redis|RedisCluster vlinks(string $key, mixed $member, bool $withscores = false)
 * @method array<int, mixed>|false|Redis|RedisCluster|string vrandmember(string $key, int $count = 0)
 * @method array<int, mixed>|false|Redis|RedisCluster vrange(string $key, string $min, string $max, int $count = -1)
 * @method false|int|Redis|RedisCluster vrem(string $key, mixed $member)
 * @method false|int|Redis|RedisCluster vsetattr(string $key, mixed $member, array<array-key, mixed>|string $attributes)
 * @method array<array-key, mixed>|false|Redis|RedisCluster vsim(string $key, mixed $member, array<array-key, mixed>|null $options = null)
 * @method bool|Redis|RedisCluster watch(array<int, string>|string $key, string ...$other_keys)
 * @method false|int|Redis|RedisCluster wait(int $numreplicas, int $timeout)
 * @method false|int|Redis|RedisCluster xack(string $key, string $group, array<int, string> $ids)
 * @method false|Redis|RedisCluster|string xadd(string $key, int|string $id, array<array-key, mixed> $values, int $maxlen = 0, bool $approx = false, bool $nomkstream = false)
 * @method array<int, mixed>|bool|Redis|RedisCluster xautoclaim(string $key, string $group, string $consumer, int $min_idle, int|string $start, int $count = -1, bool $justid = false)
 * @method array<array-key, mixed>|bool|Redis|RedisCluster xclaim(string $key, string $group, string $consumer, int $min_idle, array<int, string> $ids, array<array-key, mixed> $options)
 * @method false|int|Redis|RedisCluster xdel(string $key, array<int, string> $ids)
 * @method array<int, int>|false|Redis|RedisCluster xdelex(string $key, array<int, string> $ids, string|null $mode = null)
 * @method mixed xgroup(string $operation, string|null $key = null, string|null $group = null, int|string|null $id_or_consumer = null, bool $mkstream = false, int $entries_read = -2)
 * @method mixed xinfo(string $operation, string|null $arg1 = null, string|null $arg2 = null, int $count = -1)
 * @method false|int|Redis|RedisCluster xlen(string $key)
 * @method array<int, mixed>|false|Redis|RedisCluster xpending(string $key, string $group, int|string|null $start = null, int|string|null $end = null, int $count = -1, string|null $consumer = null)
 * @method array<string, mixed>|bool|Redis|RedisCluster xrange(string $key, int|string $start, int|string $end, int $count = -1)
 * @method array<array-key, mixed>|bool|Redis|RedisCluster xread(array<array-key, int|string> $streams, int $count = -1, int $block = -1)
 * @method array<array-key, mixed>|bool|Redis|RedisCluster xreadgroup(string $group, string $consumer, array<array-key, int|string> $streams, int $count = 1, int $block = 1)
 * @method array<string, mixed>|bool|Redis|RedisCluster xrevrange(string $key, int|string $end, int|string $start, int $count = -1)
 * @method false|int|Redis|RedisCluster xtrim(string $key, int|string $threshold, bool $approx = false, bool $minid = false, int $limit = -1)
 * @method false|float|Redis|RedisCluster zIncrBy(string $key, float $value, mixed $member)
 * @method false|int|Redis|RedisCluster zLexCount(string $key, string $min, string $max)
 * @method array<int, false|float>|false|Redis|RedisCluster zMscore(string $key, mixed $member, mixed ...$other_members)
 * @method array<array-key, float>|false|Redis|RedisCluster zPopMax(string $key, int|null $count = null)
 * @method array<array-key, float>|false|Redis|RedisCluster zPopMin(string $key, int|null $count = null)
 * @method ($options is null|false ? list<mixed> : array<array-key, mixed>)|false|Redis|RedisCluster zRange(string $key, string|int $start, string|int $end, array<array-key, mixed>|bool|null $options = null)
 * @method array<int, mixed>|false|Redis|RedisCluster zRangeByLex(string $key, string $min, string $max, int $offset = -1, int $count = -1)
 * @method false|int|Redis|RedisCluster zrangestore(string $dstkey, string $srckey, string $start, string $end, array<array-key, mixed>|bool|null $options = null)
 * @method array<array-key, mixed>|Redis|RedisCluster|string zRandMember(string $key, array<array-key, mixed> $options = [])
 * @method false|int|Redis|RedisCluster zRank(string $key, mixed $member)
 * @method false|int|Redis|RedisCluster zRemRangeByLex(string $key, string $min, string $max)
 * @method false|int|Redis|RedisCluster zRemRangeByRank(string $key, int $start, int $end)
 * @method false|int|Redis|RedisCluster zRemRangeByScore(string $key, float|int|string $start, float|int|string $end)
 * @method ($scores is null|false ? list<mixed> : array<array-key, mixed>)|false|Redis|RedisCluster zRevRange(string $key, int $start, int $end, mixed $scores = null)
 * @method array<int, mixed>|false|Redis|RedisCluster zRevRangeByLex(string $key, string $max, string $min, int $offset = -1, int $count = -1)
 * @method false|int|Redis|RedisCluster zRevRank(string $key, mixed $member)
 * @method false|float|Redis|RedisCluster zScore(string $key, mixed $member)
 * @method array<array-key, mixed>|false|Redis|RedisCluster zdiff(array<int, string> $keys, array<array-key, mixed> $options = [])
 * @method false|int|Redis|RedisCluster zdiffstore(string $dst, array<int, string> $keys)
 * @method array<array-key, mixed>|false|Redis|RedisCluster zinter(array<int, string> $keys, array<int, float|int>|null $weights = null, array<array-key, mixed> $options = [])
 * @method false|int|Redis|RedisCluster zintercard(array<int, string> $keys, int $limit = -1)
 * @method array<array-key, mixed>|false|Redis|RedisCluster zunion(array<int, string> $keys, array<int, float|int>|null $weights = null, array<array-key, mixed> $options = [])
 */
abstract class RedisConnection extends BaseConnection implements NonCopyableContext
{
    use Macroable {
        __call as macroCall;
    }

    /**
     * Top-level connection config keys that should be applied through setOption.
     */
    private const array CONNECTION_LEVEL_PHPREDIS_OPTIONS = [
        'read_timeout',
        'max_retries',
        'backoff_algorithm',
        'backoff_base',
        'backoff_cap',
        'tcp_keepalive',
    ];

    private const int MAX_SCRIPT_DIGESTS = 256;

    private const int MAX_CACHED_SCRIPT_BYTES = 16_384;

    /**
     * The connected client, unset while the connection is closed.
     *
     * Final because closing unsets it, which PHP forbids for a hooked property.
     */
    final protected Redis|RedisCluster $connection;

    /**
     * Digests for commonly reused scripts, bounded because callers can generate Lua at runtime.
     *
     * @var array<string, string>
     */
    private static array $scriptDigests = [];

    protected float $createdAt = 0.0;

    protected ?float $lifetimeExpiresAt = null;

    protected bool $availableForReuse = false;

    protected ?Dispatcher $eventDispatcher = null;

    /**
     * @var array<string, mixed>
     */
    protected array $config;

    /**
     * Current redis database.
     */
    protected ?int $database = null;

    /**
     * Determine if the native connection is watching keys.
     */
    protected bool $watching = false;

    /**
     * Determine if the connection calls should be transformed to Laravel style.
     */
    protected bool $shouldTransform = false;

    /**
     * Create a new Redis connection instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(Container $container, ConnectionPool $pool, #[SensitiveParameter] array $config)
    {
        parent::__construct($container, $pool);
        $this->config = $config;
    }

    /**
     * Pass other method calls down to the underlying client.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $command = false;

        try {
            if (static::hasMacro($name)) {
                return $this->macroCall($name, $arguments);
            }

            $name = strtolower($name);
            $command = true;
            $finishingTransaction = $this->watching && $name === 'exec' && $this->connection->getMode() === Redis::MULTI;
            swoole_clear_error();
            $result = $this->executeCommand($name, $arguments);

            // A refused command may already have been transformed to null (GET) or zero (SETNX).
            if ($result === false || ($this->shouldTransform && ($result === null || $result === 0))) {
                PhpRedisClient::throwIfClientLimitReached($this->connection, $this->connection->getLastError());
            }
        } catch (CanceledException $exception) {
            $this->markInvalid();

            throw $exception;
        } catch (RedisException|RedisClusterException|ErrorException $exception) {
            // Classify before invalidation reads the client's state; a macro's failure keeps its own meaning.
            $cancellation = $command
                ? RedisCancellation::cancellationFrom($exception, "Executing Redis command [{$name}] was canceled.")
                : null;

            // REMOVED: Laravel's command retry loop can replay writes Redis already committed.
            if ($cancellation !== null || $this->shouldInvalidateAfter($exception)) {
                $this->markInvalid();
            }

            throw $cancellation ?? $exception;
        }

        if ($name === 'watch' && $result !== false) {
            $this->watching = true;
        } elseif (
            $finishingTransaction
            || ($name === 'unwatch' && $result === true)
        ) {
            $this->watching = false;
        }

        if ($name === 'select' && $result === true) {
            $this->database = (int) ($arguments[0] ?? $arguments['db']);
        }

        return $result;
    }

    /**
     * Execute a Redis command, applying transforms when enabled.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function executeCommand(string $name, array $arguments): mixed
    {
        // REMOVED: RESET destroys authentication and database state owned by the pool.
        if ($name === 'reset') {
            throw new BadMethodCallException(
                'Cannot call reset() on a pooled Redis connection because it clears '
                . 'the authentication and selected database owned by the pool. '
                . 'For facade-managed connections, use Redis::discard(), Redis::unwatch(), '
                . 'or Redis::exec(). On a held connection, call discardTransaction(), '
                . 'unwatch(), or exec() on that same connection.'
            );
        }

        if (in_array($name, ['subscribe', 'psubscribe', 'ssubscribe'], true)) {
            return $this->callSubscribe($name, $arguments);
        }

        if (! $this->shouldTransform) {
            return $this->connection->{$name}(...$arguments);
        }

        // In MULTI/PIPELINE mode, only reshape arguments for phpredis —
        // skip return-value normalization to preserve queueing semantics.
        if ($this->isQueueingMode()) {
            $prepareMethod = 'prepare' . ucfirst($name);

            if (method_exists($this, $prepareMethod)) {
                [$method, $args] = $this->{$prepareMethod}(...$arguments);
                return $this->connection->{$method}(...$args);
            }

            return $this->connection->{$name}(...$arguments);
        }

        $callMethod = 'call' . ucfirst($name);

        if (method_exists($this, $callMethod)) {
            return $this->{$callMethod}(...$arguments);
        }

        return $this->connection->{$name}(...$arguments);
    }

    /**
     * Get the active connection.
     */
    public function getActiveConnection(): static
    {
        if ($this->check()) {
            $this->availableForReuse = false;

            return $this;
        }

        if (! $this->reconnect()) {
            throw new ConnectionException('Connection reconnect failed.');
        }

        return $this;
    }

    /**
     * Check if the connection is still valid.
     */
    public function check(): bool
    {
        if ($this->invalid) {
            return false;
        }

        if (! isset($this->connection)) {
            return false;
        }

        $now = hrtime(true) / 1e9;

        if ($this->availableForReuse) {
            // Mirrors Database\Pool\PooledConnection recycling logic. Keep in sync.
            if ($this->isLifetimeExpired($now)) {
                return false;
            }

            $maxIdleTime = $this->pool->getOptions()->maxIdleTime;

            if ($maxIdleTime !== null && $now > $maxIdleTime + max($this->lastReleaseTime, $this->lastUseTime)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Mark the connection invalid unless the supplied failure left it synchronized.
     *
     * @internal
     */
    public function invalidate(RedisException|RedisClusterException|ErrorException|null $failure = null): void
    {
        if ($failure === null || ! isset($this->connection) || $this->shouldInvalidateAfter($failure)) {
            $this->markInvalid();
        }
    }

    /**
     * Get the connection name.
     */
    public function getName(): string
    {
        return $this->pool->getName();
    }

    /**
     * Get the event dispatcher instance.
     */
    public function getEventDispatcher(): ?Dispatcher
    {
        return $this->eventDispatcher;
    }

    // REMOVED: setEventDispatcher()/unsetEventDispatcher(); pooled connections resolve
    // the application's dispatcher from their events configuration on creation and reconnect.

    /**
     * Reconnect to Redis.
     */
    abstract public function reconnect(): bool;

    /**
     * Mark the underlying Redis client as freshly connected.
     */
    protected function markReconnected(): void
    {
        $now = hrtime(true) / 1e9;
        $this->lastUseTime = $now;
        $this->createdAt = $now;
        $this->lifetimeExpiresAt = $this->pool->getOptions()->jitteredLifetimeDeadline($now);
        $this->availableForReuse = false;
        $this->watching = false;
        $this->markValid();
    }

    /**
     * Set configured options on a Redis or RedisCluster client.
     */
    protected function setOptions(Redis|RedisCluster $redis): void
    {
        $options = $this->configuredPhpRedisOptions();
        $compressionConfigured = false;

        foreach ($options as $name => $value) {
            if (is_string($name)) {
                $name = strtolower($name);

                if ($name === 'pack_ignore_numbers'
                    && ! defined(Redis::class . '::OPT_PACK_IGNORE_NUMBERS')) {
                    throw new InvalidRedisOptionException(
                        'The redis option `pack_ignore_numbers` requires PhpRedis 6.2 or later.'
                    );
                }

                if ($name === 'backoff_algorithm') {
                    $value = $this->parseBackoffAlgorithm($value);
                }

                $name = $this->phpRedisOption($name);
            }

            // PhpRedis does not apply TCP keepalive to Cluster node connections, so only a
            // disabled value is accepted, and it is never passed to the native client.
            if ($name === Redis::OPT_TCP_KEEPALIVE && $redis instanceof RedisCluster) {
                if (empty($value)) {
                    continue;
                }

                throw new InvalidRedisOptionException(
                    'The redis option `tcp_keepalive` is not supported for Redis Cluster connections.'
                );
            }

            $redis->setOption($name, $value);
            if ($name === Redis::OPT_COMPRESSION) {
                $compressionConfigured = true;
            }
        }

        // @TODO Remove when the minimum PhpRedis version reaches 6.4.0. Before
        // 6.4.0RC1, compressed JSON could be returned undecoded.
        // https://github.com/phpredis/phpredis/commit/cf95cd0a79be69943292d34e7ec1d700cd06761d
        // @phpstan-ignore argument.type (a native client requires the extension)
        if ($compressionConfigured && version_compare(phpversion('redis'), '6.4.0RC1', '<')
            && $redis->getOption(Redis::OPT_SERIALIZER) === Redis::SERIALIZER_JSON
            && $redis->getOption(Redis::OPT_COMPRESSION) !== Redis::COMPRESSION_NONE) {
            throw new InvalidRedisOptionException(
                'PhpRedis may return compressed JSON without decoding it. Disable compression, use another serializer or upgrade to PhpRedis 6.4.'
            );
        }
    }

    /**
     * Get the phpredis options configured on the connection.
     *
     * @return array<int|string, mixed>
     */
    protected function configuredPhpRedisOptions(): array
    {
        $connectionOptions = [];

        foreach (self::CONNECTION_LEVEL_PHPREDIS_OPTIONS as $key) {
            $value = $this->config[$key];

            if (($key === 'read_timeout' || $key === 'tcp_keepalive') && empty($value)) {
                continue;
            }

            $connectionOptions[$key] = $value;
        }

        return array_replace($connectionOptions, $this->config['options']);
    }

    /**
     * Resolve a phpredis option name to its native option constant.
     */
    protected function phpRedisOption(string $name): int
    {
        return match ($name) {
            'serializer' => Redis::OPT_SERIALIZER,
            'prefix' => Redis::OPT_PREFIX,
            'read_timeout' => Redis::OPT_READ_TIMEOUT,
            'scan' => Redis::OPT_SCAN,
            'failover' => RedisCluster::OPT_SLAVE_FAILOVER,
            'tcp_keepalive' => Redis::OPT_TCP_KEEPALIVE,
            'compression' => Redis::OPT_COMPRESSION,
            'reply_literal' => Redis::OPT_REPLY_LITERAL,
            'compression_level' => Redis::OPT_COMPRESSION_LEVEL,
            'pack_ignore_numbers' => Redis::OPT_PACK_IGNORE_NUMBERS,
            'max_retries' => Redis::OPT_MAX_RETRIES,
            'backoff_algorithm' => Redis::OPT_BACKOFF_ALGORITHM,
            'backoff_base' => Redis::OPT_BACKOFF_BASE,
            'backoff_cap' => Redis::OPT_BACKOFF_CAP,
            default => throw new InvalidRedisOptionException(sprintf('The redis option key `%s` is invalid.', $name)),
        };
    }

    /**
     * Parse a friendly phpredis backoff algorithm name.
     *
     * @throws InvalidRedisOptionException
     */
    protected function parseBackoffAlgorithm(mixed $algorithm): int
    {
        if (is_int($algorithm)) {
            return $algorithm;
        }

        return match ($algorithm) {
            'default' => Redis::BACKOFF_ALGORITHM_DEFAULT,
            'decorrelated_jitter' => Redis::BACKOFF_ALGORITHM_DECORRELATED_JITTER,
            'equal_jitter' => Redis::BACKOFF_ALGORITHM_EQUAL_JITTER,
            'exponential' => Redis::BACKOFF_ALGORITHM_EXPONENTIAL,
            'uniform' => Redis::BACKOFF_ALGORITHM_UNIFORM,
            'constant' => Redis::BACKOFF_ALGORITHM_CONSTANT,
            default => throw new InvalidRedisOptionException(
                sprintf('Algorithm [%s] is not a valid PhpRedis backoff algorithm.', (string) $algorithm)
            ),
        };
    }

    /**
     * Close the current connection.
     *
     * Calling the native phpredis close() releases the underlying socket
     * deterministically rather than relying on PHP refcount destruction -
     * connections trapped in pool/connection reference cycles would otherwise
     * keep their FDs open until the cycle collector runs.
     *
     * @throws CanceledException
     */
    public function close(): bool
    {
        try {
            if (isset($this->connection)) {
                $this->closeClient($this->connection);
            }
        } finally {
            unset($this->connection);
            $this->watching = false;
        }

        return true;
    }

    /**
     * Close the given native Redis client.
     *
     * @throws CanceledException
     */
    protected function closeClient(Redis|RedisCluster $client): void
    {
        try {
            swoole_clear_error();
            $client->close();
        } catch (Throwable $exception) {
            if ($cancellation = RedisCancellation::cancellationFrom(
                $exception,
                'Closing the Redis connection was canceled.',
            )) {
                throw $cancellation;
            }

            // Swallow errors from the underlying client (already-disconnected
            // socket, broken connection, RedisCluster variants without close, etc.).
            // PHP frees the client either way - we just want to release the socket.
        }
    }

    /**
     * Check the Redis client for heartbeat health.
     */
    public function heartbeatCheck(float $timeout): bool
    {
        if ($this->invalid || ! isset($this->connection)) {
            return false;
        }

        try {
            // The pool must not close the socket while canceled heartbeat cleanup is still running.
            $healthy = (new Waiter)->wait(
                fn (): bool => $this->pingForHeartbeat(),
                $timeout,
                waitForChildTermination: true,
            );
        } catch (CanceledException $exception) {
            throw $exception;
        } catch (Throwable) {
            return false;
        }

        if (! $healthy) {
            return false;
        }

        $this->lastUseTime = hrtime(true) / 1e9;

        return true;
    }

    /**
     * Release the connection back to pool.
     */
    public function release(): void
    {
        $this->shouldTransform = false;

        try {
            $queueing = $this->isQueueingMode();
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                $this->releaseAfterCancellation($exception);
            }

            $this->markInvalid();

            try {
                $this->log('Release connection failed, caused by ' . $exception, LogLevel::CRITICAL);
            } catch (Throwable $loggingException) {
                // Reporting must not prevent terminal ownership cleanup.
                if (Coroutine::causedByCancellation($loggingException)) {
                    $this->releaseAfterCancellation($loggingException);
                }
            }

            $failure = null;

            try {
                $this->dispatchReleasingEvent();
            } catch (Throwable $notificationException) {
                if (Coroutine::causedByCancellation($notificationException)) {
                    $this->releaseAfterCancellation($notificationException);
                }

                $failure = $notificationException;
            }

            // An observer can recover the connection, so invalidate it again to guarantee its replacement.
            $this->markInvalid();
            $this->resetReleaseState(true);
            $this->pool->release($this);

            if ($failure !== null) {
                throw $failure;
            }

            return;
        }

        if ($queueing || $this->watching) {
            // An invalidated operation is undergoing failure cleanup, not silently abandoning its state.
            if (! $this->invalid) {
                try {
                    $this->log(
                        $queueing
                            ? 'Discarding Redis connection left in MULTI or PIPELINE mode.'
                            : 'Discarding Redis connection left in WATCH state.',
                        LogLevel::CRITICAL
                    );
                } catch (Throwable $loggingException) {
                    // Native close must not start while cancellation is unwinding, and reporting
                    // must not prevent terminal ownership cleanup.
                    if (Coroutine::causedByCancellation($loggingException)) {
                        $this->releaseAfterCancellation($loggingException);
                    }
                }
            }

            $this->resetReleaseState(false);
            $this->discard();

            return;
        }

        $failure = null;
        $observed = false;

        // Observers run before the checks below, so whatever they leave behind is undone too.
        try {
            $observed = $this->dispatchReleasingEvent();
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                $this->releaseAfterCancellation($exception);
            }

            // Reporting an observer's failure failed too, which is thrown once the connection is returned.
            [$failure, $observed] = [$exception, true];
        }

        $cancellation = null;

        try {
            // @phpstan-ignore booleanOr.rightAlwaysFalse (an observer can watch keys through __call())
            if ($observed && ($this->isQueueingMode() || $this->watching)) {
                $this->markInvalid();
            } elseif (isset($this->connection) && $this->connection instanceof Redis) {
                if (! $this->connection->isConnected()) {
                    $this->markInvalid();
                } else {
                    // A native refusal can turn the next borrower's cache miss into an exception.
                    if (PhpRedisClient::isClientLimitError($this->connection->getLastError())) {
                        $this->connection->clearLastError();
                    }

                    $defaultDatabase = $this->config['database'];
                    if ($this->connection->getDBNum() !== $defaultDatabase && $this->select($defaultDatabase) !== true) {
                        throw new ConnectionException(
                            "Failed to select Redis database [{$defaultDatabase}] on connection [{$this->getName()}]."
                        );
                    }
                }
            }
        } catch (Throwable $exception) {
            // Only SELECT waits here, and command dispatch already classified its cancellation.
            if (Coroutine::causedByCancellation($exception)) {
                $cancellation = $exception;
                $this->markInvalid();
            } else {
                $this->markInvalid();

                // Release the known-bad socket instead of retaining it until cycle collection.
                try {
                    $this->close();
                } catch (CanceledException $closeCancellation) {
                    $cancellation = $closeCancellation;
                }

                if ($cancellation === null) {
                    try {
                        $this->log('Release connection failed, caused by ' . $exception, LogLevel::CRITICAL);
                    } catch (Throwable $loggingException) {
                        // Reporting must not prevent terminal ownership cleanup.
                        if (Coroutine::causedByCancellation($loggingException)) {
                            $cancellation = $loggingException;
                        }
                    }
                }
            }
        } finally {
            if ($cancellation !== null) {
                // This throws after releasing, so the normal release below cannot run twice.
                $this->releaseAfterCancellation($cancellation);
            }

            $this->resetReleaseState(true);
            $this->pool->release($this);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Reset state held only while a connection is borrowed.
     */
    private function resetReleaseState(bool $availableForReuse): void
    {
        $this->shouldTransform = false;
        $this->database = null;
        $this->watching = false;
        $this->availableForReuse = $availableForReuse;
    }

    /**
     * Return an invalid connection to its pool after cancellation.
     */
    private function releaseAfterCancellation(Throwable $cancellation): never
    {
        $this->markInvalid();
        $this->resetReleaseState(true);
        $this->lastReleaseTime = hrtime(true) / 1e9;

        try {
            $this->pool->release($this);
        } catch (CanceledException) {
            // The operation cancellation remains primary.
        } catch (Throwable $exception) {
            try {
                $this->log('Release connection failed, caused by ' . $exception, LogLevel::CRITICAL);
            } catch (Throwable) {
            }
        }

        throw $cancellation;
    }

    /**
     * Execute the native Redis DISCARD command.
     *
     * Use this method on a held connection because discard() removes the
     * connection from its pool.
     */
    public function discardTransaction(): bool|Redis
    {
        try {
            // Discarding a pipeline drops local commands, including a queued UNWATCH.
            $discardingTransaction = $this->watching && $this->connection->getMode() === Redis::MULTI;
            swoole_clear_error();
            $result = $this->connection->discard();
        } catch (RedisException|RedisClusterException $exception) {
            throw RedisCancellation::cancellationFrom($exception, 'Discarding the Redis transaction was canceled.') ?? $exception;
        }

        if ($result !== false && $discardingTransaction) {
            $this->watching = false;
        }

        return $result;
    }

    /**
     * Clear the tracked watch state after callback-form transaction completion.
     *
     * @internal
     */
    public function clearWatchState(): void
    {
        $this->watching = false;
    }

    /**
     * Determine if this connection has been idle long enough to be evicted.
     */
    public function isIdleExpired(?float $now = null): bool
    {
        if ($this->lastReleaseTime === 0.0) {
            return false;
        }

        // Heartbeat pings must not keep request-idle connections alive forever.
        $maxIdleTime = $this->pool->getOptions()->maxIdleTime;

        return $maxIdleTime !== null && ($now ?? hrtime(true) / 1e9) > $maxIdleTime + $this->lastReleaseTime;
    }

    /**
     * Get the connection generation creation time.
     */
    public function getCreatedAt(): float
    {
        return $this->createdAt;
    }

    /**
     * Determine if this connection generation has reached its maximum lifetime.
     */
    public function isLifetimeExpired(?float $now = null): bool
    {
        if ($this->lifetimeExpiresAt === null) {
            return false;
        }

        return ($now ?? hrtime(true) / 1e9) >= $this->lifetimeExpiresAt;
    }

    /**
     * Determine whether a failed command left the connection unsafe to reuse.
     */
    protected function shouldInvalidateAfter(RedisException|RedisClusterException|ErrorException $exception): bool
    {
        if ($exception instanceof ErrorException) {
            // Stream transport failures may surface as warnings before phpredis throws.
            $message = $exception->getMessage();

            return str_contains($message, ' bytes failed with errno=')
                || str_contains($message, 'SSL: ')
                || str_contains($message, 'SSL operation failed with code ');
        }

        if ($this->connection->getLastError() !== $exception->getMessage()) {
            return true;
        }

        $errorCode = explode(' ', $exception->getMessage(), 2)[0];

        // Managed primary endpoints can fail over without Sentinel; reopen to resolve the current primary.
        return in_array($errorCode, ['READONLY', 'MASTERDOWN'], true);
    }

    /**
     * Determine if the underlying Redis client is in pipeline/multi mode.
     *
     * Returns false by default. PhpRedisConnection overrides to check
     * the actual mode on the \Redis client.
     */
    protected function isQueueingMode(): bool
    {
        return false;
    }

    /**
     * Determine if the connection is to a Redis Cluster.
     */
    public function isCluster(): bool
    {
        return false;
    }

    /**
     * Determine if the given key contains a Redis Cluster hash tag.
     */
    public static function hasHashTag(string $key): bool
    {
        return ClusterHashTag::extract($key) !== '';
    }

    /**
     * Ping Redis for heartbeat health without shadowing the public Redis PING command.
     */
    protected function pingForHeartbeat(): bool
    {
        try {
            swoole_clear_error();

            if (! isset($this->connection)) {
                return false;
            }

            if ($this->connection instanceof Redis) {
                return $this->connection->ping() !== false;
            }

            $masters = $this->connection->_masters();

            if ($masters === []) {
                return false;
            }

            foreach ($masters as $master) {
                if ($this->connection->ping($master) === false) {
                    return false;
                }
            }

            return true;
        } catch (Throwable $exception) {
            if ($cancellation = RedisCancellation::cancellationFrom(
                $exception,
                'Pinging Redis for heartbeat health was canceled.',
            )) {
                throw $cancellation;
            }

            return false;
        }
    }

    /**
     * Log a redis connection message.
     */
    protected function log(string $message, string $level = LogLevel::WARNING): void
    {
        if ($this->container->has(StdoutLoggerInterface::class)) {
            $this->container->make(StdoutLoggerInterface::class)->log($level, $message);
        }
    }

    /**
     * Determine if the connection calls should be transformed to Laravel style.
     */
    public function shouldTransform(bool $shouldTransform = true): static
    {
        $this->shouldTransform = $shouldTransform;

        return $this;
    }

    /**
     * Get the current transformation state.
     */
    public function getShouldTransform(): bool
    {
        return $this->shouldTransform;
    }

    /**
     * Returns the value of the given key.
     */
    protected function callGet(string $key): mixed
    {
        $result = $this->connection->get($key);

        return $result !== false ? $result : null;
    }

    /**
     * Get the values of all the given keys.
     *
     * @param array<int, string> $keys
     * @return array<int, mixed>|false
     */
    protected function callMget(array $keys): array|false
    {
        if ($keys === []) {
            return [];
        }

        $values = $this->connection->mGet($keys);

        if ($values === false) {
            return false;
        }

        return array_map(
            static fn (mixed $value): mixed => $value !== false ? $value : null,
            // @phpstan-ignore argument.type (queued calls bypass result conversion)
            $values,
        );
    }

    /**
     * Prepare arguments for the set command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareSet(string $key, mixed $value, mixed $expireResolution = null, ?int $expireTTL = null, ?string $flag = null): array
    {
        return ['set', [$key, $value, is_string($expireResolution) ? [$flag, $expireResolution => $expireTTL] : $expireResolution]];
    }

    /**
     * Set the string value in the argument as the value of the key.
     */
    protected function callSet(string $key, mixed $value, mixed $expireResolution = null, ?int $expireTTL = null, ?string $flag = null): mixed
    {
        [$method, $args] = $this->prepareSet($key, $value, $expireResolution, $expireTTL, $flag);

        // SET with GET returns the previous decoded value; false may mean there was no previous value.
        return $this->connection->{$method}(...$args);
    }

    /**
     * Set the given key if it doesn't exist.
     */
    protected function callSetnx(string $key, mixed $value): int
    {
        // @phpstan-ignore cast.int (queued calls bypass result conversion)
        return (int) $this->connection->setNx($key, $value);
    }

    /**
     * Prepare arguments for the hmget command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareHmget(string $key, mixed $fields, mixed ...$otherFields): array
    {
        return ['hMGet', [$key, $otherFields === [] && is_array($fields) ? $fields : [$fields, ...$otherFields]]];
    }

    /**
     * Get the value of the given hash fields.
     *
     * @return false|list<mixed>
     */
    protected function callHmget(string $key, mixed $fields, mixed ...$otherFields): array|false
    {
        [$method, $args] = $this->prepareHmget($key, $fields, ...$otherFields);

        $values = $this->connection->{$method}(...$args);

        if ($values === false) {
            return false;
        }

        return array_values($values);
    }

    /**
     * Prepare arguments for the hmset command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareHmset(string $key, mixed $fieldValues, mixed ...$otherValues): array
    {
        if ($otherValues !== []) {
            $input = new Collection([$fieldValues, ...$otherValues]);
            $fieldValues = $input->nth(2)->combine($input->nth(2, 1))->toArray();
        }

        return ['hMSet', [$key, $fieldValues]];
    }

    /**
     * Set the given hash fields to their respective values.
     */
    protected function callHmset(string $key, mixed $fieldValues, mixed ...$otherValues): bool
    {
        [$method, $args] = $this->prepareHmset($key, $fieldValues, ...$otherValues);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Bind the hash and field positionally for both native clients.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareHsetnx(string $hash, string $key, mixed $value): array
    {
        return ['hSetNx', [$hash, $key, $value]];
    }

    /**
     * Set the given hash field if it doesn't exist.
     */
    protected function callHsetnx(string $hash, string $key, mixed $value): int
    {
        // @phpstan-ignore cast.int (queued calls bypass result conversion)
        return (int) $this->connection->hSetNx($hash, $key, $value);
    }

    /**
     * Prepare arguments for the lrem command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareLrem(string $key, int $count, mixed $value): array
    {
        return ['lRem', [$key, $value, $count]];
    }

    /**
     * Removes the first count occurrences of the value element from the list.
     */
    protected function callLrem(string $key, int $count, mixed $value): false|int
    {
        [$method, $args] = $this->prepareLrem($key, $count, $value);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Removes and returns the first element of the list stored at key.
     *
     * @return null|array<int, mixed>
     */
    protected function callBlpop(mixed ...$arguments): ?array
    {
        $result = $this->connection->blPop(...$arguments);

        // @phpstan-ignore return.type (queued calls bypass result conversion)
        return empty($result) ? null : $result;
    }

    /**
     * Removes and returns the last element of the list stored at key.
     *
     * @return null|array<int, mixed>
     */
    protected function callBrpop(mixed ...$arguments): ?array
    {
        $result = $this->connection->brPop(...$arguments);

        // @phpstan-ignore return.type (queued calls bypass result conversion)
        return empty($result) ? null : $result;
    }

    /**
     * Removes and returns random elements from the set value at key.
     *
     * When called without count, returns a single element (string|false).
     * When called with count, returns an array of elements.
     */
    protected function callSpop(string $key, ?int $count = null): mixed
    {
        if ($count !== null) {
            return $this->connection->sPop($key, $count);
        }

        return $this->connection->sPop($key);
    }

    /**
     * Convert numeric arguments accepted as strings by phpredis.
     *
     * @param array<int|string, mixed> $arguments
     * @param array<int|string> $keys
     * @return array<int|string, mixed>
     */
    private function stringifyNumericArguments(array $arguments, array $keys): array
    {
        foreach ($keys as $key) {
            $value = $arguments[$key] ?? null;

            if (is_int($value) || is_float($value)) {
                $arguments[$key] = (string) $value;
            }
        }

        return $arguments;
    }

    /**
     * Prepare arguments for the xadd command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXadd(mixed ...$arguments): array
    {
        return ['xAdd', $this->stringifyNumericArguments($arguments, [1, 'id'])];
    }

    /**
     * Add an entry to a stream.
     */
    protected function callXadd(mixed ...$arguments): false|string
    {
        [$method, $arguments] = $this->prepareXadd(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xautoclaim command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXautoclaim(mixed ...$arguments): array
    {
        return ['xAutoClaim', $this->stringifyNumericArguments($arguments, [4, 'start'])];
    }

    /**
     * Claim pending stream entries that have been idle long enough.
     *
     * @return array<int, mixed>|bool
     */
    protected function callXautoclaim(mixed ...$arguments): array|bool
    {
        [$method, $arguments] = $this->prepareXautoclaim(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xgroup command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXgroup(mixed ...$arguments): array
    {
        return ['xGroup', $this->stringifyNumericArguments($arguments, [3, 'id_or_consumer'])];
    }

    /**
     * Manage stream consumer groups.
     */
    protected function callXgroup(mixed ...$arguments): mixed
    {
        [$method, $arguments] = $this->prepareXgroup(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xpending command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXpending(mixed ...$arguments): array
    {
        return ['xPending', $this->stringifyNumericArguments($arguments, [2, 3, 'start', 'end'])];
    }

    /**
     * Get pending entries in a stream consumer group.
     *
     * @return array<int, mixed>|false
     */
    protected function callXpending(mixed ...$arguments): array|false
    {
        [$method, $arguments] = $this->prepareXpending(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xrange command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXrange(mixed ...$arguments): array
    {
        return ['xRange', $this->stringifyNumericArguments($arguments, [1, 2, 'start', 'end'])];
    }

    /**
     * Get stream entries within the given ID range.
     *
     * @return array<string, mixed>|bool
     */
    protected function callXrange(mixed ...$arguments): array|bool
    {
        [$method, $arguments] = $this->prepareXrange(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xrevrange command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXrevrange(mixed ...$arguments): array
    {
        return ['xRevRange', $this->stringifyNumericArguments($arguments, [1, 2, 'start', 'end'])];
    }

    /**
     * Get stream entries within the given ID range in reverse order.
     *
     * @return array<string, mixed>|bool
     */
    protected function callXrevrange(mixed ...$arguments): array|bool
    {
        [$method, $arguments] = $this->prepareXrevrange(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the xtrim command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareXtrim(mixed ...$arguments): array
    {
        return ['xTrim', $this->stringifyNumericArguments($arguments, [1, 'threshold', 'maxlen'])];
    }

    /**
     * Trim a stream by its length or minimum ID.
     */
    protected function callXtrim(mixed ...$arguments): false|int
    {
        [$method, $arguments] = $this->prepareXtrim(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the zadd command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareZadd(string $key, mixed $score_or_options, mixed ...$more_scores_and_mems): array
    {
        $dictionary = [$score_or_options, ...$more_scores_and_mems];
        $options = [];

        // After the first score, even an option name is a member.
        foreach ($dictionary as $index => $value) {
            if (! in_array($value, ['nx', 'xx', 'ch', 'incr', 'gt', 'lt', 'NX', 'XX', 'CH', 'INCR', 'GT', 'LT'], true)) {
                break;
            }

            $options[] = $value;
            unset($dictionary[$index]);
        }

        if (is_array(end($dictionary))) {
            foreach (array_pop($dictionary) as $member => $score) {
                $dictionary[] = $score;
                $dictionary[] = $member;
            }
        }

        return ['zAdd', [$key, $options, ...array_values($dictionary)]];
    }

    /**
     * Add one or more members to a sorted set or update its score if it already exists.
     */
    protected function callZadd(string $key, mixed ...$dictionary): false|float|int
    {
        [$method, $args] = $this->prepareZadd($key, ...$dictionary);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Prepare arguments for the zcount command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareZcount(mixed ...$arguments): array
    {
        return ['zCount', $this->stringifyNumericArguments($arguments, [1, 2, 'start', 'end'])];
    }

    /**
     * Count sorted set members within the given score range.
     */
    protected function callZcount(mixed ...$arguments): false|int
    {
        [$method, $arguments] = $this->prepareZcount(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the zremrangebyscore command.
     *
     * @return array{string, array<int|string, mixed>}
     */
    protected function prepareZremrangebyscore(mixed ...$arguments): array
    {
        return ['zRemRangeByScore', $this->stringifyNumericArguments($arguments, [1, 2, 'start', 'end', 'min', 'max'])];
    }

    /**
     * Remove sorted set members within the given score range.
     */
    protected function callZremrangebyscore(mixed ...$arguments): false|int
    {
        [$method, $arguments] = $this->prepareZremrangebyscore(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Prepare arguments for the zrangebyscore command.
     *
     * @param array<array-key, mixed> $options
     * @return array{string, array<int, mixed>}
     */
    protected function prepareZrangebyscore(string $key, float|int|string $min, float|int|string $max, array $options = []): array
    {
        if (isset($options['limit']) && ! array_is_list($options['limit'])) {
            $options['limit'] = [
                $options['limit']['offset'],
                $options['limit']['count'],
            ];
        }

        return ['zRangeByScore', [$key, $min, $max, $options]];
    }

    /**
     * Return elements with score between $min and $max.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>|false
     */
    protected function callZrangebyscore(string $key, float|int|string $min, float|int|string $max, array $options = []): array|false
    {
        [$method, $args] = $this->prepareZrangebyscore($key, $min, $max, $options);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Prepare arguments for the zrevrangebyscore command.
     *
     * @param array<array-key, mixed> $options
     * @return array{string, array<int, mixed>}
     */
    protected function prepareZrevrangebyscore(string $key, float|int|string $max, float|int|string $min, array $options = []): array
    {
        if (isset($options['limit']) && ! array_is_list($options['limit'])) {
            $options['limit'] = [
                $options['limit']['offset'],
                $options['limit']['count'],
            ];
        }

        return ['zRevRangeByScore', [$key, $max, $min, $options]];
    }

    /**
     * Return elements with score between $max and $min in reverse order.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>|false
     */
    protected function callZrevrangebyscore(string $key, float|int|string $max, float|int|string $min, array $options = []): array|false
    {
        [$method, $args] = $this->prepareZrevrangebyscore($key, $max, $min, $options);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Prepare arguments for the zinterstore command.
     *
     * @param array<int, string> $keys
     * @param array<string, mixed> $options
     * @return array{string, array<int, mixed>}
     */
    protected function prepareZinterstore(string $output, array $keys, array $options = []): array
    {
        return ['zinterstore', [$output, $keys, $options['weights'] ?? null, $options['aggregate'] ?? 'sum']];
    }

    /**
     * Find the intersection between sets and store in a new set.
     *
     * @param array<int, string> $keys
     * @param array<string, mixed> $options
     */
    protected function callZinterstore(string $output, array $keys, array $options = []): false|int
    {
        [$method, $args] = $this->prepareZinterstore($output, $keys, $options);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Prepare arguments for the zunionstore command.
     *
     * @param array<int, string> $keys
     * @param array<string, mixed> $options
     * @return array{string, array<int, mixed>}
     */
    protected function prepareZunionstore(string $output, array $keys, array $options = []): array
    {
        return ['zunionstore', [$output, $keys, $options['weights'] ?? null, $options['aggregate'] ?? 'sum']];
    }

    /**
     * Find the union between sets and store in a new set.
     *
     * @param array<int, string> $keys
     * @param array<string, mixed> $options
     */
    protected function callZunionstore(string $output, array $keys, array $options = []): false|int
    {
        [$method, $args] = $this->prepareZunionstore($output, $keys, $options);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Get the Redis scan options.
     *
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function getScanOptions(array $arguments): array
    {
        return is_array($arguments[0] ?? null)
            ? $arguments[0]
            : [
                'match' => $arguments[0] ?? '*',
                'count' => $arguments[1] ?? 10,
            ];
    }

    /**
     * Scan all keys based on options.
     */
    public function scan(mixed &$cursor, mixed ...$arguments): mixed
    {
        return $this->runScan('scan', array_merge([&$cursor], $arguments));
    }

    /**
     * Execute the transformed SCAN command.
     */
    protected function callScan(mixed &$cursor, mixed ...$arguments): mixed
    {
        $options = $this->getScanOptions($arguments);

        $result = $this->connection->scan(
            $cursor,
            $options['match'] ?? '*',
            $options['count'] ?? 10
        );

        return $this->formatScanResult($cursor, $result);
    }

    /**
     * Scan the given set for all values based on options.
     *
     * @param string $key
     */
    public function zscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        return $this->runScan('zScan', array_merge([$key, &$cursor], $arguments));
    }

    /**
     * Execute the transformed ZSCAN command.
     */
    protected function callZscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        $options = $this->getScanOptions($arguments);

        $result = $this->connection->zscan(
            $key,
            $cursor,
            $options['match'] ?? '*',
            $options['count'] ?? 10
        );

        return $this->formatScanResult($cursor, $result);
    }

    /**
     * Scan the given hash for all values based on options.
     *
     * @param string $key
     */
    public function hscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        return $this->runScan('hScan', array_merge([$key, &$cursor], $arguments));
    }

    /**
     * Execute the transformed HSCAN command.
     */
    protected function callHscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        $options = $this->getScanOptions($arguments);

        $result = $this->connection->hscan(
            $key,
            $cursor,
            $options['match'] ?? '*',
            $options['count'] ?? 10
        );

        return $this->formatScanResult($cursor, $result);
    }

    /**
     * Scan the given set for all values based on options.
     *
     * @param string $key
     */
    public function sscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        return $this->runScan('sScan', array_merge([$key, &$cursor], $arguments));
    }

    /**
     * Execute the transformed SSCAN command.
     */
    protected function callSscan(mixed $key, mixed &$cursor, mixed ...$arguments): mixed
    {
        $options = $this->getScanOptions($arguments);

        $result = $this->connection->sscan(
            $key,
            $cursor,
            $options['match'] ?? '*',
            $options['count'] ?? 10
        );

        return $this->formatScanResult($cursor, $result);
    }

    /**
     * Format a scan page while preserving a refusal on a later page.
     *
     * @return array{mixed, mixed}|false
     */
    private function formatScanResult(mixed $cursor, mixed $result): array|false
    {
        if ($cursor === 0 && empty($result)) {
            return false;
        }

        if ($result === false) {
            // On error PhpRedis keeps the previous cursor, hiding the refusal from __call().
            PhpRedisClient::throwIfClientLimitReached($this->connection, $this->connection->getLastError());
            $result = [];
        }

        return [$cursor, $result];
    }

    /**
     * Detect interrupted reads even when a transformed scan returns an empty page.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function runScan(string $method, array $arguments): mixed
    {
        $result = $this->__call($method, $arguments);

        // @TODO Remove once the minimum PhpRedis closes on partial reply headers (#2941, #2961).
        // A timeout partway through the header can leave the rest of the reply on the socket.
        $emptyPage = $this->shouldTransform && is_array($result) && ($result[1] ?? null) === [];
        if (! $this->connection instanceof Redis || ($result !== false && ! $emptyPage)) {
            return $result;
        }

        $canceled = RedisCancellation::socketWasCanceled();
        if ((! $canceled && swoole_last_error() !== SOCKET_ETIMEDOUT) || static::hasMacro($method)) {
            return $result;
        }

        $connection = $this->connection;
        $this->markInvalid();
        if ($connection->isConnected()) {
            $connection->close();
        }

        throw $canceled
            ? new CanceledException('Scanning Redis was canceled.')
            : new RedisException('Redis scan timed out.');
    }

    /**
     * Prepare arguments for the eval command.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareEval(string $script, int $numberOfKeys, mixed ...$arguments): array
    {
        return ['eval', [$script, $arguments, $numberOfKeys]];
    }

    /**
     * Evaluate a script and return its result.
     */
    protected function callEval(string $script, int $numberOfKeys, mixed ...$arguments): mixed
    {
        [$method, $args] = $this->prepareEval($script, $numberOfKeys, ...$arguments);

        return $this->normalizeNullReplies($this->connection->{$method}(...$args));
    }

    /**
     * Prepare arguments for the evalsha command.
     *
     * Queue the script itself since a queued EVALSHA cannot fall back on a cache miss.
     *
     * @return array{string, array<int, mixed>}
     */
    protected function prepareEvalsha(string $script, int $numkeys, mixed ...$arguments): array
    {
        return $this->prepareEval($script, $numkeys, ...$arguments);
    }

    /**
     * Evaluate a Lua script using its cached digest when available.
     */
    protected function callEvalsha(string $script, int $numkeys, mixed ...$arguments): mixed
    {
        return $this->runCachedScript($script, $arguments, $numkeys);
    }

    /**
     * Prepare arguments for the executeRaw command.
     *
     * @param array<int, mixed> $parameters
     * @return array{string, array<int, mixed>}
     */
    protected function prepareExecuteRaw(array $parameters): array
    {
        return ['rawCommand', $parameters];
    }

    /**
     * Execute a raw command.
     *
     * @param array<int, mixed> $parameters
     */
    protected function callExecuteRaw(array $parameters): mixed
    {
        [$method, $args] = $this->prepareExecuteRaw($parameters);

        return $this->connection->{$method}(...$args);
    }

    /**
     * Reject subscriptions on raw pooled connections.
     *
     * Pub/sub requires a dedicated, long-lived connection that is incompatible
     * with connection pooling. Use the coroutine-native subscriber instead:
     *
     *     Redis::subscribe($channels, $callback);
     *     Redis::psubscribe($channels, $callback);
     *     $subscriber = Redis::subscriber();
     *
     * @param array<array-key, mixed> $arguments
     *
     * @throws BadMethodCallException
     */
    protected function callSubscribe(string $name, array $arguments): never
    {
        throw new BadMethodCallException(
            "Cannot call {$name}() on a pooled RedisConnection. "
            . 'Use Redis::subscribe(), Redis::psubscribe(), or Redis::subscriber() for ordinary Pub/Sub.'
        );
    }

    /**
     * Determine if a custom serializer is configured on the connection.
     */
    public function serialized(): bool
    {
        return $this->connection->getOption(Redis::OPT_SERIALIZER) !== Redis::SERIALIZER_NONE;
    }

    /**
     * Determine if compression is configured on the connection.
     */
    public function compressed(): bool
    {
        return $this->connection->getOption(Redis::OPT_COMPRESSION) !== Redis::COMPRESSION_NONE;
    }

    /**
     * Determine if LZF compression is enabled.
     */
    public function lzfCompressed(): bool
    {
        return defined('Redis::COMPRESSION_LZF')
            && $this->connection->getOption(Redis::OPT_COMPRESSION) === Redis::COMPRESSION_LZF;
    }

    /**
     * Determine if ZSTD compression is enabled.
     */
    public function zstdCompressed(): bool
    {
        return defined('Redis::COMPRESSION_ZSTD')
            && $this->connection->getOption(Redis::OPT_COMPRESSION) === Redis::COMPRESSION_ZSTD;
    }

    /**
     * Determine if LZ4 compression is enabled.
     */
    public function lz4Compressed(): bool
    {
        return defined('Redis::COMPRESSION_LZ4')
            && $this->connection->getOption(Redis::OPT_COMPRESSION) === Redis::COMPRESSION_LZ4;
    }

    /**
     * Execute the given callback without prefixing scan patterns.
     *
     * Key prefixing remains unchanged. Hold this connection until the callback
     * finishes so its scan options are restored before returning it to the pool.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public function withoutScanPrefix(callable $callback): mixed
    {
        if (($this->connection->getOption(Redis::OPT_SCAN) & Redis::SCAN_PREFIX) === 0) {
            return $callback();
        }

        $this->connection->setOption(Redis::OPT_SCAN, Redis::SCAN_NOPREFIX);

        try {
            return $callback();
        } finally {
            // OPT_SCAN setters toggle individual flags; passing the saved bitmask can disable prefixing.
            $this->connection->setOption(Redis::OPT_SCAN, Redis::SCAN_PREFIX);
        }
    }

    /**
     * Execute the given callback without serialization or compression.
     *
     * Temporarily disables phpredis serialization and compression on the raw
     * connection for operations that require raw integer values (e.g., rate
     * limiter counters), then restores the original settings.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public function withoutSerializationOrCompression(callable $callback): mixed
    {
        $oldSerializer = null;

        if ($this->serialized()) {
            $oldSerializer = $this->connection->getOption(Redis::OPT_SERIALIZER);
            $this->connection->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
        }

        $oldCompressor = null;

        if ($this->compressed()) {
            $oldCompressor = $this->connection->getOption(Redis::OPT_COMPRESSION);
            $this->connection->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_NONE);
        }

        // These options are nonthrowing, in-memory phpredis fields. An I/O-backed option would require failure-aware cleanup.
        try {
            return $callback();
        } finally {
            if ($oldSerializer !== null) {
                $this->connection->setOption(Redis::OPT_SERIALIZER, $oldSerializer);
            }

            if ($oldCompressor !== null) {
                $this->connection->setOption(Redis::OPT_COMPRESSION, $oldCompressor);
            }
        }
    }

    /**
     * Pack values for use in Lua script ARGV parameters.
     *
     * Unlike regular Redis commands where phpredis auto-serializes,
     * Lua ARGV parameters must be pre-serialized strings.
     *
     * Requires phpredis 6.0+ which provides the _pack() method.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $values
     * @return ($values is list<mixed> ? list<string> : array<TKey, string>)
     */
    public function pack(array $values): array
    {
        if (empty($values)) {
            return $values;
        }

        return array_map($this->connection->_pack(...), $values);
    }

    /**
     * Get the underlying Redis client instance.
     */
    public function client(): Redis|RedisCluster|null
    {
        return $this->connection ?? null;
    }

    /**
     * Execute a Lua script using evalSha with automatic fallback to eval.
     *
     * Redis caches compiled Lua scripts by SHA1 hash. This method tries evalSha
     * first (uses cached compiled script), and falls back to eval if the script
     * isn't cached yet (NOSCRIPT error).
     *
     * Unlike naive implementations that treat any `false` return as NOSCRIPT,
     * this method wraps script and data errors returned by phpredis as `false`
     * while native server, cluster, authentication, and transport exceptions
     * propagate unchanged.
     *
     * @param string $script The Lua script to execute
     * @param array<string> $keys Redis keys (passed as KEYS[] in Lua)
     * @param array<mixed> $args Additional arguments (passed as ARGV[] in Lua)
     * @return mixed The script's return value
     *
     * @throws LuaScriptException If phpredis returns a non-NOSCRIPT script or data error
     * @throws RedisException If Redis rejects execution or the connection fails
     */
    public function evalWithShaCache(string $script, array $keys = [], array $args = []): mixed
    {
        $numKeys = count($keys);
        $arguments = [...$keys, ...$args];

        try {
            swoole_clear_error();

            // Queued commands cannot fall back to EVAL after a cache miss.
            if ($this->isQueueingMode()) {
                return $this->connection->eval($script, $arguments, $numKeys);
            }

            $result = $this->runCachedScript($script, $arguments, $numKeys);

            if ($result === false && ($error = $this->connection->getLastError()) !== null) {
                throw $this->scriptException($error);
            }

            return $result;
        } catch (RedisException|RedisClusterException|ErrorException $exception) {
            // Classify before invalidation reads the client's state.
            $cancellation = RedisCancellation::cancellationFrom($exception, 'Executing the Redis script was canceled.');

            if ($cancellation !== null || $this->shouldInvalidateAfter($exception)) {
                $this->markInvalid();
            }

            throw $cancellation ?? $exception;
        }
    }

    /**
     * Run a script by digest, sending the source only when Redis has no cached copy.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function runCachedScript(string $script, array $arguments, int $numberOfKeys): mixed
    {
        // Standalone PhpRedis retains the previous command's error.
        $this->connection->clearLastError();

        $cached = self::$scriptDigests[$script] ?? null;
        $digest = $cached ?? sha1($script);
        $result = $this->connection->evalSha($digest, $arguments, $numberOfKeys);
        $error = $result === false ? $this->connection->getLastError() : null;

        // An error mentioning NOSCRIPT in its message may come from a script that already wrote data.
        if ($error !== null && str_starts_with($error, 'NOSCRIPT ')) {
            $this->connection->clearLastError();
            $result = $this->connection->eval($script, $arguments, $numberOfKeys);
            $error = $result === false ? $this->connection->getLastError() : null;
        }

        if ($error === null && $cached === null && count(self::$scriptDigests) < self::MAX_SCRIPT_DIGESTS && strlen($script) <= self::MAX_CACHED_SCRIPT_BYTES) {
            self::$scriptDigests[$script] = $digest;
        }

        return $this->normalizeNullReplies($result);
    }

    /**
     * Create an exception for a Lua script error.
     */
    protected function scriptException(string $error): Throwable
    {
        PhpRedisClient::throwIfClientLimitReached($this->connection, $error);

        return new LuaScriptException('Lua script execution failed: ' . $error);
    }

    /**
     * Normalize topology-specific null replies.
     */
    protected function normalizeNullReplies(mixed $result): mixed
    {
        return $result;
    }

    /**
     * Safely scan the Redis keyspace for keys matching a pattern.
     *
     * This method handles the phpredis OPT_PREFIX complexity correctly:
     * - Applies OPT_PREFIX to the scan pattern exactly once, respecting SCAN_PREFIX
     * - Strips OPT_PREFIX from returned keys so they work with other commands
     *
     * The connection must be held with transform disabled so SCAN retains its
     * native phpredis cursor and result shape.
     *
     * @param string $pattern The logical key pattern (e.g., "cache:users:*"). OPT_PREFIX is added automatically;
     *                        the pattern is preserved even when it starts with the same bytes as OPT_PREFIX.
     * @param int $count The COUNT hint for SCAN (not a limit, just a hint to Redis)
     * @return Generator<string> Yields keys with OPT_PREFIX stripped
     *
     * @throws RedisClusterException|RedisException
     */
    public function safeScan(string $pattern, int $count = 1000): Generator
    {
        $optPrefix = (string) $this->connection->getOption(Redis::OPT_PREFIX);

        return (new SafeScan($this, $optPrefix))->execute($pattern, $count);
    }

    /**
     * Flush (delete) all Redis keys matching a pattern.
     *
     * Use this inside withConnection(..., transform: false) when doing multiple
     * operations on the same connection. No connection lifecycle overhead since
     * you're operating on an existing connection.
     *
     * For standalone/one-off operations, use Redis::flushByPattern() instead,
     * which handles connection lifecycle automatically.
     *
     * Uses SCAN to iterate keys efficiently and deletes them in batches.
     * Correctly handles OPT_PREFIX to avoid the double-prefixing bug.
     *
     * @param string $pattern The logical key pattern (e.g., "cache:test:*"). OPT_PREFIX is added automatically;
     *                        the pattern is preserved even when it starts with the same bytes as OPT_PREFIX.
     * @return int Number of keys deleted
     *
     * @throws RedisClusterException|RedisException
     */
    public function flushByPattern(string $pattern): int
    {
        return (new FlushByPattern($this))->execute($pattern);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        self::$scriptDigests = [];
    }
}
