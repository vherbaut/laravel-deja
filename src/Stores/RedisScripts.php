<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

/** The Lua scripts of the redis driver; each one touches a single key, so they also run on Redis Cluster. */
final class RedisScripts
{
    /**
     * Claim KEYS[1] unless it holds a live entry, in which case return its record and result.
     *
     * ARGV: now, owner, expires_at, record json, lease seconds.
     * Returns 1 on claim, or {record, result} when the key is live.
     */
    public const CLAIM = <<<'LUA'
local expires = redis.call('HGET', KEYS[1], 'expires')
if expires and tonumber(expires) > tonumber(ARGV[1]) then
    return redis.call('HMGET', KEYS[1], 'record', 'result')
end
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[1], 'owner', ARGV[2], 'state', 'processing', 'expires', ARGV[3], 'record', ARGV[4])
redis.call('EXPIRE', KEYS[1], ARGV[5])
return 1
LUA;

    /**
     * Move a processing KEYS[1] held by ARGV[1] to a new state, used to extend a lease or complete a key.
     *
     * ARGV: owner, state, expires_at, record json, result json or '', expiry seconds.
     * Returns 1 when the owner still held the key, 0 otherwise.
     */
    public const TRANSITION = <<<'LUA'
if redis.call('HGET', KEYS[1], 'owner') ~= ARGV[1] or redis.call('HGET', KEYS[1], 'state') ~= 'processing' then
    return 0
end
redis.call('HSET', KEYS[1], 'state', ARGV[2], 'expires', ARGV[3], 'record', ARGV[4])
if ARGV[5] ~= '' then
    redis.call('HSET', KEYS[1], 'result', ARGV[5])
end
redis.call('EXPIRE', KEYS[1], ARGV[6])
return 1
LUA;

    /**
     * Delete a processing KEYS[1] held by ARGV[1].
     *
     * Returns 1 when deleted, 0 otherwise.
     */
    public const RELEASE = <<<'LUA'
if redis.call('HGET', KEYS[1], 'owner') ~= ARGV[1] or redis.call('HGET', KEYS[1], 'state') ~= 'processing' then
    return 0
end
return redis.call('DEL', KEYS[1])
LUA;

    /**
     * Read the record and result of KEYS[1] when it is still live at ARGV[1].
     *
     * Returns {record, result}, or 0 when absent or expired.
     */
    public const READ = <<<'LUA'
local expires = redis.call('HGET', KEYS[1], 'expires')
if not expires or tonumber(expires) <= tonumber(ARGV[1]) then
    return 0
end
return redis.call('HMGET', KEYS[1], 'record', 'result')
LUA;

    /**
     * Delete KEYS[1] when it has expired at ARGV[1].
     *
     * Returns 1 when deleted, 0 otherwise.
     */
    public const PRUNE_KEY = <<<'LUA'
local expires = redis.call('HGET', KEYS[1], 'expires')
if expires and tonumber(expires) <= tonumber(ARGV[1]) then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    /**
     * Record member ARGV[2] with score ARGV[1] in the index KEYS[1], dropping entries scored at most ARGV[3].
     *
     * The trim keeps the index bounded even when deja:prune is never scheduled.
     */
    public const INDEX_ADD = <<<'LUA'
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[3])
return redis.call('ZADD', KEYS[1], ARGV[1], ARGV[2])
LUA;

    /**
     * Read a page of the index KEYS[1] with scores between ARGV[1] and ARGV[2].
     *
     * ARGV: min, max, offset, count.
     */
    public const INDEX_RANGE = <<<'LUA'
return redis.call('ZRANGEBYSCORE', KEYS[1], ARGV[1], ARGV[2], 'LIMIT', ARGV[3], ARGV[4])
LUA;

    /**
     * Remove the index entries of KEYS[1] whose score is at most ARGV[1].
     */
    public const INDEX_TRIM = <<<'LUA'
return redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[1])
LUA;

    /**
     * Delete KEYS[1] whatever its state.
     */
    public const FORGET = <<<'LUA'
return redis.call('DEL', KEYS[1])
LUA;

    /**
     * Remove member ARGV[1] from the index KEYS[1].
     */
    public const INDEX_REMOVE = <<<'LUA'
return redis.call('ZREM', KEYS[1], ARGV[1])
LUA;
}
