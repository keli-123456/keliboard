-- One Redis clock and hash slot for all requests of one credential generation.
redis.replicate_commands()
local clock = redis.call('TIME')
local now = tonumber(clock[1]) * 1000000 + tonumber(clock[2])
local function number(n) return string.format('%.0f', n) end
local floor = now - 2000000
local classes, state, intervals = KEYS[1], KEYS[2], KEYS[3]
local ttl = 120
redis.call('ZREMRANGEBYSCORE', intervals, '-inf', number(now - ttl * 1000000))
if ARGV[1] == 'success' then
    local arrival = tonumber(ARGV[2])
    if arrival < now - ttl * 1000000 or arrival > now then return {0,0,0,0} end
    if arrival > tonumber(redis.call('HGET', state, 'ok') or '0') then
        redis.call('HSET', state, 'ok', number(arrival))
        redis.call('EXPIRE', state, ttl)
    end
    local hit = redis.call('ZRANGEBYSCORE', intervals, number(arrival), '+inf', 'LIMIT', 0, 1)
    return {number(arrival),0,0,hit[1] and tonumber(hit[1]) <= arrival and hit[1] or '0'}
end
redis.call('ZREMRANGEBYSCORE', classes, '-inf', '(' .. number(floor))
redis.call('ZADD', classes, number(now), ARGV[2])
redis.call('EXPIRE', classes, 3)
local known, unknown, count = {}, {}, 0
for _, key in ipairs(redis.call('ZRANGEBYSCORE', classes, number(floor), number(now))) do
    local product, platform = string.match(key, '^([^:]+):(.+)$')
    if platform == '?' then unknown[product] = true
    else known[product] = true; count = count + 1 end
end
for p in pairs(unknown) do if not known[p] then count = count + 1 end end
local notice, wave = 0, 0
if count >= 3 then
    local function first(level)
        local last = tonumber(redis.call('HGET', state, level) or '0')
        redis.call('HSET', state, level, number(now))
        return last < floor
    end
    if first('three') then notice = 3 end
    if count >= 4 then
        if first('four') then notice = 4 end
        -- Merge qualifying arrival windows so a slow, admitted response can
        -- prove its own burst, never an unrelated burst at completion time.
        local prior = redis.call('ZREVRANGE', intervals, 0, 0, 'WITHSCORES')
        local start = prior[1] and tonumber(prior[2]) >= floor and prior[1] or number(floor)
        redis.call('ZADD', intervals, number(now), start)
        redis.call('EXPIRE', intervals, ttl)
        local ok = tonumber(redis.call('HGET', state, 'ok') or '0')
        if ok >= floor and ok <= now then wave = tonumber(start) end
    end
    redis.call('EXPIRE', state, ttl)
end
return {number(now),count,notice,number(wave)}
