<?php
declare(strict_types=1);

namespace app\common\service\interact;

use think\facade\Db;

/**
 * 真实 MySQL InnoDB 事务仓储（P0-1 / P0-3 加固版）：
 * - 新增房间权威指针表 la_phase0_interact_room（正式/彩排双模式物理隔离），防止 Redis meta 丢失后旧轮覆盖新轮；
 * - cancelRoundTransaction 与 commitSettlementTransaction 共用同一轮次 SELECT ... FOR UPDATE 行锁 + 条件更新 + run_instance_id 校验，
 *   绝对保证作废与结算互斥，绝不会出现 status=cancelled 却保留中奖记录与领奖码。
 */
class MySqlShakeRoundRepository implements RoundPersistenceInterface
{
    private string $connection;
    private string $roundTable;
    private string $recordTable;
    private string $roomTable;

    public function __construct(
        string $connection = 'mysql',
        string $roundTable = 'order_wedding_interact_round',
        string $recordTable = 'order_wedding_interact_record',
        string $roomTable = 'order_wedding_interact_room'
    ) {
        $this->connection = $connection;
        $this->roundTable = $roundTable;
        $this->recordTable = $recordTable;
        $this->roomTable = $roomTable;
    }

    public function ensurePhase0TestSchema(string $dbName, string $prefix = 'la_'): void
    {
        if (!str_ends_with($dbName, '_test')) {
            throw new \RuntimeException('REFUSED: ensurePhase0TestSchema only accepts *_test database names, got: ' . $dbName);
        }
        $conn = Db::connect($this->connection);
        $rt = $prefix . $this->roundTable;
        $rect = $prefix . $this->recordTable;
        $roomt = $prefix . $this->roomTable;

        $conn->execute(<<<SQL
CREATE TABLE IF NOT EXISTS `{$roomt}` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int(11) unsigned NOT NULL DEFAULT '0',
  `is_rehearsal` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `active_round_id` int(11) unsigned NOT NULL DEFAULT '0',
  `active_run_instance_id` varchar(64) NOT NULL DEFAULT '',
  `status` varchar(24) NOT NULL DEFAULT 'waiting',
  `state_rev` int(11) unsigned NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_mode` (`config_id`, `is_rehearsal`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);

        $conn->execute(<<<SQL
CREATE TABLE IF NOT EXISTS `{$rt}` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int(11) unsigned NOT NULL DEFAULT '0',
  `is_rehearsal` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `status` varchar(24) NOT NULL DEFAULT 'waiting',
  `run_instance_id` varchar(64) NOT NULL DEFAULT '',
  `run_instance_key` varchar(64) DEFAULT NULL,
  `game_type` varchar(32) NOT NULL DEFAULT 'shake',
  `game_config_json` text,
  `duration_sec` smallint(5) unsigned NOT NULL DEFAULT '30',
  `winner_limit` tinyint(3) unsigned NOT NULL DEFAULT '6',
  `allow_repeat_winner` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `prize_name` varchar(120) NOT NULL DEFAULT '',
  `prepare_start_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `countdown_start_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `round_start_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `round_end_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `settle_at_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `early_stopped_at_ms` bigint(20) unsigned NOT NULL DEFAULT '0',
  `joined_count` int(11) unsigned NOT NULL DEFAULT '0',
  `participant_count` int(11) unsigned NOT NULL DEFAULT '0',
  `active_shaker_count` int(11) unsigned NOT NULL DEFAULT '0',
  `final_ack_count` int(11) unsigned NOT NULL DEFAULT '0',
  `winner_count` int(11) unsigned NOT NULL DEFAULT '0',
  `tie_break_json` longtext,
  `top_snapshot_json` longtext,
  `anomaly_reason` varchar(64) NOT NULL DEFAULT '',
  `cancel_reason` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_run_instance_key` (`run_instance_key`),
  KEY `idx_run_instance` (`run_instance_id`),
  KEY `idx_status_settle` (`status`, `settle_at_ms`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);

        $conn->execute(<<<SQL
CREATE TABLE IF NOT EXISTS `{$rect}` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int(11) unsigned NOT NULL DEFAULT '0',
  `round_id` int(11) unsigned NOT NULL DEFAULT '0',
  `run_instance_id` varchar(64) NOT NULL DEFAULT '',
  `is_rehearsal` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `openid` varchar(64) NOT NULL DEFAULT '',
  `score` int(11) unsigned NOT NULL DEFAULT '0',
  `raw_rank_no` int(11) unsigned NOT NULL DEFAULT '0',
  `winner_rank_no` int(11) unsigned NOT NULL DEFAULT '0',
  `is_winner` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `is_tie_break_won` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `final_acked` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `prize_name` varchar(120) NOT NULL DEFAULT '',
  `claim_code` varchar(8) NOT NULL DEFAULT '',
  `active_claim_key` varchar(16) DEFAULT NULL,
  `prize_status` tinyint(1) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_round_openid` (`round_id`, `openid`),
  UNIQUE KEY `uk_config_claim_code` (`config_id`, `is_rehearsal`, `active_claim_key`),
  KEY `idx_run_instance` (`run_instance_id`),
  KEY `idx_config_winner` (`config_id`, `is_rehearsal`, `is_winner`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    }

    public function seedRound(array $round): void
    {
        $conn = Db::connect($this->connection);
        $data = [
            'id' => (int)$round['id'],
            'config_id' => (int)$round['config_id'],
            'is_rehearsal' => (int)($round['is_rehearsal'] ?? 0),
            'status' => (string)($round['status'] ?? 'waiting'),
            'run_instance_id' => (string)($round['run_instance_id'] ?? ''),
            'duration_sec' => (int)($round['duration_sec'] ?? 30),
            'winner_limit' => (int)($round['winner_limit'] ?? 6),
            'allow_repeat_winner' => (int)($round['allow_repeat_winner'] ?? 0),
            'prize_name' => (string)($round['prize_name'] ?? ''),
            'prepare_start_ms' => (int)($round['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($round['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($round['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($round['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($round['settle_at_ms'] ?? 0),
            'early_stopped_at_ms' => (int)($round['early_stopped_at_ms'] ?? 0),
            'joined_count' => (int)($round['joined_count'] ?? 0),
            'participant_count' => 0,
            'active_shaker_count' => 0,
            'final_ack_count' => 0,
            'winner_count' => 0,
            'tie_break_json' => '[]',
            'top_snapshot_json' => '[]',
            'anomaly_reason' => '',
            'cancel_reason' => '',
        ];
        if (($round['rules_version'] ?? 0) === 12) {
            $data['game_config_json'] = '{"rules_version":12}';
        }
        $conn->name($this->recordTable)->where('round_id', (int)$round['id'])->delete();
        $conn->name($this->roundTable)->where('id', (int)$round['id'])->delete();
        $conn->name($this->roundTable)->insert($data);
    }

    public function findRoomState(int $configId, bool $isRehearsal): ?array
    {
        $row = Db::connect($this->connection)
            ->name($this->roomTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        return [
            'config_id' => (int)$row['config_id'],
            'is_rehearsal' => (int)$row['is_rehearsal'],
            'active_round_id' => (int)$row['active_round_id'],
            'active_run_instance_id' => (string)$row['active_run_instance_id'],
            'status' => (string)$row['status'],
            'state_rev' => (int)$row['state_rev'],
        ];
    }

    public function findRound(int $roundId): ?array
    {
        $row = Db::connect($this->connection)->name($this->roundTable)->where('id', $roundId)->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        return $this->hydrateRoundRow($row);
    }

    public function findNextWaitingRound(int $configId, bool $isRehearsal): ?array
    {
        $row = Db::connect($this->connection)
            ->name($this->roundTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('status', 'waiting')
            ->order('id', 'asc')
            ->find();
        if (!is_array($row) || empty($row)) {
            return null;
        }
        return $this->hydrateRoundRow($row);
    }

    public function findRoundRecords(int $roundId): array
    {
        $rows = Db::connect($this->connection)
            ->name($this->recordTable)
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
        $conn = Db::connect($this->connection);
        $conn->name($this->roundTable)
            ->where('id', $roundId)
            ->where('run_instance_id', $runInstanceId)
            ->whereIn('status', ['preparing', 'countdown', 'running'])
            ->where('joined_count', '<', $joinedCount)
            ->update(['joined_count' => $joinedCount]);
    }

    public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool
    {
        if ($joinedCount <= 0) {
            return false;
        }
        $conn = Db::connect($this->connection);
        $affected = (int)$conn->name($this->roundTable)
            ->where('id', $roundId)
            ->where('status', 'waiting')
            ->where('joined_count', '<', $joinedCount)
            ->update(['joined_count' => $joinedCount]);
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
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;
        // 预先 INSERT IGNORE 房间行，保证 InnoDB 只加单行点锁、绝不产生跨房间 Supremum Gap Lock 死锁
        $this->ensureRoomRowExists($conn, $configId, $reh);

        try {
            return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $expectedStateRev, $roundFields): array {
                $room = $conn->name($this->roomTable)
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', $reh)
                    ->lock(true)
                    ->find();
                $currentRev = is_array($room) && !empty($room) ? (int)$room['state_rev'] : 1;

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

                // P0-2：非锁索引查询 + 数据库 UNIQUE KEY uk_run_instance_key 双重保障（零全表间隙锁死锁！）
                $dupRound = $conn->name($this->roundTable)
                    ->where('run_instance_id', $runInstanceId)
                    ->where('id', '<>', $roundId)
                    ->find();
                if (is_array($dupRound) && !empty($dupRound)) {
                    return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$locked['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }
                $dupRec = $conn->name($this->recordTable)
                    ->where('run_instance_id', $runInstanceId)
                    ->find();
                if (is_array($dupRec) && !empty($dupRec)) {
                    return ['ok' => false, 'code' => 'DUPLICATE_RUN_INSTANCE', 'status' => (string)$locked['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $status = (string)$locked['status'];
                // P0-1：同一实例的 initializing 幂等重试，允许继续完成 Redis 初始化与转正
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

                if (is_array($room) && !empty($room) && (int)$room['active_round_id'] > 0 && (int)$room['active_round_id'] !== $roundId) {
                    $other = $conn->name($this->roundTable)->where('id', (int)$room['active_round_id'])->lock(true)->find();
                    if (is_array($other) && in_array((string)$other['status'], $activeStates, true)) {
                        return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE', 'status' => (string)$other['status'], 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                    }
                }

                if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                    return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $affectedRound = $conn->name($this->roundTable)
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
                    ]);
                if ((int)$affectedRound !== 1) {
                    return ['ok' => false, 'code' => 'START_CONDITION_FAILED', 'status' => $status, 'prev_state_rev' => $currentRev, 'room_state_rev' => $currentRev, 'resumed_initializing' => false];
                }

                $nextRev = $currentRev + 1;
                $affectedRoom = $conn->name($this->roomTable)
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', $reh)
                    ->where('state_rev', $currentRev)
                    ->update([
                        'active_round_id' => $roundId,
                        'active_run_instance_id' => $runInstanceId,
                        'status' => 'initializing',
                        'state_rev' => $nextRev,
                    ]);
                if ((int)$affectedRoom !== 1) {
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
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $runInstanceId, $expectedStateRev, $actualJoinedCount): array {
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            if (!is_array($room) || empty($room)) {
                return ['ok' => false, 'code' => 'ROOM_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 1];
            }
            $currentRev = (int)$room['state_rev'];
            if ((int)$room['active_round_id'] !== $roundId || (string)$room['active_run_instance_id'] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
            }
            if ($currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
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

            $joinedCount = max((int)$locked['joined_count'], $actualJoinedCount);
            $affRound = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'initializing')
                ->where('run_instance_id', $runInstanceId)
                ->update([
                    'status' => 'preparing',
                    'joined_count' => $joinedCount,
                ]);
            if ((int)$affRound !== 1) {
                return ['ok' => false, 'code' => 'FINALIZE_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $affRoom = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->where('active_round_id', $roundId)
                ->where('active_run_instance_id', $runInstanceId)
                ->where('state_rev', $currentRev)
                ->update(['status' => 'preparing']);
            if ((int)$affRoom !== 1) {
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
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $runInstanceId, $expectedStateRev): array {
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            if (!is_array($room) || empty($room)) {
                return ['ok' => false, 'code' => 'ROOM_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 1];
            }
            $currentRev = (int)$room['state_rev'];
            if ((int)$room['active_round_id'] !== $roundId || (string)$room['active_run_instance_id'] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
            }
            if ($currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => (string)$room['status'], 'room_state_rev' => $currentRev];
            }

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            if ((string)$locked['status'] !== 'initializing' || (string)$locked['run_instance_id'] !== $runInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $affRound = $conn->name($this->roundTable)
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
                ]);
            if ((int)$affRound !== 1) {
                return ['ok' => false, 'code' => 'ABORT_CONDITION_FAILED', 'status' => (string)$locked['status'], 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affRoom = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->where('active_round_id', $roundId)
                ->where('active_run_instance_id', $runInstanceId)
                ->where('state_rev', $currentRev)
                ->update([
                    'active_run_instance_id' => '',
                    'status' => 'waiting',
                    'state_rev' => $nextRev,
                ]);
            if ((int)$affRoom !== 1) {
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
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $expectedRunInstanceId, $expectedStateRev): array {
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            if (!is_array($room) || empty($room)) {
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

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            $status = (string)$locked['status'];
            if ($status !== 'preparing' || (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => $status, 'room_state_rev' => $currentRev];
            }

            $affectedRound = $conn->name($this->roundTable)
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
                ]);
            if ((int)$affectedRound !== 1) {
                return ['ok' => false, 'code' => 'CANCEL_COUNTDOWN_CONDITION_FAILED', 'status' => $status, 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affectedRoom = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->where('active_round_id', $roundId)
                ->where('active_run_instance_id', $expectedRunInstanceId)
                ->where('state_rev', $currentRev)
                ->update([
                    'active_run_instance_id' => '',
                    'status' => 'waiting',
                    'state_rev' => $nextRev,
                ]);
            if ((int)$affectedRoom !== 1) {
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
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $expectedRunInstanceId, $expectedStateRev, $newEndMs, $newSettleMs, $nowMs): array {
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            if (!is_array($room) || empty($room)) {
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

            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => $currentRev];
            }
            $status = (string)$locked['status'];
            if ($status !== 'preparing' || (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'INVALID_ROUND_STATE', 'status' => $status, 'room_state_rev' => $currentRev];
            }

            $affectedRound = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('status', 'preparing')
                ->where('run_instance_id', $expectedRunInstanceId)
                ->update([
                    'round_end_ms' => $newEndMs,
                    'settle_at_ms' => $newSettleMs,
                    'early_stopped_at_ms' => $nowMs,
                ]);
            if ((int)$affectedRound !== 1) {
                return ['ok' => false, 'code' => 'EARLY_STOP_CONDITION_FAILED', 'status' => $status, 'room_state_rev' => $currentRev];
            }

            $nextRev = $currentRev + 1;
            $affectedRoom = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->where('active_round_id', $roundId)
                ->where('active_run_instance_id', $expectedRunInstanceId)
                ->where('state_rev', $currentRev)
                ->update([
                    'state_rev' => $nextRev,
                ]);
            if ((int)$affectedRoom !== 1) {
                throw new \RuntimeException('EARLY_STOP_ROOM_CAS_FAILED');
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $nextRev];
        });
    }

    public function getHistoricalWinnerOpenids(int $configId, bool $isRehearsal): array
    {
        $rows = Db::connect($this->connection)
            ->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('is_winner', 1)
            ->column('openid');
        return array_values(array_unique(array_map('strval', is_array($rows) ? $rows : [])));
    }

    public function getUsedClaimCodes(int $configId, bool $isRehearsal): array
    {
        $rows = Db::connect($this->connection)
            ->name($this->recordTable)
            ->where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->whereNotNull('active_claim_key')
            ->column('active_claim_key');
        return array_values(array_unique(array_map('strval', is_array($rows) ? $rows : [])));
    }

    public function cancelRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        string $reason
    ): array {
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $expectedStateRev, $reason): array {
            // 统一加锁顺序：先锁 roomTable 再锁 roundTable，杜绝跨轮次并发死锁
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 0, 'is_room_current_round' => false];
            }
            if ((int)$locked['config_id'] !== $configId || (int)$locked['is_rehearsal'] !== $reh) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'mismatch', 'room_state_rev' => 0, 'is_room_current_round' => false];
            }

            $status = (string)$locked['status'];
            $currentRev = is_array($room) && !empty($room) ? (int)$room['state_rev'] : 1;
            $isRoomCurrent = (!is_array($room) || empty($room)) || ((int)$room['active_round_id'] === $roundId);

            if ($status === 'finished') {
                return ['ok' => false, 'code' => 'CANNOT_CANCEL_FINISHED', 'status' => 'finished', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($status === 'cancelled') {
                return ['ok' => false, 'code' => 'ALREADY_CANCELLED', 'status' => 'cancelled', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $affected = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->whereNotIn('status', ['finished', 'cancelled'])
                ->update([
                    'status' => 'cancelled',
                    'cancel_reason' => $reason,
                ]);
            if ((int)$affected !== 1) {
                return ['ok' => false, 'code' => 'CANCEL_CONDITION_FAILED', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $nextRev = $currentRev;
            if (!is_array($room) || empty($room)) {
                $nextRev = $currentRev + 1;
                $conn->name($this->roomTable)->insert([
                    'config_id' => $configId,
                    'is_rehearsal' => $reh,
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => '',
                    'status' => 'cancelled',
                    'state_rev' => $nextRev,
                ]);
            } elseif ((int)$room['active_round_id'] === $roundId) {
                $nextRev = $currentRev + 1;
                $affRoom = $conn->name($this->roomTable)
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', $reh)
                    ->where('state_rev', $currentRev)
                    ->update([
                        'active_run_instance_id' => '',
                        'status' => 'cancelled',
                        'state_rev' => $nextRev,
                    ]);
                if ((int)$affRoom !== 1) {
                    throw new \RuntimeException('CANCEL_ROOM_REV_CAS_FAILED');
                }
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'cancelled', 'room_state_rev' => $nextRev, 'is_room_current_round' => $isRoomCurrent];
        });
    }

    public function markRoundAnomalyTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        string $reason
    ): array {
        $conn = Db::connect($this->connection);
        $reh = $isRehearsal ? 1 : 0;

        return $conn->transaction(function () use ($conn, $configId, $reh, $roundId, $expectedRunInstanceId, $reason): array {
            $room = $conn->name($this->roomTable)
                ->where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->lock(true)
                ->find();
            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                return ['ok' => false, 'code' => 'ROUND_NOT_FOUND', 'status' => 'missing', 'room_state_rev' => 0, 'is_room_current_round' => false];
            }
            $currentRev = is_array($room) && !empty($room) ? (int)$room['state_rev'] : 1;
            $isRoomCurrent = (!is_array($room) || empty($room)) || ((int)$room['active_round_id'] === $roundId);

            $status = (string)$locked['status'];
            // 终态不可逆：finished / cancelled 严禁被异常分支覆盖！
            if ($status === 'finished') {
                return ['ok' => false, 'code' => 'ALREADY_FINISHED', 'status' => 'finished', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($status === 'cancelled') {
                return ['ok' => false, 'code' => 'ALREADY_CANCELLED', 'status' => 'cancelled', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }
            if ($status === 'anomaly') {
                return ['ok' => true, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly', 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $legalPreStates = ['preparing', 'countdown', 'running', 'draining', 'settling'];
            if (!in_array($status, $legalPreStates, true) || (string)$locked['run_instance_id'] !== $expectedRunInstanceId) {
                return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $affected = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('run_instance_id', $expectedRunInstanceId)
                ->whereIn('status', $legalPreStates)
                ->update([
                    'status' => 'anomaly',
                    'anomaly_reason' => $reason,
                ]);
            if ((int)$affected !== 1) {
                return ['ok' => false, 'code' => 'ANOMALY_CONDITION_FAILED', 'status' => $status, 'room_state_rev' => $currentRev, 'is_room_current_round' => $isRoomCurrent];
            }

            $nextRev = $currentRev;
            if (!is_array($room) || empty($room)) {
                $nextRev = $currentRev + 1;
                $conn->name($this->roomTable)->insert([
                    'config_id' => $configId,
                    'is_rehearsal' => $reh,
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => $expectedRunInstanceId,
                    'status' => 'anomaly',
                    'state_rev' => $nextRev,
                ]);
            } elseif ((int)$room['active_round_id'] === $roundId) {
                $nextRev = $currentRev + 1;
                $affRoom = $conn->name($this->roomTable)
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', $reh)
                    ->where('state_rev', $currentRev)
                    ->update([
                        'status' => 'anomaly',
                        'state_rev' => $nextRev,
                    ]);
                if ((int)$affRoom !== 1) {
                    throw new \RuntimeException('ANOMALY_ROOM_REV_CAS_FAILED');
                }
            }

            return ['ok' => true, 'code' => 'OK', 'status' => 'anomaly', 'room_state_rev' => $nextRev, 'is_room_current_round' => $isRoomCurrent];
        });
    }

    public function commitSettlementTransaction(
        int $roundId,
        string $runInstanceId,
        array $records,
        array $roundUpdate
    ): array {
        $conn = Db::connect($this->connection);
        $txStart = microtime(true);

        $res = $conn->transaction(function () use ($conn, $roundId, $runInstanceId, $records, $roundUpdate): array {
            // 先无锁定位 config_id/is_rehearsal，再按统一顺序先锁 roomTable、后锁 roundTable，杜绝死锁
            $peek = $conn->name($this->roundTable)->field('config_id,is_rehearsal')->where('id', $roundId)->find();
            if (!is_array($peek) || empty($peek)) {
                throw new \RuntimeException('round not found in transaction: ' . $roundId);
            }
            $room = $conn->name($this->roomTable)
                ->where('config_id', (int)$peek['config_id'])
                ->where('is_rehearsal', (int)$peek['is_rehearsal'])
                ->lock(true)
                ->find();
            $locked = $conn->name($this->roundTable)->where('id', $roundId)->lock(true)->find();
            if (!is_array($locked) || empty($locked)) {
                throw new \RuntimeException('round not found in transaction: ' . $roundId);
            }
            $hydrated = $this->hydrateRoundRow($locked);
            $status = (string)$hydrated['status'];
            $configId = (int)$hydrated['config_id'];
            $reh = (int)$hydrated['is_rehearsal'];
            $currentRev = is_array($room) && !empty($room) ? (int)$room['state_rev'] : 1;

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

            if ($status === 'finished') {
                $existingRecords = $conn->name($this->recordTable)->where('round_id', $roundId)->select()->toArray();
                $snap = (array)$hydrated['top_snapshot'];
                return [
                    'committed' => false,
                    'status' => 'finished',
                    'code' => 'ALREADY_FINISHED',
                    'top_snapshot' => $snap,
                    'tie_break' => (array)$hydrated['tie_break'],
                    'winner_openids' => array_values(array_map(
                        static fn (array $w): string => (string)$w['openid'],
                        (array)($snap['winners'] ?? [])
                    )),
                    'records' => is_array($existingRecords) ? $existingRecords : [],
                    'room_state_rev' => $currentRev,
                ];
            }

            // P0-1：事务内严格校验 run_instance_id 与合法前置状态
            $legalPreStates = ['preparing', 'countdown', 'running', 'draining', 'settling'];
            if (!in_array($status, $legalPreStates, true) || (string)$hydrated['run_instance_id'] !== $runInstanceId) {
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

            $affected = $conn->name($this->roundTable)
                ->where('id', $roundId)
                ->where('run_instance_id', $runInstanceId)
                ->whereIn('status', $legalPreStates)
                ->update([
                    'status' => 'finished',
                    'participant_count' => (int)($roundUpdate['participant_count'] ?? 0),
                    'active_shaker_count' => (int)($roundUpdate['active_shaker_count'] ?? 0),
                    'final_ack_count' => (int)($roundUpdate['final_ack_count'] ?? 0),
                    'winner_count' => (int)($roundUpdate['winner_count'] ?? 0),
                    'tie_break_json' => json_encode($roundUpdate['tie_break'] ?? [], JSON_UNESCAPED_UNICODE),
                    'top_snapshot_json' => json_encode($roundUpdate['top_snapshot'] ?? [], JSON_UNESCAPED_UNICODE),
                ]);
            if ((int)$affected !== 1) {
                throw new \RuntimeException('SETTLE_CONDITIONAL_UPDATE_FAILED');
            }

            if (!empty($records)) {
                foreach (array_chunk($records, 200) as $chunk) {
                    $conn->name($this->recordTable)->insertAll($chunk);
                }
            }

            $nextRev = $currentRev + 1;
            if (!is_array($room) || empty($room)) {
                $conn->name($this->roomTable)->insert([
                    'config_id' => $configId,
                    'is_rehearsal' => $reh,
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => $runInstanceId,
                    'status' => 'finished',
                    'state_rev' => $nextRev,
                ]);
            } elseif ((int)$room['active_round_id'] === $roundId) {
                $affRoom = $conn->name($this->roomTable)
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', $reh)
                    ->where('state_rev', $currentRev)
                    ->update([
                        'status' => 'finished',
                        'state_rev' => $nextRev,
                    ]);
                if ((int)$affRoom !== 1) {
                    throw new \RuntimeException('SETTLE_ROOM_REV_CAS_FAILED');
                }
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
            ];
        });

        $res['tx_ms'] = round((microtime(true) - $txStart) * 1000.0, 2);
        return $res;
    }

    private function ensureRoomRowExists($conn, int $configId, int $reh): void
    {
        $prefix = (string)($conn->getConfig('prefix') ?? '');
        $table = $prefix . $this->roomTable;
        $conn->execute(
            "INSERT IGNORE INTO `{$table}` (`config_id`, `is_rehearsal`, `active_round_id`, `active_run_instance_id`, `status`, `state_rev`) VALUES (?, ?, 0, '', 'waiting', 1)",
            [$configId, $reh]
        );
    }

    private function hydrateRoundRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['config_id'] = (int)$row['config_id'];
        $row['is_rehearsal'] = (int)$row['is_rehearsal'];
        $row['duration_sec'] = (int)$row['duration_sec'];
        $row['winner_limit'] = (int)$row['winner_limit'];
        $row['allow_repeat_winner'] = (int)$row['allow_repeat_winner'];
        $row['prepare_start_ms'] = (int)$row['prepare_start_ms'];
        $row['countdown_start_ms'] = (int)$row['countdown_start_ms'];
        $row['round_start_ms'] = (int)$row['round_start_ms'];
        $row['round_end_ms'] = (int)$row['round_end_ms'];
        $row['settle_at_ms'] = (int)$row['settle_at_ms'];
        $row['early_stopped_at_ms'] = (int)$row['early_stopped_at_ms'];
        $row['joined_count'] = (int)$row['joined_count'];
        $row['tie_break'] = json_decode((string)($row['tie_break_json'] ?? '[]'), true) ?: [];
        $row['top_snapshot'] = json_decode((string)($row['top_snapshot_json'] ?? '[]'), true) ?: [];
        $row['game_type'] = InteractGameRegistry::normalizeGameType($row['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $row['game_config'] = InteractGameRegistry::decodeRoundConfig($row['game_type'], $row['game_config_json'] ?? null);
        return $row;
    }
}
