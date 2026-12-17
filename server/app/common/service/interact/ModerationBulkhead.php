<?php
declare(strict_types=1);

namespace app\common\service\interact;

/**
 * 全局共享的微信文本审核并发舱壁（Bulkhead）。
 *
 * 设计口径（已获审计批准方向）：
 * - 全部婚礼房间共享同一个并发上限（默认 12，支持按 6/8/12 对照压测）；
 * - 超过并发上限立即返回 degraded（不排队、不阻塞 PHP-FPM Worker），降级展示「幸运宾客{seq}」；
 * - 审核总超时预算严格 <= 600ms（含获取 access_token），超时或异常同样降级放行，绝不展示未过审原昵称；
 * - 槽位带短租约 TTL（3s），防止极端进程崩溃泄漏名额。
 */
class ModerationBulkhead
{
    private const GLOBAL_KEY = 'la:wshake:global:moderation_inflight';

    private const LUA_ACQUIRE = <<<'LUA'
-- KEYS[1]=global_inflight_zset
-- ARGV[1]=now_ms [2]=lease_ms [3]=limit [4]=token
local now_ms = tonumber(ARGV[1])
local lease_ms = tonumber(ARGV[2])
local limit = tonumber(ARGV[3])
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now_ms)
local active = tonumber(redis.call('ZCARD', KEYS[1]) or '0')
if active >= limit then
    return {0, active}
end
redis.call('ZADD', KEYS[1], now_ms + lease_ms, ARGV[4])
redis.call('EXPIRE', KEYS[1], 60)
return {1, active + 1}
LUA;

    private const LUA_RELEASE = <<<'LUA'
-- KEYS[1]=global_inflight_zset
-- ARGV[1]=token
return redis.call('ZREM', KEYS[1], ARGV[1])
LUA;

    private ?\Redis $redis;
    private int $limit;
    private int $timeoutMs;
    private int $leaseMs;
    /** @var array<string,int> 纯内存回退槽位 token => expire_ms */
    private static array $memorySlots = [];

    public function __construct(?\Redis $redis = null, int $limit = 12, int $timeoutMs = 600, int $leaseMs = 3000)
    {
        $this->redis = $redis;
        $this->limit = max(1, $limit);
        $this->timeoutMs = max(100, $timeoutMs);
        $this->leaseMs = max(1000, $leaseMs);
    }

    public function getLimit(): int
    {
        return $this->limit;
    }

    public function getTimeoutMs(): int
    {
        return $this->timeoutMs;
    }

    /**
     * 在全局并发舱壁保护下执行昵称审核。
     *
     * @param callable(int):array{check_status:string,reason?:string} $checker 接收剩余超时预算(ms)，返回 passed/risky/degraded
     * @return array{check_status:string,display_nickname:string,degraded:bool,reason:string,elapsed_ms:float,active_slots:int}
     */
    public function checkNicknameWithBulkhead(
        string $rawNickname,
        int $seqNo,
        callable $checker,
        ?int $nowMs = null
    ): array {
        $fallback = '幸运宾客' . str_pad((string)max(1, $seqNo), 3, '0', STR_PAD_LEFT);
        $clean = trim($rawNickname);
        if ($clean === '') {
            return [
                'check_status' => 'degraded',
                'display_nickname' => $fallback,
                'degraded' => true,
                'reason' => 'EMPTY_NICKNAME',
                'elapsed_ms' => 0.0,
                'active_slots' => 0,
            ];
        }

        $now = $nowMs ?? (int)round(microtime(true) * 1000);
        $token = $now . '_' . bin2hex(random_bytes(6));
        $acq = $this->acquireSlot($token, $now);

        if (!$acq['acquired']) {
            return [
                'check_status' => 'degraded',
                'display_nickname' => $fallback,
                'degraded' => true,
                'reason' => 'BULKHEAD_SATURATED',
                'elapsed_ms' => 0.0,
                'active_slots' => $acq['active'],
            ];
        }

        $t0 = microtime(true);
        try {
            $res = $checker($this->timeoutMs);
            $elapsedMs = (microtime(true) - $t0) * 1000.0;

            // 总耗时超过 600ms 硬预算一律按超时降级，绝不放行未确认昵称
            if ($elapsedMs > $this->timeoutMs) {
                return [
                    'check_status' => 'degraded',
                    'display_nickname' => $fallback,
                    'degraded' => true,
                    'reason' => 'TIMEOUT_EXCEEDED',
                    'elapsed_ms' => round($elapsedMs, 2),
                    'active_slots' => $acq['active'],
                ];
            }

            $status = (string)($res['check_status'] ?? 'degraded');
            if ($status === 'passed') {
                return [
                    'check_status' => 'passed',
                    'display_nickname' => $clean,
                    'degraded' => false,
                    'reason' => 'OK',
                    'elapsed_ms' => round($elapsedMs, 2),
                    'active_slots' => $acq['active'],
                ];
            }
            if ($status === 'risky') {
                return [
                    'check_status' => 'risky',
                    'display_nickname' => $fallback,
                    'degraded' => false,
                    'reason' => (string)($res['reason'] ?? 'RISKY_CONTENT'),
                    'elapsed_ms' => round($elapsedMs, 2),
                    'active_slots' => $acq['active'],
                ];
            }

            return [
                'check_status' => 'degraded',
                'display_nickname' => $fallback,
                'degraded' => true,
                'reason' => (string)($res['reason'] ?? 'SERVICE_DEGRADED'),
                'elapsed_ms' => round($elapsedMs, 2),
                'active_slots' => $acq['active'],
            ];
        } catch (\Throwable $e) {
            $elapsedMs = (microtime(true) - $t0) * 1000.0;
            return [
                'check_status' => 'degraded',
                'display_nickname' => $fallback,
                'degraded' => true,
                'reason' => 'CHECKER_EXCEPTION',
                'elapsed_ms' => round($elapsedMs, 2),
                'active_slots' => $acq['active'],
            ];
        } finally {
            $this->releaseSlot($token);
        }
    }

    /** @return array{acquired:bool,active:int} */
    public function acquireSlot(string $token, int $nowMs): array
    {
        if ($this->redis !== null) {
            $res = $this->redis->eval(
                self::LUA_ACQUIRE,
                [self::GLOBAL_KEY, (string)$nowMs, (string)$this->leaseMs, (string)$this->limit, $token],
                1
            );
            return [
                'acquired' => (int)($res[0] ?? 0) === 1,
                'active' => (int)($res[1] ?? 0),
            ];
        }

        foreach (self::$memorySlots as $k => $exp) {
            if ($exp <= $nowMs) {
                unset(self::$memorySlots[$k]);
            }
        }
        $active = count(self::$memorySlots);
        if ($active >= $this->limit) {
            return ['acquired' => false, 'active' => $active];
        }
        self::$memorySlots[$token] = $nowMs + $this->leaseMs;
        return ['acquired' => true, 'active' => $active + 1];
    }

    public function releaseSlot(string $token): void
    {
        if ($this->redis !== null) {
            $this->redis->eval(self::LUA_RELEASE, [self::GLOBAL_KEY, $token], 1);
            return;
        }
        unset(self::$memorySlots[$token]);
    }

    public static function resetMemorySlots(): void
    {
        self::$memorySlots = [];
    }
}
