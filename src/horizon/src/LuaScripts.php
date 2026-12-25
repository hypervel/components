<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

class LuaScripts
{
    /**
     * Store a job and update its indexes in one Cluster round trip.
     *
     * KEYS contains the job hash, then the sets to add to, then the sets to remove from.
     * ARGV contains the packed job ID, negative score, number of additions, expiration and field/value pairs.
     */
    public static function storeJob(): string
    {
        return <<<'LUA'
            local last = tonumber(ARGV[3]) + 1
            for i = 2, last do
                redis.call('zadd', KEYS[i], ARGV[2], ARGV[1])
            end
            for i = last + 1, #KEYS do
                redis.call('zrem', KEYS[i], ARGV[1])
            end
            redis.call('hmset', KEYS[1], unpack(ARGV, 5))
            redis.call('expireat', KEYS[1], ARGV[4])
            return 1
            LUA;
    }

    /**
     * Save retry history only if the parent still exists and no other writer changed it.
     * Return the latest packed history on conflict so PHP can merge it.
     */
    public static function updateRetries(): string
    {
        return <<<'LUA'
            local job = redis.call('hmget', KEYS[1], 'id', 'retried_by')
            if not job[1] then return 0 end
            if (job[2] or '') ~= ARGV[1] then return job[2] end
            return redis.call('hset', KEYS[1], 'retried_by', ARGV[2])
            LUA;
    }

    /**
     * Update each pair of metric hash and measured set keys for a completed job.
     *
     * ARGV[1] - The runtime in milliseconds of the current job
     */
    public static function updateMetrics(): string
    {
        return <<<'LUA'
            local sample = tonumber(ARGV[1])

            for i = 1, #KEYS, 2 do
                local key = KEYS[i]
                redis.call('sadd', KEYS[i + 1], key)

                local hash = redis.call('hmget', key, 'throughput', 'runtime')
                local count = tonumber(hash[1] or 0)
                local runtime = sample

                -- A snapshot clears the count but keeps the previous runtime for scaling.
                if count > 0 and hash[2] then
                    runtime = ((count * tonumber(hash[2])) + sample) / (count + 1)
                end

                redis.call('hmset', key, 'throughput', count + 1, 'runtime', runtime)
            end

            return 1
            LUA;
    }

    /**
     * Get the Lua script for purging recent and pending jobs off of the queue.
     *
     * KEYS[1] - The name of the recent jobs sorted set
     * KEYS[2] - The name of the pending jobs sorted set
     * ARGV[1] - The prefix of the Horizon keys
     * ARGV[2] - The name of the queue to purge
     * ARGV[3] - The cursor position
     * ARGV[4] - The optional connection name to purge
     */
    public static function purge(): string
    {
        return <<<'LUA'
            local count = 0
            local cursor = ARGV[3]
            local connection = ARGV[4]

            -- Iterate over the recent jobs sorted set
            local scanner = redis.call('zscan', KEYS[1], cursor)
            cursor = scanner[1]

            for i = 1, #scanner[2], 2 do
                local jobid = scanner[2][i]
                local hashkey = ARGV[1] .. jobid
                local job = redis.call('hmget', hashkey, 'status', 'queue', 'connection')

                -- Delete the pending/reserved jobs, that match the queue
                -- and optional connection, from the sorted sets and job hash.
                if((job[1] == 'reserved' or job[1] == 'pending') and job[2] == ARGV[2]
                    and (connection == nil or job[3] == connection)) then
                    redis.call('zrem', KEYS[1], jobid)
                    redis.call('zrem', KEYS[2], jobid)
                    redis.call('del', hashkey)
                    count = count + 1
                end
            end

            return {count, cursor}
            LUA;
    }
}
