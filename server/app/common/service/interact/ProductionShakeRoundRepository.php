<?php
declare(strict_types=1);

namespace app\common\service\interact;

use think\facade\Db;

/**
 * 生产表 MySQL 行锁事务仓储（实现 RoundPersistenceInterface）：
 * - 100% 对接 Phase 1 真实生产表：order_wedding_interact_config（双模式 live / rehearsal 权威指针）、
 *   order_wedding_interact_round、order_wedding_interact_record；
 * - 严格保持与 Phase 0 验证一致的 InnoDB 锁顺序（先锁 config 行，再锁 round 行），零跨房死锁；
 * - 结算与核销分别由 uk_run_instance_key、uk_config_reh_claim 及原子条件更新兜底。
 */
class ProductionShakeRoundRepository implements RoundPersistenceInterface
{
    private ?string $connection;
    private string $configTable = 'order_wedding_interact_config';
    private string $roundTable = 'order_wedding_interact_round';
    private string $recordTable = 'order_wedding_interact_record';
    /** @var array<string,bool> 按数据库连接+库名+表名+列名缓存列存在性，兼容未跑多游戏迁移的旧库 */
    private static array $columnExistsCache = [];

    public function __construct(?string $connection = null)
    {
        $this->connection = $connection;
    }

    private function db()
    {
        return $this->connection !== null ? Db::connect($this->connection) : Db::connect();
    }

    private function hasColumn(string $table, string $column): bool
    {
        $conn = $this->db();
        $dbName = (string)($conn->getConfig('database') ?? '');
        $prefix = (string)($conn->getConfig('prefix') ?? '');
        $cacheKey = ($this->connection ?? 'default') . '|' . $dbName . '|' . $prefix . '|' . $table . '|' . $column;
        if (array_key_exists($cacheKey, self::$columnExistsCache)) {
            return self::$columnExistsCache[$cacheKey];
        }
        $fullTable = $prefix . $table;
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $fullTable)) {
            self::$columnExistsCache[$cacheKey] = false;
            return false;
        }
        try {
            $rows = $conn->query(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                [$fullTable, $column]
            );
            $exists = is_array($rows) && !empty($rows);
        } catch (\Throwable $e) {
            $exists = false;
        }
        self::$columnExistsCache[$cacheKey] = $exists;
        return $exists;
    }

    /**
     * @return array{round:string,run:string,last_fin:string,status:string,rev:string,scene:string}
     */
    private static function modeCols(bool $isRehearsal): array
    {
        $p = $isRehearsal ? 'rehearsal_' : 'live_';
        return [
            'round' => $p . 'active_round_id',
            'run' => $p . 'active_run_instance_id',
            'last_fin' => $p . 'last_finished_round_id',
            'status' => $p . 'status',
            'rev' => $p . 'state_rev',
            'scene' => $p . 'screen_scene',
        ];
    }

    public function findRoomState(int $configId, bool $isRehearsal): ?array
    {
        $row = $this->db()->name($this->configTable)->where('id', $configId)->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        $cols = self::modeCols($isRehearsal);
        return [
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'active_round_id' => (int)($row[$cols['round']] ?? 0),
            'active_run_instance_id' => (string)($row[$cols['run']] ?? ''),
            'last_finished_round_id' => (int)($row[$cols['last_fin']] ?? 0),
            'status' => (string)($row[$cols['status']] ?? 'waiting'),
            'state_rev' => max(1, (int)($row[$cols['rev']] ?? 1)),
            'screen_scene' => (string)($row[$cols['scene']] ?? 'welcome'),
        ];
    }

    public function findRound(int $roundId): ?array
    {
        $row = $this->db()->name($this->roundTable)->where('id', $roundId)->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        $row['tie_break'] = !empty($row['tie_break_json']) ? (json_decode((string)$row['tie_break_json'], true) ?: []) : [];
        $row['top_snapshot'] = !empty($row['top_snapshot_json']) ? (json_decode((string)$row['top_snapshot_json'], true) ?: []) : [];
        $row['game_type'] = InteractGameRegistry::normalizeGameType($row['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $row['game_config'] = InteractGameRegistry::decodeRoundConfig($row['game_type'], $row['game_config_json'] ?? null);
        return $row;
    }

    public function findNextWaitingRound(int $configId, bool $isRehearsal): ?array
    {
        $row = $this->db()->name($this->roundTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('status', 'waiting')
            ->order('round_no', 'asc')
            ->order('id', 'asc')
            ->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        $row['tie_break'] = !empty($row['tie_break_json']) ? (json_decode((string)$row['tie_break_json'], true) ?: []) : [];
        $row['top_snapshot'] = !empty($row['top_snapshot_json']) ? (json_decode((string)$row['top_snapshot_json'], true) ?: []) : [];
        $row['game_type'] = InteractGameRegistry::normalizeGameType($row['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $row['game_config'] = InteractGameRegistry::decodeRoundConfig($row['game_type'], $row['game_config_json'] ?? null);
        return $row;
    }

    public function findRoundRecords(int $roundId): array
    {
        $rows = $this->db()->name($this->recordTable)
            ->where('round_id', $roundId)
            ->order('raw_rank_no', 'asc')
            ->select()
            ->toArray();
        return is_array($rows) ? $rows : [];
    }

    public function bumpRoundJoinedCount(int $roundId, string $runInstanceId, int $joinedCount): void
    {
        if ($runInstanceId === '' || $joinedCount <= 0) {
            return;
        }
        $this->db()->name($this->roundTable)
            ->where('id', $roundId)
            ->where('run_instance_id', $runInstanceId)
            ->whereIn('status', ['preparing', 'countdown', 'running'])
            ->where('joined_count', '<', $joinedCount)
            ->update(['joined_count' => $joinedCount, 'update_time' => time()]);
    }

    public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool
    {
        if ($joinedCount <= 0) {
            return false;
        }
        $affected = (int)$this->db()->name($this->roundTable)
            ->where('id', $roundId)
            ->where('status', 'waiting')
            ->where('joined_count', '<', $joinedCount)
            ->update(['joined_count' => $joinedCount, 'update_time' => time()]);
        if ($affected === 1) {
            return true;
        }
        $round = $this->findRound($roundId);
        return $round !== null
            && (string)$round['status'] === 'waiting'
            && (int)($round['joined_count'] ?? 0) >= $joinedCount;
    }

    public function beginStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        array $roundFields
    ): array {
        $conn = $this->db();
        $reh = $isRehearsal ? 1 : 0;
        $cols = self::modeCols($isRehearsal);

        try {
            return $conn->transaction(function () use ($conn, $configId, $reh, $cols, $roundId, $expectedStateRev, $roundFields): array {
                $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
                if (!is_array($cfg) || empty($cfg)) {
                    return ['ok' => false, 'code' => 'CONFIG_NOT_FOUND', 'status' => 'missing', 'prev_state_rev' => 1, 'room_state_rev' => 1, 'resumed_initializing' => false];
                }
                $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));

                $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
                if (!is_array($locked) || empty($locked)) {
                    return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
                if ((int)$locked['config_id'] !== $configId || (int)$locked['is_rehearsal'] !== $reh) {
                    return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'mismatch', 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $runInstanceId = trim((string)($roundFields['run_instance_id'] ?? ''));
                if ($runInstanceId === '') {
                    return ['ok' => false, 'code' => 'INVALID_RUN_INSTANCE_ID', 'status' => (string)$locked['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $dupRound = $conn->name($this->roundTable)
                    ->where('run_instance_id', $runInstanceId)
                    ->where('id', '<>', $roundId)
                    ->find();
                if (is_array($dupRound) && !empty($dupRound)) {
                    return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$locked['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
                $dupRec = $conn->name($this->recordTable)->where('run_instance_id', $runInstanceId)->find();
                if (is_array($dupRec) && !empty($dupRec)) {
                    return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$locked['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $status = (string)$locked['status'];
                if ($status === 'initializing' && (string)$locked['run_instance_id'] === $runInstanceId) {
                    return [
                        'ok' => true,
                        'code' => 'OK',
                        'status' => 'initializing',
                        'prev_state_rev' => max(1, $currentRev - 1),
                        'room_state_rev' => $currentRev,
                        'resumed_initializing' => true,
                    ];
                }
                if (in_array($status, ['finished', 'cancelled'], true)) {
                    return ['ok' => false, 'code' => 'ROUND_TERMINATED', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
                $activeStates = ['initializing', 'preparing', 'countdown', 'running', 'draining', 'settling'];
                if (in_array($status, $activeStates, true)) {
                    return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
                if (!in_array($status, ['waiting', 'anomaly'], true)) {
                    return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $waitingJoinedCount = (int)($locked['joined_count'] ?? 0);
                $requestedJoinedCount = max(0, (int)($roundFields['joined_count'] ?? 0));
                if ($status === 'waiting' && $waitingJoinedCount > $requestedJoinedCount) {
                    return ['ok' => false, 'code' => 'WAITING_ROSTER_INCOMPLETE', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $curActiveId = (int)($cfg[$cols['round']] ?? 0);
                if ($curActiveId > 0 && $curActiveId !== $roundId) {
                    $other = $conn->name($this->roundTable)->where('id', $curActiveId)->lock(true)->find();
                    if (is_array($other) && in_array((string)$other['status'], $activeStates, true)) {
                        return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE', 'status' => (string)$other['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                    }
                }

                if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                    return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $now = time();
                $affectedRound = (int)$conn->name($this->roundTable)
                    ->where('id', $roundId)
                    ->whereIn('status', ['waiting', 'anomaly'])
                    ->update([
                        'status' => 'initializing',
                        'run_instance_id' => $runInstanceId,
                        'run_instance_key' => $runInstanceId,
                        'prepare_start_ms' => (int)($roundFields['prepare_start_ms'] ?? 0),
                        'countdown_start_ms' => (int)($roundFields['countdown_start_ms'] ?? 0),
                        'round_start_ms' => (int)($roundFields['round_start_ms'] ?? 0),
                        'round_end_ms' => (int)($roundFields['round_end_ms'] ?? 0),
                        'settle_at_ms' => (int)($roundFields['settle_at_ms'] ?? 0),
                        'joined_count' => max($waitingJoinedCount, $requestedJoinedCount),
                        'anomaly_reason' => '',
                        'update_time' => $now,
                    ]);
                if ($affectedRound !== 1) {
                    return ['ok' => false, 'code' => 'START_CONDITION_FAILED', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $nextRev = $currentRev + 1;
                $affectedCfg = (int)$conn->name($this->configTable)
                    ->where('id', $configId)
                    ->where($cols['rev'], $currentRev)
                    ->update([
                        $cols['round'] => $roundId,
                        $cols['run'] => $runInstanceId,
                        $cols['status'] => 'initializing',
                        $cols['rev'] => $nextRev,
                        $cols['scene'] => 'race',
                        'update_time' => $now,
                    ]);
                if ($affectedCfg !== 1) {
                    throw new \RuntimeException('START_ROOM_REV_CAS_FAILED');
                }

                return [
                    'ok' => true,
                    'code' => 'OK',
                    'status' => 'initializing',
                    'prev_state_rev' => $currentRev,
                    'room_state_rev' => $nextRev,
                    'resumed_initializing' => false,
                ];
            });
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'uk_run_instance_key') || str_contains($e->getMessage(), '1062')) {
                $roomNow = $this->findRoomState($configId, $isRehearsal);
                $revNow = $roomNow !== null ? (int)$roomNow['state_rev'] : 1;
                return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => 'waiting', 'prev_state_rev' => $revNow, 'room_state_rev' => $revNow, 'resumed_initializing' => false];
            }
            throw $e;
        }
    }

    public function finalizeStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        int $actualJoinedCount
    ): array {
        $conn = $this->db();
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $cols, $roundId, $runInstanceId, $expectedStateRev, $actualJoinedCount): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'CONFIG_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 1];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            if ((int)$cfg[$cols['round']] !== $roundId || (string)$cfg[$cols['run']] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] === 'preparing' && (string)$locked['run_instance_id'] === $runInstanceId) {
                return ['ok' => true, 'code' => 'ALREADY_PREPARING', 'status' => 'preparing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] !== 'initializing' || (string)$locked['run_instance_id'] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $now = time();
            $affRound = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'initializing')
                ->where('run_instance_id', $runInstanceId)
                ->update([
                    'status' => 'preparing',
                    'joined_count' => max((int)($locked['joined_count'] ?? 0), $actualJoinedCount),
                    'update_time' => $now,
                ]);
            if ($affRound !== 1) {
                return ['ok' => false, 'code' => 'FINALIZE_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $affCfg = (int)$conn->name($this->configTable)
                ->where('id', $configId)
                ->where($cols['round'], $roundId)
                ->where($cols['run'], $runInstanceId)
                ->where($cols['rev'], $currentRev)
                ->update([$cols['status'] => 'preparing', 'update_time' => $now]);
            if ($affCfg !== 1) {
                throw new \RuntimeException('FINALIZE_ROOM_CAS_FAILED');
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $currentRev];
        });
    }

    public function abortStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        string $reason
    ): array {
        $conn = $this->db();
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $cols, $roundId, $runInstanceId, $expectedStateRev): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'CONFIG_NOT_FOUND', 'status' => 'waiting', 'room_state_rev' => 1];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            if ((int)$cfg[$cols['round']] !== $roundId || (string)$cfg[$cols['run']] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] !== 'initializing' || (string)$locked['run_instance_id'] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $now = time();
            $affRound = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'initializing')
                ->where('run_instance_id', $runInstanceId)
                ->update([
                    'status' => 'waiting',
                    'run_instance_id' => '',
                    'prepare_start_ms' => 0,
                    'countdown_start_ms' => 0,
                    'round_start_ms' => 0,
                    'round_end_ms' => 0,
                    'settle_at_ms' => 0,
                    'update_time' => $now,
                ]);
            if ($affRound !== 1) {
                return ['ok' => false, 'code' => 'ABORT_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affCfg = (int)$conn->name($this->configTable)
                ->where('id', $configId)
                ->where($cols['round'], $roundId)
                ->where($cols['run'], $runInstanceId)
                ->where($cols['rev'], $currentRev)
                ->update([
                    $cols['run'] => '',
                    $cols['status'] => 'waiting',
                    $cols['rev'] => $nextRev,
                    $cols['scene'] => 'waiting',
                    'update_time' => $now,
                ]);
            if ($affCfg !== 1) {
                throw new \RuntimeException('ABORT_ROOM_CAS_FAILED');
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'waiting', 'room_state_rev' => $nextRev];
        });
    }

    public function cancelCountdownTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        int $expectedStateRev
    ): array {
        $conn = $this->db();
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $cols, $roundId, $expectedRunInstanceId, $expectedStateRev): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => 'waiting', 'room_state_rev' => 1];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            if ((int)$cfg[$cols['round']] !== $roundId) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ((string)$cfg[$cols['run']] !== $expectedRunInstanceId || $expectedRunInstanceId === '') {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ($currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] !== 'preparing' || (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $now = time();
            $affRound = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'preparing')
                ->where('run_instance_id', $expectedRunInstanceId)
                ->update([
                    'status' => 'waiting',
                    'run_instance_id' => '',
                    'prepare_start_ms' => 0,
                    'countdown_start_ms' => 0,
                    'round_start_ms' => 0,
                    'round_end_ms' => 0,
                    'settle_at_ms' => 0,
                    'update_time' => $now,
                ]);
            if ($affRound !== 1) {
                return ['ok' => false, 'code' => 'CANCEL_COUNTDOWN_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affCfg = (int)$conn->name($this->configTable)
                ->where('id', $configId)
                ->where($cols['round'], $roundId)
                ->where($cols['run'], $expectedRunInstanceId)
                ->where($cols['rev'], $currentRev)
                ->update([
                    $cols['run'] => '',
                    $cols['status'] => 'waiting',
                    $cols['rev'] => $nextRev,
                    $cols['scene'] => 'waiting',
                    'update_time' => $now,
                ]);
            if ($affCfg !== 1) {
                throw new \RuntimeException('CANCEL_COUNTDOWN_ROOM_CAS_FAILED');
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'waiting', 'room_state_rev' => $nextRev];
        });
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
        $conn = $this->db();
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $cols, $roundId, $expectedRunInstanceId, $expectedStateRev, $newEndMs, $newSettleMs, $nowMs): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => 'waiting', 'room_state_rev' => 1];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            if ((int)$cfg[$cols['round']] !== $roundId) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ((string)$cfg[$cols['run']] !== $expectedRunInstanceId || $expectedRunInstanceId === '') {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }
            if ($currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$cfg[$cols['status']], 'room_state_rev' => $currentRev];
            }

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] !== 'preparing' || (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }
            if ($nowMs < (int)$locked['round_start_ms'] || $nowMs >= (int)$locked['round_end_ms']) {
                return ['ok' => false, 'code' => 'NOT_IN_RUNNING', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $now = time();
            $affRound = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'preparing')
                ->where('run_instance_id', $expectedRunInstanceId)
                ->update([
                    'round_end_ms' => $newEndMs,
                    'settle_at_ms' => $newSettleMs,
                    'update_time' => $now,
                ]);
            if ($affRound !== 1) {
                return ['ok' => false, 'code' => 'EARLY_STOP_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affCfg = (int)$conn->name($this->configTable)
                ->where('id', $configId)
                ->where($cols['round'], $roundId)
                ->where($cols['run'], $expectedRunInstanceId)
                ->where($cols['rev'], $currentRev)
                ->update([$cols['rev'] => $nextRev, 'update_time' => $now]);
            if ($affCfg !== 1) {
                throw new \RuntimeException('EARLY_STOP_ROOM_CAS_FAILED');
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $nextRev];
        });
    }

    public function getHistoricalWinnerOpenids(int $configId, bool $isRehearsal): array
    {
        $rows = $this->db()->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('is_winner', 1)
            ->column('openid');
        return array_values(array_unique(array_map('strval', is_array($rows) ? $rows : [])));
    }

    public function getUsedClaimCodes(int $configId, bool $isRehearsal): array
    {
        $rows = $this->db()->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('claim_code', '<>', '')
            ->column('claim_code');
        return array_values(array_unique(array_map('strval', is_array($rows) ? $rows : [])));
    }

    public function cancelRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        string $reason
    ): array {
        $conn = $this->db();
        $reh = $isRehearsal ? 1 : 0;
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $reh, $cols, $roundId, $expectedStateRev, $reason): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'CONFIG_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 1, 'is_room_current_round' => false];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            $curActiveId = (int)($cfg[$cols['round']] ?? 0);
            $isRoomCurrent = ($curActiveId === $roundId) || ($curActiveId === 0);

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev, 'is_room_current_round' => false];
            }
            if ((int)$locked['config_id'] !== $configId || (int)$locked['is_rehearsal'] !== $reh) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'mismatch', 'room_state_rev' => $currentRev, 'is_room_current_round' => false];
            }
            $status = (string)$locked['status'];
            if ($status === 'finished') {
                return ['ok' => false, 'code' => 'CANNOT_CANCEL_FINISHED', 'status' => 'finished', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($status === 'cancelled') {
                return ['ok' => true, 'code' => 'ALREADY_CANCELLED', 'status' => 'cancelled', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $now = time();
            $allowedPre = ['waiting', 'initializing', 'preparing', 'countdown', 'running', 'draining', 'settling', 'anomaly'];
            $affected = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->whereIn('status', $allowedPre)
                ->update([
                    'status' => 'cancelled',
                    'cancel_reason' => mb_substr($reason, 0, 128),
                    'update_time' => $now,
                ]);
            if ($affected !== 1) {
                $after = $conn->name($this->roundTable)->where('id', $roundId)->find();
                return ['ok' => false, 'code' => 'CANCEL_CONDITION_FAILED', 'status' => (string)($after['status'] ?? $status), 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $nextRev = $currentRev;
            if ($isRoomCurrent) {
                $nextRev = $currentRev + 1;
                $conn->name($this->configTable)
                    ->where('id', $configId)
                    ->where($cols['rev'], $currentRev)
                    ->update([
                        $cols['round'] => $roundId,
                        $cols['run'] => '',
                        $cols['status'] => 'cancelled',
                        $cols['rev'] => $nextRev,
                        $cols['scene'] => 'waiting',
                        'update_time' => $now,
                    ]);
            }

            return [
                'ok' => true,
                'code' => 'OK',
                'status' => 'cancelled',
                'room_state_rev' => $nextRev,
                'is_room_current_round' => $isRoomCurrent,
            ];
        });
    }

    public function markRoundAnomalyTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        string $reason
    ): array {
        $conn = $this->db();
        $reh = $isRehearsal ? 1 : 0;
        $cols = self::modeCols($isRehearsal);

        return $conn->transaction(function () use ($conn, $configId, $reh, $cols, $roundId, $expectedRunInstanceId, $reason): array {
            $cfg = $conn->name($this->configTable)->where('id', $configId)->lock(true)->find();
            if (!is_array($cfg) || empty($cfg)) {
                return ['ok' => false, 'code' => 'CONFIG_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 1, 'is_room_current_round' => false];
            }
            $currentRev = max(1, (int)($cfg[$cols['rev']] ?? 1));
            $isRoomCurrent = (int)($cfg[$cols['round']] ?? 0) === $roundId;

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev, 'is_room_current_round' => false];
            }
            if ((int)$locked['config_id'] !== $configId || (int)$locked['is_rehearsal'] !== $reh) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'mismatch', 'room_state_rev' => $currentRev, 'is_room_current_round' => false];
            }
            $status = (string)$locked['status'];
            if (in_array($status, ['finished', 'cancelled'], true)) {
                return ['ok' => false, 'code' => 'ROUND_ALREADY_TERMINAL', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($expectedRunInstanceId !== '' && (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($status === 'anomaly') {
                return ['ok' => true, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $now = time();
            $allowedPre = ['preparing', 'countdown', 'running', 'draining', 'settling'];
            $query = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->whereIn('status', $allowedPre);
            if ($expectedRunInstanceId !== '') {
                $query->where('run_instance_id', $expectedRunInstanceId);
            }
            $affected = (int)$query->update([
                'status' => 'anomaly',
                'anomaly_reason' => mb_substr($reason, 0, 128),
                'update_time' => $now,
            ]);
            if ($affected !== 1) {
                return ['ok' => false, 'code' => 'ANOMALY_CONDITION_FAILED', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $nextRev = $currentRev;
            if ($isRoomCurrent) {
                $nextRev = $currentRev + 1;
                $conn->name($this->configTable)
                    ->where('id', $configId)
                    ->where($cols['rev'], $currentRev)
                    ->update([
                        $cols['status'] => 'anomaly',
                        $cols['rev'] => $nextRev,
                        'update_time' => $now,
                    ]);
            }

            return [
                'ok' => true,
                'code' => 'OK',
                'status' => 'anomaly',
                'room_state_rev' => $nextRev,
                'is_room_current_round' => $isRoomCurrent,
            ];
        });
    }

    public function commitSettlementTransaction(
        int $roundId,
        string $runInstanceId,
        array $records,
        array $roundUpdate
    ): array {
        $conn = $this->db();
        $t0 = microtime(true);

        $roundMeta = $conn->name($this->roundTable)->where('id', $roundId)->find();
        if (!is_array($roundMeta) || empty($roundMeta)) {
            throw new \RuntimeException('轮次不存在: ' . $roundId);
        }
        $cid = (int)$roundMeta['config_id'];
        $isReh = (int)$roundMeta['is_rehearsal'] === 1;
        $cols = self::modeCols($isReh);

        $res = $conn->transaction(function () use ($conn, $roundId, $cid, $isReh, $cols, $runInstanceId, $records, $roundUpdate): array {
            $cfg = $conn->name($this->configTable)->where('id', $cid)->lock(true)->find();
            $currentRev = is_array($cfg) && !empty($cfg) ? max(1, (int)($cfg[$cols['rev']] ?? 1)) : 1;

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                throw new \RuntimeException('轮次不存在: ' . $roundId);
            }
            $status = (string)$locked['status'];
            if ($status === 'finished') {
                $existingRecords = $this->findRoundRecords($roundId);
                $topSnap = !empty($locked['top_snapshot_json']) ? (json_decode((string)$locked['top_snapshot_json'], true) ?: []) : [];
                $tie = !empty($locked['tie_break_json']) ? (json_decode((string)$locked['tie_break_json'], true) ?: []) : [];
                $winners = array_values(array_map(
                    static fn (array $r): string => (string)$r['openid'],
                    array_filter($existingRecords, static fn (array $r): bool => (int)$r['is_winner'] === 1)
                ));
                return [
                    'committed' => false,
                    'status' => 'finished',
                    'code' => 'ALREADY_FINISHED',
                    'top_snapshot' => $topSnap,
                    'tie_break' => $tie,
                    'winner_openids' => $winners,
                    'records' => $existingRecords,
                    'room_state_rev' => $currentRev,
                ];
            }
            if ($status === 'cancelled') {
                return [
                    'committed' => false,
                    'status' => 'cancelled',
                    'code' => 'ROUND_CANCELLED',
                    'top_snapshot' => [],
                    'tie_break' => [],
                    'winner_openids' => [],
                    'records' => [],
                    'room_state_rev' => $currentRev,
                ];
            }
            if ($runInstanceId === '' || (string)$locked['run_instance_id'] !== $runInstanceId) {
                return [
                    'committed' => false,
                    'status' => $status,
                    'code' => 'RUN_INSTANCE_MISMATCH',
                    'top_snapshot' => [],
                    'tie_break' => [],
                    'winner_openids' => [],
                    'records' => [],
                    'room_state_rev' => $currentRev,
                ];
            }

            $now = time();
            $allowedPre = ['preparing', 'countdown', 'running', 'draining', 'settling'];
            $affected = (int)$conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('run_instance_id', $runInstanceId)
                ->whereIn('status', $allowedPre)
                ->update([
                    'status' => 'finished',
                    'joined_count' => (int)($roundUpdate['joined_count'] ?? $roundUpdate['participant_count'] ?? ($locked['joined_count'] ?? 0)),
                    'active_shaker_count' => (int)($roundUpdate['active_shaker_count'] ?? 0),
                    'final_ack_count' => (int)($roundUpdate['final_ack_count'] ?? 0),
                    'eligible_count' => (int)($roundUpdate['eligible_count'] ?? 0),
                    'winner_count' => (int)($roundUpdate['winner_count'] ?? 0),
                    'tie_break_json' => json_encode($roundUpdate['tie_break'] ?? [], JSON_UNESCAPED_UNICODE),
                    'top_snapshot_json' => json_encode($roundUpdate['top_snapshot'] ?? [], JSON_UNESCAPED_UNICODE),
                    'update_time' => $now,
                ]);
            if ($affected !== 1) {
                return [
                    'committed' => false,
                    'status' => $status,
                    'code' => 'SETTLE_CONDITION_FAILED',
                    'top_snapshot' => [],
                    'tie_break' => [],
                    'winner_openids' => [],
                    'records' => [],
                    'room_state_rev' => $currentRev,
                ];
            }

            if (!empty($records)) {
                $hasDetailCol = $this->hasColumn($this->recordTable, 'detail_json');
                $rows = [];
                foreach ($records as $rec) {
                    $claimCode = (string)($rec['claim_code'] ?? '');
                    $isWinner = (int)($rec['is_winner'] ?? 0);
                    $row = [
                        'config_id' => (int)$rec['config_id'],
                        'is_rehearsal' => (int)$rec['is_rehearsal'],
                        'round_id' => $roundId,
                        'run_instance_id' => (string)$rec['run_instance_id'],
                        'openid' => (string)$rec['openid'],
                        'score' => (int)$rec['score'],
                        'raw_rank_no' => (int)$rec['raw_rank_no'],
                        'winner_rank_no' => (int)$rec['winner_rank_no'],
                        'is_winner' => $isWinner,
                        'is_tie_break_won' => (int)($rec['is_tie_break_won'] ?? 0),
                        'final_acked' => (int)($rec['final_acked'] ?? 0),
                        'claim_code' => $claimCode,
                        'active_claim_key' => ($isWinner === 1 && $claimCode !== '') ? $claimCode : null,
                        'prize_status' => 0,
                        'create_time' => $now,
                        'update_time' => $now,
                    ];
                    if ($hasDetailCol) {
                        $detailJson = null;
                        if (isset($rec['detail_json']) && is_string($rec['detail_json']) && trim($rec['detail_json']) !== '') {
                            $detailJson = $rec['detail_json'];
                        } elseif (isset($rec['detail']) && is_array($rec['detail']) && !empty($rec['detail'])) {
                            $encodedDetail = json_encode($rec['detail'], JSON_UNESCAPED_UNICODE);
                            $detailJson = is_string($encodedDetail) ? $encodedDetail : null;
                        }
                        $row['detail_json'] = $detailJson;
                    }
                    $rows[] = $row;
                }
                foreach (array_chunk($rows, 200) as $chunk) {
                    $conn->name($this->recordTable)->insertAll($chunk);
                }
            }

            $nextRev = $currentRev;
            if (is_array($cfg) && !empty($cfg) && (int)($cfg[$cols['round']] ?? 0) === $roundId) {
                $nextRev = $currentRev + 1;
                $conn->name($this->configTable)
                    ->where('id', $cid)
                    ->where($cols['rev'], $currentRev)
                    ->update([
                        $cols['last_fin'] => $roundId,
                        $cols['status'] => 'finished',
                        $cols['rev'] => $nextRev,
                        $cols['scene'] => 'result',
                        'update_time' => $now,
                    ]);
            }

            $winners = array_values(array_map(
                static fn (array $r): string => (string)$r['openid'],
                array_filter($records, static fn (array $r): bool => (int)$r['is_winner'] === 1)
            ));

            return [
                'committed' => true,
                'status' => 'finished',
                'code' => 'COMMITTED',
                'top_snapshot' => (array)($roundUpdate['top_snapshot'] ?? []),
                'tie_break' => (array)($roundUpdate['tie_break'] ?? []),
                'winner_openids' => $winners,
                'records' => $records,
                'room_state_rev' => $nextRev,
            ];
        });

        $res['tx_ms'] = round((microtime(true) - $t0) * 1000, 2);
        return $res;
    }

    /**
     * 原子领奖核销（WHERE prize_status = 0 杜绝并发重复发奖）。
     *
     * @return array{ok:bool,code:string,record:?array}
     */
    public function verifyPrizeClaimAtomic(
        int $configId,
        bool $isRehearsal,
        string $claimCode,
        string $verifierType,
        int $verifierId
    ): array {
        $claimCode = trim($claimCode);
        if ($claimCode === '') {
            return ['ok' => false, 'code' => 'EMPTY_CLAIM_CODE', 'record' => null];
        }
        $conn = $this->db();
        $reh = $isRehearsal ? 1 : 0;
        $now = time();

        $affected = (int)$conn->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $reh)
            ->where('active_claim_key', $claimCode)
            ->where('is_winner', 1)
            ->where('prize_status', 0)
            ->update([
                'prize_status' => 1,
                'prize_verified_by_type' => mb_substr($verifierType, 0, 16),
                'prize_verified_by_id' => max(0, $verifierId),
                'prize_verified_at' => $now,
                'update_time' => $now,
            ]);

        $record = $conn->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $reh)
            ->where('active_claim_key', $claimCode)
            ->find();

        if ($affected === 1) {
            return ['ok' => true, 'code' => 'OK', 'record' => is_array($record) ? $record : null];
        }
        if (!is_array($record) || empty($record)) {
            return ['ok' => false, 'code' => 'CLAIM_CODE_NOT_FOUND', 'record' => null];
        }
        if ((int)($record['prize_status'] ?? 0) === 1) {
            return ['ok' => false, 'code' => 'ALREADY_VERIFIED', 'record' => $record];
        }
        return ['ok' => false, 'code' => 'VERIFY_FAILED', 'record' => $record];
    }
}
