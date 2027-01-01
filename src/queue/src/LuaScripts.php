<?php

declare(strict_types=1);

namespace Hypervel\Queue;

class LuaScripts
{
    private const string MIGRATE = <<<'LUA'
local function migrate(source, queue, notify, now, limit)
    local jobs = redis.call('zrangebyscore', source, '-inf', now, 'limit', 0, limit)

    if #jobs > 0 then
        redis.call('zremrangebyrank', source, 0, #jobs - 1)

        local notifications = {}
        for i = 1, math.min(#jobs, 100) do
            notifications[i] = 1
        end

        for i = 1, #jobs, 100 do
            local last = math.min(i + 99, #jobs)
            redis.call('rpush', queue, unpack(jobs, i, last))
            redis.call('rpush', notify, unpack(notifications, 1, last - i + 1))
        end
    end

    return jobs
end
LUA;

    private const string POP = <<<'LUA'
-- Pop the first job off of the queue...
local job = redis.call('lpop', KEYS[1])
local reserved = false
local attempts = false

if job ~= false then
    local decodeSucceeded, payload = pcall(cjson.decode, job)

    if decodeSucceeded and type(payload) == 'table' then
        local currentAttempts = tonumber(payload['attempts'])

        if currentAttempts ~= nil then
            attempts = currentAttempts + 1
            payload['attempts'] = attempts
            -- Identical deliveries must occupy distinct sorted-set members.
            payload['hypervel:reservation'] = ARGV[#ARGV]
            reserved = cjson.encode(payload)
        end
    end

    if reserved == false then
        reserved = job
    end

    redis.call('zadd', KEYS[2], ARGV[1], reserved)
    redis.call('lpop', KEYS[3])
end

return {job, reserved, attempts}
LUA;

    /**
     * Get the Lua script for computing the size of queue.
     *
     * KEYS[1] - The name of the primary queue
     * KEYS[2] - The name of the "delayed" queue
     * KEYS[3] - The name of the "reserved" queue
     */
    public static function size(): string
    {
        return <<<'LUA'
return redis.call('llen', KEYS[1]) + redis.call('zcard', KEYS[2]) + redis.call('zcard', KEYS[3])
LUA;
    }

    /**
     * Get the Lua script for pushing jobs onto the queue.
     *
     * KEYS[1] - The queue to push the job onto, for example: queues:foo
     * KEYS[2] - The notification list for the queue we are pushing jobs onto, for example: queues:foo:notify
     * ARGV[1] - The job payload
     */
    public static function push(): string
    {
        return <<<'LUA'
-- Push the job onto the queue...
redis.call('rpush', KEYS[1], ARGV[1])
-- Push a notification onto the "notify" queue...
redis.call('rpush', KEYS[2], 1)
LUA;
    }

    /**
     * Get the Lua script for pushing delayed jobs onto the queue.
     *
     * KEYS[1] - The delayed queue to push the job onto, for example: queues:foo:delayed
     * ARGV[1] - The UNIX timestamp at which the job should become available
     * ARGV[2] - The job payload
     */
    public static function later(): string
    {
        return <<<'LUA'
-- Push the job onto the delayed queue...
redis.call('zadd', KEYS[1], ARGV[1], ARGV[2])
LUA;
    }

    /**
     * Get the Lua script for pushing a batch of immediate and delayed jobs.
     *
     * KEYS[1] - The queue to push immediate jobs onto
     * KEYS[2] - The notification list for the queue
     * KEYS[3] - The delayed queue to push delayed jobs onto
     * ARGV[odd] - "i" for an immediate job, or its delayed availability timestamp
     * ARGV[even] - The job payload paired with the preceding mode or timestamp
     */
    public static function bulk(): string
    {
        return <<<'LUA'
local stored = 0
local buffered = 0
local payloads = {}
local notifications = {}

local function flush()
    if buffered > 0 then
        redis.call('rpush', KEYS[1], unpack(payloads, 1, buffered))
        redis.call('rpush', KEYS[2], unpack(notifications, 1, buffered))
        stored = stored + buffered
        buffered = 0
    end
end

for i = 1, #ARGV, 2 do
    if ARGV[i] == 'i' then
        buffered = buffered + 1
        payloads[buffered] = ARGV[i + 1]
        notifications[buffered] = 1

        if buffered == 100 then
            flush()
        end
    else
        -- Preserve earlier jobs and their notifications if a later write fails.
        flush()
        redis.call('zadd', KEYS[3], ARGV[i], ARGV[i + 1])
        stored = stored + 1
    end
end

flush()

return stored
LUA;
    }

    /**
     * Get the Lua script for popping the next job off of the queue.
     *
     * KEYS[1] - The queue to pop jobs from, for example: queues:foo
     * KEYS[2] - The queue to place reserved jobs on, for example: queues:foo:reserved
     * KEYS[3] - The notify queue
     * ARGV[1] - The time at which the reserved job will expire
     * ARGV[2] - A unique token for this reservation
     */
    public static function pop(): string
    {
        return self::POP;
    }

    /**
     * Migrate due jobs and reserve the next job in queue order.
     *
     * KEYS[1..3] - The primary, reserved and notify keys used by pop()
     * KEYS[4] - The delayed queue
     * ARGV[1] - The new reservation's expiry
     * ARGV[2] - The current UNIX timestamp
     * ARGV[3] - The migration limit for each sorted set
     * ARGV[4] - Whether to retry expired reservations (1 or 0)
     * ARGV[5] - Whether to also return the migrated delayed and expired jobs (1 or 0)
     * ARGV[6] - A unique token for this reservation
     */
    public static function migrateAndPop(): string
    {
        return self::MIGRATE . <<<'LUA'

local delayed = migrate(KEYS[4], KEYS[1], KEYS[3], ARGV[2], ARGV[3])
local expired = {}
if ARGV[4] == '1' then
    expired = migrate(KEYS[2], KEYS[1], KEYS[3], ARGV[2], ARGV[3])
end

local function pop()

LUA . self::POP . <<<'LUA'

end

local result = pop()
if ARGV[5] == '1' then
    result[4] = delayed
    result[5] = expired
end

return result
LUA;
    }

    /**
     * Get the Lua script for releasing reserved jobs.
     *
     * KEYS[1] - The "delayed" queue we release jobs onto, for example: queues:foo:delayed
     * KEYS[2] - The queue the jobs are currently on, for example: queues:foo:reserved
     * ARGV[1] - The raw payload of the job to add to the "delayed" queue
     * ARGV[2] - The UNIX timestamp at which the job should become available
     */
    public static function release(): string
    {
        return <<<'LUA'
-- A later attempt may have finished while this worker was still running.
if redis.call('zrem', KEYS[2], ARGV[1]) == 0 then
    return 0
end

redis.call('zadd', KEYS[1], ARGV[2], ARGV[1])

return 1
LUA;
    }

    /**
     * Get the Lua script to migrate expired jobs back onto the queue.
     *
     * KEYS[1] - The queue we are removing jobs from, for example: queues:foo:reserved
     * KEYS[2] - The queue we are moving jobs to, for example: queues:foo
     * KEYS[3] - The notification list for the queue we are moving jobs to, for example queues:foo:notify
     * ARGV[1] - The current UNIX timestamp
     * ARGV[2] - The maximum number of jobs to migrate
     */
    public static function migrateExpiredJobs(): string
    {
        return self::MIGRATE . <<<'LUA'

return migrate(KEYS[1], KEYS[2], KEYS[3], ARGV[1], ARGV[2])
LUA;
    }

    /**
     * Get the Lua script for removing all jobs from the queue.
     *
     * KEYS[1] - The name of the primary queue
     * KEYS[2] - The name of the "delayed" queue
     * KEYS[3] - The name of the "reserved" queue
     * KEYS[4] - The name of the "notify" queue
     */
    public static function clear(): string
    {
        return <<<'LUA'
local size = redis.call('llen', KEYS[1]) + redis.call('zcard', KEYS[2]) + redis.call('zcard', KEYS[3])
redis.call('del', KEYS[1], KEYS[2], KEYS[3], KEYS[4])
return size
LUA;
    }
}
