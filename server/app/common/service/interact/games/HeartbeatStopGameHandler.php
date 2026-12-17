<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\ShakeStoreInterface;
use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\WeddingShakeEngine;

/**
 * G3 13.14 秒心动卡点处理器（盲表定格 + 600ms 服务端时钟防作弊校准 + 单次原子定格锁）。
 */
class HeartbeatStopGameHandler implements InteractGameHandlerInterface
{
    public const MAX_CLIENT_DRIFT_MS = 600;
    public const LOCKED_BROADCAST_THROTTLE_MS = 300;
    public const SCORE_BASE = 1000000;

    /** @var array<string,int> 无 Redis 连接时内存级 300ms 房间广播节流时间戳 */
    private static array $localThrottleMs = [];

    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_HEARTBEAT_STOP;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        if (!in_array($action, ['heartbeat_stop', 'stop'], true)) {
            throw new \RuntimeException('心动卡点不支持的宾客动作: ' . $action);
        }

        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $openid = trim((string)($ctx['openid'] ?? ''));
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        $redis = $rt['redis'] ?? null;

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return [
                'accepted' => false,
                'code' => 'ROOM_NOT_READY',
                'game_type' => $this->getGameType(),
                'server_now_ms' => $nowMs,
            ];
        }

        $activeRoundId = (int)($meta['active_round_id'] ?? 0);
        $activeRunId = (string)($meta['active_run_instance_id'] ?? '');
        $roundId = (int)($payload['round_id'] ?? ($ctx['round_id'] ?? $activeRoundId));
        if ($roundId <= 0) {
            $roundId = $activeRoundId;
        }
        $runInstanceId = trim((string)($payload['run_instance_id'] ?? ($ctx['run_instance_id'] ?? $activeRunId)));
        if ($runInstanceId === '') {
            $runInstanceId = $activeRunId;
        }

        if ($roundId !== $activeRoundId || $runInstanceId === '' || $runInstanceId !== $activeRunId) {
            return [
                'accepted' => false,
                'code' => 'STALE_INSTANCE',
                'game_type' => $this->getGameType(),
                'server_now_ms' => $nowMs,
            ];
        }

        $phase = WeddingShakeEngine::derivePhase($meta, $nowMs);
        $roundStartMs = (int)($meta['round_start_ms'] ?? 0);
        if (!in_array($phase, ['running', 'draining'], true) || $roundStartMs <= 0) {
            return [
                'accepted' => false,
                'code' => $phase === 'preparing' || $phase === 'countdown' ? 'NOT_STARTED' : 'ROUND_INACTIVE',
                'status' => $phase,
                'game_type' => $this->getGameType(),
                'server_now_ms' => $nowMs,
            ];
        }

        $playerState = $store->getPlayerRunState($configId, $isRehearsal, $runInstanceId, $openid);
        if (empty($playerState['in_roster'])) {
            return [
                'accepted' => false,
                'code' => 'NOT_IN_ROSTER',
                'status' => $phase,
                'game_type' => $this->getGameType(),
                'server_now_ms' => $nowMs,
            ];
        }

        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            InteractGameRegistry::GAME_HEARTBEAT_STOP,
            $meta['game_config'] ?? null
        );
        $targetMs = (int)($gameConfig['target_ms'] ?? 13140);

        $serverElapsedMs = max(0, $nowMs - $roundStartMs);
        $hasClientElapsed = array_key_exists('elapsed_ms', $payload)
            && $payload['elapsed_ms'] !== null
            && $payload['elapsed_ms'] !== '';
        $clientElapsedMs = $hasClientElapsed ? max(0, (int)$payload['elapsed_ms']) : $serverElapsedMs;
        $driftMs = abs($serverElapsedMs - $clientElapsedMs);
        $serverCalibrated = $driftMs > self::MAX_CLIENT_DRIFT_MS;
        $effectiveElapsedMs = $serverCalibrated ? $serverElapsedMs : $clientElapsedMs;

        $diffMs = abs($effectiveElapsedMs - $targetMs);
        $score = max(1, self::SCORE_BASE - $diffMs);
        $isPerfect = ($diffMs <= 20);

        $detail = [
            'elapsed_ms' => $effectiveElapsedMs,
            'target_ms' => $targetMs,
            'diff_ms' => $diffMs,
            'is_perfect' => $isPerfect,
            'server_calibrated' => $serverCalibrated,
        ];

        // 单次原子定格锁（onlyIfAbsent=true / HSETNX）：已定格严禁覆盖！
        $locked = $store->setPlayerDetail($configId, $isRehearsal, $runInstanceId, $openid, $detail, true);
        if (!$locked) {
            $origDetail = $store->playerDetail($configId, $isRehearsal, $runInstanceId, $openid);
            $curState = $store->getPlayerRunState($configId, $isRehearsal, $runInstanceId, $openid);
            return [
                'accepted' => false,
                'code' => 'ALREADY_STOPPED',
                'already_stopped' => true,
                'game_type' => $this->getGameType(),
                'status' => $phase,
                'confirmed_count' => (int)($curState['confirmed_count'] ?? 0),
                'raw_rank' => (int)($curState['raw_rank'] ?? 0),
                'final_ack' => (bool)($curState['final_ack'] ?? true),
                'detail' => $origDetail,
                'server_now_ms' => $nowMs,
            ];
        }

        // maxCps = 0 表示无速率上限（由服务端单次定格锁与时钟校验保证防作弊）
        $reportRes = $store->reportScoreAtomic(
            $configId,
            $isRehearsal,
            $roundId,
            $runInstanceId,
            $openid,
            $score,
            $nowMs,
            true,
            0
        );

        $lockedCount = $store->detailCount($configId, $isRehearsal, $runInstanceId);
        if (!empty($reportRes['accepted']) && $this->tryAcquireThrottle($configId, $isRehearsal, $nowMs, $redis)) {
            WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'game_type' => $this->getGameType(),
                'game_event' => 'heartbeat_locked',
                'locked_count' => $lockedCount,
            ], $redis);
        }

        $reportRes['already_stopped'] = false;
        $reportRes['game_type'] = $this->getGameType();
        $reportRes['detail'] = $detail;
        $reportRes['locked_count'] = $lockedCount;
        return $reportRes;
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        throw new \RuntimeException('心动卡点不支持专属控场动作: ' . $action);
    }

    private function tryAcquireThrottle(int $configId, bool $isRehearsal, int $nowMs, ?\Redis $redis): bool
    {
        $roomKey = $configId . ':' . ($isRehearsal ? '1' : '0');
        if ($redis instanceof \Redis) {
            try {
                $key = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':heartbeat_locked_throttle';
                return (bool)$redis->set($key, '1', ['nx', 'px' => self::LOCKED_BROADCAST_THROTTLE_MS]);
            } catch (\Throwable $e) {
                // 回退进程内节流
            }
        }
        $last = self::$localThrottleMs[$roomKey] ?? 0;
        if (($nowMs - $last) < self::LOCKED_BROADCAST_THROTTLE_MS) {
            return false;
        }
        self::$localThrottleMs[$roomKey] = $nowMs;
        return true;
    }
}
