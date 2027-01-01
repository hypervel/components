<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis;

/** @internal */
final class TagIndexScripts
{
    // KEYS: registry, forward hashes, then (data, reverse) pairs.
    // ARGV: operation, seconds, tag count, tags, then (logical key, payload) pairs.
    public const string WRITE = <<<'LUA'
        local operation, seconds, count = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3])
        local first = count + 2
        local data, reverse = KEYS[first], KEYS[first + 1]
        local deadline = 0

        if operation == 'add' and redis.call('EXISTS', data) == 1 then return 0 end

        if operation == 'increment' then
            local exists = redis.call('EXISTS', data)
            -- INCRBY and GET preserve integers outside Lua's exact number range.
            local result = redis.pcall('INCRBY', data, ARGV[count + 5])
            if type(result) == 'table' then
                if result.err == 'ERR value is not an integer or out of range'
                    or result.err == 'ERR increment or decrement would overflow' then return false end
                return result
            end
            if count == 0 then
                if exists == 0 then redis.call('UNLINK', reverse) end
                return redis.call('GET', data)
            end
            deadline = redis.call('PEXPIRETIME', data)
        elseif operation == 'touch' then
            if redis.call('EXISTS', data) == 0 or redis.call('HLEN', reverse) ~= count then return 0 end
            for i = 1, count do
                if redis.call('HEXISTS', reverse, ARGV[i+3]) == 0 then return 0 end
            end
        end

        if seconds > 0 then
            local now = redis.call('TIME')
            deadline = now[1] * 1000 + math.floor(now[2] / 1000) + seconds * 1000
        end

        local function writeFields(hash, fields)
            if deadline > 0 then
                redis.call('HSETEX', hash, 'PXAT', deadline, 'FIELDS', #fields / 2, unpack(fields))
            else
                redis.call('HSET', hash, unpack(fields))
            end
        end

        if count > 0 then
            local members = {}
            for i = first, #KEYS, 2 do
                members[#members+1] = ARGV[i+2]
                members[#members+1] = '1'
            end
            for i = 1, count do writeFields(KEYS[i+1], members) end
            for i = 4, count+3, 256 do
                redis.call('SADD', KEYS[1], unpack(ARGV, i, math.min(i+255, count+3)))
            end
        end

        local labels = {}
        for i = 1, count do
            labels[#labels+1] = ARGV[i+3]
            labels[#labels+1] = '1'
        end

        for i = first, #KEYS, 2 do
            if operation ~= 'touch' then redis.call('UNLINK', KEYS[i+1]) end
            for start = 1, #labels, 512 do
                if #labels <= 512 then
                    writeFields(KEYS[i+1], labels)
                else
                    writeFields(KEYS[i+1], {unpack(labels, start, math.min(start+511, #labels))})
                end
            end
            if operation == 'touch' then
                return redis.call('PEXPIREAT', data, deadline)
            elseif operation == 'increment' then
                return redis.call('GET', data)
            elseif deadline > 0 then
                redis.call('SET', KEYS[i], ARGV[i+3], 'PXAT', deadline)
            else
                redis.call('SET', KEYS[i], ARGV[i+3])
            end
        end
        return 1
        LUA;

    public const string TOUCH = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then return 0 end
        local tags = redis.call('HKEYS', KEYS[2])
        if #tags > 0 then return tags end
        return redis.call('EXPIRE', KEYS[1], ARGV[1])
        LUA;

    public const string INVALIDATE = <<<'LUA'
        for i = 2, #KEYS, 2 do
            if redis.call('HEXISTS', KEYS[i+1], ARGV[1]) == 1 then
                redis.call('UNLINK', KEYS[i], KEYS[i+1])
            end
        end
        return redis.call('HDEL', KEYS[1], unpack(ARGV, 2))
        LUA;

    public const string PRUNE = <<<'LUA'
        local removed = 0
        for i = 2, #KEYS, 2 do
            if redis.call('EXISTS', KEYS[i]) == 0 then redis.call('UNLINK', KEYS[i+1]) end
            if redis.call('HEXISTS', KEYS[i+1], ARGV[1]) == 0 then
                removed = removed + redis.call('HDEL', KEYS[1], ARGV[i/2+1])
            end
        end
        return removed
        LUA;

    public const string DEREGISTER = <<<'LUA'
        local removed = 0
        for i = 2, #KEYS do
            if redis.call('EXISTS', KEYS[i]) == 0 then
                removed = removed + redis.call('SREM', KEYS[1], ARGV[i-1])
            end
        end
        return removed
        LUA;
}
