<?php
declare(strict_types=1);

namespace app\common\service\interact;

/**
 * 生产级 Redis Lua 原子存储（P0-1~P0-4 加固版，支持 Redis 5/6/7/8 + phpredis pconnect）。
 */
class RedisShakeStore implements ShakeStoreInterface
{
    private const FINAL_PLAYERS_SENTINEL = '__ready__';
    private const FINAL_PLAYERS_COUNT_FIELD = '__expected_count__';
    private const GLOBAL_ACTIVE_PLAYERS_KEY = 'wedding_interact:global_active_players';

    private \Redis $redis;

    private const LUA_JOIN_ROUND = <<<'LUA'
-- KEYS: [1]=meta [2]=joined [3]=global_active_players
-- ARGV: [1]=ns [2]=round_id [3]=openid [4]=now_ms [5]=max_players [6]=global_max_active [7]=global_window_ms
local ns = ARGV[1]
local round_id = ARGV[2]
local openid = ARGV[3]
local now_ms = tonumber(ARGV[4])
local max_players = tonumber(ARGV[5]) or 0
local global_max_active = tonumber(ARGV[6]) or 0
local global_window_ms = tonumber(ARGV[7]) or 0

-- P1-2：Lua 原子内部校验房间 meta 是否存在，缺失时绝不静默默认 waiting，由外层恢复后重试
if redis.call('EXISTS', KEYS[1]) == 0 then
    return {0, 0, 'ROOM_META_MISSING', 'missing', '', 0}
end

local raw_status = redis.call('HGET', KEYS[1], 'status') or 'waiting'
local active_round = redis.call('HGET', KEYS[1], 'active_round_id') or ''
local active_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
local cd_start = tonumber(redis.call('HGET', KEYS[1], 'countdown_start_ms') or '0')
local round_start = tonumber(redis.call('HGET', KEYS[1], 'round_start_ms') or '0')
local round_end = tonumber(redis.call('HGET', KEYS[1], 'round_end_ms') or '0')
local settle_at = tonumber(redis.call('HGET', KEYS[1], 'settle_at_ms') or '0')
local is_untimed = tonumber(redis.call('HGET', KEYS[1], 'is_untimed') or '0') == 1

local phase = raw_status
if raw_status ~= 'waiting' and raw_status ~= 'initializing' and raw_status ~= 'finished' and raw_status ~= 'cancelled' and raw_status ~= 'anomaly' and raw_status ~= 'settling' then
    if is_untimed then
        if round_start > 0 and now_ms < cd_start then
            phase = 'preparing'
        elseif round_start > 0 and now_ms < round_start then
            phase = 'countdown'
        else
            phase = 'running'
        end
    elseif now_ms < cd_start then
        phase = 'preparing'
    elseif now_ms < round_start then
        phase = 'countdown'
    elseif now_ms < round_end then
        phase = 'running'
    elseif now_ms < settle_at then
        phase = 'draining'
    else
        phase = 'settling'
    end
end

local is_active = (phase == 'preparing' or phase == 'countdown' or phase == 'running' or phase == 'draining' or phase == 'settling')
if is_active and active_round ~= '' and active_round ~= round_id then
    return {0, 0, 'OTHER_ROUND_ACTIVE', phase, active_run, tonumber(redis.call('ZCARD', KEYS[2]) or '0')}
end

if active_round == round_id and phase == 'initializing' then
    return {0, 0, 'ROUND_INITIALIZING_RETRY', phase, active_run, tonumber(redis.call('ZCARD', KEYS[2]) or '0')}
end

if active_round == round_id and (phase == 'running' or phase == 'draining' or phase == 'settling' or phase == 'finished' or phase == 'anomaly' or phase == 'cancelled') then
    local roster_key = ns .. ':run:' .. active_run .. ':roster'
    local in_roster = (active_run ~= '' and redis.call('SISMEMBER', roster_key, openid) == 1)
    local cnt = active_run ~= '' and tonumber(redis.call('SCARD', roster_key) or '0') or tonumber(redis.call('ZCARD', KEYS[2]) or '0')
    if in_roster then
        return {1, 1, 'ALREADY_IN_ROSTER', phase, active_run, cnt}
    end
    return {0, 0, 'ROUND_ALREADY_STARTED', phase, active_run, cnt}
end

-- 判定是否进入 preparing/countdown 入场通道（同步入花名册 + rank）
local admit_run = (active_round == round_id and active_run ~= '' and (phase == 'preparing' or phase == 'countdown'))

-- 严格幂等：当前 openid 是否已在本轮已入场集合 / 花名册中
local already_in_joined = (redis.call('ZSCORE', KEYS[2], openid) ~= false)
local already_admitted = already_in_joined
local cur_count = tonumber(redis.call('ZCARD', KEYS[2]) or '0')
if admit_run then
    local roster_key = ns .. ':run:' .. active_run .. ':roster'
    local already_in_roster = (redis.call('SISMEMBER', roster_key, openid) == 1)
    already_admitted = already_in_joined or already_in_roster
    cur_count = math.max(cur_count, tonumber(redis.call('SCARD', roster_key) or '0'))
end

-- 单场人数上限原子校验（未入场且已满立即拒绝，不写任何键）
if max_players > 0 and (not already_admitted) and cur_count >= max_players then
    return {0, 0, 'ROOM_FULL', phase, active_run, cur_count}
end

-- 全服活动人数上限原子校验（未在全服集合且已满立即拒绝，不写任何键）
local global_member = ns .. ':' .. openid
if global_max_active > 0 then
    redis.call('ZREMRANGEBYSCORE', KEYS[3], '-inf', now_ms)
    local in_global = (redis.call('ZSCORE', KEYS[3], global_member) ~= false)
    local global_count = tonumber(redis.call('ZCARD', KEYS[3]) or '0')
    if (not in_global) and global_count >= global_max_active then
        return {0, 0, 'GLOBAL_CAPACITY_FULL', phase, active_run, cur_count}
    end
end

-- 通过双重护栏后执行写入
redis.call('ZADD', KEYS[2], 'NX', now_ms, openid)
redis.call('EXPIRE', KEYS[2], 86400)

if global_window_ms > 0 then
    redis.call('ZADD', KEYS[3], now_ms + global_window_ms, global_member)
    redis.call('EXPIRE', KEYS[3], 86400)
end

if admit_run then
    local roster_key = ns .. ':run:' .. active_run .. ':roster'
    local rank_key = ns .. ':run:' .. active_run .. ':rank'
    redis.call('SADD', roster_key, openid)
    redis.call('EXPIRE', roster_key, 86400)
    redis.call('ZADD', rank_key, 'NX', 0, openid)
    redis.call('EXPIRE', rank_key, 86400)
    local rcnt = tonumber(redis.call('SCARD', roster_key) or '0')
    redis.call('HSET', KEYS[1], 'joined_count', tostring(rcnt))
    redis.call('EXPIRE', KEYS[1], 86400)
    return {1, 1, 'ADMITTED_TO_RUN', phase, active_run, rcnt}
end

local wcnt = tonumber(redis.call('ZCARD', KEYS[2]) or '0')
if (active_round == round_id or active_round == '' or active_round == '0') and raw_status == 'waiting' then
    redis.call('HSET', KEYS[1], 'joined_count', tostring(wcnt))
    redis.call('EXPIRE', KEYS[1], 86400)
end
return {1, 0, 'JOINED_WAITING', 'waiting', '', wcnt}
LUA;

    private const LUA_CAS_START_RUN = <<<'LUA'
-- KEYS: [1]=meta [2]=init_done [3]=joined [4]=roster [5]=rank [6]=alive_marker
-- ARGV: [1]=expected_rev [2]=now_ms [3]=ttl_sec [4]=meta_json [5]=base_rev [6]=round_id [7]=run_instance_id
local expected_rev = tonumber(ARGV[1])
local now_ms = tonumber(ARGV[2])
local ttl_sec = tonumber(ARGV[3])
local base_rev = tonumber(ARGV[5])
local target_round_id = ARGV[6] or ''
local target_run_id = ARGV[7] or ''

local meta = cjson.decode(ARGV[4])
local forced_rev = tonumber(meta['forced_state_rev'] or '0')
local exists_meta = redis.call('EXISTS', KEYS[1]) == 1
local current_rev = exists_meta and tonumber(redis.call('HGET', KEYS[1], 'state_rev') or tostring(base_rev)) or base_rev

if forced_rev > 0 then
    -- 两阶段开赛：DB 事务已推进至 forced_rev；仅允许覆盖更低版本的旧缓存，或同实例幂等重试
    if exists_meta and current_rev >= forced_rev then
        local cur_round = redis.call('HGET', KEYS[1], 'active_round_id') or ''
        local cur_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
        if current_rev == forced_rev and cur_round == target_round_id and cur_run == target_run_id then
            local jc = tonumber(redis.call('SCARD', KEYS[4]) or '0')
            return {1, 'OK', jc, forced_rev}
        end
        return {0, 'STALE_REV_REJECTED', 0, current_rev}
    end
else
    if exists_meta then
        local raw_status = redis.call('HGET', KEYS[1], 'status') or 'waiting'
        local cd_start = tonumber(redis.call('HGET', KEYS[1], 'countdown_start_ms') or '0')
        local round_start = tonumber(redis.call('HGET', KEYS[1], 'round_start_ms') or '0')
        local round_end = tonumber(redis.call('HGET', KEYS[1], 'round_end_ms') or '0')
        local settle_at = tonumber(redis.call('HGET', KEYS[1], 'settle_at_ms') or '0')
        local is_untimed = tonumber(redis.call('HGET', KEYS[1], 'is_untimed') or '0') == 1
        local phase = raw_status
        if raw_status ~= 'waiting' and raw_status ~= 'initializing' and raw_status ~= 'finished' and raw_status ~= 'cancelled' and raw_status ~= 'anomaly' and raw_status ~= 'settling' then
            if is_untimed then
                if round_start > 0 and now_ms < cd_start then
                    phase = 'preparing'
                elseif round_start > 0 and now_ms < round_start then
                    phase = 'countdown'
                else
                    phase = 'running'
                end
            elseif now_ms < cd_start then
                phase = 'preparing'
            elseif now_ms < round_start then
                phase = 'countdown'
            elseif now_ms < round_end then
                phase = 'running'
            elseif now_ms < settle_at then
                phase = 'draining'
            else
                phase = 'settling'
            end
        end
        if phase == 'preparing' or phase == 'countdown' or phase == 'running' or phase == 'draining' or phase == 'settling' then
            return {0, 'ROUND_ALREADY_ACTIVE', 0, current_rev}
        end
    end
    if expected_rev > 0 and current_rev ~= expected_rev then
        return {0, 'REV_CONFLICT', 0, current_rev}
    end
end

-- P0-2：init_done 严格绑定 target_round_id（绝不允许跨轮复用实例 ID；同轮同实例支持故障重试）
local init_owner = redis.call('GET', KEYS[2])
if init_owner ~= false then
    if init_owner ~= target_round_id then
        return {0, 'DUPLICATE_RUN_INSTANCE', 0, current_rev}
    end
    local cur_round = redis.call('HGET', KEYS[1], 'active_round_id') or ''
    local cur_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
    local cur_status = redis.call('HGET', KEYS[1], 'status') or ''
    if cur_round ~= target_round_id or cur_run ~= target_run_id or (cur_status ~= 'initializing' and cur_status ~= 'preparing') then
        return {0, 'DUPLICATE_RUN_INSTANCE', 0, current_rev}
    end
else
    redis.call('SET', KEYS[2], target_round_id, 'EX', ttl_sec)
    local joined = redis.call('ZRANGE', KEYS[3], 0, -1)
    for i = 1, #joined do
        redis.call('SADD', KEYS[4], joined[i])
        redis.call('ZADD', KEYS[5], 'NX', 0, joined[i])
    end
    redis.call('EXPIRE', KEYS[4], ttl_sec)
    redis.call('EXPIRE', KEYS[5], ttl_sec)
    redis.call('SET', KEYS[6], target_round_id, 'EX', ttl_sec)
end

local next_rev = forced_rev > 0 and forced_rev or (current_rev + 1)
local joined_count = tonumber(redis.call('SCARD', KEYS[4]) or '0')
meta['base_state_rev'] = nil
meta['forced_state_rev'] = nil
meta['state_rev'] = next_rev
meta['joined_count'] = joined_count
redis.call('DEL', KEYS[1])
for k, v in pairs(meta) do
    redis.call('HSET', KEYS[1], k, tostring(v))
end
redis.call('EXPIRE', KEYS[1], ttl_sec)
return {1, 'OK', joined_count, next_rev}
LUA;

    private const LUA_ACTIVATE_START_RUN = <<<'LUA'
-- KEYS: [1]=meta
-- ARGV: [1]=round_id [2]=run_instance_id [3]=state_rev [4]=joined_count
local round_id = redis.call('HGET', KEYS[1], 'active_round_id') or ''
local run_id = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
local state_rev = tonumber(redis.call('HGET', KEYS[1], 'state_rev') or '0')
local status = redis.call('HGET', KEYS[1], 'status') or ''
if round_id ~= ARGV[1] or run_id ~= ARGV[2] or state_rev ~= tonumber(ARGV[3]) then
    return {0, 'RUN_INSTANCE_MISMATCH', state_rev}
end
if status == 'preparing' then
    return {1, 'ALREADY_ACTIVE', state_rev}
end
if status ~= 'initializing' then
    return {0, 'INVALID_START_STATE', state_rev}
end
redis.call('HSET', KEYS[1], 'status', 'preparing', 'joined_count', ARGV[4])
redis.call('EXPIRE', KEYS[1], 86400)
return {1, 'OK', state_rev}
LUA;

    private const LUA_REPORT_SCORE = <<<'LUA'
-- KEYS: [1]=meta [2]=roster [3]=rank [4]=rate [5]=final_scores [6]=final_ack
-- ARGV: [1]=round_id [2]=run_instance_id [3]=openid [4]=client_count [5]=now_ms [6]=is_final [7]=max_cps
local active_round = redis.call('HGET', KEYS[1], 'active_round_id')
local active_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
local state_rev = tonumber(redis.call('HGET', KEYS[1], 'state_rev') or '0')
local raw_status = redis.call('HGET', KEYS[1], 'status') or 'waiting'
local round_start_ms = tonumber(redis.call('HGET', KEYS[1], 'round_start_ms') or '0')
local round_end_ms = tonumber(redis.call('HGET', KEYS[1], 'round_end_ms') or '0')
local settle_at_ms = tonumber(redis.call('HGET', KEYS[1], 'settle_at_ms') or '0')
local duration_sec = math.max(1, tonumber(redis.call('HGET', KEYS[1], 'duration_sec') or '30'))
local now_ms = tonumber(ARGV[5])
local is_final = tonumber(ARGV[6]) == 1

if active_round ~= ARGV[1] or active_run == '' or active_run ~= ARGV[2] then
    return {'STALE_INSTANCE', 0, 0, 0, 0, raw_status, state_rev, active_run, round_end_ms, settle_at_ms}
end

if raw_status == 'waiting' or raw_status == 'initializing' or raw_status == 'settling' or raw_status == 'finished' or raw_status == 'cancelled' or raw_status == 'anomaly' then
    local cur = tonumber(redis.call('ZSCORE', KEYS[3], ARGV[3]) or '0')
    local rk = redis.call('ZREVRANK', KEYS[3], ARGV[3])
    return {'ROUND_INACTIVE', cur, rk and (rk + 1) or 0, 0, 0, raw_status, state_rev, active_run, round_end_ms, settle_at_ms}
end

if now_ms < round_start_ms then
    return {'NOT_STARTED', 0, 0, 0, 0, raw_status, state_rev, active_run, round_end_ms, settle_at_ms}
end

if now_ms >= settle_at_ms then
    local cur = tonumber(redis.call('ZSCORE', KEYS[3], ARGV[3]) or '0')
    local rk = redis.call('ZREVRANK', KEYS[3], ARGV[3])
    return {'WINDOW_CLOSED', cur, rk and (rk + 1) or 0, 0, 0, 'settling', state_rev, active_run, round_end_ms, settle_at_ms}
end

if now_ms >= round_end_ms and (not is_final) then
    local cur = tonumber(redis.call('ZSCORE', KEYS[3], ARGV[3]) or '0')
    local rk = redis.call('ZREVRANK', KEYS[3], ARGV[3])
    return {'DRAINING_FINAL_ONLY', cur, rk and (rk + 1) or 0, 0, 0, 'draining', state_rev, active_run, round_end_ms, settle_at_ms}
end

if redis.call('SISMEMBER', KEYS[2], ARGV[3]) ~= 1 then
    return {'NOT_IN_ROSTER', 0, 0, 0, 0, raw_status, state_rev, active_run, round_end_ms, settle_at_ms}
end

local phase = now_ms >= round_end_ms and 'draining' or 'running'

if redis.call('SISMEMBER', KEYS[6], ARGV[3]) == 1 then
    local locked = tonumber(redis.call('HGET', KEYS[5], ARGV[3]) or redis.call('ZSCORE', KEYS[3], ARGV[3]) or '0')
    local rk = redis.call('ZREVRANK', KEYS[3], ARGV[3])
    return {'OK', locked, rk and (rk + 1) or 0, 1, 1, phase, state_rev, active_run, round_end_ms, settle_at_ms}
end

local cur_rank = tonumber(redis.call('ZSCORE', KEYS[3], ARGV[3]) or '0')
local prev = redis.call('HGET', KEYS[4], ARGV[3])
local has_prev = prev ~= false and prev ~= nil
local last_ms, last_cnt = round_start_ms, cur_rank
if has_prev then
    local sep = string.find(prev, ':')
    if sep then
        last_ms = tonumber(string.sub(prev, 1, sep - 1)) or round_start_ms
        last_cnt = math.max(cur_rank, tonumber(string.sub(prev, sep + 1)) or cur_rank)
    end
end

local req_cnt = math.max(0, tonumber(ARGV[4]) or 0)
local raw_max_cps = tonumber(ARGV[7])
local accepted = last_cnt

if raw_max_cps ~= nil and raw_max_cps <= 0 then
    -- max_cps <= 0 表示无速率上限（用于 heartbeat_stop 等服务端已校验单次定格分）
    if req_cnt > last_cnt then
        local eff_now = math.min(now_ms, round_end_ms)
        accepted = req_cnt
        redis.call('HSET', KEYS[4], ARGV[3], tostring(eff_now) .. ':' .. tostring(accepted))
    end
else
    local max_cps = math.max(1, raw_max_cps or 16)
    local hard_cap = duration_sec * max_cps
    if req_cnt > last_cnt then
        local eff_now = math.min(now_ms, round_end_ms)
        local elapsed_sec = math.max(0.2, (eff_now - round_start_ms) / 1000.0)
        local cumulative_cap = math.min(math.ceil(elapsed_sec * max_cps) + 2, hard_cap)
        if has_prev and eff_now <= last_ms and (not is_final) then
            accepted = last_cnt
        else
            local raw_dt = (eff_now - last_ms) / 1000.0
            local dt_sec = math.max(0.2, raw_dt)
            if is_final and dt_sec < 1.5 then
                -- 终值包允许最多 1.5s 队列抖动宽限（仍受累计时长上限 cumulative_cap 与 hard_cap 双重卡控），
                -- 防止普通上报排队晚到接近 round_end_ms 时误杀合法尾段摇动
                dt_sec = math.min(1.5, elapsed_sec)
            end
            local max_delta = math.ceil(dt_sec * max_cps) + 2
            accepted = math.min(req_cnt, last_cnt + max_delta, cumulative_cap, hard_cap)
            redis.call('HSET', KEYS[4], ARGV[3], tostring(eff_now) .. ':' .. tostring(accepted))
        end
    end
end

accepted = math.max(cur_rank, accepted)
redis.call('ZADD', KEYS[3], accepted, ARGV[3])
redis.call('EXPIRE', KEYS[3], 86400)
redis.call('EXPIRE', KEYS[4], 7200)

local final_ack = 0
if is_final then
    redis.call('HSET', KEYS[5], ARGV[3], tostring(accepted))
    redis.call('EXPIRE', KEYS[5], 86400)
    redis.call('SADD', KEYS[6], ARGV[3])
    redis.call('EXPIRE', KEYS[6], 86400)
    final_ack = 1
end

local rk = redis.call('ZREVRANK', KEYS[3], ARGV[3])
local gap = 0
if rk and rk > 0 then
    local leader = redis.call('ZREVRANGE', KEYS[3], rk - 1, rk - 1, 'WITHSCORES')
    gap = math.max(0, tonumber(leader[2]) - accepted)
end
return {'OK', accepted, rk and (rk + 1) or 0, final_ack, 0, phase, state_rev, active_run, round_end_ms, settle_at_ms, gap}
LUA;

    private const LUA_FREEZE_RUN = <<<'LUA'
-- KEYS: [1]=meta [2]=alive_marker [3]=roster [4]=rank [5]=frozen_rank [6]=final_scores [7]=final_ack
-- ARGV: [1]=round_id [2]=run_instance_id [3]=now_ms [4]=expected_joined_count
local active_round = redis.call('HGET', KEYS[1], 'active_round_id')
local active_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
if active_round ~= ARGV[1] or active_run ~= ARGV[2] then
    return {'RUN_INSTANCE_MISMATCH', 0, 0, 0, 0}
end
local cur_status = redis.call('HGET', KEYS[1], 'status') or 'waiting'
if cur_status == 'finished' or cur_status == 'cancelled' or cur_status == 'anomaly' then
    return {'TERMINAL_STATUS_' .. string.upper(cur_status), 0, 0, 0, 0, 0}
end
local settle_at_ms = tonumber(redis.call('HGET', KEYS[1], 'settle_at_ms') or '0')
if tonumber(ARGV[3]) < settle_at_ms then
    return {'SETTLE_WINDOW_NOT_REACHED', 0, 0, 0, 0}
end

redis.call('HSET', KEYS[1], 'status', 'settling')
redis.call('EXPIRE', KEYS[1], 86400)

if redis.call('EXISTS', KEYS[5]) == 0 then
    if redis.call('EXISTS', KEYS[4]) == 1 then
        redis.call('ZUNIONSTORE', KEYS[5], 1, KEYS[4])
        redis.call('EXPIRE', KEYS[5], 86400)
    end
end

local meta_joined = tonumber(redis.call('HGET', KEYS[1], 'joined_count') or '0')
local required_count = math.max(tonumber(ARGV[4]) or 0, meta_joined)
local roster_exists = redis.call('EXISTS', KEYS[3]) == 1
local roster_count = tonumber(redis.call('SCARD', KEYS[3]) or '0')
local frozen_count = tonumber(redis.call('ZCARD', KEYS[5]) or '0')
local final_ack_count = tonumber(redis.call('SCARD', KEYS[7]) or '0')
local final_scores_count = tonumber(redis.call('HLEN', KEYS[6]) or '0')

-- 核验 1：alive_marker 必存在且归属当前 round_id（严禁跨轮复用实例 ID）
local alive_owner = redis.call('GET', KEYS[2])
if alive_owner == false then
    return {'ALIVE_MARKER_MISSING', roster_count, frozen_count, final_ack_count, 0, 0}
end
if alive_owner ~= ARGV[1] then
    return {'RUN_ROUND_MISMATCH', roster_count, frozen_count, final_ack_count, 0, 0}
end

-- 核验 2：花名册键缺失或截断
if required_count > 0 and ((not roster_exists) or roster_count < required_count) then
    return {'ROSTER_MISSING_OR_TRUNCATED', roster_count, frozen_count, final_ack_count, 0, 0}
end

-- 核验 2b：冻结榜人数与花名册人数严格一致且不低于权威入场数
if frozen_count < math.max(required_count, roster_count) then
    return {'RANK_COUNT_UNDERFLOW', roster_count, frozen_count, final_ack_count, 0, 0}
end
if frozen_count > roster_count then
    return {'RANK_EXTRA_MEMBER', roster_count, frozen_count, final_ack_count, 0, 0}
end

-- 核验 3：roster 与 frozen_rank 成员双向完全一致
local roster_members = redis.call('SMEMBERS', KEYS[3])
local missing_roster = 0
for i = 1, #roster_members do
    if redis.call('ZSCORE', KEYS[5], roster_members[i]) == false then
        missing_roster = missing_roster + 1
    end
end
if missing_roster > 0 then
    return {'ROSTER_MEMBER_MISSING', roster_count, frozen_count, final_ack_count, missing_roster, 0}
end
local frozen_members = redis.call('ZRANGE', KEYS[5], 0, -1)
for i = 1, #frozen_members do
    if redis.call('SISMEMBER', KEYS[3], frozen_members[i]) ~= 1 then
        return {'RANK_EXTRA_MEMBER', roster_count, frozen_count, final_ack_count, 0, 0}
    end
end

-- 核验 4：final_ack 与 final_scores 双向完全一致且冻结分数严格相等（==）
if final_ack_count ~= final_scores_count then
    local err_code = final_ack_count > final_scores_count and 'FINAL_SCORES_MIRROR_MISSING' or 'FINAL_ACK_SET_MISSING_OR_MISMATCH'
    return {err_code, roster_count, frozen_count, final_ack_count, 0, 0}
end

local ack_members = redis.call('SMEMBERS', KEYS[7])
local mismatch = 0
for i = 1, #ack_members do
    local m = ack_members[i]
    local ack_s = redis.call('HGET', KEYS[6], m)
    if ack_s == false then
        return {'FINAL_SCORES_MIRROR_MISSING', roster_count, frozen_count, final_ack_count, 0, 0}
    end
    local f_s = redis.call('ZSCORE', KEYS[5], m)
    if f_s == false or (tonumber(f_s) or 0) ~= (tonumber(ack_s) or 0) then
        mismatch = mismatch + 1
    end
end

local finals = redis.call('HGETALL', KEYS[6])
for i = 1, #finals, 2 do
    local member = finals[i]
    if redis.call('SISMEMBER', KEYS[7], member) ~= 1 then
        return {'FINAL_ACK_SET_MISSING_OR_MISMATCH', roster_count, frozen_count, final_ack_count, 0, 0}
    end
    local ack_score = tonumber(finals[i + 1]) or 0
    local f_score = redis.call('ZSCORE', KEYS[5], member)
    if f_score == false or (tonumber(f_score) or 0) ~= ack_score then
        mismatch = mismatch + 1
    end
end
if mismatch > 0 then
    return {'FINAL_SCORE_MISMATCH', roster_count, frozen_count, final_ack_count, 0, mismatch}
end

return {'OK', roster_count, frozen_count, final_ack_count, 0, 0}
LUA;

    private const LUA_WRITE_ROOM_META_GUARDED = <<<'LUA'
-- KEYS: [1]=meta
-- ARGV: [1]=incoming_rev [2]=incoming_round_id [3]=incoming_run_id [4]=incoming_status
--       [5]=allow_same_rev_repair [6]=ttl_sec [7]=meta_json
local inc_rev = tonumber(ARGV[1]) or 0
local inc_round = ARGV[2] or ''
local inc_run = ARGV[3] or ''
local inc_status = ARGV[4] or ''
local allow_same = tonumber(ARGV[5]) == 1
local ttl_sec = math.max(1, tonumber(ARGV[6]) or 86400)

local exists = redis.call('EXISTS', KEYS[1]) == 1
if exists then
    local cur_rev = tonumber(redis.call('HGET', KEYS[1], 'state_rev') or '0')
    local cur_round = redis.call('HGET', KEYS[1], 'active_round_id') or ''
    local cur_run = redis.call('HGET', KEYS[1], 'active_run_instance_id') or ''
    local cur_status = redis.call('HGET', KEYS[1], 'status') or ''

    if inc_rev < cur_rev then
        return {0, 'STALE_REV_REJECTED', cur_rev}
    end
    if inc_rev == cur_rev then
        if not allow_same then
            return {0, 'SAME_REV_REJECTED', cur_rev}
        end
        if cur_round ~= inc_round or cur_run ~= inc_run or cur_status ~= inc_status then
            return {0, 'SAME_REV_STATE_MISMATCH', cur_rev}
        end
    end
end

local meta = cjson.decode(ARGV[7])
redis.call('DEL', KEYS[1])
for k, v in pairs(meta) do
    redis.call('HSET', KEYS[1], k, tostring(v))
end
redis.call('EXPIRE', KEYS[1], ttl_sec)
return {1, 'OK', inc_rev}
LUA;

    private const LUA_RELEASE_LOCK = <<<'LUA'
-- KEYS: [1]=lock_key
-- ARGV: [1]=owner_token
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const LUA_NEXT_GUEST_SEQ = <<<'LUA'
-- KEYS: [1]=guest_seq_key
-- ARGV: [1]=db_max_seq [2]=ttl_sec
local db_max = tonumber(ARGV[1]) or 0
local ttl_sec = math.max(60, tonumber(ARGV[2]) or 86400)
local cur = tonumber(redis.call('GET', KEYS[1]) or '0') or 0
if cur < db_max then
    cur = db_max
    redis.call('SET', KEYS[1], tostring(cur))
end
local next_val = tonumber(redis.call('INCR', KEYS[1])) or (cur + 1)
redis.call('EXPIRE', KEYS[1], ttl_sec)
return next_val
LUA;

    public function __construct(\Redis $redis)
    {
        $this->redis = $redis;
    }

    private function ns(int $configId, bool $isRehearsal): string
    {
        return 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live');
    }

    public function getRoomMeta(int $configId, bool $isRehearsal): ?array
    {
        $raw = $this->redis->hGetAll($this->ns($configId, $isRehearsal) . ':meta');
        if (!is_array($raw) || empty($raw)) {
            return null;
        }
        return $this->hydrateMetaTypes($raw);
    }

    public function writeRoomMetaGuarded(
        int $configId,
        bool $isRehearsal,
        array $meta,
        bool $allowSameRevRepair = false,
        int $ttlSec = 86400
    ): array {
        $key = $this->ns($configId, $isRehearsal) . ':meta';
        $payload = [];
        foreach ($meta as $k => $v) {
            if (is_array($v)) {
                $payload[(string)$k] = (string)json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif (is_bool($v)) {
                $payload[(string)$k] = $v ? '1' : '0';
            } else {
                $payload[(string)$k] = (string)$v;
            }
        }
        $incRev = max(1, (int)($meta['state_rev'] ?? 1));
        $payload['state_rev'] = (string)$incRev;

        $res = $this->redis->eval(
            self::LUA_WRITE_ROOM_META_GUARDED,
            [
                $key,
                (string)$incRev,
                (string)($meta['active_round_id'] ?? ''),
                (string)($meta['active_run_instance_id'] ?? ''),
                (string)($meta['status'] ?? ''),
                $allowSameRevRepair ? '1' : '0',
                (string)max(1, $ttlSec),
                json_encode($payload, JSON_UNESCAPED_UNICODE),
            ],
            1
        );

        return [
            'written' => (int)($res[0] ?? 0) === 1,
            'code' => (string)($res[1] ?? 'WRITE_FAILED'),
            'current_rev' => (int)($res[2] ?? $incRev),
        ];
    }

    public function acquireLock(string $lockKey, int $ttlSec = 5): ?string
    {
        $token = bin2hex(random_bytes(8));
        $ok = (bool)$this->redis->set($lockKey, $token, ['nx', 'ex' => max(1, $ttlSec)]);
        return $ok ? $token : null;
    }

    public function releaseLock(string $lockKey, string $ownerToken): bool
    {
        if ($ownerToken === '') {
            return false;
        }
        $res = (int)$this->redis->eval(self::LUA_RELEASE_LOCK, [$lockKey, $ownerToken], 1);
        return $res === 1;
    }

    public function joinRoundAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $openid,
        int $nowMs,
        int $maxPlayers = 0,
        int $globalMaxActivePlayers = 0,
        int $globalWindowMs = 1800000
    ): array {
        $ns = $this->ns($configId, $isRehearsal);
        $res = $this->redis->eval(
            self::LUA_JOIN_ROUND,
            [
                $ns . ':meta',
                $ns . ':round:' . $roundId . ':joined',
                self::GLOBAL_ACTIVE_PLAYERS_KEY,
                $ns,
                (string)$roundId,
                $openid,
                (string)$nowMs,
                (string)max(0, $maxPlayers),
                (string)max(0, $globalMaxActivePlayers),
                (string)max(0, $globalWindowMs),
            ],
            3
        );
        return [
            'joined' => (int)($res[0] ?? 0) === 1,
            'admitted_to_current_run' => (int)($res[1] ?? 0) === 1,
            'code' => (string)($res[2] ?? 'ERROR'),
            'phase' => (string)($res[3] ?? 'waiting'),
            'run_instance_id' => (string)($res[4] ?? ''),
            'joined_count' => (int)($res[5] ?? 0),
        ];
    }

    public function casStartRunOnce(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        int $nowMs,
        array $nextMeta,
        int $ttlSec = 86400
    ): array {
        $ns = $this->ns($configId, $isRehearsal);
        $baseRev = (int)($nextMeta['base_state_rev'] ?? 1);
        $serializedMeta = [];
        foreach ($nextMeta as $k => $v) {
            if (is_array($v)) {
                $serializedMeta[(string)$k] = (string)json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif (is_bool($v)) {
                $serializedMeta[(string)$k] = $v ? '1' : '0';
            } else {
                $serializedMeta[(string)$k] = $v;
            }
        }
        $res = $this->redis->eval(
            self::LUA_CAS_START_RUN,
            [
                $ns . ':meta',
                $ns . ':run:' . $runInstanceId . ':init_done',
                $ns . ':round:' . $roundId . ':joined',
                $ns . ':run:' . $runInstanceId . ':roster',
                $ns . ':run:' . $runInstanceId . ':rank',
                $ns . ':run:' . $runInstanceId . ':alive_marker',
                (string)$expectedStateRev,
                (string)$nowMs,
                (string)$ttlSec,
                json_encode($serializedMeta, JSON_UNESCAPED_UNICODE),
                (string)$baseRev,
                (string)$roundId,
                $runInstanceId,
            ],
            6
        );
        $ok = (int)($res[0] ?? 0) === 1;
        $code = (string)($res[1] ?? 'ERROR');
        $joinedCount = (int)($res[2] ?? 0);
        $stateRev = (int)($res[3] ?? $baseRev);
        $meta = $this->getRoomMeta($configId, $isRehearsal) ?? [];
        return [
            'ok' => $ok,
            'code' => $code,
            'initialized' => $ok,
            'joined_count' => $joinedCount,
            'state_rev' => $stateRev,
            'meta' => $meta,
        ];
    }

    public function activateStartRun(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $stateRev,
        int $joinedCount
    ): array {
        $res = $this->redis->eval(
            self::LUA_ACTIVATE_START_RUN,
            [
                $this->ns($configId, $isRehearsal) . ':meta',
                (string)$roundId,
                $runInstanceId,
                (string)$stateRev,
                (string)$joinedCount,
            ],
            1
        );
        return [
            'ok' => (int)($res[0] ?? 0) === 1,
            'code' => (string)($res[1] ?? 'ACTIVATION_FAILED'),
            'state_rev' => (int)($res[2] ?? 0),
        ];
    }

    public function reportScoreAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        string $openid,
        int $clientCount,
        int $nowMs,
        bool $isFinal,
        int $maxCps = 16
    ): array {
        $ns = $this->ns($configId, $isRehearsal);
        $res = $this->redis->eval(
            self::LUA_REPORT_SCORE,
            [
                $ns . ':meta',
                $ns . ':run:' . $runInstanceId . ':roster',
                $ns . ':run:' . $runInstanceId . ':rank',
                $ns . ':run:' . $runInstanceId . ':rate',
                $ns . ':run:' . $runInstanceId . ':final_scores',
                $ns . ':run:' . $runInstanceId . ':final_ack',
                (string)$roundId,
                $runInstanceId,
                $openid,
                (string)max(0, $clientCount),
                (string)$nowMs,
                $isFinal ? '1' : '0',
                (string)$maxCps,
            ],
            6
        );

        $code = (string)($res[0] ?? 'ERROR');
        return [
            'code' => $code,
            'accepted' => $code === 'OK',
            'confirmed_count' => (int)($res[1] ?? 0),
            'raw_rank' => (int)($res[2] ?? 0),
            'gap' => (int)($res[10] ?? 0),
            'final_ack' => (int)($res[3] ?? 0) === 1,
            'idempotent_replay' => (int)($res[4] ?? 0) === 1,
            'status' => (string)($res[5] ?? 'waiting'),
            'state_rev' => (int)($res[6] ?? 0),
            'run_instance_id' => (string)($res[7] ?? ''),
            'round_end_ms' => (int)($res[8] ?? 0),
            'settle_at_ms' => (int)($res[9] ?? 0),
            'server_now_ms' => $nowMs,
        ];
    }

    public function freezeRunAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $nowMs,
        int $expectedJoinedCount = 0
    ): array {
        $ns = $this->ns($configId, $isRehearsal);
        $frozenKey = $ns . ':run:' . $runInstanceId . ':frozen_rank';
        $finalAckKey = $ns . ':run:' . $runInstanceId . ':final_ack';
        $res = $this->redis->eval(
            self::LUA_FREEZE_RUN,
            [
                $ns . ':meta',
                $ns . ':run:' . $runInstanceId . ':alive_marker',
                $ns . ':run:' . $runInstanceId . ':roster',
                $ns . ':run:' . $runInstanceId . ':rank',
                $frozenKey,
                $ns . ':run:' . $runInstanceId . ':final_scores',
                $finalAckKey,
                (string)$roundId,
                $runInstanceId,
                (string)$nowMs,
                (string)$expectedJoinedCount,
            ],
            7
        );

        $code = (string)($res[0] ?? 'ERROR');
        $rosterCount = (int)($res[1] ?? 0);
        $frozenCount = (int)($res[2] ?? 0);
        $finalAckCount = (int)($res[3] ?? 0);
        $missingRoster = (int)($res[4] ?? 0);
        $regressedFinal = (int)($res[5] ?? 0);

        $rawScores = $this->redis->zRevRange($frozenKey, 0, -1, true);
        $scores = [];
        $activeShakerCount = 0;
        if (is_array($rawScores)) {
            foreach ($rawScores as $openid => $score) {
                $intScore = (int)round((float)$score);
                $scores[(string)$openid] = $intScore;
                if ($intScore > 0) {
                    $activeShakerCount++;
                }
            }
        }
        $ackedRaw = $this->redis->sMembers($finalAckKey);
        $finalAckedOpenids = is_array($ackedRaw) ? array_map('strval', $ackedRaw) : [];

        // P0-2：Lua 冻结后 PHP 读回数量二次校验，防两次往返间缓存丢失
        if ($code === 'OK'
            && (count($scores) !== $frozenCount || count($scores) !== $rosterCount || count($finalAckedOpenids) !== $finalAckCount)
        ) {
            $code = 'FROZEN_READBACK_MISMATCH';
        }

        return [
            'ok' => $code === 'OK',
            'anomaly_reason' => $code === 'OK' ? '' : $code,
            'scores' => $scores,
            'final_acked_openids' => $finalAckedOpenids,
            'roster_count' => $rosterCount,
            'active_shaker_count' => $activeShakerCount,
            'final_ack_count' => $finalAckCount,
            'missing_roster_count' => $missingRoster,
            'regressed_final_count' => $regressedFinal,
        ];
    }

    public function isRunDataIntact(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedJoinedCount
    ): bool {
        if ($runInstanceId === '' || $roundId <= 0) {
            return false;
        }
        $ns = $this->ns($configId, $isRehearsal);
        $aliveOwner = $this->redis->get($ns . ':run:' . $runInstanceId . ':alive_marker');
        if (!is_string($aliveOwner) || $aliveOwner !== (string)$roundId) {
            return false;
        }
        $rosterCnt = (int)$this->redis->sCard($ns . ':run:' . $runInstanceId . ':roster');
        $rankCnt = (int)$this->redis->zCard($ns . ':run:' . $runInstanceId . ':rank');
        if ($rosterCnt !== $rankCnt) {
            return false;
        }
        if ($expectedJoinedCount > 0 && $rosterCnt < $expectedJoinedCount) {
            return false;
        }
        return true;
    }

    public function getTopScores(int $configId, bool $isRehearsal, string $runInstanceId, int $limit = 10): array
    {
        $rankKey = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':rank';
        $raw = $this->redis->zRevRange($rankKey, 0, max(0, $limit - 1), true);
        $list = [];
        $rank = 0;
        if (is_array($raw)) {
            foreach ($raw as $openid => $score) {
                $rank++;
                $list[] = ['openid' => (string)$openid, 'score' => (int)round((float)$score), 'raw_rank' => $rank];
            }
        }
        return $list;
    }

    public function getPlayerRunState(int $configId, bool $isRehearsal, string $runInstanceId, string $openid): array
    {
        $ns = $this->ns($configId, $isRehearsal);
        $inRoster = (bool)$this->redis->sIsMember($ns . ':run:' . $runInstanceId . ':roster', $openid);
        $score = $this->redis->zScore($ns . ':run:' . $runInstanceId . ':rank', $openid);
        $rank = $this->redis->zRevRank($ns . ':run:' . $runInstanceId . ':rank', $openid);
        $finalAck = (bool)$this->redis->sIsMember($ns . ':run:' . $runInstanceId . ':final_ack', $openid);
        return [
            'gap' => $rank > 0 ? max(0, (int)current($this->redis->zRevRange($ns . ':run:' . $runInstanceId . ':rank', $rank - 1, $rank - 1, true) ?: [0]) - (int)$score) : 0,
            'in_roster' => $inRoster,
            'confirmed_count' => $score === false ? 0 : (int)round((float)$score),
            'raw_rank' => $rank === false ? 0 : ((int)$rank + 1),
            'final_ack' => $finalAck,
        ];
    }

    public function waitingRoster(int $id, bool $mode, int $roundId): array
    {
        $key = $this->ns($id, $mode) . ':round:' . $roundId . ':joined';
        return array_map('strval', $this->redis->zRange($key, 0, -1) ?: []);
    }

    public function roster(int $id, bool $mode, string $run): array
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':roster';
        return array_map('strval', $this->redis->sMembers($key) ?: []);
    }

    public function playerDetail(int $id, bool $mode, string $run, string $oid): array
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':player_detail';
        return json_decode((string)$this->redis->hGet($key, $oid), true) ?: [];
    }

    public function light(int $id, bool $mode, string $run, string $oid): int
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':player_detail';
        return (int)$this->redis->eval(<<<'LUA'
if ARGV[1] == '' then
    redis.call('SETEX', KEYS[2], 86400, 1)
elseif redis.call('EXISTS', KEYS[2]) == 1 or redis.call('SISMEMBER', KEYS[3], ARGV[1]) == 0 then
    return -1
else
    redis.call('HSETNX', KEYS[1], ARGV[1], '{"sent":true}')
    redis.call('EXPIRE', KEYS[1], 86400)
end
return redis.call('HLEN', KEYS[1])
LUA, [$key, $key . ':sealed', $this->ns($id, $mode) . ':run:' . $run . ':roster', $oid], 3);
    }

    public function recordRainCombo(int $id, bool $mode, string $run, int $combo): void
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':game_state';
        $this->redis->eval(<<<'LUA'
local current = cjson.decode(redis.call('GET', KEYS[1]) or '{}')
if (current.max_combo or 0) < tonumber(ARGV[1]) then
    current.max_combo = tonumber(ARGV[1])
    redis.call('SETEX', KEYS[1], 86400, cjson.encode(current))
end
return 1
LUA, [$key, $combo], 1);
    }

    public function detailCount(int $id, bool $mode, string $run): int
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':player_detail';
        return (int)$this->redis->hLen($key);
    }

    public function getJoinedCount(int $configId, bool $isRehearsal, int $roundId): int
    {
        return (int)$this->redis->zCard($this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':joined');
    }

    public function isJoinedWaiting(int $configId, bool $isRehearsal, int $roundId, string $openid): bool
    {
        if ($roundId <= 0 || trim($openid) === '') {
            return false;
        }
        return $this->redis->zScore($this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':joined', $openid) !== false;
    }

    public function saveFinishedCache(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        ?array $metaIfAllowed,
        bool $allowWriteMeta,
        array $finalSnapshot,
        array $playerResults,
        array $newWinnerOpenids,
        int $ttlSec = 86400
    ): array {
        $ns = $this->ns($configId, $isRehearsal);
        $snapKey = $ns . ':round:' . $roundId . ':final_snapshot';
        $snapOk = (bool)$this->redis->setEx($snapKey, $ttlSec, json_encode($finalSnapshot, JSON_UNESCAPED_UNICODE));

        $playersKey = $ns . ':round:' . $roundId . ':final_players';
        $encoded = [
            self::FINAL_PLAYERS_SENTINEL => '1',
            self::FINAL_PLAYERS_COUNT_FIELD => (string)count($playerResults),
        ];
        foreach ($playerResults as $oid => $info) {
            $encoded[(string)$oid] = json_encode($info, JSON_UNESCAPED_UNICODE);
        }
        $this->redis->del($playersKey);
        $hmsetOk = (bool)$this->redis->hMSet($playersKey, $encoded);
        $expirePlayersOk = $hmsetOk && (bool)$this->redis->expire($playersKey, $ttlSec);
        $playersOk = $hmsetOk && $expirePlayersOk;

        $winnersOk = true;
        if (!empty($newWinnerOpenids)) {
            $winKey = $ns . ':winners_history';
            $saddRes = $this->redis->sAdd($winKey, ...$newWinnerOpenids);
            $winnersOk = ($saddRes !== false) && (bool)$this->redis->expire($winKey, $ttlSec);
        }

        $metaWritten = true;
        $metaCode = 'META_SKIPPED';
        if ($allowWriteMeta && $metaIfAllowed !== null) {
            $metaRes = $this->writeRoomMetaGuarded($configId, $isRehearsal, $metaIfAllowed, true, $ttlSec);
            $metaWritten = (bool)$metaRes['written'];
            $metaCode = (string)$metaRes['code'];
        }

        $allOk = $snapOk && $playersOk && $winnersOk && (!$allowWriteMeta || $metaWritten);
        return [
            'ok' => $allOk,
            'snapshot_written' => $snapOk,
            'players_written' => $playersOk,
            'meta_written' => $metaWritten,
            'code' => !$snapOk ? 'SNAPSHOT_WRITE_FAILED' : (!$playersOk ? 'PLAYERS_WRITE_FAILED' : (!$winnersOk ? 'WINNERS_WRITE_FAILED' : $metaCode)),
        ];
    }

    public function getFinishedSnapshot(int $configId, bool $isRehearsal, int $roundId): ?array
    {
        $raw = $this->redis->get($this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_snapshot');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return WeddingShakeEngine::visibleDraw($this, $configId, $isRehearsal, is_array($decoded) ? $decoded : null);
    }

    public function getFinishedPlayerLookup(int $configId, bool $isRehearsal, int $roundId, string $openid): array
    {
        $playersKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_players';
        $vals = $this->redis->hMGet($playersKey, [self::FINAL_PLAYERS_SENTINEL, self::FINAL_PLAYERS_COUNT_FIELD, $openid]);
        if (!is_array($vals) || ($vals[self::FINAL_PLAYERS_SENTINEL] ?? false) === false || ($vals[self::FINAL_PLAYERS_COUNT_FIELD] ?? false) === false) {
            return ['cache_ready' => false, 'participated' => false, 'result' => null];
        }
        // P0-3：校验 HLEN 必须严格等于 expected_count + 2（防单条冠军记录缺失误判未参赛）
        $expectedCount = (int)$vals[self::FINAL_PLAYERS_COUNT_FIELD];
        $actualLen = (int)$this->redis->hLen($playersKey);
        if ($actualLen !== ($expectedCount + 2)) {
            return ['cache_ready' => false, 'participated' => false, 'result' => null];
        }
        $raw = $vals[$openid] ?? false;
        if (!is_string($raw) || $raw === '') {
            return ['cache_ready' => true, 'participated' => false, 'result' => null];
        }
        $decoded = json_decode($raw, true);
        return [
            'cache_ready' => true,
            'participated' => is_array($decoded),
            'result' => is_array($decoded) ? WeddingShakeEngine::visiblePlayer($this, $configId, $isRehearsal, $roundId, $decoded) : null,
        ];
    }

    public function releaseGlobalActivePlayers(int $configId, bool $isRehearsal, array $openids = []): void
    {
        $ns = $this->ns($configId, $isRehearsal);
        if (!empty($openids)) {
            foreach (array_chunk($openids, 200) as $chunk) {
                $members = array_map(static fn (string $oid): string => $ns . ':' . $oid, $chunk);
                $this->redis->zRem(self::GLOBAL_ACTIVE_PLAYERS_KEY, ...$members);
            }
            return;
        }
        $it = null;
        while (($members = $this->redis->zScan(self::GLOBAL_ACTIVE_PLAYERS_KEY, $it, $ns . ':*', 200)) !== false) {
            $memberNames = is_array($members) ? array_keys($members) : [];
            if (!empty($memberNames)) {
                $this->redis->zRem(self::GLOBAL_ACTIVE_PLAYERS_KEY, ...array_values($memberNames));
            }
        }
    }

    public function clearRehearsalNamespace(int $configId): void
    {
        $pattern = $this->ns($configId, true) . '*';
        $it = null;
        while (($keys = $this->redis->scan($it, $pattern, 200)) !== false) {
            if (!empty($keys)) {
                $this->redis->del($keys);
            }
        }
        $this->releaseGlobalActivePlayers($configId, true, []);
    }

    public function shouldSyncWaitingJoinedCountToDb(int $configId, bool $isRehearsal, int $roundId, int $throttleMs = 500): bool
    {
        $key = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':waiting_db_sync';
        return (bool)$this->redis->set($key, '1', ['nx', 'px' => max(100, $throttleMs)]);
    }

    public function upsertGuestProfile(
        int $configId,
        bool $isRehearsal,
        string $openid,
        array $profile,
        int $ttlSec = 86400
    ): void {
        $openid = trim($openid);
        if ($configId <= 0 || $openid === '') {
            return;
        }
        $key = $this->ns($configId, $isRehearsal) . ':profiles';
        $encoded = json_encode([
            'guest_key' => (string)($profile['guest_key'] ?? ''),
            'seq_no' => (int)($profile['seq_no'] ?? 0),
            'display_nickname' => (string)($profile['display_nickname'] ?? '幸运宾客'),
            'display_avatar' => (string)($profile['display_avatar'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);
        if (is_string($encoded)) {
            $this->redis->hSet($key, $openid, $encoded);
            $this->redis->expire($key, max(60, $ttlSec));
        }
    }

    public function getGuestProfiles(int $configId, bool $isRehearsal, array $openids): array
    {
        $clean = array_values(array_unique(array_filter(array_map('strval', $openids), static fn (string $v): bool => trim($v) !== '')));
        if ($configId <= 0 || empty($clean)) {
            return [];
        }
        $key = $this->ns($configId, $isRehearsal) . ':profiles';
        $raw = $this->redis->hMGet($key, $clean);
        if (!is_array($raw)) {
            return [];
        }
        $result = [];
        foreach ($raw as $oid => $json) {
            if (!is_string($json) || $json === '') {
                continue;
            }
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $result[(string)$oid] = $decoded;
            }
        }
        return $result;
    }

    public function setRoomScreenScene(int $configId, bool $isRehearsal, string $scene, int $ttlSec = 86400): void
    {
        $scene = trim($scene);
        if ($configId <= 0 || $scene === '') {
            return;
        }
        $key = $this->ns($configId, $isRehearsal) . ':screen_scene';
        $this->redis->setEx($key, max(60, $ttlSec), $scene);
    }

    public function getRoomScreenScene(int $configId, bool $isRehearsal): ?string
    {
        if ($configId <= 0) {
            return null;
        }
        $val = $this->redis->get($this->ns($configId, $isRehearsal) . ':screen_scene');
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    public function reportWorkerOnlineGuests(
        int $configId,
        bool $isRehearsal,
        string $workerTag,
        int $count,
        int $ttlSec = 10
    ): void {
        $workerTag = trim($workerTag);
        if ($configId <= 0 || $workerTag === '') {
            return;
        }
        $key = $this->ns($configId, $isRehearsal) . ':ws_online';
        $count = max(0, $count);
        if ($count === 0) {
            $this->redis->hDel($key, $workerTag);
            return;
        }
        $this->redis->hSet($key, $workerTag, $count . ':' . time());
        $this->redis->expire($key, max(5, $ttlSec * 2));
    }

    public function getRoomOnlineGuests(int $configId, bool $isRehearsal, int $fallbackCount = 0): int
    {
        if ($configId <= 0) {
            return max(0, $fallbackCount);
        }
        $key = $this->ns($configId, $isRehearsal) . ':ws_online';
        $all = $this->redis->hGetAll($key);
        if (!is_array($all) || empty($all)) {
            return max(0, $fallbackCount);
        }
        $now = time();
        $total = 0;
        $staleFields = [];
        foreach ($all as $field => $val) {
            $parts = explode(':', (string)$val, 2);
            $cnt = max(0, (int)($parts[0] ?? 0));
            $ts = (int)($parts[1] ?? 0);
            if ($ts > 0 && ($now - $ts) <= 12) {
                $total += $cnt;
            } else {
                $staleFields[] = (string)$field;
            }
        }
        if (!empty($staleFields)) {
            $this->redis->hDel($key, ...$staleFields);
        }
        return max($total, max(0, $fallbackCount));
    }

    public function nextGuestSeqNo(int $configId, bool $isRehearsal, int $dbMaxSeqNo = 0): int
    {
        $key = $this->ns($configId, $isRehearsal) . ':guest_seq';
        $val = (int)$this->redis->eval(
            self::LUA_NEXT_GUEST_SEQ,
            [$key, (string)max(0, $dbMaxSeqNo), '86400'],
            1
        );
        return max($dbMaxSeqNo + 1, $val);
    }

    public function setGameState(
        int $configId,
        bool $isRehearsal,
        string $runInstanceId,
        array $state,
        int $ttlSec = 86400
    ): bool {
        $runInstanceId = trim($runInstanceId);
        if ($configId <= 0 || $runInstanceId === '') {
            return false;
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':game_state';
        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return false;
        }
        return (bool)$this->redis->setEx($key, max(60, $ttlSec), $encoded);
    }

    public function getGameState(int $configId, bool $isRehearsal, string $runInstanceId): ?array
    {
        $runInstanceId = trim($runInstanceId);
        if ($configId <= 0 || $runInstanceId === '') {
            return null;
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':game_state';
        $raw = $this->redis->get($key);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function setPlayerDetail(
        int $configId,
        bool $isRehearsal,
        string $runInstanceId,
        string $openid,
        array $detail,
        bool $onlyIfAbsent = false,
        int $ttlSec = 86400
    ): bool {
        $runInstanceId = trim($runInstanceId);
        $openid = trim($openid);
        if ($configId <= 0 || $runInstanceId === '' || $openid === '') {
            return false;
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':player_detail';
        $encoded = json_encode($detail, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return false;
        }
        if ($onlyIfAbsent) {
            $written = (bool)$this->redis->hSetNx($key, $openid, $encoded);
            if ($written) {
                $this->redis->expire($key, max(60, $ttlSec));
            }
            return $written;
        }
        $res = $this->redis->hSet($key, $openid, $encoded);
        if ($res === false) {
            return false;
        }
        $this->redis->expire($key, max(60, $ttlSec));
        return true;
    }

    public function getAllPlayerDetails(int $configId, bool $isRehearsal, string $runInstanceId): array
    {
        $runInstanceId = trim($runInstanceId);
        if ($configId <= 0 || $runInstanceId === '') {
            return [];
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':player_detail';
        $raw = $this->redis->hGetAll($key);
        if (!is_array($raw) || empty($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $oid => $json) {
            if (!is_string($json) || $json === '') {
                continue;
            }
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $out[(string)$oid] = $decoded;
            }
        }
        return $out;
    }

    private function hydrateMetaTypes(array $raw): array
    {
        $intFields = [
            'active_round_id', 'state_rev', 'duration_sec', 'winner_limit', 'allow_repeat_winner',
            'prepare_start_ms', 'countdown_start_ms', 'round_start_ms', 'round_end_ms', 'settle_at_ms',
            'joined_count', 'is_rehearsal', 'is_untimed',
        ];
        foreach ($intFields as $field) {
            if (isset($raw[$field])) {
                $raw[$field] = (int)$raw[$field];
            }
        }
        if (isset($raw['game_config']) && is_string($raw['game_config'])) {
            $decodedCfg = json_decode($raw['game_config'], true);
            $raw['game_config'] = is_array($decodedCfg) ? $decodedCfg : [];
        }
        return $raw;
    }
}
