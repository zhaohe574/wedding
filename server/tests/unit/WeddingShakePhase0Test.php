<?php
declare(strict_types=1);

/**
 * 婚礼现场摇一摇 Phase 0 核心协议与稳定性纯内存单测（严禁连接数据库）。
 *
 * 覆盖全部四轮审计 P0 / P1 红线：
 *  1. LoginMiddleware 空 token 免登严格 0 SQL 短路（不触碰 UserTokenCache / la_user_session）
 *  2. 左闭右开时间轴：preparing(3.5s) -> countdown(3.0s) -> running -> draining(2.5s) -> settling
 *  3. 最后 1 秒取消倒计时 + 旧 run_instance_id 延迟请求隔离
 *  4. 提前结束 2200ms 同步缓冲 + 2500ms 终值确认窗 + draining 期间拒绝非终值包
 *  5. 开赛唯一一次初始化（ZADD NX 绝不覆盖已有分）与单调递增、速率上限（12次/秒）
 *  6. 500 人完整与局部异常熔断（丢1人、替换1人保持500人、冠军204分被清零、alive_marker丢失）
 *  7. DB 终态优先结算顺序（DB 已 finished 但 Redis 写回失败/全清空时自动修复缓存不误报 anomaly；cancelled 拦截）
 *  8. 公平性与业务规则（零分不中奖、压线同分公平抽签、不可重复中奖保留真实排名、整场唯一 4 位领奖码、彩排物理隔离、乐观锁 REV_CONFLICT、全键 TTL 校验）
 *
 * 直接执行：
 *   php server/tests/unit/WeddingShakePhase0Test.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\api\http\middleware\LoginMiddleware;
use app\common\service\interact\InMemoryShakeStore;
use app\common\service\interact\ModerationBulkhead;
use app\common\service\interact\RoundPersistenceInterface;
use app\common\service\interact\WeddingShakeEngine;

/**
 * 内存持久化仓储（完整模拟 MySQL 行锁互斥、房间权威指针、条件更新与 DB 计数断言）。
 */
class InMemoryRoundRepository implements RoundPersistenceInterface
{
    /** @var array<int,array<string,mixed>> */
    public array $rounds = [];
    /** @var array<int,array<int,array<string,mixed>>> roundId => records */
    public array $records = [];
    /** @var array<string,array<string,mixed>> */
    public array $rooms = [];
    public int $queryCount = 0;

    private function roomKey(int $configId, bool $isRehearsal): string
    {
        return $configId . ':' . ($isRehearsal ? '1' : '0');
    }

    public function seedRound(array $round): void
    {
        $this->rounds[(int)$round['id']] = $round;
    }

    public function findRoomState(int $configId, bool $isRehearsal): ?array
    {
        $this->queryCount++;
        return $this->rooms[$this->roomKey($configId, $isRehearsal)] ?? null;
    }

    public function findRound(int $roundId): ?array
    {
        $this->queryCount++;
        return $this->rounds[$roundId] ?? null;
    }

    public function findRoundRecords(int $roundId): array
    {
        $this->queryCount++;
        return $this->records[$roundId] ?? [];
    }

    public function bumpRoundJoinedCount(int $roundId, string $runInstanceId, int $joinedCount): void
    {
        $this->queryCount++;
        if (isset($this->rounds[$roundId])
            && (string)($this->rounds[$roundId]['run_instance_id'] ?? '') === $runInstanceId
            && in_array((string)($this->rounds[$roundId]['status'] ?? ''), ['preparing', 'countdown', 'running'], true)
        ) {
            $cur = (int)($this->rounds[$roundId]['joined_count'] ?? 0);
            if ($joinedCount > $cur) {
                $this->rounds[$roundId]['joined_count'] = $joinedCount;
            }
        }
    }

    public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool
    {
        $this->queryCount++;
        if (!isset($this->rounds[$roundId])
            || (string)($this->rounds[$roundId]['status'] ?? '') !== 'waiting'
        ) {
            return false;
        }
        $this->rounds[$roundId]['joined_count'] = max(
            (int)($this->rounds[$roundId]['joined_count'] ?? 0),
            $joinedCount
        );
        return true;
    }

    public function findNextWaitingRound(int $configId, bool $isRehearsal): ?array
    {
        $this->queryCount++;
        $candidates = [];
        foreach ($this->rounds as $id => $r) {
            if ((int)$r['config_id'] === $configId && ((int)$r['is_rehearsal'] === 1) === $isRehearsal && (string)$r['status'] === 'waiting') {
                $candidates[(int)$id] = $r;
            }
        }
        if (empty($candidates)) {
            return null;
        }
        ksort($candidates);
        return reset($candidates) ?: null;
    }

    public function beginStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        array $roundFields
    ): array {
        $this->queryCount++;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        $currentRev = $room !== null ? (int)$room['state_rev'] : 1;

        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null || (int)$existing['config_id'] !== $configId || ((int)$existing['is_rehearsal'] === 1) !== $isRehearsal) {
            return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }

        $runInstanceId = trim((string)($roundFields['run_instance_id'] ?? ''));
        if ($runInstanceId === '') {
            return ['ok' => false, 'code' => 'INVALID_RUN_INSTANCE_ID', 'status' => (string)$existing['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }
        foreach ($this->rounds as $rid => $r) {
            if ((int)$rid === $roundId
                && (string)($existing['status'] ?? '') === 'initializing'
                && (string)($existing['run_instance_id'] ?? '') === $runInstanceId
            ) {
                continue;
            }
            if (((int)$rid !== $roundId && (string)($r['run_instance_id'] ?? '') === $runInstanceId)
                || (string)($r['run_instance_key'] ?? '') === $runInstanceId
            ) {
                return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$existing['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
            }
        }
        foreach ($this->records as $rows) {
            foreach ($rows as $rec) {
                if ((string)($rec['run_instance_id'] ?? '') === $runInstanceId) {
                    return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$existing['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
            }
        }

        $status = (string)$existing['status'];
        if ($status === 'initializing' && (string)($existing['run_instance_id'] ?? '') === $runInstanceId) {
            return ['ok' => true, 'code' => 'OK', 'status' => 'initializing', 'prev_state_rev' => max(1, $currentRev - 1), 'room_state_rev' => $currentRev, 'resumed_initializing' => true];
        }
        if (in_array($status, ['finished', 'cancelled'], true)) {
            return ['ok' => false, 'code' => 'ROUND_TERMINATED', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }
        $activeStates = ['initializing', 'preparing', 'countdown', 'running', 'draining', 'settling'];
        if (in_array($status, $activeStates, true)) {
            return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }
        $waitingJoinedCount = (int)($existing['joined_count'] ?? 0);
        $requestedJoinedCount = max(0, (int)($roundFields['joined_count'] ?? 0));
        if ($status === 'waiting' && $waitingJoinedCount > $requestedJoinedCount) {
            return ['ok' => false, 'code' => 'WAITING_ROSTER_INCOMPLETE', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }
        if ($room !== null && (int)$room['active_round_id'] > 0 && (int)$room['active_round_id'] !== $roundId) {
            $other = $this->rounds[(int)$room['active_round_id']] ?? null;
            if ($other !== null && in_array((string)$other['status'], $activeStates, true)) {
                return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE', 'status' => (string)$other['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
            }
        }
        if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
        }

        $nextRev = $currentRev + 1;
        $this->rounds[$roundId] = array_merge($existing, [
            'status' => 'initializing',
            'run_instance_id' => $runInstanceId,
            'run_instance_key' => $runInstanceId,
            'prepare_start_ms' => (int)($roundFields['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($roundFields['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($roundFields['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($roundFields['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($roundFields['settle_at_ms'] ?? 0),
            'joined_count' => max((int)($existing['joined_count'] ?? 0), (int)($roundFields['joined_count'] ?? 0)),
            'anomaly_reason' => '',
        ]);
        $this->rooms[$rk] = [
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'active_round_id' => $roundId,
            'active_run_instance_id' => $runInstanceId,
            'status' => 'initializing',
            'state_rev' => $nextRev,
        ];
        return ['ok' => true, 'code' => 'OK', 'status' => 'initializing', 'prev_state_rev' => $currentRev, 'room_state_rev' => $nextRev, 'resumed_initializing' => false];
    }

    public function finalizeStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        int $actualJoinedCount
    ): array {
        $this->queryCount++;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        if ($room === null || (int)$room['active_round_id'] !== $roundId || (string)$room['active_run_instance_id'] !== $runInstanceId) {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)($room['status'] ?? 'missing'), 'room_state_rev' => (int)($room['state_rev'] ?? 1)];
        }
        if ((int)$room['state_rev'] !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => (int)$room['state_rev']];
        }
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing !== null && (string)$existing['status'] === 'preparing' && (string)$existing['run_instance_id'] === $runInstanceId) {
            return ['ok' => true, 'code' => 'ALREADY_PREPARING', 'status' => 'preparing', 'room_state_rev' => $expectedStateRev];
        }
        if ($existing === null || (string)$existing['status'] !== 'initializing' || (string)$existing['run_instance_id'] !== $runInstanceId) {
            return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)($existing['status'] ?? 'missing'), 'room_state_rev' => $expectedStateRev];
        }
        $this->rounds[$roundId]['status'] = 'preparing';
        $this->rounds[$roundId]['joined_count'] = max((int)($existing['joined_count'] ?? 0), $actualJoinedCount);
        $this->rooms[$rk]['status'] = 'preparing';
        return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $expectedStateRev];
    }

    public function abortStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        string $reason
    ): array {
        $this->queryCount++;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        if ($room === null || (int)$room['active_round_id'] !== $roundId || (string)$room['active_run_instance_id'] !== $runInstanceId) {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)($room['status'] ?? 'missing'), 'room_state_rev' => (int)($room['state_rev'] ?? 1)];
        }
        if ((int)$room['state_rev'] !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => (int)$room['state_rev']];
        }
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null || (string)$existing['status'] !== 'initializing' || (string)$existing['run_instance_id'] !== $runInstanceId) {
            return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)($existing['status'] ?? 'missing'), 'room_state_rev' => $expectedStateRev];
        }
        $nextRev = $expectedStateRev + 1;
        $this->rounds[$roundId] = array_merge($existing, [
            'status' => 'waiting',
            'run_instance_id' => '',
            'prepare_start_ms' => 0,
            'countdown_start_ms' => 0,
            'round_start_ms' => 0,
            'round_end_ms' => 0,
            'settle_at_ms' => 0,
        ]);
        $this->rooms[$rk] = array_merge($room, [
            'active_run_instance_id' => '',
            'status' => 'waiting',
            'state_rev' => $nextRev,
        ]);
        return ['ok' => true, 'code' => 'OK', 'status' => 'waiting', 'room_state_rev' => $nextRev];
    }

    public function cancelCountdownTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        int $expectedStateRev
    ): array {
        $this->queryCount++;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        if ($room === null) {
            return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => 'waiting', 'room_state_rev' => 1];
        }
        $currentRev = (int)$room['state_rev'];
        if ((int)$room['active_round_id'] !== $roundId) {
            return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        if ((string)$room['active_run_instance_id'] !== $expectedRunInstanceId || $expectedRunInstanceId === '') {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        if ($currentRev !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null || (string)$existing['status'] !== 'preparing' || (string)($existing['run_instance_id'] ?? '') !== $expectedRunInstanceId) {
            return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)($existing['status'] ?? 'missing'), 'room_state_rev' => $currentRev];
        }

        $nextRev = $currentRev + 1;
        $this->rounds[$roundId] = array_merge($existing, [
            'status' => 'waiting',
            'run_instance_id' => '',
            'prepare_start_ms' => 0,
            'countdown_start_ms' => 0,
            'round_start_ms' => 0,
            'round_end_ms' => 0,
            'settle_at_ms' => 0,
        ]);
        $this->rooms[$rk] = array_merge($room, [
            'active_run_instance_id' => '',
            'status' => 'waiting',
            'state_rev' => $nextRev,
        ]);
        return ['ok' => true, 'code' => 'OK', 'status' => 'waiting', 'room_state_rev' => $nextRev];
    }

    public function earlyStopRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        int $expectedStateRev,
        int $newEndMs,
        int $newSettleMs,
        int $nowMs
    ): array {
        $this->queryCount++;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        if ($room === null) {
            return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => 'waiting', 'room_state_rev' => 1];
        }
        $currentRev = (int)$room['state_rev'];
        if ((int)$room['active_round_id'] !== $roundId) {
            return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        if ((string)$room['active_run_instance_id'] !== $expectedRunInstanceId || $expectedRunInstanceId === '') {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        if ($currentRev !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
        }
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null || (string)$existing['status'] !== 'preparing' || (string)($existing['run_instance_id'] ?? '') !== $expectedRunInstanceId) {
            return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)($existing['status'] ?? 'missing'), 'room_state_rev' => $currentRev];
        }

        $nextRev = $currentRev + 1;
        $this->rounds[$roundId] = array_merge($existing, [
            'round_end_ms' => $newEndMs,
            'settle_at_ms' => $newSettleMs,
            'early_stopped_at_ms' => $nowMs,
        ]);
        $this->rooms[$rk] = array_merge($room, [
            'state_rev' => $nextRev,
        ]);
        return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $nextRev];
    }

    public function getHistoricalWinnerOpenids(int $configId, bool $isRehearsal): array
    {
        $this->queryCount++;
        $winners = [];
        foreach ($this->records as $roundRecords) {
            foreach ($roundRecords as $rec) {
                if ((int)$rec['config_id'] === $configId
                    && ((int)$rec['is_rehearsal'] === 1) === $isRehearsal
                    && (int)$rec['is_winner'] === 1
                ) {
                    $winners[(string)$rec['openid']] = true;
                }
            }
        }
        return array_keys($winners);
    }

    public function getUsedClaimCodes(int $configId, bool $isRehearsal): array
    {
        $this->queryCount++;
        $codes = [];
        foreach ($this->records as $roundRecords) {
            foreach ($roundRecords as $rec) {
                if ((int)$rec['config_id'] === $configId
                    && ((int)$rec['is_rehearsal'] === 1) === $isRehearsal
                    && !empty($rec['active_claim_key'])
                ) {
                    $codes[(string)$rec['active_claim_key']] = true;
                }
            }
        }
        return array_keys($codes);
    }

    public function cancelRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        string $reason
    ): array {
        $this->queryCount++;
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null || (int)$existing['config_id'] !== $configId || ((int)$existing['is_rehearsal'] === 1) !== $isRehearsal) {
            return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 0];
        }
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        $currentRev = $room !== null ? (int)$room['state_rev'] : 1;
        $isRoomCurrent = ($room === null) || ((int)$room['active_round_id'] === $roundId);

        $status = (string)$existing['status'];
        if ($status === 'finished') {
            return ['ok' => false, 'code' => 'CANNOT_CANCEL_FINISHED', 'status' => 'finished', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }
        if ($status === 'cancelled') {
            return ['ok' => false, 'code' => 'ALREADY_CANCELLED', 'status' => 'cancelled', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }
        if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }

        $this->rounds[$roundId]['status'] = 'cancelled';
        $this->rounds[$roundId]['cancel_reason'] = $reason;
        $nextRev = $currentRev;
        if ($room === null || (int)$room['active_round_id'] === $roundId) {
            $nextRev = $currentRev + 1;
            $this->rooms[$rk] = [
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'active_round_id' => $roundId,
                'active_run_instance_id' => '',
                'status' => 'cancelled',
                'state_rev' => $nextRev,
            ];
        }
        return ['ok' => true, 'code' => 'OK', 'status' => 'cancelled', 'room_state_rev' => $nextRev, 'is_room_current_round' => $isRoomCurrent];
    }

    public function markRoundAnomalyTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        string $reason
    ): array {
        $this->queryCount++;
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null) {
            return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 0, 'is_room_current_round' => false];
        }
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        $currentRev = $room !== null ? (int)$room['state_rev'] : 1;
        $isRoomCurrent = ($room === null) || ((int)$room['active_round_id'] === $roundId);
        $status = (string)$existing['status'];

        if ($status === 'finished') {
            return ['ok' => false, 'code' => 'ALREADY_FINISHED', 'status' => 'finished', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }
        if ($status === 'cancelled') {
            return ['ok' => false, 'code' => 'ALREADY_CANCELLED', 'status' => 'cancelled', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }
        if ($status === 'anomaly') {
            return ['ok' => true, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }
        $legal = ['preparing', 'countdown', 'running', 'draining', 'settling'];
        if (!in_array($status, $legal, true) || (string)($existing['run_instance_id'] ?? '') !== $expectedRunInstanceId) {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
        }

        $this->rounds[$roundId]['status'] = 'anomaly';
        $this->rounds[$roundId]['anomaly_reason'] = $reason;
        $nextRev = $currentRev;
        if ($room === null || (int)$room['active_round_id'] === $roundId) {
            $nextRev = $currentRev + 1;
            $this->rooms[$rk] = [
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'active_round_id' => $roundId,
                'active_run_instance_id' => $expectedRunInstanceId,
                'status' => 'anomaly',
                'state_rev' => $nextRev,
            ];
        }
        return ['ok' => true, 'code' => 'OK', 'status' => 'anomaly', 'room_state_rev' => $nextRev, 'is_room_current_round' => $isRoomCurrent];
    }

    public function commitSettlementTransaction(
        int $roundId,
        string $runInstanceId,
        array $records,
        array $roundUpdate
    ): array {
        $this->queryCount++;
        $existing = $this->rounds[$roundId] ?? null;
        if ($existing === null) {
            throw new RuntimeException('round missing');
        }
        $configId = (int)$existing['config_id'];
        $isRehearsal = (int)$existing['is_rehearsal'] === 1;
        $rk = $this->roomKey($configId, $isRehearsal);
        $room = $this->rooms[$rk] ?? null;
        $currentRev = $room !== null ? (int)$room['state_rev'] : 1;

        if ((string)$existing['status'] === 'cancelled') {
            return [
                'committed' => false,
                'status' => 'cancelled',
                'code' => 'ROUND_CANCELLED',
                'top_snapshot' => [],
                'tie_break' => [],
                'winner_openids' => [],
                'records' => [],
                'room_state_rev' => $currentRev,
                'tx_ms' => 0.1,
            ];
        }
        if ((string)$existing['status'] === 'finished') {
            $snap = (array)($existing['top_snapshot'] ?? []);
            return [
                'committed' => false,
                'status' => 'finished',
                'code' => 'ALREADY_FINISHED',
                'top_snapshot' => $snap,
                'tie_break' => (array)($existing['tie_break'] ?? []),
                'winner_openids' => array_values(array_map(
                    static fn (array $w): string => (string)$w['openid'],
                    (array)($snap['winners'] ?? [])
                )),
                'records' => $this->records[$roundId] ?? [],
                'room_state_rev' => $currentRev,
                'tx_ms' => 0.1,
            ];
        }

        $legalPreStates = ['preparing', 'countdown', 'running', 'draining', 'settling'];
        if (!in_array((string)$existing['status'], $legalPreStates, true)
            || (string)($existing['run_instance_id'] ?? '') !== $runInstanceId
        ) {
            return [
                'committed' => false,
                'status' => (string)$existing['status'],
                'code' => 'RUN_INSTANCE_MISMATCH',
                'top_snapshot' => [],
                'tie_break' => [],
                'winner_openids' => [],
                'records' => [],
                'room_state_rev' => $currentRev,
                'tx_ms' => 0.1,
            ];
        }

        $used = array_flip($this->getUsedClaimCodes($configId, $isRehearsal));
        foreach ($records as $rec) {
            if (!empty($rec['active_claim_key'])) {
                $ck = (string)$rec['active_claim_key'];
                if (isset($used[$ck])) {
                    throw new RuntimeException('DUPLICATE_CLAIM_CODE:' . $ck);
                }
                $used[$ck] = true;
            }
        }

        $this->records[$roundId] = $records;
        $this->rounds[$roundId] = array_merge($existing, $roundUpdate);

        $nextRev = $currentRev + 1;
        if ($room === null || (int)$room['active_round_id'] === $roundId) {
            $this->rooms[$rk] = [
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'active_round_id' => $roundId,
                'active_run_instance_id' => $runInstanceId,
                'status' => 'finished',
                'state_rev' => $nextRev,
            ];
        }

        $snap = (array)($roundUpdate['top_snapshot'] ?? []);
        return [
            'committed' => true,
            'status' => 'finished',
            'code' => 'OK',
            'top_snapshot' => $snap,
            'tie_break' => (array)($roundUpdate['tie_break'] ?? []),
            'winner_openids' => array_values(array_map(
                static fn (array $w): string => (string)$w['openid'],
                (array)($snap['winners'] ?? [])
            )),
            'records' => $records,
            'room_state_rev' => $nextRev,
            'tx_ms' => 0.1,
        ];
    }
}

$assertions = 0;
$assertSame = static function ($expected, $actual, string $label) use (&$assertions): void {
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};
$assertTrue = static function (bool $cond, string $label) use (&$assertions): void {
    $assertions++;
    if (!$cond) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

// ===========================================================================
// 1. LoginMiddleware 0-SQL 短路验证（空 token 且免登录绝不触碰 UserTokenCache/DB）
// ===========================================================================
$middleware = new LoginMiddleware();
$fakeRequest = new class {
    public object $controllerObject;
    public $userInfo = null;
    public int $userId = -1;
    public function __construct()
    {
        $this->controllerObject = new class {
            public function isNotNeedLogin(): bool
            {
                return true;
            }
        };
    }
    public function header(string $name, string $default = ''): string
    {
        return $default;
    }
};
$nextCalled = false;
$middlewareResult = $middleware->handle($fakeRequest, static function ($req) use (&$nextCalled) {
    $nextCalled = true;
    return 'PASSED_ZERO_SQL';
});
$assertSame(true, $nextCalled, '1. LoginMiddleware 空 token 免登应放行 next');
$assertSame('PASSED_ZERO_SQL', $middlewareResult, '1. LoginMiddleware 直接返回 next 结果（未触发 ThinkPHP/DB 初始化）');
$assertSame(0, $fakeRequest->userId, '1. 空 token 免登 userId=0');
$assertSame([], $fakeRequest->userInfo, '1. 空 token 免登 userInfo=[]');

// ===========================================================================
// 2. 左闭右开时间轴 + A 类热路径严格 0 SQL 验证
// ===========================================================================
$store = new InMemoryShakeStore();
$repo = new InMemoryRoundRepository();
$seedVal = 12345;
$deterministicRng = static function (int $min, int $max) use (&$seedVal): int {
    $seedVal = ($seedVal * 1103515245 + 12345) & 0x7fffffff;
    return $min + ($seedVal % ($max - $min + 1));
};
$engine = new WeddingShakeEngine($store, $repo, $deterministicRng);

$repo->seedRound([
    'id' => 101,
    'config_id' => 1,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 3,
    'allow_repeat_winner' => 0,
    'prize_name' => '幸运玩偶',
]);

$T0 = 1765000000000;
for ($i = 1; $i <= 5; $i++) {
    $engine->joinRound(1, false, 101, 'guest_' . $i, $T0 - 5000 + $i);
}

$start = $engine->startRound(1, false, 101, 1, $T0, 'run_101_a');
$assertSame(true, $start['ok'], '2. 开赛成功');
$meta = $start['meta'];
$assertSame($T0 + 3500, $meta['countdown_start_ms'], '2. preparing 严格 3500ms');
$assertSame($T0 + 6500, $meta['round_start_ms'], '2. countdown 严格 3000ms');
$assertSame($T0 + 36500, $meta['round_end_ms'], '2. running 严格 30000ms');
$assertSame($T0 + 39000, $meta['settle_at_ms'], '2. draining 严格 2500ms');

// preparing 阶段迟到入场（guest_6）应自动通过 ZADD NX 0 纳入花名册，且绝不覆盖已有分数
$engine->joinRound(1, false, 101, 'guest_6', $T0 + 1000);

// 统计 A 类热路径操作前 DB 查询数
$dbBeforeHotPath = $repo->queryCount;

$assertSame('preparing', WeddingShakeEngine::derivePhase($meta, $T0 + 3499), '2. T_cd-1 仍为 preparing');
$assertSame('countdown', WeddingShakeEngine::derivePhase($meta, $T0 + 3500), '2. T_cd 为 countdown');
$assertSame('countdown', WeddingShakeEngine::derivePhase($meta, $T0 + 6499), '2. T_start-1 仍为 countdown');
$assertSame('running', WeddingShakeEngine::derivePhase($meta, $T0 + 6500), '2. T_start 为 running');
$assertSame('draining', WeddingShakeEngine::derivePhase($meta, $T0 + 36500), '2. T_end 为 draining');
$assertSame('settling', WeddingShakeEngine::derivePhase($meta, $T0 + 39000), '2. T_settle 为 settling');

// 未开赛拒收
$rEarly = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 5, $T0 + 6499, false);
$assertSame('NOT_STARTED', $rEarly['code'], '2. T_start-1ms 拒绝记分');

// 正常赛中上报（模拟 1 秒内最多 16+2=18 次限幅）
$r1 = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 100, $T0 + 7500, false);
$assertSame('OK', $r1['code'], '2. 赛中上报成功');
$assertSame(18, $r1['confirmed_count'], '2. 1秒内速率限幅=16*1+2=18，防刷生效');

// 单调不回退：收到乱序旧分 5 绝不把 18 冲回 5
$rRegress = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 5, $T0 + 8500, false);
$assertSame(18, $rRegress['confirmed_count'], '2. 单调递增保护：低分不回退');

// 重复调用 casStartRunOnce 绝不覆盖已有分且拒绝重复开赛
$reInit = $store->casStartRunOnce(1, false, 101, 'run_101_a', 0, $T0 + 8500, $meta);
$assertSame(false, $reInit['ok'], '2. 同 run_instance_id 重复开赛被原子拒绝');
$pState = $store->getPlayerRunState(1, false, 'run_101_a', 'guest_1');
$assertSame(18, $pState['confirmed_count'], '2. 重复调用后已有分数绝不被清零');

// draining 阶段拒绝非终值包，接收终值包（直到 settle_at_ms - 1），settle_at_ms 整点拒绝
$rDrainNonFinal = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 20, $T0 + 36500, false);
$assertSame('DRAINING_FINAL_ONLY', $rDrainNonFinal['code'], '2. draining 期间拒绝非终值上报');

$rDrainFinal = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 20, $T0 + 38999, true);
$assertSame('OK', $rDrainFinal['code'], '2. settle_at_ms-1ms 接收终值包');
$assertSame(true, $rDrainFinal['final_ack'], '2. 终值包返回 final_ack=true');
$assertSame(20, $rDrainFinal['confirmed_count'], '2. 终值包正确记分');

$rClosed = $engine->reportScore(1, false, 101, 'run_101_a', 'guest_1', 25, $T0 + 39000, true);
$assertSame('WINDOW_CLOSED', $rClosed['code'], '2. settle_at_ms 整点严格关闭窗口（左闭右开）');

// A 类大屏与宾客轮询
$screen = $engine->getScreenState(1, false, $T0 + 39000);
$assertSame(true, $screen['need_settle'], '2. 大屏轮询仅返回 need_settle=true，不直接写库');
$guestState = $engine->getGuestState(1, false, 'guest_1', $T0 + 38000);
$assertSame(20, $guestState['confirmed_count'], '2. 宾客状态读到准确 confirmed_count');

$assertSame($dbBeforeHotPath, $repo->queryCount, '2. A 类热路径（report + screenState + guestState）严格 0 SQL');

// ===========================================================================
// 3. 最后 1 秒取消倒计时 + 双控乐观锁 REV_CONFLICT + 旧实例隔离
// ===========================================================================
$repo->seedRound([
    'id' => 102,
    'config_id' => 2,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 20,
    'winner_limit' => 3,
    'allow_repeat_winner' => 0,
    'prize_name' => '红包',
]);
$engine->joinRound(2, false, 102, 'u_a', $T0);
$s102 = $engine->startRound(2, false, 102, 1, $T0, 'run_102_v1');
$revAfterStart = $s102['state_rev'];

// 并发双控拿着旧 rev=1 再点开始 -> 已被原子拒绝（ROUND_ALREADY_ACTIVE）
$dupStart = $engine->startRound(2, false, 102, 1, $T0 + 50);
$assertSame(false, $dupStart['ok'], '3. 双控并发拦截第二次开赛');
$assertTrue(in_array($dupStart['code'], ['REV_CONFLICT', 'ROUND_ALREADY_ACTIVE'], true), '3. 返回冲突或活跃拦截码');

// 最后 1 秒（T_start - 100ms）取消倒计时
$cancel = $engine->cancelCountdown(2, false, 102, $revAfterStart, $T0 + 6400);
$assertSame(true, $cancel['ok'], '3. 最后 1 秒取消倒计时成功');
$assertSame('waiting', $cancel['meta']['status'], '3. 取消后立即回退 waiting');

// 旧 run_102_v1 延迟请求到达 -> 拦截
$staleRep = $engine->reportScore(2, false, 102, 'run_102_v1', 'u_a', 10, $T0 + 7000, false);
$assertSame('STALE_INSTANCE', $staleRep['code'], '3. 已取消的旧 run_instance_id 延迟请求被彻底拦截');

// 重开生成新 run_102_v2，旧实例仍无法污染新实例
$s102v2 = $engine->startRound(2, false, 102, $cancel['state_rev'], $T0 + 8000, 'run_102_v2');
$assertSame(true, $s102v2['ok'], '3. 取消后重新开赛成功');
$staleOnNew = $engine->reportScore(2, false, 102, 'run_102_v1', 'u_a', 99, $T0 + 16000, false);
$assertSame('STALE_INSTANCE', $staleOnNew['code'], '3. 旧 run_102_v1 绝不能污染新 run_102_v2');

// ===========================================================================
// 4. 提前结束（2200ms 预告缓冲 + 2500ms 终值收尾窗）
// ===========================================================================
$tEarlyClick = $T0 + 16000;
$early = $engine->earlyStopRound(2, false, 102, $s102v2['state_rev'], $tEarlyClick);
$assertSame(true, $early['ok'], '4. 赛中提前结束成功');
$assertSame($tEarlyClick + 2200, $early['meta']['round_end_ms'], '4. 提前结束预留 2200ms 同步缓冲');
$assertSame($tEarlyClick + 2200 + 2500, $early['meta']['settle_at_ms'], '4. 提前结束衔接 2500ms 终值窗');

// 在 1520ms（超过旧方案 1500ms 但在新 2200ms 内）收到常规上报仍可正常记分
$repInNotice = $engine->reportScore(2, false, 102, 'run_102_v2', 'u_a', 12, $tEarlyClick + 1520, false);
$assertSame('OK', $repInNotice['code'], '4. 提前结束 2200ms 预告窗内 1520ms 常规上报正常通过');
$repFinal = $engine->reportScore(2, false, 102, 'run_102_v2', 'u_a', 18, $tEarlyClick + 3500, true);
$assertSame('OK', $repFinal['code'], '4. 提前结束收尾窗内终值确认成功');

// ===========================================================================
// 5. 500 人完整与局部异常熔断（丢1人 / 换1人保持500 / 冠军204分被清零 / marker 丢失）
// ===========================================================================
$setup500 = static function (int $roundId, int $configId) use ($engine, $repo, $T0): array {
    $repo->seedRound([
        'id' => $roundId,
        'config_id' => $configId,
        'is_rehearsal' => 0,
        'status' => 'waiting',
        'duration_sec' => 30,
        'winner_limit' => 6,
        'allow_repeat_winner' => 0,
        'prize_name' => '伴手礼',
    ]);
    for ($i = 1; $i <= 500; $i++) {
        $engine->joinRound($configId, false, $roundId, 'p_' . $i, $T0 - 1000);
    }
    $runId = 'run_' . $roundId;
    $res = $engine->startRound($configId, false, $roundId, 1, $T0, $runId);
    $roundStart = $res['meta']['round_start_ms'];
    $roundEnd = $res['meta']['round_end_ms'];
    $settleAt = $res['meta']['settle_at_ms'];
    // 模拟冠军 p_1 摇到 204 分并完成终值确认，其余部分人摇分
    $engine->reportScore($configId, false, $roundId, $runId, 'p_1', 100, $roundStart + 10000, false);
    $engine->reportScore($configId, false, $roundId, $runId, 'p_1', 204, $roundEnd + 200, true);
    for ($i = 2; $i <= 20; $i++) {
        $engine->reportScore($configId, false, $roundId, $runId, 'p_' . $i, 100 - $i, $roundEnd + 300, true);
    }
    return ['run_id' => $runId, 'settle_at' => $settleAt];
};

// 5a. 500 人丢 1 人 -> 优先触发 O(1) ZCARD 数量下溢熔断 RANK_COUNT_UNDERFLOW
$s5a = $setup500(201, 10);
$store->debugInjectDeleteRankMember(10, false, $s5a['run_id'], 'p_499');
$res5a = $engine->settleRound(201, $s5a['settle_at']);
$assertSame('ANOMALY_HALTED', $res5a['code'], '5a. 500人丢1人触发熔断');
$assertSame('RANK_COUNT_UNDERFLOW', $res5a['anomaly_reason'], '5a. 熔断原因为 RANK_COUNT_UNDERFLOW');

// 5b. 500 人替换 1 人（总数仍是 500！）-> 熔断 ROSTER_MEMBER_MISSING
$s5b = $setup500(202, 11);
$store->debugInjectReplaceRankMember(11, false, $s5b['run_id'], 'p_500', 'intruder_999', 188);
$res5b = $engine->settleRound(202, $s5b['settle_at']);
$assertSame('ANOMALY_HALTED', $res5b['code'], '5b. 原参赛者被替换但总数仍500人，仍精准拦截');
$assertSame('ROSTER_MEMBER_MISSING', $res5b['anomaly_reason'], '5b. 揪出花名册成员缺失');

// 5c. 500 人冠军 p_1 的 204 分被异常重置为 0（总数仍是 500！）-> 熔断 FINAL_SCORE_REGRESSED
$s5c = $setup500(203, 12);
$store->debugInjectResetRankScore(12, false, $s5c['run_id'], 'p_1', 0);
$res5c = $engine->settleRound(203, $s5c['settle_at']);
$assertSame('ANOMALY_HALTED', $res5c['code'], '5c. 冠军204分被清零（人数仍500）触发熔断');
$assertSame('FINAL_SCORE_MISMATCH', $res5c['anomaly_reason'], '5c. 揪出终值分数不一致');

// 5d. alive_marker 丢失 -> 熔断 ALIVE_MARKER_MISSING
$s5d = $setup500(204, 13);
$store->debugInjectDropAliveMarker(13, false, $s5d['run_id']);
$res5d = $engine->settleRound(204, $s5d['settle_at']);
$assertSame('ANOMALY_HALTED', $res5d['code'], '5d. alive_marker 丢失触发熔断');
$assertSame('ALIVE_MARKER_MISSING', $res5d['anomaly_reason'], '5d. 熔断原因为 ALIVE_MARKER_MISSING');

// ===========================================================================
// 6. DB 终态优先结算 + Redis 写回失败/全清空自愈 + cancelled 拦截
// ===========================================================================
$s6 = $setup500(205, 14);
// 模拟 MySQL COMMIT 成功但 Step 4 Redis 写回失败
$store->failNextFinishedCacheWrite = true;
$res6 = $engine->settleRound(205, $s6['settle_at']);
$assertSame(true, $res6['ok'], '6. DB COMMIT 成功即便 Redis 写回抖动仍返回成功');
$assertSame('COMMITTED_CACHE_DEFERRED', $res6['code'], '6. 标记缓存延迟修复');
$originalWinners = $res6['top_snapshot']['winners'];
$assertSame(6, count($originalWinners), '6. 500人正常结算产生 6 名中奖者');
$assertSame('p_1', $originalWinners[0]['openid'], '6. 冠军为 p_1 (204分)');

// 现在模拟 Redis 全部缓存丢失后再触发结算 -> 必须先查 DB 发现 finished，直接修复缓存而不是误入 anomaly！
$store->debugWipeAllCache();
$res6Repair = $engine->settleRound(205, $s6['settle_at'] + 5000);
$assertSame('REPAIRED_FROM_DB', $res6Repair['code'], '6. Redis 全空时优先查 DB 修复缓存，绝不误报 anomaly');
$assertSame($originalWinners, $res6Repair['top_snapshot']['winners'], '6. 修复后的中奖名单与领奖码与原落库 100% 一致');
$assertTrue($store->getFinishedSnapshot(14, false, 205) !== null, '6. Redis 终态快照已成功自愈');

// 已作废轮次收到延迟结算请求 -> 立即中止
$repo->seedRound([
    'id' => 206,
    'config_id' => 15,
    'is_rehearsal' => 0,
    'status' => 'cancelled',
    'run_instance_id' => 'run_206',
    'settle_at_ms' => $T0,
]);
$resCancelSettle = $engine->settleRound(206, $T0 + 10000);
$assertSame('ROUND_CANCELLED', $resCancelSettle['code'], '6. 已作废轮次禁止再次结算');

// ===========================================================================
// 7. 公平性与业务规则（零分不中奖 / 压线同分抽签 / 不可重复中奖 / 整场唯一领奖码 / 彩排隔离 / TTL）
// ===========================================================================
$repo->seedRound([
    'id' => 301,
    'config_id' => 20,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '一轮奖',
]);
foreach (['a', 'b', 'c', 'd', 'zero_guy'] as $u) {
    $engine->joinRound(20, false, 301, $u, $T0);
}
$r301Start = $engine->startRound(20, false, 301, 1, $T0, 'run_301');
$rs = $r301Start['meta']['round_start_ms'];
$re = $r301Start['meta']['round_end_ms'];
$sa = $r301Start['meta']['settle_at_ms'];
// a=100 独一；b=80、c=80、d=80 压线争第 2 名；zero_guy=0 不摇
$engine->reportScore(20, false, 301, 'run_301', 'a', 100, $rs + 10000, true);
$engine->reportScore(20, false, 301, 'run_301', 'b', 80, $rs + 10000, true);
$engine->reportScore(20, false, 301, 'run_301', 'c', 80, $rs + 10000, true);
$engine->reportScore(20, false, 301, 'run_301', 'd', 80, $rs + 10000, true);

$settle301 = $engine->settleRound(301, $sa);
$assertSame(true, $settle301['ok'], '7. 同分抽签轮次结算成功');
$w301 = $settle301['top_snapshot']['winners'];
$assertSame(2, count($w301), '7. 取前 2 名');
$assertSame('a', $w301[0]['openid'], '7. 第 1 名为 a');
$assertSame(1, $w301[1]['is_tie_break_won'], '7. 第 2 名标记同分抽签胜出');
$assertSame(80, $settle301['tie_break']['cutoff_score'], '7. 落库同分抽签分数线 80');
$assertSame(3, count($settle301['tie_break']['tied_openids']), '7. 落库全部 3 位同分候选人');

// 第二轮（不可重复中奖 + 只有 a 和 zero_guy 参赛 -> a 保留真实第 1 名但不中奖，zero_guy 零分不中奖 -> 0 人中奖）
$repo->seedRound([
    'id' => 302,
    'config_id' => 20,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '二轮奖',
]);
$engine->joinRound(20, false, 302, 'a', $sa + 1000);
$engine->joinRound(20, false, 302, 'zero_guy', $sa + 1000);
$r302Start = $engine->startRound(20, false, 302, 0, $sa + 2000, 'run_302');
$engine->reportScore(20, false, 302, 'run_302', 'a', 120, $r302Start['meta']['round_start_ms'] + 10000, true);
$settle302 = $engine->settleRound(302, $r302Start['meta']['settle_at_ms']);
$assertSame(0, count($settle302['top_snapshot']['winners']), '7. 老赢家排除且零分不中奖 -> 本轮中奖 0 人');
// 验证 a 的真实成绩与全场排名仍然完整保存
$aRec = null;
foreach ($repo->records[302] as $rec) {
    if ($rec['openid'] === 'a') {
        $aRec = $rec;
    }
}
$assertSame(120, $aRec['score'], '7. 不可重复中奖者仍保留真实成绩 120');
$assertSame(1, $aRec['raw_rank_no'], '7. 不可重复中奖者仍保留全场第 1 排名');
$assertSame(0, $aRec['is_winner'], '7. 不可重复中奖者 is_winner=0');
$assertSame(null, $aRec['active_claim_key'], '7. 未中奖者不占领奖编号');

// 彩排空间物理隔离：清空彩排绝不影响正式快照
$repo->seedRound([
    'id' => 399,
    'config_id' => 20,
    'is_rehearsal' => 1,
    'status' => 'waiting',
    'duration_sec' => 10,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '彩排测试奖',
]);
$engine->joinRound(20, true, 399, 'staff_tester', $sa + 1000);
$rReh = $engine->startRound(20, true, 399, 0, $sa + 2000, 'run_399');
$store->clearRehearsalNamespace(20);
$assertSame(null, $store->getRoomMeta(20, true), '7. 彩排清空后彩排命名空间干净归零');
$assertTrue($store->getFinishedSnapshot(20, false, 301) !== null, '7. 清空彩排绝不影响正式轮次快照');

// 全键 TTL 校验：所有写入键均带有正 TTL
$ttls = $store->debugGetTtls();
$assertTrue(count($ttls) > 0, '7. 已记录 Redis TTL');
foreach ($ttls as $k => $ttl) {
    $assertTrue($ttl > 0 && $ttl <= 86400, '7. Key 具备合法过期时间: ' . $k);
}

// ===========================================================================
// 8. 审计复现 #1：旧轮次重复结算修复缓存，绝不覆盖正在进行的新轮次
// ===========================================================================
$repo->seedRound([
    'id' => 401,
    'config_id' => 30,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 10,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '一轮奖',
]);
$repo->seedRound([
    'id' => 402,
    'config_id' => 30,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '二轮奖',
]);
$engine->joinRound(30, false, 401, 'champ_1', $T0);
$engine->joinRound(30, false, 401, 'runner_2', $T0);
$s401 = $engine->startRound(30, false, 401, 1, $T0, 'run_401');
$engine->reportScore(30, false, 401, 'run_401', 'champ_1', 130, $s401['meta']['round_end_ms'] - 100, true);
$engine->reportScore(30, false, 401, 'run_401', 'runner_2', 75, $s401['meta']['round_end_ms'] - 100, true);
$settle401 = $engine->settleRound(401, $s401['meta']['settle_at_ms']);
$assertSame(true, $settle401['ok'], '8. 第 401 轮正常结算');

// 开启第 402 轮并进入 running
$t402 = $s401['meta']['settle_at_ms'] + 2000;
$engine->joinRound(30, false, 402, 'runner_2', $t402 - 500);
$s402 = $engine->startRound(30, false, 402, 0, $t402, 'run_402');
$assertSame(true, $s402['ok'], '8. 第 402 轮正常开赛');

// 此时旧轮次 401 被延迟/定时任务重复触发 settleRound -> 绝不能把 meta 覆盖回 401！
$reSettle401 = $engine->settleRound(401, $s402['meta']['round_start_ms'] + 3000);
$assertSame('REPAIRED_FROM_DB', $reSettle401['code'], '8. 旧轮次重复结算走 DB 修复分支');
$screenDuring402 = $engine->getScreenState(30, false, $s402['meta']['round_start_ms'] + 3000);
$assertSame(402, $screenDuring402['active_round_id'], '8. 房间 active_round_id 仍保持 402 未被旧轮次覆盖');
$assertSame('run_402', $screenDuring402['run_instance_id'], '8. 房间 run_instance_id 仍保持 run_402');
$assertSame('running', $screenDuring402['status'], '8. 第 402 轮状态仍为 running');
$r402Score = $engine->reportScore(30, false, 402, 'run_402', 'runner_2', 20, $s402['meta']['round_start_ms'] + 3100, false);
$assertSame('OK', $r402Score['code'], '8. 旧轮次修复缓存后，第 402 轮仍可正常计分');

// ===========================================================================
// 9. 审计复现 #2：Redis 全清重建后，大屏冠军 130 分与宾客个人成绩 130 分完全一致（不归零）
// ===========================================================================
$repo->seedRound([
    'id' => 410,
    'config_id' => 31,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 1,
    'allow_repeat_winner' => 0,
    'prize_name' => '头等奖',
]);
$engine->joinRound(31, false, 410, 'champ_130', $T0);
$engine->joinRound(31, false, 410, 'loser_88', $T0);
$s410 = $engine->startRound(31, false, 410, 1, $T0, 'run_410');
$engine->reportScore(31, false, 410, 'run_410', 'champ_130', 130, $s410['meta']['round_start_ms'] + 15000, true);
$engine->reportScore(31, false, 410, 'run_410', 'loser_88', 88, $s410['meta']['round_start_ms'] + 15000, true);
$engine->settleRound(410, $s410['meta']['settle_at_ms']);

// 彻底清空 Redis 缓存并从 DB 重建
$store->debugWipeAllCache();
$repair410 = $engine->settleRound(410, $s410['meta']['settle_at_ms'] + 5000);
$assertSame('REPAIRED_FROM_DB', $repair410['code'], '9. Redis 全清后从 DB 重建成功');
$scr410 = $engine->getScreenState(31, false, $s410['meta']['settle_at_ms'] + 5100);
$assertSame(130, $scr410['final_snapshot']['winners'][0]['score'], '9. 大屏冠军仍为 130 分');
$gChamp = $engine->getGuestState(31, false, 'champ_130', $s410['meta']['settle_at_ms'] + 5100);
$assertSame(130, $gChamp['confirmed_count'], '9. 宾客冠军个人成绩仍为 130 分（绝不归零）');
$assertSame(1, $gChamp['raw_rank'], '9. 宾客冠军个人排名仍为第 1 名');
$assertSame(1, $gChamp['is_winner'], '9. 宾客冠军仍保留中奖标记与领奖码');
$assertTrue($gChamp['claim_code'] !== '', '9. 宾客冠军领奖码恢复完整');
$gLoser = $engine->getGuestState(31, false, 'loser_88', $s410['meta']['settle_at_ms'] + 5100);
$assertSame(88, $gLoser['confirmed_count'], '9. 非中奖宾客个人成绩也完整恢复为 88 分');
$assertSame(2, $gLoser['raw_rank'], '9. 非中奖宾客个人排名为第 2 名');

// ===========================================================================
// 10. 审计复现 #3：相同最终成绩重复提交（0/700/1400ms）100% 真幂等，成绩绝不漂移
// ===========================================================================
$repo->seedRound([
    'id' => 420,
    'config_id' => 32,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 3,
    'allow_repeat_winner' => 0,
    'prize_name' => '伴手礼',
]);
$engine->joinRound(32, false, 420, 'idem_user', $T0);
$s420 = $engine->startRound(32, false, 420, 1, $T0, 'run_420');
$rs420 = $s420['meta']['round_start_ms'];
$re420 = $s420['meta']['round_end_ms'];
// 在第 28s 上报 100 分
$engine->reportScore(32, false, 420, 'run_420', 'idem_user', 100, $rs420 + 28000, false);
// 结束瞬间（0ms / 700ms / 1400ms）三次重复提交同一最终成绩 150（2秒理论最大增量 34 -> 锁定 134）
$f1 = $engine->reportScore(32, false, 420, 'run_420', 'idem_user', 150, $re420 + 0, true);
$f2 = $engine->reportScore(32, false, 420, 'run_420', 'idem_user', 150, $re420 + 700, true);
$f3 = $engine->reportScore(32, false, 420, 'run_420', 'idem_user', 150, $re420 + 1400, true);
$assertSame(134, $f1['confirmed_count'], '10. 第 1 次终值按 2s 速率限幅锁定 134');
$assertSame(false, $f1['idempotent_replay'], '10. 第 1 次非重放');
$assertSame(134, $f2['confirmed_count'], '10. 第 2 次重发严格保持 134（绝不涨成 139）');
$assertSame(true, $f2['idempotent_replay'], '10. 第 2 次标记幂等重放');
$assertSame(134, $f3['confirmed_count'], '10. 第 3 次重发严格保持 134（绝不涨成 144）');
$assertSame(true, $f3['idempotent_replay'], '10. 第 3 次标记幂等重放');

// ===========================================================================
// 11. 审计复现 #4：双控同版本并发开赛仅一个成功 + 禁赛中切轮 + 禁作废已完成轮次
// ===========================================================================
$repo->seedRound([
    'id' => 431,
    'config_id' => 33,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '奖A',
]);
$repo->seedRound([
    'id' => 432,
    'config_id' => 33,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 30,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '奖B',
]);
$engine->joinRound(33, false, 431, 'u1', $T0);
$race1 = $engine->startRound(33, false, 431, 1, $T0, 'run_431_host');
$race2 = $engine->startRound(33, false, 431, 1, $T0, 'run_431_director');
$assertSame(true, $race1['ok'], '11a. 并发双控仅第 1 个开赛成功');
$assertSame(false, $race2['ok'], '11a. 同版本第 2 个并发开赛必须失败，不生成第二个实例');
$assertSame('run_431_host', $store->getRoomMeta(33, false)['active_run_instance_id'], '11a. 全房唯一实例为 run_431_host');

// 4b: 第 431 轮比赛中直接尝试开启第 432 轮（即使拿最新 rev）-> 必须拒绝 ROUND_ALREADY_ACTIVE！
$hijack = $engine->startRound(33, false, 432, $race1['state_rev'], $race1['meta']['round_start_ms'] + 5000, 'run_432_hijack');
$assertSame(false, $hijack['ok'], '11b. 比赛进行中禁止直接切轮开启第 432 轮');
$assertSame('ROUND_ALREADY_ACTIVE', $hijack['code'], '11b. 明确返回 ROUND_ALREADY_ACTIVE');

// 4c: 正常结束第 431 轮后尝试作废已完成轮次 -> 必须拒绝 CANNOT_CANCEL_FINISHED！
$engine->reportScore(33, false, 431, 'run_431_host', 'u1', 50, $race1['meta']['round_start_ms'] + 5000, true);
$engine->settleRound(431, $race1['meta']['settle_at_ms']);
$cancelFinished = $engine->cancelRound(33, false, 431, 0, '误点作废');
$assertSame(false, $cancelFinished['ok'], '11c. 已完成轮次严禁作废');
$assertSame('CANNOT_CANCEL_FINISHED', $cancelFinished['code'], '11c. 明确返回 CANNOT_CANCEL_FINISHED');
$assertSame('finished', $repo->findRound(431)['status'], '11c. DB 轮次状态保持 finished 不变');

// ===========================================================================
// 12. 审计复现 #6：倒计时期间扫码入场可正常计分；正式开跑后扫码明确拒绝
// ===========================================================================
$repo->seedRound([
    'id' => 440,
    'config_id' => 34,
    'is_rehearsal' => 0,
    'status' => 'waiting',
    'duration_sec' => 20,
    'winner_limit' => 2,
    'allow_repeat_winner' => 0,
    'prize_name' => '倒计时奖',
]);
$engine->joinRound(34, false, 440, 'early_guest', $T0 - 1000);
$s440 = $engine->startRound(34, false, 440, 1, $T0, 'run_440');
// 在 countdown 阶段（T_cd + 1500ms）扫码入场
$cdJoin = $engine->joinRound(34, false, 440, 'countdown_guest', $s440['meta']['countdown_start_ms'] + 1500);
$assertSame(true, $cdJoin['joined'], '12a. 倒计时期间扫码允许入场');
$assertSame(true, $cdJoin['admitted_to_current_run'], '12a. 倒计时期间同步纳入当前开赛花名册');
$assertSame('ADMITTED_TO_RUN', $cdJoin['code'], '12a. 返回 ADMITTED_TO_RUN');

// 正式开跑后 countdown_guest 可以正常计分并完赛结算
$cdScore = $engine->reportScore(34, false, 440, 'run_440', 'countdown_guest', 45, $s440['meta']['round_start_ms'] + 5000, true);
$assertSame('OK', $cdScore['code'], '12a. 倒计时入场宾客正式比赛正常计分（不再报 NOT_IN_ROSTER）');
$assertSame(45, $cdScore['confirmed_count'], '12a. 倒计时入场宾客成绩准确确认');

// 正式开跑后（running）新扫码宾客 -> 明确拒绝，绝不返回误导性 joined=true
$lateJoin = $engine->joinRound(34, false, 440, 'running_late_guest', $s440['meta']['round_start_ms'] + 5000);
$assertSame(false, $lateJoin['joined'], '12b. 正式开跑后新扫码宾客明确拒绝入场');
$assertSame('ROUND_ALREADY_STARTED', $lateJoin['code'], '12b. 返回明确提示码 ROUND_ALREADY_STARTED');

// 第 440 轮正常结算，验证 countdown_guest 进入中奖名单且无完整性异常
$settle440 = $engine->settleRound(440, $s440['meta']['settle_at_ms']);
$assertSame(true, $settle440['ok'], '12c. 含倒计时入场宾客的轮次完整通过冻结核验与结算');
$assertSame('countdown_guest', $settle440['top_snapshot']['winners'][0]['openid'], '12c. countdown_guest 正常成为冠军');

// ===========================================================================
// 13. P0-1 回归：作废与结算并发绝对互斥 + run_instance_id 事务强校验
// ===========================================================================
$repo->seedRound([
    'id' => 501, 'config_id' => 40, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 10, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '互斥奖',
]);
$engine->joinRound(40, false, 501, 'winner_x', $T0);
$s501 = $engine->startRound(40, false, 501, 1, $T0, 'run_501');
$engine->reportScore(40, false, 501, 'run_501', 'winner_x', 80, $s501['meta']['round_start_ms'] + 5000, true);
// 情况 A：结算先提交 -> 紧随其后的作废必须失败（绝不把已完成轮次改成 cancelled）
$resSettle501 = $engine->settleRound(501, $s501['meta']['settle_at_ms']);
$resCancel501 = $engine->cancelRound(40, false, 501, 0, '并发作废');
$assertSame(true, $resSettle501['ok'], '13a. 结算先胜出');
$assertSame(false, $resCancel501['ok'], '13a. 作废后到被行锁事务拒绝');
$assertSame('CANNOT_CANCEL_FINISHED', $resCancel501['code'], '13a. 明确返回 CANNOT_CANCEL_FINISHED');
$assertSame('finished', $repo->findRound(501)['status'], '13a. DB 最终保持 finished');

// 情况 B：作废先提交 -> 紧随其后的结算事务必须中止且 0 条中奖归档
$repo->seedRound([
    'id' => 502, 'config_id' => 41, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 10, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '互斥奖B',
]);
$engine->joinRound(41, false, 502, 'winner_y', $T0);
$s502 = $engine->startRound(41, false, 502, 1, $T0, 'run_502');
$engine->reportScore(41, false, 502, 'run_502', 'winner_y', 80, $s502['meta']['round_start_ms'] + 5000, true);
$resCancel502 = $engine->cancelRound(41, false, 502, $s502['state_rev'], '主持人先作废');
$resSettle502 = $engine->settleRound(502, $s502['meta']['settle_at_ms']);
$assertSame(true, $resCancel502['ok'], '13b. 作废先胜出');
$assertSame(false, $resSettle502['ok'], '13b. 随后结算必须中止');
$assertSame('ROUND_CANCELLED', $resSettle502['code'], '13b. 明确返回 ROUND_CANCELLED');
$assertSame(0, count($repo->findRoundRecords(502)), '13b. 作废轮次绝不产生任何中奖归档记录');

// 情况 C：commitSettlementTransaction 传入错误 run_instance_id -> 事务内拒绝
$badTx = $repo->commitSettlementTransaction(502, 'wrong_run_id', [], ['status' => 'finished']);
$assertSame('cancelled', $badTx['status'], '13c. 已作废轮次事务直接拦截');
$repo->seedRound([
    'id' => 503, 'config_id' => 42, 'is_rehearsal' => 0, 'status' => 'running',
    'run_instance_id' => 'real_run_503', 'duration_sec' => 10, 'winner_limit' => 2,
]);
$mismatchTx = $repo->commitSettlementTransaction(503, 'stale_run_503', [], ['status' => 'finished']);
$assertSame(false, $mismatchTx['committed'], '13c. run_instance_id 不匹配禁止提交事务');
$assertSame('RUN_INSTANCE_MISMATCH', $mismatchTx['code'], '13c. 返回 RUN_INSTANCE_MISMATCH');

// ===========================================================================
// 14. P0-2 回归：花名册丢失+删冠军 / 终值镜像丢失+冠军清零 -> 全部精准熔断
// ===========================================================================
$s14a = $setup500(511, 43);
$store->debugInjectDropRoster(43, false, $s14a['run_id']);
$store->debugInjectDeleteRankMember(43, false, $s14a['run_id'], 'p_1');
$res14a = $engine->settleRound(511, $s14a['settle_at']);
$assertSame('ANOMALY_HALTED', $res14a['code'], '14a. 花名册丢失+删冠军精准熔断，绝不发出错误冠军榜');
$assertSame('ROSTER_MISSING_OR_TRUNCATED', $res14a['anomaly_reason'], '14a. 熔断原因 ROSTER_MISSING_OR_TRUNCATED');

$s14b = $setup500(512, 44);
$store->debugInjectDropFinalScoresMirror(44, false, $s14b['run_id']);
$store->debugInjectResetRankScore(44, false, $s14b['run_id'], 'p_1', 0);
$res14b = $engine->settleRound(512, $s14b['settle_at']);
$assertSame('ANOMALY_HALTED', $res14b['code'], '14b. final_scores 镜像丢失+冠军归零精准熔断');
$assertSame('FINAL_SCORES_MIRROR_MISSING', $res14b['anomaly_reason'], '14b. 熔断原因 FINAL_SCORES_MIRROR_MISSING');

// ===========================================================================
// 15. P0-3 回归：仅 Redis meta 丢失 -> 旧轮绝不覆盖新轮，且进行中轮次绝不可重开清零
// ===========================================================================
$repo->seedRound([
    'id' => 521, 'config_id' => 45, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 10, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '1轮',
]);
$repo->seedRound([
    'id' => 522, 'config_id' => 45, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '2轮',
]);
$engine->joinRound(45, false, 521, 'u_p03', $T0);
$s521 = $engine->startRound(45, false, 521, 1, $T0, 'run_521');
$engine->reportScore(45, false, 521, 'run_521', 'u_p03', 80, $s521['meta']['round_start_ms'] + 5000, true);
$engine->settleRound(521, $s521['meta']['settle_at_ms']);

$t522 = $s521['meta']['settle_at_ms'] + 2000;
$engine->joinRound(45, false, 522, 'u_p03', $t522 - 500);
$s522 = $engine->startRound(45, false, 522, 0, $t522, 'run_522');
$rev522 = $s522['state_rev'];
$engine->reportScore(45, false, 522, 'run_522', 'u_p03', 130, $s522['meta']['round_start_ms'] + 15000, false);

// 仅删除 Redis meta！
$store->debugInjectDropRoomMeta(45, false);

// 15a: 触发旧轮次 521 重复结算 -> DB 权威指针显示当前是 522，绝不把 meta 写回 521！
$rep521 = $engine->settleRound(521, $s522['meta']['round_start_ms'] + 16000);
$assertSame('REPAIRED_FROM_DB', $rep521['code'], '15a. 521 修复自身轮次快照');
$assertSame(null, $store->getRoomMeta(45, false), '15a. 旧轮次 521 绝不重建覆盖房间 meta');

// 15b: 此时尝试对正在进行的 522 重新开赛 -> 必须被 DB 权威指针拦截，并自动恢复 522 meta，原 130 分保留！
$restart522 = $engine->startRound(45, false, 522, 0, $s522['meta']['round_start_ms'] + 16500, 'run_522_dup');
$assertSame(false, $restart522['ok'], '15b. meta 丢失后绝不可对进行中 522 重开生成新实例');
$assertSame('ROUND_ALREADY_ACTIVE', $restart522['code'], '15b. 返回 ROUND_ALREADY_ACTIVE');
$assertSame($rev522, $store->getRoomMeta(45, false)['state_rev'], '15b. state_rev 保持权威值未回退');
$assertSame('run_522', $store->getRoomMeta(45, false)['active_run_instance_id'], '15b. 保留原实例 run_522');
$g522 = $engine->getGuestState(45, false, 'u_p03', $s522['meta']['round_start_ms'] + 16600);
$assertSame(130, $g522['confirmed_count'], '15b. 原 130 分完整保留未归零');

// ===========================================================================
// 16. P0-4 + 附带修复：final_players 单独丢失三态识别 + 重复结算不涨 state_rev + 真实 final_ack
// ===========================================================================
$repo->seedRound([
    'id' => 530, 'config_id' => 46, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '精准确认奖',
]);
$repo->seedRound([
    'id' => 531, 'config_id' => 46, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '下一轮',
]);
foreach (['champ_no_final', 'runner_with_final', 'real_zero'] as $oid) {
    $engine->joinRound(46, false, 530, $oid, $T0);
}
$s530 = $engine->startRound(46, false, 530, 1, $T0, 'run_530');
// champ_no_final 只发普通上报 130（从未发 is_final=1），runner_with_final 发终值 100，real_zero 不摇
$engine->reportScore(46, false, 530, 'run_530', 'champ_no_final', 130, $s530['meta']['round_start_ms'] + 15000, false);
$engine->reportScore(46, false, 530, 'run_530', 'runner_with_final', 100, $s530['meta']['round_end_ms'] + 100, true);
$settle530 = $engine->settleRound(530, $s530['meta']['settle_at_ms']);
$assertSame(true, $settle530['ok'], '16. 530 轮正常结算');
$assertSame(1, $settle530['top_snapshot']['final_ack_count'], '16. 终值确认人数为 1');

// 附带修复 2：未发终值的冠军 final_ack 必须为 false，发过终值的 runner 必须为 true
$gChampNoFinal = $engine->getGuestState(46, false, 'champ_no_final', $s530['meta']['settle_at_ms'] + 100);
$assertSame(130, $gChampNoFinal['confirmed_count'], '16a. 冠军成绩 130');
$assertSame(false, $gChampNoFinal['final_ack'], '16a. 未发终值者 final_ack=false（不再矛盾）');
$gRunnerFinal = $engine->getGuestState(46, false, 'runner_with_final', $s530['meta']['settle_at_ms'] + 100);
$assertSame(true, $gRunnerFinal['final_ack'], '16a. 发过终值者 final_ack=true');

// 三态区分：真实零分 vs 未参赛 vs final_players 单独丢失
$gRealZero = $engine->getGuestState(46, false, 'real_zero', $s530['meta']['settle_at_ms'] + 100);
$assertSame('ok', $gRealZero['result_status'], '16b. 真实零分参赛者 result_status=ok');
$assertSame(0, $gRealZero['confirmed_count'], '16b. 真实零分 confirmed_count=0');
$gOutsider = $engine->getGuestState(46, false, 'never_joined', $s530['meta']['settle_at_ms'] + 100);
$assertSame('not_participated', $gOutsider['result_status'], '16b. 未参赛宾客 result_status=not_participated');

// 仅删除 final_players（保留 meta 与 final_snapshot）
$store->debugInjectDropFinishedPlayersOnly(46, false, 530);
$gCacheMiss = $engine->getGuestState(46, false, 'champ_no_final', $s530['meta']['settle_at_ms'] + 200);
$assertSame(false, $gCacheMiss['hydrated'], '16c. final_players 单独丢失返回 hydrated=false');
$assertSame('cache_missing', $gCacheMiss['result_status'], '16c. 返回 result_status=cache_missing（绝不伪装成0分未中奖）');

// SingleFlight 重建恢复后冠军 130 分立即可见
$hyd = $engine->hydrateRoomFromDb(46, false);
$assertSame(true, $hyd['hydrated'], '16c. hydrateRoomFromDb 重建成功');
$gRestored = $engine->getGuestState(46, false, 'champ_no_final', $s530['meta']['settle_at_ms'] + 300);
$assertSame(true, $gRestored['hydrated'], '16c. 重建后 hydrated=true');
$assertSame(130, $gRestored['confirmed_count'], '16c. 冠军成绩恢复 130');
$assertSame(1, $gRestored['is_winner'], '16c. 冠军中奖标记恢复');

// 附带修复 1：重复结算不递增 state_rev，下一轮持原 state_rev 开赛零 REV_CONFLICT
$revBeforeRepeat = $store->getRoomMeta(46, false)['state_rev'];
$engine->settleRound(530, $s530['meta']['settle_at_ms'] + 500);
$revAfterRepeat = $store->getRoomMeta(46, false)['state_rev'];
$assertSame($revBeforeRepeat, $revAfterRepeat, '16d. 已完成轮次重复结算绝不递增 state_rev');
$engine->joinRound(46, false, 531, 'next_round_guest', $s530['meta']['settle_at_ms'] + 800);
$s531 = $engine->startRound(46, false, 531, $revBeforeRepeat, $s530['meta']['settle_at_ms'] + 1000, 'run_531');
$assertSame(true, $s531['ok'], '16d. 下一轮用原 state_rev 正常开赛无 REV_CONFLICT');

// ===========================================================================
// 17. ModerationBulkhead 全局并发舱壁与 600ms 超时降级测试
// ===========================================================================
ModerationBulkhead::resetMemorySlots();
$bh = new ModerationBulkhead(null, 2, 120, 3000);
$s1 = $bh->acquireSlot('tok1', 1000);
$s2 = $bh->acquireSlot('tok2', 1000);
$s3 = $bh->acquireSlot('tok3', 1000);
$assertSame(true, $s1['acquired'], '17. 槽位 1 获取成功');
$assertSame(true, $s2['acquired'], '17. 槽位 2 获取成功');
$assertSame(false, $s3['acquired'], '17. 满载时第 3 路立即拒绝不排队');

$satRes = $bh->checkNicknameWithBulkhead('恶搞昵称', 8, static fn () => ['check_status' => 'passed'], 1000);
$assertSame('degraded', $satRes['check_status'], '17. 满载立即降级');
$assertSame('BULKHEAD_SATURATED', $satRes['reason'], '17. 降级原因 BULKHEAD_SATURATED');
$assertSame('幸运宾客008', $satRes['display_nickname'], '17. 降级显示幸运宾客008，绝不放行未审原昵称');
$bh->releaseSlot('tok1');
$bh->releaseSlot('tok2');

$riskyRes = $bh->checkNicknameWithBulkhead('违规词', 9, static fn () => ['check_status' => 'risky']);
$assertSame('risky', $riskyRes['check_status'], '17. 审核命中 risky 明确拦下');
$assertSame('幸运宾客009', $riskyRes['display_nickname'], '17. 违规昵称绝不作为展示名');

$slowRes = $bh->checkNicknameWithBulkhead('慢审昵称', 10, static function () {
    usleep(160000);
    return ['check_status' => 'passed'];
});
$assertSame('degraded', $slowRes['check_status'], '17. 超出总超时预算强制降级');
$assertSame('TIMEOUT_EXCEEDED', $slowRes['reason'], '17. 标记 TIMEOUT_EXCEEDED');
$assertSame('幸运宾客010', $slowRes['display_nickname'], '17. 超时展示幸运宾客010');

// ===========================================================================
// 18. 新审计 P0-1 回归：异常结算分支严禁覆盖已 finished / cancelled 终态（场景 A & B）
// ===========================================================================
// 场景 A：结算读到 running 后、冻结前主持人作废 -> 冻结报 RUN_INSTANCE_MISMATCH，绝不把 cancelled 改写为 anomaly！
$repo->seedRound([
    'id' => 601, 'config_id' => 50, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 10, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '奖601',
]);
$engine->joinRound(50, false, 601, 'u601', $T0);
$s601 = $engine->startRound(50, false, 601, 1, $T0, 'run_601');
$engine->reportScore(50, false, 601, 'run_601', 'u601', 90, $s601['meta']['round_start_ms'] + 5000, true);
// 主持人作废
$cancel601 = $engine->cancelRound(50, false, 601, $s601['state_rev'], '主持人取消');
$assertSame(true, $cancel601['ok'], '18a. 主持人作废成功');
// 直接模拟异常事务尝试改写已 cancelled 轮次 -> 必须拒绝，保持 cancelled，且不可再次开赛！
$anAttemptA = $repo->markRoundAnomalyTransaction(50, false, 601, 'run_601', 'RUN_INSTANCE_MISMATCH');
$assertSame(false, $anAttemptA['ok'], '18a. 异常事务禁止覆盖已作废轮次');
$assertSame('cancelled', $repo->findRound(601)['status'], '18a. DB 状态保持 cancelled');
$reStart601 = $engine->startRound(50, false, 601, 0, $T0 + 50000);
$assertSame(false, $reStart601['ok'], '18a. 已作废轮次绝不可重新开赛');

// 场景 B：第一轮已完成且第二轮已开赛 -> 迟到的第一轮异常分支绝不能把第一轮 finished 改写为 anomaly！
$repo->seedRound([
    'id' => 602, 'config_id' => 51, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 10, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '奖602',
]);
$repo->seedRound([
    'id' => 603, 'config_id' => 51, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '奖603',
]);
$engine->joinRound(51, false, 602, 'u602', $T0);
$s602 = $engine->startRound(51, false, 602, 1, $T0, 'run_602');
$engine->reportScore(51, false, 602, 'run_602', 'u602', 95, $s602['meta']['round_start_ms'] + 5000, true);
$engine->settleRound(602, $s602['meta']['settle_at_ms']);
$t603 = $s602['meta']['settle_at_ms'] + 2000;
$engine->joinRound(51, false, 603, 'u602', $t603 - 500);
$engine->startRound(51, false, 603, 0, $t603, 'run_603');
$anAttemptB = $repo->markRoundAnomalyTransaction(51, false, 602, 'run_602', 'ALIVE_MARKER_MISSING');
$assertSame(false, $anAttemptB['ok'], '18b. 异常事务禁止覆盖已完成轮次');
$assertSame('ALREADY_FINISHED', $anAttemptB['code'], '18b. 返回 ALREADY_FINISHED');
$assertSame('finished', $repo->findRound(602)['status'], '18b. 第一轮保持 finished 不可逆');

// ===========================================================================
// 19. 新审计 P0-2 回归：排行榜多出未报名成员 / 130 篡改 155 / 单独丢 final_ack -> 全部熔断
// ===========================================================================
// 19a: 1 人报名 130 分，排行榜多出未报名成员 160 分 -> RANK_EXTRA_MEMBER
$repo->seedRound([
    'id' => 611, 'config_id' => 52, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '奖611',
]);
$engine->joinRound(52, false, 611, 'real_130', $T0);
$s611 = $engine->startRound(52, false, 611, 1, $T0, 'run_611');
$engine->reportScore(52, false, 611, 'run_611', 'real_130', 130, $s611['meta']['round_start_ms'] + 12000, true);
$store->debugInjectExtraRankMember(52, false, 'run_611', 'ghost_160', 160);
$res611 = $engine->settleRound(611, $s611['meta']['settle_at_ms']);
$assertSame('ANOMALY_HALTED', $res611['code'], '19a. 排行榜多出未报名成员必须熔断，绝不发给 ghost_160');
$assertSame('RANK_EXTRA_MEMBER', $res611['anomaly_reason'], '19a. 熔断原因为 RANK_EXTRA_MEMBER');
$assertSame(0, count($repo->findRoundRecords(611)), '19a. 归档 0 条记录');

// 19b: 已确认终值 130，排行榜异常篡改为 155（> 130）-> FINAL_SCORE_MISMATCH
$repo->seedRound([
    'id' => 612, 'config_id' => 53, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '奖612',
]);
$engine->joinRound(53, false, 612, 'u612', $T0);
$s612 = $engine->startRound(53, false, 612, 1, $T0, 'run_612');
$engine->reportScore(53, false, 612, 'run_612', 'u612', 130, $s612['meta']['round_start_ms'] + 12000, true);
$store->debugInjectResetRankScore(53, false, 'run_612', 'u612', 155);
$res612 = $engine->settleRound(612, $s612['meta']['settle_at_ms']);
$assertSame('ANOMALY_HALTED', $res612['code'], '19b. 已确认终值 130 篡改为 155 严格相等校验熔断');
$assertSame('FINAL_SCORE_MISMATCH', $res612['anomaly_reason'], '19b. 熔断原因为 FINAL_SCORE_MISMATCH');

// 19c: 单独丢失 final_ack 集合（保留 final_scores）-> FINAL_ACK_SET_MISSING_OR_MISMATCH
$repo->seedRound([
    'id' => 613, 'config_id' => 54, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '奖613',
]);
$engine->joinRound(54, false, 613, 'u613', $T0);
$s613 = $engine->startRound(54, false, 613, 1, $T0, 'run_613');
$engine->reportScore(54, false, 613, 'run_613', 'u613', 130, $s613['meta']['round_start_ms'] + 12000, true);
$store->debugInjectDropFinalAckSet(54, false, 'run_613');
$res613 = $engine->settleRound(613, $s613['meta']['settle_at_ms']);
$assertSame('ANOMALY_HALTED', $res613['code'], '19c. 单独丢失 final_ack 集合必须熔断');
$assertSame('FINAL_ACK_SET_MISSING_OR_MISMATCH', $res613['anomaly_reason'], '19c. 熔断原因为 FINAL_ACK_SET_MISSING_OR_MISMATCH');

// ===========================================================================
// 20. 新审计 P0-3 回归：作废非当前轮不覆活动房 / 赛中全丢禁虚假就绪 / 单条冠军丢失检出 / 缓存修复失败如实报错
// ===========================================================================
// 20a: 621 正在比赛中，丢失 meta，此时作废未开赛的 622 -> 绝不把 Redis meta 写成 622 cancelled！
$repo->seedRound([
    'id' => 621, 'config_id' => 55, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '621',
]);
$repo->seedRound([
    'id' => 622, 'config_id' => 55, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 30, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '622',
]);
$engine->joinRound(55, false, 621, 'u621', $T0);
$s621 = $engine->startRound(55, false, 621, 1, $T0, 'run_621');
$store->debugInjectDropRoomMeta(55, false);
$c622 = $engine->cancelRound(55, false, 622, 0, '取消备用轮');
$assertSame(true, $c622['ok'], '20a. 作废未开赛备用轮 622 成功');
$assertSame(null, $store->getRoomMeta(55, false), '20a. 非当前轮作废绝不把 Redis meta 覆写为 622');
$hyd621 = $engine->hydrateRoomFromDb(55, false);
$assertSame(true, $hyd621['hydrated'], '20a. 621 核心数据仍在，重建后仍指向 621');
$assertSame(621, $hyd621['active_round_id'], '20a. 重建后活动轮次仍为 621');
$r621 = $engine->reportScore(55, false, 621, 'run_621', 'u621', 40, $s621['meta']['round_start_ms'] + 5000, false);
$assertSame('OK', $r621['code'], '20a. 第 621 轮继续上报正常');

// 20b: 比赛中 Redis 全部数据丢失 -> hydrateRoomFromDb 严禁返回虚假就绪，必须置 anomaly 并返回 MID_RACE_CACHE_LOST！
$store->debugWipeAllCache();
$hydLost = $engine->hydrateRoomFromDb(55, false);
$assertSame(false, $hydLost['hydrated'], '20b. 赛中 Redis 全丢绝不返回虚假就绪');
$assertSame('anomaly', $hydLost['status'], '20b. 明确转为 anomaly 暂停等待主持人重赛');
$assertSame('MID_RACE_CACHE_LOST', $hydLost['code'], '20b. 明确返回 MID_RACE_CACHE_LOST');
$assertSame('anomaly', $repo->findRound(621)['status'], '20b. DB 同步落盘 anomaly');

// 20c: 仅删除 final_players 中冠军 1 条（保留 __ready__）-> 必须检出 cache_missing，绝不误判未参赛 0 分！
$repo->seedRound([
    'id' => 630, 'config_id' => 56, 'is_rehearsal' => 0, 'status' => 'waiting',
    'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '630',
]);
$engine->joinRound(56, false, 630, 'champ630', $T0);
$engine->joinRound(56, false, 630, 'other630', $T0);
$s630 = $engine->startRound(56, false, 630, 1, $T0, 'run_630');
$engine->reportScore(56, false, 630, 'run_630', 'champ630', 130, $s630['meta']['round_start_ms'] + 12000, true);
$engine->reportScore(56, false, 630, 'run_630', 'other630', 60, $s630['meta']['round_start_ms'] + 12000, true);
$engine->settleRound(630, $s630['meta']['settle_at_ms']);
$store->debugInjectDeleteSingleFinishedPlayer(56, false, 630, 'champ630');
$g630Miss = $engine->getGuestState(56, false, 'champ630', $s630['meta']['settle_at_ms'] + 100);
$assertSame(false, $g630Miss['hydrated'], '20c. 单条冠军记录丢失必须返回 hydrated=false');
$assertSame('cache_missing', $g630Miss['result_status'], '20c. 返回 cache_missing 绝不误判未参赛 0 分');

// 20d: DB 已 finished，但缓存修复写回 Redis 失败 -> 必须如实返回 ok=false & CACHE_REPAIR_FAILED，绝不误报 REPAIRED_FROM_DB！
$store->failNextFinishedCacheWrite = true;
$repFail = $engine->settleRound(630, $s630['meta']['settle_at_ms'] + 500);
$assertSame(false, $repFail['ok'], '20d. 缓存修复失败返回 ok=false');
$assertSame('CACHE_REPAIR_FAILED', $repFail['code'], '20d. 返回 CACHE_REPAIR_FAILED 供后续重试');
$assertSame(false, $repFail['cache_repaired'], '20d. 明确标注 cache_repaired=false');

// ===========================================================================
// 21. v3 审计 P0-1a 回归：缓存重建与主持人作废并发交错，绝不允许旧版本 rev=2 回写覆盖已作废 rev=3！
// ===========================================================================
{
    $hookStore = new class extends InMemoryShakeStore {
        /** @var ?callable */
        public $beforeWriteMetaHook = null;
        public int $rejectedStaleWrites = 0;

        public function writeRoomMetaGuarded(
            int $configId,
            bool $isRehearsal,
            array $meta,
            bool $allowSameRevRepair = false,
            int $ttlSec = 86400
        ): array {
            if ($this->beforeWriteMetaHook !== null) {
                $cb = $this->beforeWriteMetaHook;
                $this->beforeWriteMetaHook = null;
                $cb($configId, $isRehearsal, $meta);
            }
            $res = parent::writeRoomMetaGuarded($configId, $isRehearsal, $meta, $allowSameRevRepair, $ttlSec);
            if (!$res['written']) {
                $this->rejectedStaleWrites++;
            }
            return $res;
        }
    };
    $hookRepo = new InMemoryRoundRepository();
    $hookEngine = new WeddingShakeEngine($hookStore, $hookRepo);

    $hookRepo->seedRound([
        'id' => 641, 'config_id' => 61, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 30, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '641',
    ]);
    $hookEngine->joinRound(61, false, 641, 'g641', $T0);
    $s641 = $hookEngine->startRound(61, false, 641, 1, $T0, 'run_641');
    $assertSame(2, $s641['state_rev'], '21a. 开赛后初始 state_rev=2');
    $r130 = $hookEngine->reportScore(61, false, 641, 'run_641', 'g641', 130, $s641['meta']['round_start_ms'] + 12000, false);
    $assertSame(130, $r130['confirmed_count'], '21a. 宾客已得 130 分');

    // 丢失 Redis meta，模拟 hydrateRoomFromDb 已读 DB 并通过 DB 复核、正要写入 Redis 的瞬间，主持人并发作废！
    $hookStore->debugInjectDropRoomMeta(61, false);
    $cancelResInHook = null;
    $hookStore->beforeWriteMetaHook = static function () use ($hookEngine, &$cancelResInHook): void {
        $cancelResInHook = $hookEngine->cancelRound(61, false, 641, 2, '现场突发作废');
    };
    $hydRes = $hookEngine->hydrateRoomFromDb(61, false);

    $assertSame(true, $cancelResInHook['ok'], '21a. 主持人并发作废成功');
    $assertSame(3, $cancelResInHook['state_rev'], '21a. 作废后权威 state_rev=3');
    $assertSame(1, $hookStore->rejectedStaleWrites, '21a. 原子版本守卫拦截了旧版本 rev=2 的回写');
    $assertSame('cancelled', $hydRes['status'], '21a. 缓存重建服从最新权威状态 cancelled');
    $assertSame('STALE_HYDRATE_SUPERSEDED', $hydRes['code'] ?? '', '21a. 返回 STALE_HYDRATE_SUPERSEDED');
    $assertSame('cancelled', $hookRepo->findRound(641)['status'], '21a. DB 保持 cancelled');
    $scr641 = $hookEngine->getScreenState(61, false, $s641['meta']['round_start_ms'] + 15000);
    $assertSame('cancelled', $scr641['status'], '21a. 大屏状态保持 cancelled，绝不回退为 running/draining');
    $assertSame(3, $scr641['state_rev'], '21a. 大屏 state_rev 保持 3，绝不回退到 2');
    $r131 = $hookEngine->reportScore(61, false, 641, 'run_641', 'g641', 131, $s641['meta']['round_start_ms'] + 16000, false);
    $assertSame(false, $r131['accepted'], '21a. 已作废比赛绝不能继续计分到 131');
}

// ===========================================================================
// 22. v3 审计 P0-1b 回归：缓存重建与结算、开启下一轮并发交错，绝不覆盖已完成/新轮次！
// ===========================================================================
{
    $hookStore2 = new class extends InMemoryShakeStore {
        /** @var ?callable */
        public $beforeWriteMetaHook = null;
        public int $rejectedStaleWrites = 0;

        public function writeRoomMetaGuarded(
            int $configId,
            bool $isRehearsal,
            array $meta,
            bool $allowSameRevRepair = false,
            int $ttlSec = 86400
        ): array {
            if ($this->beforeWriteMetaHook !== null) {
                $cb = $this->beforeWriteMetaHook;
                $this->beforeWriteMetaHook = null;
                $cb($configId, $isRehearsal, $meta);
            }
            $res = parent::writeRoomMetaGuarded($configId, $isRehearsal, $meta, $allowSameRevRepair, $ttlSec);
            if (!$res['written']) {
                $this->rejectedStaleWrites++;
            }
            return $res;
        }
    };
    $hookRepo2 = new InMemoryRoundRepository();
    $hookEngine2 = new WeddingShakeEngine($hookStore2, $hookRepo2);

    $hookRepo2->seedRound([
        'id' => 642, 'config_id' => 62, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '642',
    ]);
    $hookRepo2->seedRound([
        'id' => 643, 'config_id' => 62, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '643',
    ]);
    $hookEngine2->joinRound(62, false, 642, 'g642', $T0);
    $s642 = $hookEngine2->startRound(62, false, 642, 1, $T0, 'run_642');
    $hookEngine2->reportScore(62, false, 642, 'run_642', 'g642', 120, $s642['meta']['round_start_ms'] + 12000, true);

    // 22a: 重建写回前并发完成结算（rev=3）并开启第 643 轮（rev=4）-> 旧第 642 轮 rev=2 回写必须被拒绝！
    $hookStore2->debugInjectDropRoomMeta(62, false);
    $hookStore2->beforeWriteMetaHook = static function () use ($hookEngine2, $hookStore2, $s642, $T0): void {
        // 先补回 642 meta 完成结算，再立刻开启 643 轮
        $hookStore2->writeRoomMetaGuarded(62, false, $s642['meta'], true);
        $hookEngine2->settleRound(642, $s642['meta']['settle_at_ms']);
        $hookEngine2->joinRound(62, false, 643, 'g643', $s642['meta']['settle_at_ms'] + 100);
        $hookEngine2->startRound(62, false, 643, 3, $s642['meta']['settle_at_ms'] + 200, 'run_643');
    };
    $hyd642 = $hookEngine2->hydrateRoomFromDb(62, false);
    $assertSame(1, $hookStore2->rejectedStaleWrites, '22a. 旧轮 rev=2 重建被原子版本守卫拒绝');
    $assertSame('STALE_HYDRATE_SUPERSEDED', $hyd642['code'] ?? '', '22a. 返回 STALE_HYDRATE_SUPERSEDED');
    $curMeta62 = $hookStore2->getRoomMeta(62, false);
    $assertSame(643, (int)$curMeta62['active_round_id'], '22a. 房间活动轮次保持新轮 643，未被旧轮覆盖');
    $assertSame(4, (int)$curMeta62['state_rev'], '22a. 房间版本保持 rev=4');
}

// ===========================================================================
// 23. v3 审计 P0-1c 回归：分布式互斥锁唯一持有者令牌与原子释放（防锁过期误删他人新锁）
// ===========================================================================
{
    $lockStore = new InMemoryShakeStore();
    $tokA = $lockStore->acquireLock('la:wshake:test:owner_lock', 5);
    $assertTrue(is_string($tokA) && $tokA !== '', '23. Worker A 获取锁返回非空唯一 token');
    $assertSame(null, $lockStore->acquireLock('la:wshake:test:owner_lock', 5), '23. 锁持有期间 Worker B 无法重复获取');

    // 模拟锁 TTL 过期，Worker B 抢到新锁
    $lockStore->debugExpireLock('la:wshake:test:owner_lock');
    $tokB = $lockStore->acquireLock('la:wshake:test:owner_lock', 5);
    $assertTrue(is_string($tokB) && $tokB !== '' && $tokB !== $tokA, '23. 过期后 Worker B 获取新锁且 token 不同');

    // Worker A 迟到执行 releaseLock($tokA) -> 必须返回 false，绝不能误删 Worker B 的新锁！
    $assertSame(false, $lockStore->releaseLock('la:wshake:test:owner_lock', $tokA), '23. Worker A 旧 token 释放被拒绝');
    $assertSame(null, $lockStore->acquireLock('la:wshake:test:owner_lock', 5), '23. Worker B 的锁仍完好，Worker C 无法抢占');

    // Worker B 用自己的 token 正常释放
    $assertSame(true, $lockStore->releaseLock('la:wshake:test:owner_lock', $tokB), '23. Worker B 凭正确 token 原子释放成功');
    $tokC = $lockStore->acquireLock('la:wshake:test:owner_lock', 5);
    $assertTrue(is_string($tokC) && $tokC !== '', '23. 释放后 Worker C 可正常获取锁');
}

// ===========================================================================
// 24. v3 审计 P0-2 回归：比赛中 Redis 全丢后先触发重复 startRound，绝不能恢复虚假 running / 0 分！
// ===========================================================================
{
    $repo->seedRound([
        'id' => 650, 'config_id' => 65, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 30, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '650',
    ]);
    $engine->joinRound(65, false, 650, 'champ650', $T0);
    $s650 = $engine->startRound(65, false, 650, 1, $T0, 'run_650');
    $r650 = $engine->reportScore(65, false, 650, 'run_650', 'champ650', 130, $s650['meta']['round_start_ms'] + 12000, false);
    $assertSame(130, $r650['confirmed_count'], '24. 宾客已得 130 分');

    // 模拟比赛中 Redis 全丢后，先调用一次重复 startRound（未先调 hydrateRoomFromDb）
    $store->debugWipeAllCache();
    $dupStart = $engine->startRound(65, false, 650, 0, $s650['meta']['round_start_ms'] + 13000);
    $assertSame(false, $dupStart['ok'], '24. 赛中缓存全丢后重复开赛必须失败');
    $assertSame('MID_RACE_CACHE_LOST', $dupStart['code'], '24. startRound 走统一恢复入口立即识别 MID_RACE_CACHE_LOST');
    $assertSame('anomaly', $dupStart['status'], '24. 直接进入 anomaly 暂停状态');
    $assertSame('anomaly', $repo->findRound(650)['status'], '24. DB 同步落盘 anomaly');

    // 查询宾客状态必须显示 anomaly，绝不能返回虚假 running / hydrated=true / 0 分！
    $gs650 = $engine->getGuestState(65, false, 'champ650', $s650['meta']['round_start_ms'] + 14000);
    $assertSame('anomaly', $gs650['status'], '24. 宾客端状态为 anomaly，绝非虚假 running');
}

// ===========================================================================
// 25. v4 审计 P0-1a 回归：重复结算并发交错（请求 B 锁前读旧态 -> A 完成结算 -> B 获锁）大屏绝不卡在 settling 且可立刻开下一轮！
// ===========================================================================
{
    $p01Store = new class extends InMemoryShakeStore {
        /** @var ?callable */
        public $beforeAcquireSettleLockHook = null;

        public function acquireLock(string $lockKey, int $ttlSec = 5): ?string
        {
            if ($this->beforeAcquireSettleLockHook !== null && str_contains($lockKey, ':settle_lock:')) {
                $cb = $this->beforeAcquireSettleLockHook;
                $this->beforeAcquireSettleLockHook = null;
                $cb();
            }
            return parent::acquireLock($lockKey, $ttlSec);
        }
    };
    $p01Repo = new InMemoryRoundRepository();
    $p01Engine = new WeddingShakeEngine($p01Store, $p01Repo);

    $p01Repo->seedRound([
        'id' => 661, 'config_id' => 66, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '661',
    ]);
    $p01Repo->seedRound([
        'id' => 662, 'config_id' => 66, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '662',
    ]);
    $p01Engine->joinRound(66, false, 661, 'u661', $T0);
    $s661 = $p01Engine->startRound(66, false, 661, 1, $T0, 'run_661');
    $p01Engine->reportScore(66, false, 661, 'run_661', 'u661', 125, $s661['meta']['round_start_ms'] + 12000, true);

    // 模拟请求 B 先读取到未完成轮次，随后在获取 settle_lock 前请求 A 完成结算并释放锁！
    $settleARes = null;
    $p01Store->beforeAcquireSettleLockHook = static function () use ($p01Engine, $s661, &$settleARes): void {
        $settleARes = $p01Engine->settleRound(661, $s661['meta']['settle_at_ms']);
    };
    $settleBRes = $p01Engine->settleRound(661, $s661['meta']['settle_at_ms']);

    $assertSame(true, $settleARes['ok'], '25a. 请求 A 正常完成结算');
    $assertSame('finished', $settleARes['status'], '25a. 请求 A 落态 finished');
    $assertSame(true, $settleBRes['ok'], '25a. 请求 B 锁内重读 DB 权威终态后安全返回 REPAIRED_FROM_DB');
    $assertSame('REPAIRED_FROM_DB', $settleBRes['code'], '25a. 请求 B 返回 REPAIRED_FROM_DB');

    $scr661 = $p01Engine->getScreenState(66, false, $s661['meta']['settle_at_ms'] + 100);
    $assertSame('finished', $scr661['status'], '25a. 重复结算后大屏保持 finished，绝不退回 settling');
    $assertSame(3, $scr661['state_rev'], '25a. state_rev 保持 3');

    // 直接测试冻结脚本：对已 finished 的 meta 调用 freezeRunAtomic 必须被 TERMINAL_STATUS_FINISHED 拦截且不改 status！
    $freezeOnFinished = $p01Store->freezeRunAtomic(66, false, 661, 'run_661', $s661['meta']['settle_at_ms'] + 200, 1);
    $assertSame(false, $freezeOnFinished['ok'], '25a. 冻结脚本严禁覆盖已 finished 状态');
    $assertSame('TERMINAL_STATUS_FINISHED', $freezeOnFinished['anomaly_reason'], '25a. 返回 TERMINAL_STATUS_FINISHED');
    $assertSame('finished', $p01Store->getRoomMeta(66, false)['status'], '25a. Redis meta 仍为 finished');

    // 结算后可立即开启下一轮 662（绝不返回 ROUND_ALREADY_ACTIVE！）
    $p01Engine->joinRound(66, false, 662, 'u661', $s661['meta']['settle_at_ms'] + 300);
    $s662 = $p01Engine->startRound(66, false, 662, 3, $s661['meta']['settle_at_ms'] + 400, 'run_662');
    $assertSame(true, $s662['ok'], '25a. 重复结算后可立即开启第 662 轮');
    $assertSame(4, $s662['state_rev'], '25a. 第 662 轮 state_rev=4');
}

// ===========================================================================
// 26. v4 审计 P0-1b 回归：已进入 anomaly 的比赛再次结算，绝不退回 settling！
// ===========================================================================
{
    $p01bStore = new InMemoryShakeStore();
    $p01bRepo = new InMemoryRoundRepository();
    $p01bEngine = new WeddingShakeEngine($p01bStore, $p01bRepo);

    $p01bRepo->seedRound([
        'id' => 663, 'config_id' => 67, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '663',
    ]);
    $p01bEngine->joinRound(67, false, 663, 'u663', $T0);
    $s663 = $p01bEngine->startRound(67, false, 663, 1, $T0, 'run_663');
    $p01bStore->debugInjectDropAliveMarker(67, false, 'run_663');

    $an1 = $p01bEngine->settleRound(663, $s663['meta']['settle_at_ms']);
    $assertSame('anomaly', $an1['status'], '26. 首次冻结异常进入 anomaly');
    $an2 = $p01bEngine->settleRound(663, $s663['meta']['settle_at_ms'] + 500);
    $assertSame('ALREADY_ANOMALY', $an2['code'], '26. 异常比赛再次结算返回 ALREADY_ANOMALY');
    $assertSame('anomaly', $an2['status'], '26. 仍保持 anomaly');
    $scr663 = $p01bEngine->getScreenState(67, false, $s663['meta']['settle_at_ms'] + 600);
    $assertSame('anomaly', $scr663['status'], '26. 大屏保持 anomaly，绝不退回 settling');
}

// ===========================================================================
// 27. v4 审计 P0-2a 回归：控制锁过期后旧 cancelCountdown 恢复执行，绝不把已开启的第 2 轮覆写回第 1 轮！
// ===========================================================================
{
    $p02Store = new InMemoryShakeStore();
    $p02Repo = new class extends InMemoryRoundRepository {
        /** @var ?callable */
        public $beforeCancelCountdownTxHook = null;

        public function cancelCountdownTransaction(
            int $configId,
            bool $isRehearsal,
            int $roundId,
            string $expectedRunInstanceId,
            int $expectedStateRev
        ): array {
            if ($this->beforeCancelCountdownTxHook !== null) {
                $cb = $this->beforeCancelCountdownTxHook;
                $this->beforeCancelCountdownTxHook = null;
                $cb();
            }
            return parent::cancelCountdownTransaction($configId, $isRehearsal, $roundId, $expectedRunInstanceId, $expectedStateRev);
        }
    };
    $p02Engine = new WeddingShakeEngine($p02Store, $p02Repo);

    $p02Repo->seedRound([
        'id' => 671, 'config_id' => 68, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '671',
    ]);
    $p02Repo->seedRound([
        'id' => 672, 'config_id' => 68, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '672',
    ]);
    $p02Engine->joinRound(68, false, 671, 'u671', $T0);
    $s671 = $p02Engine->startRound(68, false, 671, 1, $T0, 'run_671');
    $assertSame(2, $s671['state_rev'], '27a. 第 1 轮开赛 rev=2');

    // A 发起取消倒计时读取第 1 轮 meta(rev=2) 后暂停 -> 控制锁过期 -> B 作废第 1 轮(rev=3)并开启第 2 轮(rev=4) -> A 恢复执行！
    $p02Repo->beforeCancelCountdownTxHook = static function () use ($p02Store, $p02Engine, $T0): void {
        $p02Store->debugExpireLock('la:wshake:68:live:ctrl_lock');
        $c1 = $p02Engine->cancelRound(68, false, 671, 2, '现场重来');
        if (!$c1['ok']) {
            throw new RuntimeException('expected cancelRound to succeed');
        }
        $p02Engine->joinRound(68, false, 672, 'u671', $T0 + 100);
        $s2 = $p02Engine->startRound(68, false, 672, 3, $T0 + 200, 'run_672');
        if (!$s2['ok']) {
            throw new RuntimeException('expected startRound(672) to succeed');
        }
    };
    $staleCancelCd = $p02Engine->cancelCountdown(68, false, 671, 2, $T0 + 1000);
    $assertSame(false, $staleCancelCd['ok'], '27a. 锁过期后恢复的旧 cancelCountdown 必须被 DB 事务拒绝');
    $assertSame(672, (int)$p02Repo->findRoomState(68, false)['active_round_id'], '27a. DB 房间当前轮次保持第 672 轮');
    $assertSame(4, (int)$p02Repo->findRoomState(68, false)['state_rev'], '27a. DB 版本保持 rev=4，绝不回退到 3');
    $assertSame('preparing', $p02Repo->findRoomState(68, false)['status'], '27a. DB 状态保持 preparing');
    $assertSame('cancelled', $p02Repo->findRound(671)['status'], '27a. 第 671 轮保持 cancelled，绝不被改回 waiting');

    // 丢失房间缓存并重建，必须重建出正确的第 672 轮！
    $p02Store->debugInjectDropRoomMeta(68, false);
    $hyd68 = $p02Engine->hydrateRoomFromDb(68, false);
    $assertSame(true, $hyd68['hydrated'], '27a. 丢 meta 后从 DB 正确重建');
    $assertSame(672, $hyd68['active_round_id'], '27a. 重建结果仍是第 672 轮');
}

// ===========================================================================
// 28. v4 审计 P0-2b 回归：无第 2 轮时，锁过期旧 cancelCountdown / earlyStopRound 绝不能把已作废比赛恢复为 waiting！
// ===========================================================================
{
    $p02bStore = new InMemoryShakeStore();
    $p02bRepo = new class extends InMemoryRoundRepository {
        /** @var ?callable */
        public $beforeCancelCountdownTxHook = null;

        public function cancelCountdownTransaction(
            int $configId,
            bool $isRehearsal,
            int $roundId,
            string $expectedRunInstanceId,
            int $expectedStateRev
        ): array {
            if ($this->beforeCancelCountdownTxHook !== null) {
                $cb = $this->beforeCancelCountdownTxHook;
                $this->beforeCancelCountdownTxHook = null;
                $cb();
            }
            return parent::cancelCountdownTransaction($configId, $isRehearsal, $roundId, $expectedRunInstanceId, $expectedStateRev);
        }
    };
    $p02bEngine = new WeddingShakeEngine($p02bStore, $p02bRepo);

    $p02bRepo->seedRound([
        'id' => 673, 'config_id' => 69, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '673',
    ]);
    $p02bEngine->joinRound(69, false, 673, 'u673', $T0);
    $p02bEngine->startRound(69, false, 673, 1, $T0, 'run_673');

    $p02bRepo->beforeCancelCountdownTxHook = static function () use ($p02bStore, $p02bEngine): void {
        $p02bStore->debugExpireLock('la:wshake:69:live:ctrl_lock');
        $p02bEngine->cancelRound(69, false, 673, 2, '作废本轮');
    };
    $staleCd2 = $p02bEngine->cancelCountdown(69, false, 673, 2, $T0 + 1000);
    $assertSame(false, $staleCd2['ok'], '28. 旧 cancelCountdown 被拒绝');
    $assertSame('cancelled', $p02bRepo->findRound(673)['status'], '28. 已作废轮次保持 cancelled，绝不恢复为 waiting');
    $restartAttempt = $p02bEngine->startRound(69, false, 673, 3, $T0 + 2000);
    $assertSame(false, $restartAttempt['ok'], '28. 已作废轮次绝不能被再次开启');
    $assertSame('ROUND_TERMINATED', $restartAttempt['code'], '28. 返回 ROUND_TERMINATED');
}

// ===========================================================================
// 29. v4 审计 P1-1 回归：倒计时结束前 500ms 丢失 meta，第 2 位宾客入场自动恢复并补入花名册，结算归档 2 人！
// ===========================================================================
{
    $p11Store = new InMemoryShakeStore();
    $p11Repo = new InMemoryRoundRepository();
    $p11Engine = new WeddingShakeEngine($p11Store, $p11Repo);

    $p11Repo->seedRound([
        'id' => 680, 'config_id' => 60, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '680',
    ]);
    $p11Engine->joinRound(60, false, 680, 'cd_guest_1', $T0);
    $s680 = $p11Engine->startRound(60, false, 680, 1, $T0, 'run_680');
    $m680 = $s680['meta'];

    // 倒计时结束前 500ms 模拟房间 meta 丢失
    $p11Store->debugInjectDropRoomMeta(60, false);
    $j2 = $p11Engine->joinRound(60, false, 680, 'cd_guest_2', $m680['round_start_ms'] - 500);
    $assertSame(true, $j2['joined'], '29. 第 2 位宾客入场成功');
    $assertSame(true, $j2['admitted_to_current_run'], '29. 自动恢复 meta 后成功补入当前花名册');
    $assertSame('ADMITTED_TO_RUN', $j2['code'], '29. 返回 ADMITTED_TO_RUN 而非 JOINED_WAITING');
    $assertSame(2, $j2['joined_count'], '29. 报名花名册人数为 2');

    // 开赛后两位宾客均正常计分且最终结算归档 2 人！
    $r1 = $p11Engine->reportScore(60, false, 680, 'run_680', 'cd_guest_1', 80, $m680['round_start_ms'] + 12000, true);
    $r2 = $p11Engine->reportScore(60, false, 680, 'run_680', 'cd_guest_2', 95, $m680['round_start_ms'] + 12000, true);
    $assertSame(true, $r1['accepted'], '29. 宾客 1 正常计分');
    $assertSame(true, $r2['accepted'], '29. 宾客 2 正常计分（不再返回 NOT_IN_ROSTER）');

    $set680 = $p11Engine->settleRound(680, $m680['settle_at_ms']);
    $assertSame(true, $set680['ok'], '29. 结算成功');
    $assertSame(2, count($p11Repo->findRoundRecords(680)), '29. DB 实际归档 2 名宾客成绩');
}

// ===========================================================================
// 30. v5 审计 P0-1a 回归：第 1 轮结算缓存写回失败（Redis 滞留 settling）后立即开第 2 轮，自动协调并成功开赛！
// ===========================================================================
{
    $v6s1 = new InMemoryShakeStore();
    $v6r1 = new InMemoryRoundRepository();
    $v6e1 = new WeddingShakeEngine($v6s1, $v6r1);

    $v6r1->seedRound([
        'id' => 681, 'config_id' => 91, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '681',
    ]);
    $v6r1->seedRound([
        'id' => 682, 'config_id' => 91, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '682',
    ]);
    $v6e1->joinRound(91, false, 681, 'u681', $T0);
    $v6e1->joinRound(91, false, 682, 'u682', $T0);
    $s681 = $v6e1->startRound(91, false, 681, 1, $T0, 'run_681');
    $v6e1->reportScore(91, false, 681, 'run_681', 'u681', 120, $s681['meta']['round_start_ms'] + 12000, true);

    // 注入第 1 轮结算后缓存回写失败 -> DB 已 finished(rev=3)，Redis 滞留 settling(rev=2)
    $v6s1->failNextFinishedCacheWrite = true;
    $set681 = $v6e1->settleRound(681, $s681['meta']['settle_at_ms']);
    $assertSame('COMMITTED_CACHE_DEFERRED', $set681['code'], '30. 第 1 轮 DB 已提交、缓存待补齐');
    $assertSame('settling', $v6s1->getRoomMeta(91, false)['status'], '30. 此时 Redis 仍滞留 settling');

    // 主持人立即开启第 2 轮 -> 预协调补齐第 1 轮缓存并正常开启第 2 轮，绝不把第 2 轮误判为 MID_RACE_CACHE_LOST！
    $s682 = $v6e1->startRound(91, false, 682, 3, $s681['meta']['settle_at_ms'] + 500, 'run_682');
    $assertSame(true, $s682['ok'], '30. 上一轮滞留 settling 时开启第 2 轮自动协调成功');
    $assertSame(4, $s682['state_rev'], '30. 第 2 轮 state_rev=4');
    $assertSame('preparing', $v6r1->findRound(682)['status'], '30. DB 第 2 轮正常落盘 preparing');
    $assertSame(682, (int)$v6s1->getRoomMeta(91, false)['active_round_id'], '30. Redis 大屏指向第 2 轮');
}

// ===========================================================================
// 31. v5 审计 P0-1b 回归：两阶段开赛（initializing）失败补偿、初始化期间并发恢复与宕机续跑
// ===========================================================================
{
    // 31a: DB 已落盘 initializing，但 Redis casStartRunOnce 抛异常 -> 补偿回滚回 waiting，后续重试成功！
    $v6s2 = new InMemoryShakeStore();
    $v6r2 = new InMemoryRoundRepository();
    $v6e2 = new WeddingShakeEngine($v6s2, $v6r2);
    $v6r2->seedRound([
        'id' => 683, 'config_id' => 92, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '683',
    ]);
    $v6e2->joinRound(92, false, 683, 'u683', $T0);
    $v6s2->failNextCasStart = true;
    $failStart = $v6e2->startRound(92, false, 683, 1, $T0);
    $assertSame(false, $failStart['ok'], '31a. Redis 初始化异常时开赛返回失败');
    $assertSame('REDIS_START_EXCEPTION', $failStart['code'], '31a. 返回 REDIS_START_EXCEPTION');
    $assertSame('waiting', $v6r2->findRound(683)['status'], '31a. 补偿事务将 DB 轮次干净回滚为 waiting，绝不留 preparing 或 anomaly');
    $assertSame('waiting', $v6r2->findRoomState(92, false)['status'], '31a. DB 房间状态同步回滚为 waiting');

    $retryStart = $v6e2->startRound(92, false, 683, (int)$failStart['state_rev'], $T0 + 500);
    $assertSame(true, $retryStart['ok'], '31a. Redis 恢复后重试开赛成功');
    $assertSame('preparing', $v6r2->findRound(683)['status'], '31a. 重试后 DB 转正为 preparing');

    // 31b: DB 刚提交 initializing、Redis 尚未初始化时，并发宾客触发 hydrateRoomFromDb -> 返回 ROUND_INITIALIZING_RETRY，绝不置 anomaly！
    $v6s3 = new InMemoryShakeStore();
    $v6r3 = new InMemoryRoundRepository();
    $v6e3 = new WeddingShakeEngine($v6s3, $v6r3);
    $v6r3->seedRound([
        'id' => 684, 'config_id' => 93, 'is_rehearsal' => 1, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '684',
    ]);
    $v6r3->beginStartRoundTransaction(93, true, 684, 1, [
        'run_instance_id' => 'run_684_init',
        'prepare_start_ms' => $T0,
        'countdown_start_ms' => $T0 + 3500,
        'round_start_ms' => $T0 + 6500,
        'round_end_ms' => $T0 + 21500,
        'settle_at_ms' => $T0 + 24000,
        'joined_count' => 0,
    ]);
    $hydDuringInit = $v6e3->hydrateRoomFromDb(93, true, 684);
    $assertSame('initializing', $hydDuringInit['status'], '31b. 初始化期间缓存恢复保持 initializing');
    $assertSame('ROUND_INITIALIZING_RETRY', $hydDuringInit['code'] ?? '', '31b. 返回 ROUND_INITIALIZING_RETRY 绝不误杀');
    $assertSame('initializing', $v6r3->findRound(684)['status'], '31b. DB 绝不被误判为 anomaly');

    // 31c: 前次进程在 initializing 期间中断（未完成 Redis 初始化），再次调用 startRound 自动清理孤儿 initializing 并正常开赛！
    $recoverStart = $v6e3->startRound(93, true, 684, 2, $T0 + 1000);
    $assertSame(true, $recoverStart['ok'], '31c. 孤儿 initializing 自动回滚并重新开赛成功');
    $assertSame('preparing', $v6r3->findRound(684)['status'], '31c. 重新开赛后 DB 为 preparing');
}

// ===========================================================================
// 32. v5 审计 P0-2 回归：跨轮复用 run_instance_id 严格阻断，第 1 轮 130 分绝不可串分到第 2 轮！
// ===========================================================================
{
    $v6s4 = new InMemoryShakeStore();
    $v6r4 = new InMemoryRoundRepository();
    $v6e4 = new WeddingShakeEngine($v6s4, $v6r4);

    $v6r4->seedRound([
        'id' => 685, 'config_id' => 94, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '685',
    ]);
    $v6r4->seedRound([
        'id' => 686, 'config_id' => 94, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '686',
    ]);
    $v6e4->joinRound(94, false, 685, 'guest_A', $T0);
    $s685 = $v6e4->startRound(94, false, 685, 1, $T0, 'shared_run_id');
    $v6e4->reportScore(94, false, 685, 'shared_run_id', 'guest_A', 130, $s685['meta']['round_start_ms'] + 12000, true);
    $v6e4->settleRound(685, $s685['meta']['settle_at_ms']);

    $v6e4->joinRound(94, false, 686, 'guest_B', $s685['meta']['settle_at_ms'] + 100);
    $dupAttempt = $v6e4->startRound(94, false, 686, 3, $s685['meta']['settle_at_ms'] + 200, 'shared_run_id');
    $assertSame(false, $dupAttempt['ok'], '32. 跨轮复用实例 ID 必须失败');
    $assertSame('DUPLICATE_RUN_INSTANCE', $dupAttempt['code'], '32. DB 事务层直接返回 DUPLICATE_RUN_INSTANCE');
    $assertSame('waiting', $v6r4->findRound(686)['status'], '32. 第 2 轮保持 waiting，未留半启动状态');
    // 额外校验 Redis 侧归属绑定：即使拿第 1 轮的 shared_run_id 去检验第 2 轮，isRunDataIntact 必须为 false！
    $assertSame(false, $v6s4->isRunDataIntact(94, false, 686, 'shared_run_id', 1), '32. Redis alive_marker 绑定 round_id，跨轮检查必为 false');
}

// ===========================================================================
// 33. v5 审计 P1-1 回归：全新等待厅大屏实时人数正确显示（非 0）+ 作废后缓存同步禁止第 3 人报名！
// ===========================================================================
{
    $v6s5 = new InMemoryShakeStore();
    $v6r5 = new InMemoryRoundRepository();
    $v6e5 = new WeddingShakeEngine($v6s5, $v6r5);

    $v6r5->seedRound([
        'id' => 691, 'config_id' => 95, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '691',
    ]);
    $v6e5->joinRound(95, false, 691, 'w1', $T0);
    $v6e5->joinRound(95, false, 691, 'w2', $T0 + 50);

    $scrW = $v6e5->getScreenState(95, false, $T0 + 100);
    $assertSame(691, $scrW['active_round_id'], '33. 全新等待厅大屏当前轮次为真实 691（非 0）');
    $assertSame(2, $scrW['joined_count'], '33. 全新等待厅大屏实时人数为 2（非 0）');
    $gsW = $v6e5->getGuestState(95, false, 'w1', $T0 + 100);
    $assertSame(691, $gsW['round_id'], '33. 宾客端当前轮次为真实 691');

    $cancelW = $v6e5->cancelRound(95, false, 691, 1, '取消等待轮');
    $assertSame(true, $cancelW['ok'], '33. 作废等待轮成功');
    $assertSame(true, $cancelW['cache_synced'], '33. 缓存同步标记为 true');
    $assertSame('cancelled', $v6s5->getRoomMeta(95, false)['status'], '33. Redis 缓存同步变为 cancelled');

    $j3AfterCancel = $v6e5->joinRound(95, false, 691, 'w3', $T0 + 200);
    $assertSame(false, $j3AfterCancel['joined'], '33. 作废后第 3 位宾客无法再报名');
}

// ===========================================================================
// 34. v5 审计 P1-2 回归：PHP 检查后、Lua 执行前瞬间丢失 meta -> Lua 原子返回 ROOM_META_MISSING，自动恢复并入花名册！
// ===========================================================================
{
    $v6s6 = new class extends InMemoryShakeStore {
        public bool $dropMetaBeforeNextJoin = false;

        public function joinRoundAtomic(
            int $configId,
            bool $isRehearsal,
            int $roundId,
            string $openid,
            int $nowMs,
            int $maxPlayers = 0,
            int $globalMaxActivePlayers = 0,
            int $globalWindowMs = 1800000
        ): array
        {
            if ($this->dropMetaBeforeNextJoin) {
                $this->dropMetaBeforeNextJoin = false;
                $this->debugInjectDropRoomMeta($configId, $isRehearsal);
            }
            return parent::joinRoundAtomic($configId, $isRehearsal, $roundId, $openid, $nowMs, $maxPlayers, $globalMaxActivePlayers, $globalWindowMs);
        }
    };
    $v6r6 = new InMemoryRoundRepository();
    $v6e6 = new WeddingShakeEngine($v6s6, $v6r6);

    $v6r6->seedRound([
        'id' => 692, 'config_id' => 96, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 2, 'allow_repeat_winner' => 0, 'prize_name' => '692',
    ]);
    $v6e6->joinRound(96, false, 692, 'j1', $T0);
    $s692 = $v6e6->startRound(96, false, 692, 1, $T0, 'run_692');
    $m692 = $s692['meta'];

    // 模拟倒计时期间在 joinRoundAtomic 执行瞬间丢失 meta
    $v6s6->dropMetaBeforeNextJoin = true;
    $j2 = $v6e6->joinRound(96, false, 692, 'j2', $m692['round_start_ms'] - 400);
    $assertSame(true, $j2['admitted_to_current_run'], '34. Lua 原子拦截 ROOM_META_MISSING 并自动恢复补入花名册');
    $assertSame('ADMITTED_TO_RUN', $j2['code'], '34. 返回 ADMITTED_TO_RUN');
    $assertSame(true, $v6e6->reportScore(96, false, 692, 'run_692', 'j1', 80, $m692['round_start_ms'] + 12000, true)['accepted'], '34. j1 正常上报');
    $assertSame(true, $v6e6->reportScore(96, false, 692, 'run_692', 'j2', 95, $m692['round_start_ms'] + 12000, true)['accepted'], '34. j2 正常上报');
    $v6e6->settleRound(692, $m692['settle_at_ms']);
    $assertSame(2, count($v6r6->findRoundRecords(692)), '34. 最终归档 2 人');
}

// ===========================================================================
// 35. v5 审计 P1-3 回归：终态缓存 snapshot / final_players 任意一项写入失败或读回缺失，绝不误报 REPAIRED_FROM_DB！
// ===========================================================================
{
    $v6s7 = new class extends InMemoryShakeStore {
        public bool $dropSnapshotAfterSave = false;
        public bool $dropPlayersAfterSave = false;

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
            $res = parent::saveFinishedCache($configId, $isRehearsal, $roundId, $runInstanceId, $metaIfAllowed, $allowWriteMeta, $finalSnapshot, $playerResults, $newWinnerOpenids, $ttlSec);
            if ($this->dropSnapshotAfterSave) {
                $this->dropSnapshotAfterSave = false;
                $res['snapshot_written'] = false;
                $res['ok'] = false;
            }
            if ($this->dropPlayersAfterSave) {
                $this->dropPlayersAfterSave = false;
                $this->debugInjectDropFinishedPlayersOnly($configId, $isRehearsal, $roundId);
                $res['players_written'] = false;
                $res['ok'] = false;
            }
            return $res;
        }
    };
    $v6r7 = new InMemoryRoundRepository();
    $v6e7 = new WeddingShakeEngine($v6s7, $v6r7);
    $v6r7->seedRound([
        'id' => 693, 'config_id' => 97, 'is_rehearsal' => 0, 'status' => 'waiting',
        'duration_sec' => 15, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '693',
    ]);
    $v6e7->joinRound(97, false, 693, 'p693', $T0);
    $s693 = $v6e7->startRound(97, false, 693, 1, $T0, 'run_693');
    $v6e7->reportScore(97, false, 693, 'run_693', 'p693', 110, $s693['meta']['round_start_ms'] + 12000, true);
    $v6e7->settleRound(693, $s693['meta']['settle_at_ms']);

    $v6s7->dropSnapshotAfterSave = true;
    $repSnapFail = $v6e7->settleRound(693, $s693['meta']['settle_at_ms'] + 200);
    $assertSame(false, $repSnapFail['ok'], '35a. final_snapshot 写入失败绝不返回 ok=true');
    $assertSame('CACHE_REPAIR_FAILED', $repSnapFail['code'], '35a. 返回 CACHE_REPAIR_FAILED');

    $v6s7->dropPlayersAfterSave = true;
    $repPlFail = $v6e7->settleRound(693, $s693['meta']['settle_at_ms'] + 300);
    $assertSame(false, $repPlFail['ok'], '35b. final_players 写入失败绝不返回 ok=true');
    $assertSame('CACHE_REPAIR_FAILED', $repPlFail['code'], '35b. 返回 CACHE_REPAIR_FAILED');
}

// ===========================================================================
// 36. v7 回归：开赛提交前不可计分，数据库确认后可恢复并结算
// ===========================================================================
{
    $v7r = new class extends InMemoryRoundRepository {
        public bool $failFinalizeOnce = true;

        public function finalizeStartRoundTransaction(
            int $configId,
            bool $isRehearsal,
            int $roundId,
            string $runInstanceId,
            int $expectedStateRev,
            int $actualJoinedCount
        ): array {
            if ($this->failFinalizeOnce) {
                $this->failFinalizeOnce = false;
                throw new RuntimeException('SIMULATED_PROCESS_INTERRUPTION_BEFORE_DB_FINALIZE');
            }
            return parent::finalizeStartRoundTransaction($configId, $isRehearsal, $roundId, $runInstanceId, $expectedStateRev, $actualJoinedCount);
        }
    };
    $v7s = new InMemoryShakeStore();
    $v7e = new WeddingShakeEngine($v7s, $v7r);
    $v7r->seedRound(['id' => 701, 'config_id' => 101, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $v7e->joinRound(101, false, 701, 'guest_701', $T0);
    try {
        $v7e->startRound(101, false, 701, 1, $T0, 'run_701');
        $assertTrue(false, '36. 模拟数据库最终确认前中断必须抛出');
    } catch (RuntimeException $e) {
        $assertSame('SIMULATED_PROCESS_INTERRUPTION_BEFORE_DB_FINALIZE', $e->getMessage(), '36. 捕获数据库最终确认前中断');
    }
    $v7meta = $v7s->getRoomMeta(101, false);
    $assertSame('initializing', $v7meta['status'], '36. Redis 保持不可计分的 initializing');
    $assertSame('initializing', $v7r->findRound(701)['status'], '36. 数据库仍为 initializing');
    $v7state = $v7e->getGuestState(101, false, 'guest_701', $T0 + 7000);
    $assertSame(false, $v7state['hydrated'], '36. 数据库确认前宾客端不显示运行中');
    $assertSame('round_initializing', $v7state['result_status'], '36. 返回初始化中状态');
    $v7report = $v7e->reportScore(101, false, 701, 'run_701', 'guest_701', 130, $T0 + 7000, true);
    $assertSame(false, $v7report['accepted'], '36. 数据库确认前终值上报被拒绝');
    $assertSame('ROUND_INACTIVE', $v7report['code'], '36. 上报明确返回 ROUND_INACTIVE');
    $v7settle = $v7e->settleRound(701, $T0 + 22000);
    $assertSame(true, $v7settle['ok'], '36. 结算入口自动恢复开赛并完成归档');
    $assertSame('finished', $v7r->findRound(701)['status'], '36. 数据库最终落为 finished');
    $assertSame(1, count($v7r->records[701] ?? []), '36. 完整归档 1 名已报名宾客');
}

// ===========================================================================
// 37. v7 回归：等待厅 Redis 全失效时禁止丢失已报名宾客后空场开赛
// ===========================================================================
{
    $v7s = new InMemoryShakeStore();
    $v7r = new InMemoryRoundRepository();
    $v7e = new WeddingShakeEngine($v7s, $v7r);
    $v7r->seedRound(['id' => 702, 'config_id' => 102, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $v7e->joinRound(102, false, 702, 'guest_702_a', $T0);
    $v7e->joinRound(102, false, 702, 'guest_702_b', $T0 + 1);
    $assertSame(2, (int)$v7r->findRound(702)['joined_count'], '37. 等待厅人数单调持久化到数据库');
    $v7s->debugWipeAllCache();
    $v7e->hydrateRoomFromDb(102, false, 702);
    $emptyStart = $v7e->startRound(102, false, 702, 1, $T0 + 100);
    $assertSame(false, $emptyStart['ok'], '37. 报名名单缺失时禁止开赛');
    $assertSame('WAITING_ROSTER_INCOMPLETE', $emptyStart['code'], '37. 等待厅 Redis 丢失后返回 WAITING_ROSTER_INCOMPLETE 拦截开赛');
    $assertSame('waiting', $v7r->findRound(702)['status'], '37. 轮次仍为 waiting，没有生成空榜');
    $assertSame(0, count($v7r->records[702] ?? []), '37. 空名单没有生成错误成绩');
    $v7e->joinRound(102, false, 702, 'guest_702_a', $T0 + 200);
    $v7e->joinRound(102, false, 702, 'guest_702_b', $T0 + 201);
    $restoredStart = $v7e->startRound(102, false, 702, (int)$emptyStart['state_rev'], $T0 + 300, 'run_702_restored');
    $assertSame(true, $restoredStart['ok'], '37. 两名宾客重新入场后可开赛');
    $assertSame(2, (int)$restoredStart['meta']['joined_count'], '37. 恢复花名册完整包含两名宾客');
}

// ===========================================================================
// 38. v7 回归：取消倒计时后同轮实例编号不可复用
// ===========================================================================
{
    $v7s = new InMemoryShakeStore();
    $v7r = new InMemoryRoundRepository();
    $v7e = new WeddingShakeEngine($v7s, $v7r);
    $v7r->seedRound(['id' => 703, 'config_id' => 103, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $v7e->joinRound(103, false, 703, 'guest_703_a', $T0);
    $first = $v7e->startRound(103, false, 703, 1, $T0, 'run_703_old');
    $cancelled = $v7e->cancelCountdown(103, false, 703, $first['state_rev'], $T0 + 6400);
    $v7e->joinRound(103, false, 703, 'guest_703_b', $T0 + 6500);
    $reuse = $v7e->startRound(103, false, 703, $cancelled['state_rev'], $T0 + 6600, 'run_703_old');
    $assertSame(false, $reuse['ok'], '38. 取消后不能复用旧 run_instance_id');
    $assertSame('DUPLICATE_RUN_INSTANCE', $reuse['code'], '38. 旧实例重开被持久唯一键拒绝');
    $second = $v7e->startRound(103, false, 703, $cancelled['state_rev'], $T0 + 6700, 'run_703_new');
    $assertSame(true, $second['ok'], '38. 使用新实例重新开赛成功');
    $assertSame(2, (int)$second['meta']['joined_count'], '38. 新花名册包含取消后入场的宾客');
    $rA = $v7e->reportScore(103, false, 703, 'run_703_new', 'guest_703_a', 20, $second['meta']['round_start_ms'] + 1000);
    $rB = $v7e->reportScore(103, false, 703, 'run_703_new', 'guest_703_b', 25, $second['meta']['round_start_ms'] + 1000);
    $assertSame(true, $rA['accepted'], '38. 原宾客正常计分');
    $assertSame(true, $rB['accepted'], '38. 后入场宾客正常计分');
}

// ===========================================================================
// 39. v7 回归：终态缓存重建失败必须返回失败
// ===========================================================================
{
    $v7s = new InMemoryShakeStore();
    $v7r = new InMemoryRoundRepository();
    $v7e = new WeddingShakeEngine($v7s, $v7r);
    $v7r->seedRound(['id' => 704, 'config_id' => 104, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $v7e->joinRound(104, false, 704, 'guest_704', $T0);
    $v7start = $v7e->startRound(104, false, 704, 1, $T0, 'run_704');
    $v7e->reportScore(104, false, 704, 'run_704', 'guest_704', 60, $v7start['meta']['round_start_ms'] + 1000, true);
    $v7e->settleRound(704, $v7start['meta']['settle_at_ms']);
    $v7s->debugInjectDropFinishedPlayersOnly(104, false, 704);
    $v7s->failNextFinishedCacheWrite = true;
    $failedHydrate = $v7e->hydrateRoomFromDb(104, false);
    $assertSame(false, $failedHydrate['hydrated'], '39. 终态缓存写回失败不能报告重建成功');
    $assertSame('CACHE_REPAIR_FAILED', $failedHydrate['code'], '39. 终态重建如实返回 CACHE_REPAIR_FAILED');
    $retryHydrate = $v7e->hydrateRoomFromDb(104, false);
    $assertSame(true, $retryHydrate['hydrated'], '39. 写入恢复后可重新修复终态缓存');
}

// ===========================================================================
// 40. v8 回归：普通上报排队晚到接近 round_end_ms 时，终值包合法尾分绝不被误杀削分，同时仍严防作弊暴涨
// ===========================================================================
{
    $v8s = new InMemoryShakeStore();
    $v8r = new InMemoryRoundRepository();
    $v8e = new WeddingShakeEngine($v8s, $v8r);
    $v8r->seedRound(['id' => 705, 'config_id' => 105, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 5, 'winner_limit' => 1]);
    $v8e->joinRound(105, false, 705, 'honest_tail', $T0);
    $v8e->joinRound(105, false, 705, 'cheater_tail', $T0);
    $s705 = $v8e->startRound(105, false, 705, 1, $T0, 'run_705');
    $rs705 = $s705['meta']['round_start_ms'];
    $re705 = $s705['meta']['round_end_ms'];

    // 模拟真实排队：honest_tail 在 t=4.95s 才送达普通上报 32 分，紧接着在 t=5.015s 送达终值 37 分（总均速仅 7.4 CPS）
    $n1 = $v8e->reportScore(105, false, 705, 'run_705', 'honest_tail', 32, $re705 - 50, false);
    $assertSame(32, $n1['confirmed_count'], '40a. 延迟到达的普通上报确认 32');
    $f1 = $v8e->reportScore(105, false, 705, 'run_705', 'honest_tail', 37, $re705 + 15, true);
    $assertSame(37, $f1['confirmed_count'], '40a. 紧随其后的合法终值 37 绝不被误杀削为 35');
    $assertSame(true, $f1['final_ack'], '40a. 终值返回 final_ack=true');

    // 模拟极端作弊：cheater_tail 在 t=4.95s 仅 10 分，t=5.015s 妄图一次刷到 300 分 -> 仍被 1.5s 脉冲上限(10+26=36)严控
    $v8e->reportScore(105, false, 705, 'run_705', 'cheater_tail', 10, $re705 - 50, false);
    $fc = $v8e->reportScore(105, false, 705, 'run_705', 'cheater_tail', 300, $re705 + 15, true);
    $assertSame(36, $fc['confirmed_count'], '40b. 作弊脉冲 10->300 仍被严格限幅至 36');
}

// ===========================================================================
// 41. v8 回归：等待厅高并发入场 DB 节流（消除 500 次同行写锁热点），且 Redis 丢失后仍拦截空场开赛
// ===========================================================================
{
    $v8s2 = new InMemoryShakeStore();
    $v8r2 = new class extends InMemoryRoundRepository {
        public int $waitingBumpCalls = 0;

        public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool
        {
            $this->waitingBumpCalls++;
            return parent::bumpWaitingRoundJoinedCount($roundId, $joinedCount);
        }
    };
    $v8e2 = new WeddingShakeEngine($v8s2, $v8r2);
    $v8r2->seedRound(['id' => 706, 'config_id' => 106, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    for ($i = 1; $i <= 50; $i++) {
        $v8e2->joinRound(106, false, 706, 'burst_u_' . $i, $T0 + $i);
    }
    $assertTrue($v8r2->waitingBumpCalls <= 10, '41a. 50人瞬间集中入场节流合并，DB 写次数大幅降低（实测=' . $v8r2->waitingBumpCalls . '）');
    $assertTrue((int)$v8r2->findRound(706)['joined_count'] >= 5, '41b. DB 已记录有效报名基线，防止空场开赛');
    $v8s2->debugWipeAllCache();
    $v8e2->hydrateRoomFromDb(106, false, 706);
    $blocked = $v8e2->startRound(106, false, 706, 1, $T0 + 200);
    $assertSame('WAITING_ROSTER_INCOMPLETE', $blocked['code'], '41c. Redis 全清后依然可靠拦截空场开赛');
}

// ===========================================================================
// 42. v8 回归：Workerman WS 票据 HMAC 签名校验 & Redis Pub/Sub RESP2 增量分片/粘包解析
// ===========================================================================
{
    $signer = new \app\common\service\interact\ws\ShakeTicketSigner('unit_test_secret_key_1234567890');
    $tk = $signer->issue(88, false, 'guest_openid_1', 'guest', 60000, $T0);
    $claims = $signer->verify($tk, $T0 + 1000);
    $assertSame(88, $claims['config_id'] ?? 0, '42a. 合法 WS 票据解析 config_id 正确');
    $assertSame('guest_openid_1', $claims['subject'] ?? '', '42a. 合法 WS 票据解析 subject 正确');
    $assertSame('guest', $claims['role'] ?? '', '42a. 合法 WS 票据解析 role 正确');
    $assertSame(null, $signer->verify($tk, $T0 + 60001), '42b. 过期票据必须被拒绝');
    $assertSame(null, $signer->verify($tk . 'x', $T0 + 1000), '42c. 篡改签名票据必须被拒绝');
    $signerOther = new \app\common\service\interact\ws\ShakeTicketSigner('another_secret_key_0987654321');
    $assertSame(null, $signerOther->verify($tk, $T0 + 1000), '42d. 密钥不匹配票据必须被拒绝');

    $parser = new \app\common\service\interact\ws\ShakeRoomPubSub();
    $subAck = "*3\r\n\$9\r\nsubscribe\r\n\$20\r\nwedding:shake:events\r\n:1\r\n";
    $m1 = '{"event":"round_started","config_id":88}';
    $m2 = '{"event":"round_finished","config_id":88}';
    $stream = $subAck
        . "*3\r\n\$7\r\nmessage\r\n\$20\r\nwedding:shake:events\r\n\$" . strlen($m1) . "\r\n" . $m1 . "\r\n"
        . "*3\r\n\$7\r\nmessage\r\n\$20\r\nwedding:shake:events\r\n\$" . strlen($m2) . "\r\n" . $m2 . "\r\n";
    // 故意按 11 字节随机切碎喂入，模拟 TCP 半包与粘包
    $collected = [];
    for ($off = 0; $off < strlen($stream); $off += 11) {
        foreach ($parser->feed(substr($stream, $off, 11)) as $item) {
            $collected[] = $item;
        }
    }
    $assertSame(2, count($collected), '42e. RESP2 增量解析器正确解出分片粘包后的 2 条 message');
    $assertSame($m1, $collected[0]['payload'] ?? '', '42e. 第 1 条 Pub/Sub 载荷完整');
    $assertSame($m2, $collected[1]['payload'] ?? '', '42e. 第 2 条 Pub/Sub 载荷完整');
}

// ===========================================================================
// 43. 审计回归 #1：领奖码严禁随公开快照广播，仅通过个人已鉴权成绩返回
// ===========================================================================
{
    $s43 = new InMemoryShakeStore();
    $r43 = new InMemoryRoundRepository();
    $e43 = new WeddingShakeEngine($s43, $r43);
    $r43->seedRound(['id' => 801, 'config_id' => 201, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1, 'prize_name' => '定制礼盒']);
    $e43->joinRound(201, false, 801, 'win_u1', $T0 - 500);
    $e43->joinRound(201, false, 801, 'lose_u2', $T0 - 400);
    $st43 = $e43->startRound(201, false, 801, 1, $T0, 'run_801');
    $assertSame(true, $st43['ok'], '43a. 轮次 801 开赛成功');
    $e43->reportScore(201, false, 801, 'run_801', 'win_u1', 66, $st43['meta']['round_start_ms'] + 3000, true);
    $e43->reportScore(201, false, 801, 'run_801', 'lose_u2', 12, $st43['meta']['round_start_ms'] + 3000, true);
    $settle43 = $e43->settleRound(801, $st43['meta']['settle_at_ms']);
    $assertSame(true, $settle43['ok'], '43b. 轮次 801 结算成功');
    $wSnap = $settle43['top_snapshot']['winners'][0] ?? [];
    $assertSame('win_u1', $wSnap['openid'] ?? '', '43b. 结算快照包含中奖者 openid');
    $assertSame(false, array_key_exists('claim_code', $wSnap), '43b. 结算快照绝不包含 claim_code');
    $assertSame(false, array_key_exists('active_claim_key', $wSnap), '43b. 结算快照绝不包含 active_claim_key');

    $scr43 = $e43->getScreenState(201, false, $st43['meta']['settle_at_ms'] + 200);
    $assertSame(false, array_key_exists('claim_code', $scr43['final_snapshot']['winners'][0] ?? []), '43c. 大屏快照不含 claim_code');
    $assertSame(false, array_key_exists('claim_code', $scr43['top'][0] ?? []), '43c. 大屏 top 不含 claim_code');

    // 纵深防御：模拟历史遗留带 claim_code 的快照经 sanitizePublicSnapshot 过滤
    $dirtySnap = [
        'winners' => [['openid' => 'legacy_u', 'score' => 99, 'claim_code' => '7788', 'active_claim_key' => '7788']],
        'top10' => [['openid' => 'legacy_u', 'score' => 99, 'claim_code' => '7788']],
    ];
    $cleanSnap = WeddingShakeEngine::sanitizePublicSnapshot($dirtySnap);
    $assertSame(false, array_key_exists('claim_code', $cleanSnap['winners'][0]), '43d. sanitizePublicSnapshot 剥离 winners.claim_code');
    $assertSame(false, array_key_exists('active_claim_key', $cleanSnap['winners'][0]), '43d. sanitizePublicSnapshot 剥离 winners.active_claim_key');
    $assertSame(false, array_key_exists('claim_code', $cleanSnap['top10'][0]), '43d. sanitizePublicSnapshot 剥离 top10.claim_code');

    // 个人已鉴权成绩仍正常返回自己的领奖码，他人看不到
    $gWin = $e43->getGuestState(201, false, 'win_u1', $st43['meta']['settle_at_ms'] + 200);
    $gLose = $e43->getGuestState(201, false, 'lose_u2', $st43['meta']['settle_at_ms'] + 200);
    $assertTrue($gWin['claim_code'] !== '', '43e. 中奖者本人 getGuestState 正常拿到领奖码');
    $assertSame('', $gLose['claim_code'], '43e. 非中奖者 getGuestState 拿不到任何领奖码');
}

// ===========================================================================
// 44. 审计回归 #4：单场人数上限 + 全服活动人数上限原子校验、幂等重入与名额释放
// ===========================================================================
{
    $s44 = new InMemoryShakeStore();
    $r44 = new InMemoryRoundRepository();
    $e44 = new WeddingShakeEngine($s44, $r44);
    $r44->seedRound(['id' => 811, 'config_id' => 211, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $r44->seedRound(['id' => 812, 'config_id' => 212, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);

    // 单场上限 maxPlayers=2
    $j1 = $e44->joinRound(211, false, 811, 'u1', $T0, 2, 3);
    $j2 = $e44->joinRound(211, false, 811, 'u2', $T0 + 10, 2, 3);
    $j1Dup = $e44->joinRound(211, false, 811, 'u1', $T0 + 20, 2, 3);
    $j3Full = $e44->joinRound(211, false, 811, 'u3', $T0 + 30, 2, 3);
    $assertSame(true, $j1['joined'], '44a. 第 1 人入场成功');
    $assertSame(true, $j2['joined'], '44a. 第 2 人入场成功');
    $assertSame(true, $j1Dup['joined'], '44a. 已入场宾客满员后重入仍幂等放行');
    $assertSame(2, $j1Dup['joined_count'], '44a. 幂等重入不虚增人数');
    $assertSame(false, $j3Full['joined'], '44b. 第 3 人超过单场上限被原子拒绝');
    $assertSame('ROOM_FULL', $j3Full['code'], '44b. 单场满员返回 ROOM_FULL');
    $assertSame(2, $j3Full['joined_count'], '44b. 单场拒绝后计数保持 2');

    // 开赛进入 countdown 后，单场上限依然生效，已入场宾客仍幂等放行
    $st44 = $e44->startRound(211, false, 811, 1, $T0 + 100, 'run_811');
    $assertSame(true, $st44['ok'], '44c. 房间 A 开赛成功');
    $cdDup = $e44->joinRound(211, false, 811, 'u1', $st44['meta']['countdown_start_ms'] + 500, 2, 3);
    $cdFull = $e44->joinRound(211, false, 811, 'u3', $st44['meta']['countdown_start_ms'] + 600, 2, 3);
    $assertSame(true, $cdDup['joined'], '44c. countdown 期间已入场宾客幂等放行');
    $assertSame(false, $cdFull['joined'], '44c. countdown 期间新宾客受单场上限拦截');
    $assertSame('ROOM_FULL', $cdFull['code'], '44c. countdown 期间单场满员返回 ROOM_FULL');

    // 全服上限 globalMax=3（房间 A 占 2 人，房间 B 仅剩 1 个全服名额）
    $b1 = $e44->joinRound(212, false, 812, 'b1', $T0 + 200, 10, 3);
    $b2 = $e44->joinRound(212, false, 812, 'b2', $T0 + 210, 10, 3);
    $b1Dup = $e44->joinRound(212, false, 812, 'b1', $T0 + 220, 10, 3);
    $assertSame(true, $b1['joined'], '44d. 房间 B 第 1 人占满全服 3 人上限');
    $assertSame(false, $b2['joined'], '44d. 房间 B 第 2 人触发全服上限被拒绝');
    $assertSame('GLOBAL_CAPACITY_FULL', $b2['code'], '44d. 全服满载返回 GLOBAL_CAPACITY_FULL');
    $assertSame(true, $b1Dup['joined'], '44d. 全服满载时已在全服集合的宾客重入幂等放行');

    // 房间 A 结算释放 2 个全服名额后，房间 B 新宾客可正常入场
    $e44->reportScore(211, false, 811, 'run_811', 'u1', 30, $st44['meta']['round_start_ms'] + 2000, true);
    $settle44 = $e44->settleRound(811, $st44['meta']['settle_at_ms']);
    $assertSame(true, $settle44['ok'], '44e. 房间 A 结算成功并释放全服名额');
    $b2After = $e44->joinRound(212, false, 812, 'b2', $st44['meta']['settle_at_ms'] + 100, 10, 3);
    $assertSame(true, $b2After['joined'], '44e. 释放名额后房间 B 新宾客成功入场');
}

// ===========================================================================
// 45. 审计回归 #6：正式模式禁止 0 人开赛，彩排模式允许空场测试
// ===========================================================================
{
    $s45 = new InMemoryShakeStore();
    $r45 = new InMemoryRoundRepository();
    $e45 = new WeddingShakeEngine($s45, $r45);
    $r45->seedRound(['id' => 821, 'config_id' => 221, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);
    $r45->seedRound(['id' => 822, 'config_id' => 221, 'is_rehearsal' => 1, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1]);

    $blockedLive = $e45->startRound(221, false, 821, 1, $T0, 'run_821_zero');
    $assertSame(false, $blockedLive['ok'], '45a. 正式模式 0 人报名禁止开赛');
    $assertSame('NO_PARTICIPANTS', $blockedLive['code'], '45a. 正式模式 0 人开赛返回 NO_PARTICIPANTS');
    $assertSame('waiting', $r45->findRound(821)['status'], '45a. 被拦截后轮次保持 waiting');

    // 加入 1 人后正式模式正常开赛
    $e45->joinRound(221, false, 821, 'live_p1', $T0 + 100);
    $okLive = $e45->startRound(221, false, 821, 1, $T0 + 200, 'run_821_ok');
    $assertSame(true, $okLive['ok'], '45b. 至少 1 人报名后正式模式正常开赛');

    // 彩排模式允许 0 人空场开赛与结算
    $okReh = $e45->startRound(221, true, 822, 1, $T0 + 300, 'run_822_reh_zero');
    $assertSame(true, $okReh['ok'], '45c. 彩排模式允许 0 人空场开赛');
    $settleReh = $e45->settleRound(822, $okReh['meta']['settle_at_ms']);
    $assertSame(true, $settleReh['ok'], '45c. 彩排模式 0 人轮次可正常结算');
}

// ===========================================================================
// 46. 互动核心脱敏：公开快照剥离 openid/id/领奖码并生成确定性 guest_key，抽签名单压缩为计数
// ===========================================================================
{
    $snapshot46 = [
        'round_id' => 841,
        'winners' => [
            ['id' => 11, 'openid' => 'oid_win_1', 'score' => 99, 'claim_code' => '7788', 'active_claim_key' => '7788'],
            ['guest_key' => 'g_existing', 'openid' => 'oid_win_2', 'id' => 12, 'score' => 88],
        ],
        'top10' => [
            ['id' => 21, 'openid' => 'oid_top_1', 'score' => 99, 'claim_code' => '7788', 'active_claim_key' => '7788'],
        ],
        'tie_break' => [
            'cutoff_score' => 80,
            'slots_remaining' => 1,
            'tied_openids' => ['o1', 'o2', 'o3'],
            'selected_openids' => ['o2'],
        ],
    ];
    $mapper46 = static fn (string $oid): string => 'gk_' . strtoupper($oid);
    $anon46 = WeddingShakeEngine::anonymizePublicSnapshot($snapshot46, $mapper46);
    $anon46Again = WeddingShakeEngine::anonymizePublicSnapshot($snapshot46, $mapper46);
    $assertSame($anon46, $anon46Again, '46a. anonymizePublicSnapshot 结果确定性稳定');

    $w46 = $anon46['winners'];
    $assertSame(false, array_key_exists('openid', $w46[0]), '46b. winners 剥离 openid');
    $assertSame(false, array_key_exists('id', $w46[0]), '46b. winners 剥离 id');
    $assertSame(false, array_key_exists('claim_code', $w46[0]), '46b. winners 剥离 claim_code');
    $assertSame(false, array_key_exists('active_claim_key', $w46[0]), '46b. winners 剥离 active_claim_key');
    $assertSame('gk_OID_WIN_1', $w46[0]['guest_key'] ?? '', '46c. winners 生成确定性 guest_key');
    $assertSame('g_existing', $w46[1]['guest_key'] ?? '', '46c. 已有 guest_key 保留不被覆盖');
    $assertSame(false, array_key_exists('openid', $w46[1]), '46c. 已有 guest_key 的条目同样剥离 openid/id');
    $assertSame(false, array_key_exists('id', $w46[1]), '46c. 已有 guest_key 的条目同样剥离 id');

    $t46 = $anon46['top10'][0];
    $assertSame('gk_OID_TOP_1', $t46['guest_key'] ?? '', '46d. top10 生成确定性 guest_key');
    $assertSame(false, array_key_exists('openid', $t46), '46d. top10 剥离 openid');
    $assertSame(false, array_key_exists('id', $t46), '46d. top10 剥离 id');
    $assertSame(false, array_key_exists('claim_code', $t46), '46d. top10 剥离 claim_code');
    $assertSame(false, array_key_exists('active_claim_key', $t46), '46d. top10 剥离 active_claim_key');

    $tb46 = $anon46['tie_break'];
    $assertSame(false, array_key_exists('tied_openids', $tb46), '46e. tie_break 剥离 tied_openids');
    $assertSame(false, array_key_exists('selected_openids', $tb46), '46e. tie_break 剥离 selected_openids');
    $assertSame(3, $tb46['tied_count'] ?? -1, '46e. tie_break 保留 tied_count');
    $assertSame(1, $tb46['selected_count'] ?? -1, '46e. tie_break 保留 selected_count');
    $assertSame(80, $tb46['cutoff_score'] ?? -1, '46e. tie_break 保留 cutoff_score');
}

// ===========================================================================
// 47. getGuestState 个人报名状态全生命周期：等待厅 / 赛中 / 结算后均按个人实际报名精准区分
// ===========================================================================
{
    $s47 = new InMemoryShakeStore();
    $r47 = new InMemoryRoundRepository();
    $e47 = new WeddingShakeEngine($s47, $r47);
    $r47->seedRound(['id' => 851, 'config_id' => 231, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 15, 'winner_limit' => 1, 'prize_name' => '报名状态奖']);

    $e47->joinRound(231, false, 851, 'guest_A', $T0);
    // 等待厅存在 active_round_id=851，仅 A 已报名
    $waitA = $e47->getGuestState(231, false, 'guest_A', $T0 + 100);
    $waitB = $e47->getGuestState(231, false, 'guest_B', $T0 + 100);
    $assertSame(true, $waitA['joined'] ?? null, '47a. 等待厅已报名宾客 A joined=true');
    $assertSame(851, $waitA['joined_round_id'] ?? -1, '47a. A joined_round_id=851');
    $assertSame(false, $waitA['in_roster'] ?? null, '47a. 等待厅 A 未开赛 in_roster=false');
    $assertSame(false, $waitB['joined'] ?? null, '47b. 等待厅未报名宾客 B joined=false（不被 active_round_id 误判）');
    $assertSame(0, $waitB['joined_round_id'] ?? -1, '47b. B joined_round_id=0');
    $assertSame(false, $waitB['in_roster'] ?? null, '47b. 等待厅 B in_roster=false');

    $start47 = $e47->startRound(231, false, 851, 1, $T0, 'run_851');
    $assertSame(true, $start47['ok'], '47c. 轮次 851 开赛成功');
    $prepA = $e47->getGuestState(231, false, 'guest_A', $T0 + 1000);
    $prepB = $e47->getGuestState(231, false, 'guest_B', $T0 + 1000);
    $assertSame('preparing', $prepA['status'], '47c. 处于 preparing 阶段');
    $assertSame(true, $prepA['joined'], '47c. preparing A joined=true');
    $assertSame(true, $prepA['in_roster'], '47c. preparing A in_roster=true');
    $assertSame(851, $prepA['joined_round_id'], '47c. preparing A joined_round_id=851');
    $assertSame(false, $prepB['joined'], '47c. preparing B joined=false');
    $assertSame(false, $prepB['in_roster'], '47c. preparing B in_roster=false');
    $assertSame(0, $prepB['joined_round_id'], '47c. preparing B joined_round_id=0');

    $e47->reportScore(231, false, 851, 'run_851', 'guest_A', 66, $start47['meta']['round_start_ms'] + 3000, true);
    $runA = $e47->getGuestState(231, false, 'guest_A', $start47['meta']['round_start_ms'] + 4000);
    $runB = $e47->getGuestState(231, false, 'guest_B', $start47['meta']['round_start_ms'] + 4000);
    $assertSame('running', $runA['status'], '47d. 处于 running 阶段');
    $assertSame(true, $runA['joined'], '47d. running A joined=true');
    $assertSame(true, $runA['in_roster'], '47d. running A in_roster=true');
    $assertSame(851, $runA['joined_round_id'], '47d. running A joined_round_id=851');
    $assertSame(false, $runB['joined'], '47d. running B joined=false');
    $assertSame(false, $runB['in_roster'], '47d. running B in_roster=false');
    $assertSame(0, $runB['joined_round_id'], '47d. running B joined_round_id=0');

    $settle47 = $e47->settleRound(851, $start47['meta']['settle_at_ms']);
    $assertSame(true, $settle47['ok'], '47e. 轮次 851 结算成功');
    $finA = $e47->getGuestState(231, false, 'guest_A', $start47['meta']['settle_at_ms'] + 100);
    $finB = $e47->getGuestState(231, false, 'guest_B', $start47['meta']['settle_at_ms'] + 100);
    $assertSame('finished', $finA['status'], '47e. 处于 finished 阶段');
    $assertSame(true, $finA['joined'], '47e. finished A joined=true');
    $assertSame(851, $finA['joined_round_id'], '47e. finished A joined_round_id=851');
    $assertSame(false, $finB['joined'], '47e. finished B joined=false');
    $assertSame(0, $finB['joined_round_id'], '47e. finished B joined_round_id=0');
}

// ===========================================================================
// 48. ShakeTicketSigner::publicGuestKey 确定性、跨房/彩排隔离与空串处理
// ===========================================================================
{
    $signer48 = new \app\common\service\interact\ws\ShakeTicketSigner('unit_test_secret_key_1234567890');
    $k1 = $signer48->publicGuestKey(88, false, 'openid_abc');
    $k2 = $signer48->publicGuestKey(88, false, 'openid_abc');
    $assertSame($k1, $k2, '48a. publicGuestKey 同一入参结果确定一致');
    $assertTrue(str_starts_with($k1, 'g_'), '48a. publicGuestKey 前缀为 g_');
    $assertSame(18, strlen($k1), '48a. publicGuestKey 长度为 2+16');
    $assertTrue($k1 !== $signer48->publicGuestKey(89, false, 'openid_abc'), '48b. 不同 configId 隔离');
    $assertTrue($k1 !== $signer48->publicGuestKey(88, true, 'openid_abc'), '48c. 正式/彩排跨房隔离');
    $assertSame('', $signer48->publicGuestKey(88, false, ''), '48d. 空串返回空串');
    $assertSame('', $signer48->publicGuestKey(88, false, '   '), '48d. 纯空白串返回空串');
}

// ===========================================================================
// 49. 等待态 meta.joined_count 同步 + settleRound joined_count / eligible_count / tie_break 回归
// ===========================================================================
{
    $s49 = new InMemoryShakeStore();
    $r49 = new InMemoryRoundRepository();
    $e49 = new WeddingShakeEngine($s49, $r49);
    $r49->seedRound(['id' => 861, 'config_id' => 241, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '第一轮奖']);
    $r49->seedRound(['id' => 862, 'config_id' => 241, 'is_rehearsal' => 0, 'status' => 'waiting', 'duration_sec' => 10, 'winner_limit' => 1, 'allow_repeat_winner' => 0, 'prize_name' => '第二轮奖']);

    $j49_1 = $e49->joinRound(241, false, 861, 'g49_1', $T0);
    $assertSame(true, $j49_1['joined'], '49a. 第 1 位等待态入场成功');
    $assertSame(1, (int)($s49->getRoomMeta(241, false)['joined_count'] ?? -1), '49a. 等待态 1 人入场后 meta.joined_count 立即同步为 1');

    $j49_2 = $e49->joinRound(241, false, 861, 'g49_2', $T0 + 50);
    $assertSame(true, $j49_2['joined'], '49b. 第 2 位等待态入场成功');
    $assertSame(2, (int)($s49->getRoomMeta(241, false)['joined_count'] ?? -1), '49b. 等待态 2 人入场后 meta.joined_count 立即同步为 2');

    // 重复入场幂等不虚增
    $j49_dup = $e49->joinRound(241, false, 861, 'g49_1', $T0 + 80);
    $assertSame(true, $j49_dup['joined'], '49c. 重复入场幂等成功');
    $assertSame(2, (int)($s49->getRoomMeta(241, false)['joined_count'] ?? -1), '49c. 重复入场后 meta.joined_count 仍为 2');

    $st49_1 = $e49->startRound(241, false, 861, 1, $T0 + 100, 'run_861');
    $assertSame(true, $st49_1['ok'], '49d. 轮次 861 开赛成功');
    $e49->reportScore(241, false, 861, 'run_861', 'g49_1', 150, $st49_1['meta']['round_end_ms'] - 100, true);
    $e49->reportScore(241, false, 861, 'run_861', 'g49_2', 90, $st49_1['meta']['round_end_ms'] - 100, true);
    $settle49_1 = $e49->settleRound(861, $st49_1['meta']['settle_at_ms']);
    $assertSame(true, $settle49_1['ok'], '49d. 轮次 861 结算成功');
    $round861 = $r49->findRound(861);
    $assertSame(2, (int)($round861['joined_count'] ?? -1), '49d. 轮次 861 结算落库 joined_count === roster_count(2)');
    $assertSame(2, (int)($round861['eligible_count'] ?? -1), '49d. 轮次 861 结算落库 eligible_count === 2');

    // 第 2 轮：4 人参玩，g49_1 已中奖不可重复，g49_4 为 0 分，g49_2 & g49_3 同分触发抽签
    foreach (['g49_1', 'g49_2', 'g49_3', 'g49_4'] as $idx => $oid) {
        $e49->joinRound(241, false, 862, $oid, $T0 + 40000 + $idx * 10);
    }
    $rev49 = (int)($r49->findRoomState(241, false)['state_rev'] ?? 1);
    $st49_2 = $e49->startRound(241, false, 862, $rev49, $T0 + 41000, 'run_862');
    $assertSame(true, $st49_2['ok'], '49e. 轮次 862 开赛成功');
    $e49->reportScore(241, false, 862, 'run_862', 'g49_1', 160, $st49_2['meta']['round_end_ms'] - 100, true);
    $e49->reportScore(241, false, 862, 'run_862', 'g49_2', 100, $st49_2['meta']['round_end_ms'] - 100, true);
    $e49->reportScore(241, false, 862, 'run_862', 'g49_3', 100, $st49_2['meta']['round_end_ms'] - 100, true);
    // g49_4 保持 0 分
    $settle49_2 = $e49->settleRound(862, $st49_2['meta']['settle_at_ms']);
    $assertSame(true, $settle49_2['ok'], '49e. 轮次 862 结算成功');
    $round862 = $r49->findRound(862);
    $assertSame(4, (int)($round862['joined_count'] ?? -1), '49f. 轮次 862 结算落库 joined_count === roster_count(4)');
    $assertSame(2, (int)($round862['eligible_count'] ?? -1), '49f. 轮次 862 结算落库 eligible_count 精准排除已中奖者与 0 分者 (=2)');
    $assertSame(true, (bool)($settle49_2['tie_break']['triggered'] ?? false), '49f. 同分抽签 tie_break.triggered=true');
}

// ===========================================================================
// 50. InMemoryShakeStore 宾客档案热缓存 / 场景缓存 / 跨 Worker 在线人数聚合与过期边界 / 原子 nextGuestSeqNo
// ===========================================================================
{
    $s50 = new InMemoryShakeStore();

    // 50a. 宾客档案热缓存正向 + 双模式隔离 + TTL + 彩排清理
    $s50->upsertGuestProfile(250, false, 'oid_live_1', [
        'guest_key' => 'g_live_1',
        'seq_no' => 1,
        'display_nickname' => '新郎挚友',
        'display_avatar' => 'https://cdn.example.com/a1.jpg',
    ], 300);
    $s50->upsertGuestProfile(250, true, 'oid_reh_1', [
        'guest_key' => 'g_reh_1',
        'seq_no' => 1,
        'display_nickname' => '彩排宾客',
        'display_avatar' => '',
    ], 300);
    $s50->upsertGuestProfile(250, false, '   ', ['display_nickname' => '应忽略']);

    $liveProfiles = $s50->getGuestProfiles(250, false, ['oid_live_1', 'oid_reh_1', 'oid_missing']);
    $assertSame(1, count($liveProfiles), '50a1. 正式档案缓存仅命中正式宾客，不串彩排与缺失键');
    $assertSame('新郎挚友', $liveProfiles['oid_live_1']['display_nickname'] ?? '', '50a2. 档案昵称读取一致');
    $assertSame('https://cdn.example.com/a1.jpg', $liveProfiles['oid_live_1']['display_avatar'] ?? '', '50a3. 档案头像读取一致');
    $assertTrue(($s50->debugGetTtls()['la:wshake:250:live:profiles'] ?? 0) >= 60, '50a4. 档案缓存设置有效 TTL');

    // 50b. 大屏场景缓存正向 + 双模式隔离 + 彩排清理
    $assertSame(null, $s50->getRoomScreenScene(250, false), '50b1. 未写入场景缓存返回 null');
    $s50->setRoomScreenScene(250, false, 'waiting', 600);
    $s50->setRoomScreenScene(250, true, 'result', 600);
    $s50->setRoomScreenScene(250, false, '   '); // 空白忽略
    $assertSame('waiting', $s50->getRoomScreenScene(250, false), '50b2. 正式场景缓存读取正确且不被空白覆盖');
    $assertSame('result', $s50->getRoomScreenScene(250, true), '50b3. 彩排场景缓存与正式隔离');

    // 50c. 跨 Worker 在线人数聚合 + 0 值清除 + fallback 下限 + 12s 过期边界
    $s50->reportWorkerOnlineGuests(250, false, 'w1', 12, 10);
    $s50->reportWorkerOnlineGuests(250, false, 'w2', 18, 10);
    $s50->reportWorkerOnlineGuests(250, true, 'w1', 99, 10);
    $assertSame(30, $s50->getRoomOnlineGuests(250, false, 5), '50c1. 跨 Worker 聚合正式房间在线人数=30');
    $assertSame(40, $s50->getRoomOnlineGuests(250, false, 40), '50c2. fallbackCount 大于聚合值时取 fallbackCount=40');
    $assertSame(99, $s50->getRoomOnlineGuests(250, true, 0), '50c3. 彩排与正式在线人数相互隔离');

    // 上报 0 人移除该 Worker
    $s50->reportWorkerOnlineGuests(250, false, 'w2', 0, 10);
    $assertSame(12, $s50->getRoomOnlineGuests(250, false, 0), '50c4. Worker 上报 0 后即时从聚合中移除');

    // 过期边界：w1 回拨至 13s 前（超过 12s 窗口被剔除），w3 恰好 12s 前（边界保留）
    $s50->reportWorkerOnlineGuests(250, false, 'w3', 7, 10);
    $workerOnlineProp = new ReflectionProperty(InMemoryShakeStore::class, 'workerOnline');
    $workerOnlineProp->setAccessible(true);
    $onlineMap = $workerOnlineProp->getValue($s50);
    $onlineKey = 'la:wshake:250:live:ws_online';
    $nowTs50 = time();
    $onlineMap[$onlineKey]['w1']['ts'] = $nowTs50 - 13;
    $onlineMap[$onlineKey]['w3']['ts'] = $nowTs50 - 12;
    $workerOnlineProp->setValue($s50, $onlineMap);
    $assertSame(7, $s50->getRoomOnlineGuests(250, false, 0), '50c5. 超过 12s 失联 Worker 被淘汰，12s 边界 Worker 保留');

    // 全部 Worker 过期时回退 fallbackCount
    $onlineMap = $workerOnlineProp->getValue($s50);
    $onlineMap[$onlineKey]['w3']['ts'] = $nowTs50 - 20;
    $workerOnlineProp->setValue($s50, $onlineMap);
    $assertSame(3, $s50->getRoomOnlineGuests(250, false, 3), '50c6. 全部 Worker 失联过期后安全回退 fallbackCount');

    // 50d. 原子 nextGuestSeqNo 正向递增、DB 领先追平与双模式隔离
    $assertSame(1, $s50->nextGuestSeqNo(250, false, 0), '50d1. 首个序号从 1 起分配');
    $assertSame(2, $s50->nextGuestSeqNo(250, false, 0), '50d2. 并发持旧 dbMax=0 仍严格递增至 2');
    $assertSame(3, $s50->nextGuestSeqNo(250, false, 1), '50d3. 持滞后 dbMax=1 仍递增至 3');
    $assertSame(21, $s50->nextGuestSeqNo(250, false, 20), '50d4. DB 序号领先时自动追平至 dbMax+1=21');
    $assertSame(22, $s50->nextGuestSeqNo(250, false, 20), '50d5. 追平后继续单调递增至 22');
    $assertSame(1, $s50->nextGuestSeqNo(250, true, 0), '50d6. 彩排序号命名空间与正式隔离');
    $assertTrue(($s50->debugGetTtls()['la:wshake:250:live:guest_seq'] ?? 0) >= 60, '50d7. 序号键设置 TTL');

    // 清理彩排命名空间不影响正式档案/场景/序号
    $s50->clearRehearsalNamespace(250);
    $assertSame([], $s50->getGuestProfiles(250, true, ['oid_reh_1']), '50e1. clearRehearsalNamespace 清空彩排档案缓存');
    $assertSame(null, $s50->getRoomScreenScene(250, true), '50e2. clearRehearsalNamespace 清空彩排场景缓存');
    $assertSame(1, $s50->nextGuestSeqNo(250, true, 0), '50e3. clearRehearsalNamespace 重置彩排序号计数器');
    $assertSame(1, count($s50->getGuestProfiles(250, false, ['oid_live_1'])), '50e4. 正式档案缓存丝毫未受彩排清理影响');
    $assertSame('waiting', $s50->getRoomScreenScene(250, false), '50e5. 正式场景缓存丝毫未受彩排清理影响');
    $assertSame(23, $s50->nextGuestSeqNo(250, false, 0), '50e6. 正式序号计数器丝毫未受彩排清理影响');
}

echo sprintf("[PASS] WeddingShakePhase0Test: %d assertions passed.\n", $assertions);
