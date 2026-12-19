redis.replicate_commands()
local t = redis.call('TIME')
local now = tonumber(t[1]) * 1000000 + tonumber(t[2])
local cutoff = now - tonumber(ARGV[1]) * 1000000
local values = KEYS[1]
-- Check the second key before mutating either: Lua errors do not roll back earlier writes.
if KEYS[2] then redis.call('ZCARD', KEYS[2]) end
redis.call('ZREMRANGEBYSCORE', values, '-inf', cutoff)
local had = redis.call('ZCARD', values) > 0 and 1 or 0
local added = redis.call('ZADD', values, now, ARGV[2])
redis.call('EXPIRE', values, ARGV[1])
local count = redis.call('ZCARD', values)
if KEYS[2] then
    values = KEYS[2]
    redis.call('ZREMRANGEBYSCORE', values, '-inf', cutoff)
    redis.call('ZADD', values, now, ARGV[3])
    redis.call('EXPIRE', values, ARGV[1])
end
return {had, added, count, ARGV[4] == '1' and {} or redis.call('ZRANGE', values, 0, -1)}
