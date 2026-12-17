<?php
declare(strict_types=1);

namespace app\common\service\interact;

use app\common\service\interact\games\RpsKnockoutGameHandler;

/**
 * 婚礼现场摇一摇核心状态机与强一致结算引擎（P0-1~P0-4 全面加固版）。
 *
 * 闭环保证：
 * - P0-1：作废与结算共用同一 DB 行锁（cancelRoundTransaction / commitSettlementTransaction），校验 run_instance_id、前置态与 affected_rows===1，绝对互斥；
 * - P0-2：freezeRunAtomic 四重核验（alive_marker、花名册存在与人数下界、全员成员子集、final_ack <-> final_scores 双向核验），杜绝部分缓存丢失发错冠军；
 * - P0-3：持久化 DB 权威房间指针（findRoomState / saveRoomState），Redis meta 丢失时旧轮绝不接管房间，进行中轮次绝不可重开清零，支持 SingleFlight 重建；
 * - P0-4：getGuestState 三态区分（cache_missing / not_participated / ok），绝不把缓存缺失伪装成 0 分；
 * - 附带修复：重复结算修复缓存不递增 state_rev；每名玩家持久化真实 final_acked。
 */
class WeddingShakeEngine
{
    public const PREPARE_MS = 3500;
    public const COUNTDOWN_MS = 3000;
    public const DRAINING_MS = 2500;
    public const EARLY_STOP_NOTICE_MS = 2200;
    public const DEFAULT_MAX_CPS = 16;
    public const RED_PACKET_RAIN_MAX_CPS = 45;

    private ShakeStoreInterface $store;
    private RoundPersistenceInterface $repo;
    /** @var callable(int,int):int */
    private $randomInt;

    public function __construct(
        ShakeStoreInterface $store,
        RoundPersistenceInterface $repo,
        ?callable $randomInt = null
    ) {
        $this->store = $store;
        $this->repo = $repo;
        $this->randomInt = $randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    public static function derivePhase(array $meta, int $nowMs): string
    {
        $rawStatus = (string)($meta['status'] ?? 'waiting');
        if (in_array($rawStatus, ['waiting', 'initializing', 'finished', 'cancelled', 'anomaly'], true)) {
            return $rawStatus;
        }
        if ($rawStatus === 'settling') {
            return 'settling';
        }

        $countdownStartMs = (int)($meta['countdown_start_ms'] ?? 0);
        $roundStartMs = (int)($meta['round_start_ms'] ?? 0);
        $roundEndMs = (int)($meta['round_end_ms'] ?? 0);
        $settleAtMs = (int)($meta['settle_at_ms'] ?? 0);

        if (!empty($meta['is_untimed'])) {
            if ($roundStartMs > 0 && $nowMs < $countdownStartMs) {
                return 'preparing';
            }
            if ($roundStartMs > 0 && $nowMs < $roundStartMs) {
                return 'countdown';
            }
            return 'running';
        }

        if ($nowMs < $countdownStartMs) {
            return 'preparing';
        }
        if ($nowMs < $roundStartMs) {
            return 'countdown';
        }
        if ($nowMs < $roundEndMs) {
            return 'running';
        }
        if ($nowMs < $settleAtMs) {
            return 'draining';
        }
        return 'settling';
    }

    /**
     * 纵深防御：剥离公开快照中的领奖码与敏感核销键，确保广播与大屏数据绝不泄漏个人领奖码。
     *
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    public static function visibleDraw(ShakeStoreInterface $store, int $id, bool $mode, ?array $snap): ?array
    {
        if (($snap['game_config']['rules_version'] ?? 0) !== 12 || ($snap['draw_mode'] ?? '') !== 'blind_box') {
            return $snap;
        }
        $state = $store->getGameState($id, $mode, $snap['run_instance_id']) ?? $snap['game_state'] ?? ['opened_boxes' => $snap['opened_boxes'] ?? []];
        $opened = $state['opened_boxes'] ?? [];
        $snap['opened_boxes'] = $opened;
        $snap['game_state'] = $state;
        $snap['winners'] = array_values(array_filter($snap['winners'] ?? [],
            static fn ($w) => in_array($w['box_index'] ?? -1, $opened, true)));
        return $snap;
    }

    public static function visiblePlayer(ShakeStoreInterface $store, int $id, bool $mode, int $rid, array $result): array
    {
        if (isset($result['detail']['box_index'])) {
            $snap = $store->getFinishedSnapshot($id, $mode, $rid);
            if (!$snap || (($snap['game_config']['rules_version'] ?? 0) === 12
                && !in_array($result['detail']['box_index'], $snap['opened_boxes'] ?? [], true))) {
                return ['is_winner' => 0, 'claim_code' => '', 'winner_rank_no' => 0, 'score' => 0];
            }
        }
        return $result;
    }

    public static function sanitizePublicSnapshot(array $snapshot): array
    {
        foreach (['winners', 'top10'] as $key) {
            if (isset($snapshot[$key]) && is_array($snapshot[$key])) {
                foreach ($snapshot[$key] as $idx => $row) {
                    if (is_array($row)) {
                        unset($snapshot[$key][$idx]['claim_code'], $snapshot[$key][$idx]['active_claim_key']);
                    }
                }
            }
        }
        return $snapshot;
    }

    /**
     * 公开快照脱敏：剥离领奖码/核销键，并将 openid/id 替换为确定性 guest_key，同时将同分抽签名单压缩为计数。
     *
     * @param array<string,mixed> $snapshot
     * @param callable(string):string $guestKeyMapper
     * @return array<string,mixed>
     */
    public static function anonymizePublicSnapshot(array $snapshot, callable $guestKeyMapper): array
    {
        $snapshot = self::sanitizePublicSnapshot($snapshot);
        foreach (['winners', 'top10'] as $key) {
            if (isset($snapshot[$key]) && is_array($snapshot[$key])) {
                foreach ($snapshot[$key] as $idx => $row) {
                    if (is_array($row)) {
                        if (empty($row['guest_key']) && !empty($row['openid'])) {
                            $row['guest_key'] = (string)$guestKeyMapper((string)$row['openid']);
                        }
                        unset($row['openid'], $row['id']);
                        $snapshot[$key][$idx] = $row;
                    }
                }
            }
        }
        if (isset($snapshot['tie_break']) && is_array($snapshot['tie_break'])) {
            if (isset($snapshot['tie_break']['tied_openids']) && is_array($snapshot['tie_break']['tied_openids'])) {
                $snapshot['tie_break']['tied_count'] = count($snapshot['tie_break']['tied_openids']);
            }
            if (isset($snapshot['tie_break']['selected_openids']) && is_array($snapshot['tie_break']['selected_openids'])) {
                $snapshot['tie_break']['selected_count'] = count($snapshot['tie_break']['selected_openids']);
            }
            if (!empty($snapshot['tie_break']['tied_count']) && !empty($snapshot['tie_break']['selected_count'])) {
                $snapshot['tie_break']['triggered'] = true;
            }
            unset($snapshot['tie_break']['tied_openids'], $snapshot['tie_break']['selected_openids']);
        }
        return $snapshot;
    }

    private function ctrlLockKey(int $configId, bool $isRehearsal): string
    {
        return 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':ctrl_lock';
    }

    /**
     * B 类 SingleFlight 房间与终态缓存重建（双检锁：500 人同时撞击严格仅触发 1 次 DB 重建，其余 499 次 0 SQL 命中缓存）。
     *
     * @return array{hydrated:bool,rebuilt:bool,waited_singleflight:bool,active_round_id:int,status:string}
     */
    public function hydrateRoomFromDb(int $configId, bool $isRehearsal, int $hintRoundId = 0): array
    {
        $ready = $this->checkRoomCacheReady($configId, $isRehearsal);
        if ($ready !== null) {
            return $ready;
        }

        $lockKey = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':hydrate_lock';
        $lockToken = $this->store->acquireLock($lockKey, 5);
        if ($lockToken === null) {
            for ($i = 0; $i < 20; $i++) {
                usleep(15000);
                $ready = $this->checkRoomCacheReady($configId, $isRehearsal);
                if ($ready !== null) {
                    $ready['waited_singleflight'] = true;
                    return $ready;
                }
            }
            return [
                'hydrated' => false,
                'rebuilt' => false,
                'waited_singleflight' => true,
                'active_round_id' => 0,
                'status' => 'rebuilding',
            ];
        }

        try {
            // Double-check inside lock：前一个重建者刚释放锁时绝不重复查库
            $ready = $this->checkRoomCacheReady($configId, $isRehearsal);
            if ($ready !== null) {
                return $ready;
            }

            $room = $this->repo->findRoomState($configId, $isRehearsal);
            if ($room === null || (int)$room['active_round_id'] <= 0) {
                // P1-1：全新等待厅必须绑定真实等待轮次 ID（严禁固定写 active_round_id=0 导致大屏人数为 0）
                $waitingRound = null;
                if ($hintRoundId > 0) {
                    $cand = $this->repo->findRound($hintRoundId);
                    if ($cand !== null
                        && (int)$cand['config_id'] === $configId
                        && ((int)$cand['is_rehearsal'] === 1) === $isRehearsal
                    ) {
                        $waitingRound = $cand;
                    }
                }
                if ($waitingRound === null) {
                    $waitingRound = $this->repo->findNextWaitingRound($configId, $isRehearsal);
                }
                $waitingRoundId = $waitingRound !== null ? (int)$waitingRound['id'] : 0;
                $waitingStatus = $waitingRound !== null ? (string)$waitingRound['status'] : 'waiting';
                $waitingGameType = InteractGameRegistry::normalizeGameType($waitingRound['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
                $waitingGameConfig = InteractGameRegistry::decodeRoundConfig(
                    $waitingGameType,
                    $waitingRound['game_config_json'] ?? ($waitingRound['game_config'] ?? null)
                );
                $idleMeta = [
                    'active_round_id' => $waitingRoundId,
                    'active_run_instance_id' => '',
                    'status' => $waitingStatus,
                    'state_rev' => $room !== null ? max(1, (int)$room['state_rev']) : 1,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'round_title' => (string)($waitingRound['title'] ?? ''),
                    'prize_name' => (string)($waitingRound['prize_name'] ?? ''),
                    'game_type' => $waitingGameType,
                    'game_config' => $waitingGameConfig,
                    'is_untimed' => InteractGameRegistry::isUntimed($waitingGameType) ? 1 : 0,
                    'duration_sec' => (int)($waitingRound['duration_sec'] ?? 30),
                    'winner_limit' => (int)($waitingRound['winner_limit'] ?? 6),
                    'allow_repeat_winner' => (int)($waitingRound['allow_repeat_winner'] ?? 0),
                    'prepare_start_ms' => 0,
                    'countdown_start_ms' => 0,
                    'round_start_ms' => 0,
                    'round_end_ms' => 0,
                    'settle_at_ms' => 0,
                    'joined_count' => 0,
                ];
                $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $idleMeta, true);
                return [
                    'hydrated' => true,
                    'rebuilt' => true,
                    'waited_singleflight' => false,
                    'active_round_id' => $waitingRoundId,
                    'status' => $waitingStatus,
                ];
            }

            $activeRoundId = (int)$room['active_round_id'];
            $round = $this->repo->findRound($activeRoundId);
            if ($round === null) {
                return [
                    'hydrated' => false,
                    'rebuilt' => false,
                    'waited_singleflight' => false,
                    'active_round_id' => 0,
                    'status' => 'waiting',
                ];
            }

            $rebuiltMeta = $this->buildMetaFromDb($room, $round);
            $roundStatus = (string)$round['status'];

            // P0-1：initializing 状态绝不可误判为 MID_RACE_CACHE_LOST！
            // 若 Redis 核心数据已就绪（上次在 finalize 前宕机），自动补完成 finalize；否则返回 ROUND_INITIALIZING_RETRY
            if ($roundStatus === 'initializing') {
                $runId = (string)($round['run_instance_id'] ?? '');
                $expectedJoined = (int)($round['joined_count'] ?? 0);
                if ($runId !== '' && $this->store->isRunDataIntact($configId, $isRehearsal, $activeRoundId, $runId, $expectedJoined)) {
                    $fin = $this->repo->finalizeStartRoundTransaction(
                        $configId,
                        $isRehearsal,
                        $activeRoundId,
                        $runId,
                        (int)$room['state_rev'],
                        $expectedJoined
                    );
                    if ($fin['ok']) {
                        $rebuiltMeta['status'] = 'preparing';
                        $rebuiltMeta['state_rev'] = (int)$fin['room_state_rev'];
                        if (!$this->activateRunMeta($configId, $isRehearsal, $rebuiltMeta)) {
                            return [
                                'hydrated' => false,
                                'rebuilt' => false,
                                'waited_singleflight' => false,
                                'active_round_id' => $activeRoundId,
                                'status' => 'initializing',
                                'code' => 'ROUND_CACHE_ACTIVATION_RETRY',
                            ];
                        }
                        return [
                            'hydrated' => true,
                            'rebuilt' => true,
                            'waited_singleflight' => false,
                            'active_round_id' => $activeRoundId,
                            'status' => 'preparing',
                        ];
                    }
                    return [
                        'hydrated' => false,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => $activeRoundId,
                        'status' => 'initializing',
                        'code' => 'ROUND_INITIALIZING_RETRY',
                    ];
                }
                return [
                    'hydrated' => false,
                    'rebuilt' => false,
                    'waited_singleflight' => false,
                    'active_round_id' => $activeRoundId,
                    'status' => 'initializing',
                    'code' => 'ROUND_INITIALIZING_RETRY',
                ];
            }

            // 统一所有活动轮次恢复入口：先执行核心数据完整性检查 + DB 权威版本复核 + 原子版本守卫写回
            if (in_array($roundStatus, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
                $rec = $this->recoverActiveRoundFromDbOrHalt($configId, $isRehearsal, $room, $round);
                if (!$rec['ok']) {
                    if ($rec['code'] === 'STALE_HYDRATE_SUPERSEDED') {
                        return [
                            'hydrated' => true,
                            'rebuilt' => false,
                            'waited_singleflight' => false,
                            'active_round_id' => (int)($rec['meta']['active_round_id'] ?? $activeRoundId),
                            'status' => (string)$rec['status'],
                            'code' => 'STALE_HYDRATE_SUPERSEDED',
                        ];
                    }
                    return [
                        'hydrated' => false,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => $activeRoundId,
                        'status' => (string)$rec['status'],
                        'code' => (string)$rec['code'],
                    ];
                }
                return [
                    'hydrated' => true,
                    'rebuilt' => true,
                    'waited_singleflight' => false,
                    'active_round_id' => (int)($rec['meta']['active_round_id'] ?? $activeRoundId),
                    'status' => (string)$rec['status'],
                ];
            }

            if ($roundStatus === 'finished') {
                $snapshot = (array)($round['top_snapshot'] ?? []);
                $dbRecords = $this->repo->findRoundRecords($activeRoundId);
                $playerResults = self::buildPlayerResultsMap($dbRecords);
                $winnerOpenids = array_values(array_map(
                    static fn (array $w): string => (string)$w['openid'],
                    (array)($snapshot['winners'] ?? [])
                ));

                // 写回前复核 DB 权威房间版本：若期间已切入新轮次，仅修复旧轮终态数据，绝不覆盖新轮房间 meta
                $latestRoom = $this->repo->findRoomState($configId, $isRehearsal);
                $allowWriteMeta = $latestRoom === null
                    || ((int)$latestRoom['active_round_id'] === $activeRoundId
                        && (int)$latestRoom['state_rev'] === (int)$room['state_rev']);

                $repaired = $this->repairFinishedCacheBestEffort(
                    $configId,
                    $isRehearsal,
                    $round,
                    $snapshot,
                    $playerResults,
                    $winnerOpenids,
                    $allowWriteMeta,
                    (int)($latestRoom['state_rev'] ?? $room['state_rev'])
                );

                if (!$repaired) {
                    return [
                        'hydrated' => false,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => $activeRoundId,
                        'status' => 'finished',
                        'code' => 'CACHE_REPAIR_FAILED',
                    ];
                }

                if (!$allowWriteMeta) {
                    $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                    return [
                        'hydrated' => $curMeta !== null,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => (int)($curMeta['active_round_id'] ?? ($latestRoom['active_round_id'] ?? $activeRoundId)),
                        'status' => (string)($curMeta['status'] ?? ($latestRoom['status'] ?? 'waiting')),
                        'code' => 'STALE_HYDRATE_SUPERSEDED',
                    ];
                }
            } else {
                // 写回前先复核 DB 权威房间版本，再走原子版本约束写回
                $latestRoom = $this->repo->findRoomState($configId, $isRehearsal);
                if ($latestRoom !== null
                    && ((int)$latestRoom['state_rev'] !== (int)$room['state_rev']
                        || (int)$latestRoom['active_round_id'] !== $activeRoundId
                        || (string)$latestRoom['status'] !== (string)$room['status'])
                ) {
                    $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                    return [
                        'hydrated' => $curMeta !== null,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => (int)($curMeta['active_round_id'] ?? $latestRoom['active_round_id']),
                        'status' => (string)($curMeta['status'] ?? $latestRoom['status']),
                        'code' => 'STALE_HYDRATE_SUPERSEDED',
                    ];
                }

                $writeRes = $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $rebuiltMeta, true);
                if (!$writeRes['written']) {
                    $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                    return [
                        'hydrated' => $curMeta !== null,
                        'rebuilt' => false,
                        'waited_singleflight' => false,
                        'active_round_id' => (int)($curMeta['active_round_id'] ?? $activeRoundId),
                        'status' => (string)($curMeta['status'] ?? $rebuiltMeta['status']),
                        'code' => 'STALE_HYDRATE_SUPERSEDED',
                    ];
                }
            }

            return [
                'hydrated' => true,
                'rebuilt' => true,
                'waited_singleflight' => false,
                'active_round_id' => $activeRoundId,
                'status' => (string)$rebuiltMeta['status'],
            ];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    /**
     * 定时补偿任务专用：恢复滞留超过阈值的 initializing 轮次。
     * 持有 ctrl_lock 串行校验：若 Redis 核心数据完整则补完成 finalize（转正 preparing），
     * 否则执行补偿事务 abortStartRoundTransaction 回滚至 waiting，避免轮次永久卡死。
     *
     * @return array{recovered:bool,action:string,status:string,code:string}
     */
    public function recoverStaleInitializingRound(int $configId, bool $isRehearsal, int $roundId): array
    {
        $lockKey = $this->ctrlLockKey($configId, $isRehearsal);
        $lockToken = $this->store->acquireLock($lockKey, 10);
        if ($lockToken === null) {
            return ['recovered' => false, 'action' => 'busy', 'status' => 'initializing', 'code' => 'CTRL_LOCK_BUSY'];
        }

        try {
            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
            $round = $this->repo->findRound($roundId);
            if ($dbRoom === null || $round === null) {
                return ['recovered' => false, 'action' => 'noop', 'status' => 'missing', 'code' => 'NOT_FOUND'];
            }
            if ((string)$round['status'] !== 'initializing') {
                return ['recovered' => false, 'action' => 'noop', 'status' => (string)$round['status'], 'code' => 'NOT_INITIALIZING'];
            }

            $runId = (string)($round['run_instance_id'] ?? '');
            $expectedJoined = (int)($round['joined_count'] ?? 0);
            if ($runId !== '' && $this->store->isRunDataIntact($configId, $isRehearsal, $roundId, $runId, $expectedJoined)) {
                $fin = $this->repo->finalizeStartRoundTransaction(
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runId,
                    (int)$dbRoom['state_rev'],
                    $expectedJoined
                );
                if (!empty($fin['ok'])) {
                    $recMeta = $this->buildMetaFromDb($dbRoom, $round);
                    $recMeta['status'] = 'preparing';
                    $recMeta['state_rev'] = (int)($fin['room_state_rev'] ?? $dbRoom['state_rev']);
                    $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $recMeta, true);
                    return ['recovered' => true, 'action' => 'finalized', 'status' => 'preparing', 'code' => 'OK'];
                }
                return ['recovered' => false, 'action' => 'finalize_failed', 'status' => 'initializing', 'code' => (string)($fin['code'] ?? 'FINALIZE_FAILED')];
            }

            $aborted = $this->repo->abortStartRoundTransaction(
                $configId,
                $isRehearsal,
                $roundId,
                $runId,
                (int)$dbRoom['state_rev'],
                'CRON_STALE_INITIALIZING_RECOVERY'
            );
            if (!empty($aborted['ok'])) {
                $waitMeta = $this->buildMetaFromDb($dbRoom, $round);
                $waitMeta['status'] = 'waiting';
                $waitMeta['active_run_instance_id'] = '';
                $waitMeta['state_rev'] = (int)($aborted['room_state_rev'] ?? $dbRoom['state_rev']);
                $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $waitMeta, true);
                return ['recovered' => true, 'action' => 'aborted_to_waiting', 'status' => 'waiting', 'code' => 'OK'];
            }

            return ['recovered' => false, 'action' => 'abort_failed', 'status' => 'initializing', 'code' => (string)($aborted['code'] ?? 'ABORT_FAILED')];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    /**
     * 原子入场准入（P1-2 零竞态窗口）：
     * - Lua 内部原子检查 meta 存在性，缺失时直接返回 ROOM_META_MISSING；
     * - 仅在 ROOM_META_MISSING 时调用 hydrateRoomFromDb(..., $roundId) 恢复并重试 1 次，
     *   彻底消除「PHP 判存在后、Lua 执行前丢缓存」导致漏进花名册的窗口。
     */
    public function joinRound(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $openid,
        int $nowMs,
        int $maxPlayers = 0,
        int $globalMaxActivePlayers = 0
    ): array {
        $res = $this->store->joinRoundAtomic($configId, $isRehearsal, $roundId, $openid, $nowMs, $maxPlayers, $globalMaxActivePlayers);
        if (($res['code'] ?? '') === 'ROOM_META_MISSING') {
            $hyd = $this->hydrateRoomFromDb($configId, $isRehearsal, $roundId);
            $hydStatus = (string)($hyd['status'] ?? '');
            if ($hydStatus === 'rebuilding' || $hydStatus === 'initializing') {
                return [
                    'joined' => false,
                    'admitted_to_current_run' => false,
                    'code' => $hydStatus === 'initializing' ? 'ROUND_INITIALIZING_RETRY' : 'ROOM_STATE_RECOVERING_RETRY',
                    'phase' => $hydStatus,
                    'run_instance_id' => '',
                    'joined_count' => 0,
                ];
            }
            if ($hydStatus === 'anomaly' || ($hyd['code'] ?? '') === 'MID_RACE_CACHE_LOST') {
                return [
                    'joined' => false,
                    'admitted_to_current_run' => false,
                    'code' => 'ROUND_ANOMALY_HALTED',
                    'phase' => 'anomaly',
                    'run_instance_id' => '',
                    'joined_count' => 0,
                ];
            }
            $res = $this->store->joinRoundAtomic($configId, $isRehearsal, $roundId, $openid, $nowMs, $maxPlayers, $globalMaxActivePlayers);
            if (($res['code'] ?? '') === 'ROOM_META_MISSING') {
                return [
                    'joined' => false,
                    'admitted_to_current_run' => false,
                    'code' => 'ROOM_STATE_RECOVERING_RETRY',
                    'phase' => 'rebuilding',
                    'run_instance_id' => '',
                    'joined_count' => 0,
                ];
            }
        }

        if (!empty($res['admitted_to_current_run'])
            && (int)($res['joined_count'] ?? 0) > 0
            && (string)($res['run_instance_id'] ?? '') !== ''
        ) {
            try {
                $this->repo->bumpRoundJoinedCount($roundId, (string)$res['run_instance_id'], (int)$res['joined_count']);
            } catch (\Throwable $e) {
                return array_merge($res, ['joined' => false, 'code' => 'ROUND_JOIN_PERSIST_RETRY']);
            }
        } elseif (!empty($res['joined']) && ($res['code'] ?? '') === 'JOINED_WAITING') {
            $joinedCount = (int)($res['joined_count'] ?? 0);
            $needDbBump = $joinedCount <= 5
                || $this->store->shouldSyncWaitingJoinedCountToDb($configId, $isRehearsal, $roundId, 500);
            if ($needDbBump) {
                try {
                    if (!$this->repo->bumpWaitingRoundJoinedCount($roundId, $joinedCount)) {
                        return array_merge($res, ['joined' => false, 'code' => 'ROUND_JOIN_PERSIST_RETRY']);
                    }
                } catch (\Throwable $e) {
                    return array_merge($res, ['joined' => false, 'code' => 'ROUND_JOIN_PERSIST_RETRY']);
                }
            }
        }
        return $res;
    }

    /**
     * 两阶段原子 CAS 开赛控制（P0-1 / P0-2 彻底闭环跨存储一致性）：
     * 0) 若上一轮在 DB 已 finished 但 Redis 仍滞留 settling / 旧版本，先完成终态缓存协调；
     * 1) 若 DB 遗留前次中断的 initializing：核心数据完好则自动转正 preparing，缺失则按版本安全回滚至 waiting；
     * 2) Phase 1：DB 行锁事务 beginStartRoundTransaction（waiting -> initializing，且校验 run_instance_id 全局唯一）；
     * 3) Redis 原子初始化 casStartRunOnce（alive_marker / init_done 严格绑定 round_id）；若异常或失败，
     *    立即执行补偿事务 abortStartRoundTransaction（initializing -> waiting），绝不留半启动轮次或误判 anomaly；
     * 4) Phase 2：DB 行锁事务 finalizeStartRoundTransaction（initializing -> preparing）。
     */
    public function startRound(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        int $nowMs,
        ?string $customRunInstanceId = null
    ): array {
        $lockKey = $this->ctrlLockKey($configId, $isRehearsal);
        $lockToken = $this->store->acquireLock($lockKey, 5);
        if ($lockToken === null) {
            $meta = $this->store->getRoomMeta($configId, $isRehearsal) ?? [];
            return [
                'ok' => false,
                'code' => 'CONTROL_BUSY',
                'state_rev' => (int)($meta['state_rev'] ?? 1),
                'meta' => $meta,
            ];
        }

        try {
            $round = $this->repo->findRound($roundId);
            if ($round === null || (int)$round['config_id'] !== $configId || (bool)$round['is_rehearsal'] !== $isRehearsal) {
                throw new \RuntimeException('轮次不存在或归属不匹配');
            }
            if (in_array((string)$round['status'], ['finished', 'cancelled'], true)) {
                return [
                    'ok' => false,
                    'code' => 'ROUND_TERMINATED',
                    'state_rev' => (int)(($this->store->getRoomMeta($configId, $isRehearsal) ?? [])['state_rev'] ?? 1),
                ];
            }

            // 预协调与统一活动轮次守卫
            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
            if ($dbRoom !== null && (int)$dbRoom['active_round_id'] > 0) {
                $dbActiveRound = (int)$dbRoom['active_round_id'] === $roundId
                    ? $round
                    : $this->repo->findRound((int)$dbRoom['active_round_id']);
                if ($dbActiveRound !== null) {
                    $dbActiveStatus = (string)$dbActiveRound['status'];

                    // P0-1：若上一轮在 DB 已 finished，而 Redis 仍滞留 settling 或旧版本，先协调补齐终态缓存！
                    if ($dbActiveStatus === 'finished' && (int)$dbActiveRound['id'] !== $roundId) {
                        $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                        $needRepairPrev = ($curMeta === null)
                            || ((int)($curMeta['active_round_id'] ?? 0) === (int)$dbActiveRound['id']
                                && ((string)($curMeta['status'] ?? '') !== 'finished'
                                    || (int)($curMeta['state_rev'] ?? 0) < (int)$dbRoom['state_rev']));
                        if ($needRepairPrev) {
                            $prevSnap = (array)($dbActiveRound['top_snapshot'] ?? []);
                            $prevRecs = $this->repo->findRoundRecords((int)$dbActiveRound['id']);
                            $prevPlayers = self::buildPlayerResultsMap($prevRecs);
                            $prevWinners = array_values(array_map(
                                static fn (array $w): string => (string)$w['openid'],
                                (array)($prevSnap['winners'] ?? [])
                            ));
                            $repairedPrev = $this->repairFinishedCacheBestEffort(
                                $configId,
                                $isRehearsal,
                                $dbActiveRound,
                                $prevSnap,
                                $prevPlayers,
                                $prevWinners,
                                true,
                                (int)$dbRoom['state_rev']
                            );
                            if (!$repairedPrev) {
                                return [
                                    'ok' => false,
                                    'code' => 'PREV_ROUND_CACHE_RECONCILE_FAILED',
                                    'status' => 'finished',
                                    'state_rev' => (int)$dbRoom['state_rev'],
                                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? [],
                                ];
                            }
                        }
                    } elseif ($dbActiveStatus === 'initializing') {
                        // P0-1：持有 ctrl_lock 时发现前次中断遗留的 initializing：有完整数据则转正，缺失则安全回滚至 waiting！
                        $initRoundId = (int)$dbActiveRound['id'];
                        $initRunId = (string)($dbActiveRound['run_instance_id'] ?? '');
                        $initExpectedJoined = (int)($dbActiveRound['joined_count'] ?? 0);
                        if ($initRunId !== ''
                            && $this->store->isRunDataIntact($configId, $isRehearsal, $initRoundId, $initRunId, $initExpectedJoined)
                        ) {
                            $fin = $this->repo->finalizeStartRoundTransaction(
                                $configId,
                                $isRehearsal,
                                $initRoundId,
                                $initRunId,
                                (int)$dbRoom['state_rev'],
                                $initExpectedJoined
                            );
                            $recMeta = $this->buildMetaFromDb($dbRoom, $dbActiveRound);
                            $recMeta['status'] = 'preparing';
                            $recMeta['state_rev'] = (int)($fin['room_state_rev'] ?? $dbRoom['state_rev']);
                            $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $recMeta, true);
                            return [
                                'ok' => false,
                                'code' => 'ROUND_ALREADY_ACTIVE',
                                'status' => 'preparing',
                                'state_rev' => (int)$recMeta['state_rev'],
                                'meta' => $recMeta,
                            ];
                        }
                        $aborted = $this->repo->abortStartRoundTransaction(
                            $configId,
                            $isRehearsal,
                            $initRoundId,
                            $initRunId,
                            (int)$dbRoom['state_rev'],
                            'ORPHANED_INITIALIZING_RECOVERY'
                        );
                        if ($aborted['ok']) {
                            $waitMeta = $this->buildMetaFromDb($dbRoom, $dbActiveRound);
                            $waitMeta['status'] = 'waiting';
                            $waitMeta['active_run_instance_id'] = '';
                            $waitMeta['state_rev'] = (int)$aborted['room_state_rev'];
                            $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $waitMeta, true);
                            if ($expectedStateRev > 0 && $expectedStateRev === (int)$dbRoom['state_rev']) {
                                $expectedStateRev = (int)$aborted['room_state_rev'];
                            }
                            $round = $this->repo->findRound($roundId) ?? $round;
                        }
                    } else {
                        $dbMeta = $this->buildMetaFromDb($dbRoom, $dbActiveRound);
                        $dbPhase = self::derivePhase($dbMeta, $nowMs);
                        if (in_array($dbPhase, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
                            $rec = $this->recoverActiveRoundFromDbOrHalt($configId, $isRehearsal, $dbRoom, $dbActiveRound);
                            if (!$rec['ok']) {
                                return [
                                    'ok' => false,
                                    'code' => (string)$rec['code'],
                                    'status' => (string)$rec['status'],
                                    'state_rev' => (int)$rec['state_rev'],
                                    'meta' => $rec['meta'],
                                ];
                            }
                            return [
                                'ok' => false,
                                'code' => 'ROUND_ALREADY_ACTIVE',
                                'state_rev' => (int)$rec['state_rev'],
                                'meta' => $rec['meta'],
                            ];
                        }
                    }
                }
            }

            $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            $gameConfig = InteractGameRegistry::decodeRoundConfig(
                $gameType,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            );
            $isUntimed = InteractGameRegistry::isUntimed($gameType);
            $durationSec = InteractGameRegistry::sanitizeDurationSec(
                $gameType,
                (int)($round['duration_sec'] ?? 0),
                $gameConfig
            );
            $runInstanceId = ($customRunInstanceId !== null && trim($customRunInstanceId) !== '')
                ? trim($customRunInstanceId)
                : ('run_' . $roundId . '_' . $nowMs . '_' . bin2hex(random_bytes(4)));
            if ($gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN) {
                $gameConfig = games\RainSequence::config($gameConfig, $runInstanceId, $durationSec * 1000);
            }
            if ($isUntimed) {
                $prepareStartMs = $nowMs;
                $countdownStartMs = $nowMs;
                $roundStartMs = $nowMs;
                $roundEndMs = 0;
                $settleAtMs = 0;
            } else {
                $prepareStartMs = $nowMs;
                $countdownStartMs = $prepareStartMs + self::PREPARE_MS;
                $roundStartMs = $countdownStartMs + self::COUNTDOWN_MS;
                $roundEndMs = $roundStartMs + $durationSec * 1000;
                $settleAtMs = $roundEndMs + self::DRAINING_MS;
            }
            $preJoinedCount = $this->store->getJoinedCount($configId, $isRehearsal, $roundId);

            // #6 正式模式禁止 0 人开赛：lucky_draw / rps_knockout / blessing_wall 允许 0 人等待厅开赛（其中 rps_knockout 由处理器校验全房已入场宾客）；
            // shake / red_packet_rain / heartbeat_stop 等维持 joined_count > 0 校验不变
            $allowZeroJoined = in_array($gameType, [
                InteractGameRegistry::GAME_BLESSING_WALL,
                InteractGameRegistry::GAME_LUCKY_DRAW,
                InteractGameRegistry::GAME_RPS_KNOCKOUT,
            ], true);
            if (($gameConfig['rules_version'] ?? 0) === 12) {
                $allowZeroJoined = false;
                if (!$isRehearsal && $preJoinedCount === 0) {
                    return ['ok' => false, 'code' => 'NO_PARTICIPANTS'];
                }
            }
            $dbJoinedBaseline = (int)($round['joined_count'] ?? 0);
            if (!$isRehearsal && !$allowZeroJoined && $preJoinedCount <= 0 && $dbJoinedBaseline <= 0) {
                return [
                    'ok' => false,
                    'code' => 'NO_PARTICIPANTS',
                    'status' => (string)$round['status'],
                    'joined_count' => 0,
                    'state_rev' => (int)($dbRoom['state_rev'] ?? 1),
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? [],
                ];
            }

            // Phase 1：DB 行锁事务原子落盘 initializing（并校验 run_instance_id 全局唯一）
            $tx = $this->repo->beginStartRoundTransaction($configId, $isRehearsal, $roundId, $expectedStateRev, [
                'run_instance_id' => $runInstanceId,
                'prepare_start_ms' => $prepareStartMs,
                'countdown_start_ms' => $countdownStartMs,
                'round_start_ms' => $roundStartMs,
                'round_end_ms' => $roundEndMs,
                'settle_at_ms' => $settleAtMs,
                'joined_count' => $preJoinedCount,
            ]);
            if (!$tx['ok']) {
                return [
                    'ok' => false,
                    'code' => (string)$tx['code'],
                    'status' => (string)$tx['status'],
                    'state_rev' => (int)$tx['room_state_rev'],
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? [],
                ];
            }

            $initRev = (int)$tx['room_state_rev'];
            $candidateMeta = [
                'base_state_rev' => (int)$tx['prev_state_rev'],
                'forced_state_rev' => $initRev,
                'round_title' => (string)($round['title'] ?? ''),
                'prize_name' => (string)($round['prize_name'] ?? ''),
                'active_round_id' => $roundId,
                'active_run_instance_id' => $runInstanceId,
                'status' => 'initializing',
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'game_type' => $gameType,
                'game_config' => $gameConfig,
                'is_untimed' => $isUntimed ? 1 : 0,
                'duration_sec' => $durationSec,
                'winner_limit' => $gameType === InteractGameRegistry::GAME_LIGHT ? 0 : max(1, min(20, (int)($round['winner_limit'] ?? 6))),
                'allow_repeat_winner' => (int)($round['allow_repeat_winner'] ?? 0),
                'prepare_start_ms' => $prepareStartMs,
                'countdown_start_ms' => $countdownStartMs,
                'round_start_ms' => $roundStartMs,
                'round_end_ms' => $roundEndMs,
                'settle_at_ms' => $settleAtMs,
            ];

            $cas = null;
            $redisFailCode = '';
            try {
                $cas = $this->store->casStartRunOnce(
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runInstanceId,
                    (int)$tx['prev_state_rev'],
                    $nowMs,
                    $candidateMeta
                );
                if (!$cas['ok']) {
                    $redisFailCode = (string)($cas['code'] ?? 'REDIS_START_FAILED');
                }
            } catch (\Throwable $e) {
                $redisFailCode = 'REDIS_START_EXCEPTION';
            }

            if ($redisFailCode !== '') {
                // P0-1 补偿事务：Redis 初始化失败，原子将 DB 从 initializing 回滚回 waiting，绝不遗留半启动或误判 anomaly！
                $aborted = $this->repo->abortStartRoundTransaction(
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runInstanceId,
                    $initRev,
                    $redisFailCode
                );
                $rolledRev = (int)($aborted['room_state_rev'] ?? $initRev);
                try {
                    if ($aborted['ok']) {
                        $this->store->writeRoomMetaGuarded($configId, $isRehearsal, [
                            'active_round_id' => $roundId,
                            'active_run_instance_id' => '',
                            'status' => 'waiting',
                            'state_rev' => $rolledRev,
                            'round_title' => (string)($round['title'] ?? ''),
                            'prize_name' => (string)($round['prize_name'] ?? ''),
                            'is_rehearsal' => $isRehearsal ? 1 : 0,
                            'game_type' => $gameType,
                            'game_config' => $gameConfig,
                            'is_untimed' => $isUntimed ? 1 : 0,
                            'duration_sec' => $durationSec,
                            'winner_limit' => $gameType === InteractGameRegistry::GAME_LIGHT ? 0 : max(1, min(20, (int)($round['winner_limit'] ?? 6))),
                            'allow_repeat_winner' => (int)($round['allow_repeat_winner'] ?? 0),
                            'prepare_start_ms' => 0,
                            'countdown_start_ms' => 0,
                            'round_start_ms' => 0,
                            'round_end_ms' => 0,
                            'settle_at_ms' => 0,
                            'joined_count' => 0,
                        ], true);
                    }
                } catch (\Throwable $ignored) {
                    // Redis 不可用时忽略回写，DB 已安全回滚为 waiting
                }
                return [
                    'ok' => false,
                    'code' => $redisFailCode,
                    'status' => 'waiting',
                    'state_rev' => $rolledRev,
                    'meta' => is_array($cas) ? (array)($cas['meta'] ?? []) : [],
                ];
            }

            // Phase 2：Redis 初始化已成功，原子将 DB 从 initializing 转正为 preparing！
            $fin = $this->repo->finalizeStartRoundTransaction(
                $configId,
                $isRehearsal,
                $roundId,
                $runInstanceId,
                $initRev,
                (int)$cas['joined_count']
            );
            if (!$fin['ok']) {
                return [
                    'ok' => false,
                    'code' => (string)$fin['code'],
                    'status' => (string)$fin['status'],
                    'state_rev' => (int)$fin['room_state_rev'],
                    'meta' => $cas['meta'],
                ];
            }

            $preparingMeta = (array)$cas['meta'];
            $preparingMeta['status'] = 'preparing';
            $preparingMeta['state_rev'] = (int)$fin['room_state_rev'];
            $preparingMeta['joined_count'] = (int)$cas['joined_count'];
            if (!$this->activateRunMeta($configId, $isRehearsal, $preparingMeta)) {
                return [
                    'ok' => false,
                    'code' => 'START_CACHE_ACTIVATION_RETRY',
                    'status' => 'initializing',
                    'state_rev' => (int)$fin['room_state_rev'],
                    'run_instance_id' => $runInstanceId,
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? $preparingMeta,
                ];
            }

            return [
                'ok' => true,
                'code' => 'OK',
                'state_rev' => (int)$fin['room_state_rev'],
                'run_instance_id' => $runInstanceId,
                'meta' => $preparingMeta,
            ];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    public function cancelCountdown(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        int $nowMs
    ): array {
        $lockKey = $this->ctrlLockKey($configId, $isRehearsal);
        $lockToken = $this->store->acquireLock($lockKey, 5);
        if ($lockToken === null) {
            return ['ok' => false, 'code' => 'CONTROL_BUSY'];
        }
        try {
            $meta = $this->store->getRoomMeta($configId, $isRehearsal);
            if ($meta === null || (int)($meta['active_round_id'] ?? 0) !== $roundId) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'state_rev' => (int)($meta['state_rev'] ?? 0)];
            }
            $currentRev = (int)($meta['state_rev'] ?? 1);
            $expectedRunId = (string)($meta['active_run_instance_id'] ?? '');
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'state_rev' => $currentRev, 'meta' => $meta];
            }

            $phase = self::derivePhase($meta, $nowMs);
            if (!in_array($phase, ['preparing', 'countdown'], true)) {
                return ['ok' => false, 'code' => 'CANNOT_CANCEL_PHASE_' . strtoupper($phase), 'state_rev' => $currentRev, 'meta' => $meta];
            }

            // P0-2：事务内严格校验轮次、开赛实例、state_rev 与合法前置态，锁过期旧请求绝不能改库！
            $tx = $this->repo->cancelCountdownTransaction(
                $configId,
                $isRehearsal,
                $roundId,
                $expectedRunId,
                $currentRev
            );
            if (!$tx['ok']) {
                return [
                    'ok' => false,
                    'code' => (string)$tx['code'],
                    'status' => (string)$tx['status'],
                    'state_rev' => (int)$tx['room_state_rev'],
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? $meta,
                ];
            }

            $nextRev = (int)$tx['room_state_rev'];
            $nextMeta = array_merge($meta, [
                'status' => 'waiting',
                'active_run_instance_id' => '',
                'state_rev' => $nextRev,
                'prepare_start_ms' => 0,
                'countdown_start_ms' => 0,
                'round_start_ms' => 0,
                'round_end_ms' => 0,
                'settle_at_ms' => 0,
            ]);
            $writeRes = $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $nextMeta, false);
            if (!$writeRes['written']) {
                return [
                    'ok' => false,
                    'code' => 'CACHE_REV_CONFLICT',
                    'state_rev' => (int)$writeRes['current_rev'],
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? $nextMeta,
                ];
            }

            return ['ok' => true, 'code' => 'OK', 'state_rev' => $nextRev, 'meta' => $nextMeta];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    public function earlyStopRound(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        int $nowMs
    ): array {
        $lockKey = $this->ctrlLockKey($configId, $isRehearsal);
        $lockToken = $this->store->acquireLock($lockKey, 5);
        if ($lockToken === null) {
            return ['ok' => false, 'code' => 'CONTROL_BUSY'];
        }
        try {
            $meta = $this->store->getRoomMeta($configId, $isRehearsal);
            if ($meta === null || (int)($meta['active_round_id'] ?? 0) !== $roundId) {
                return ['ok' => false, 'code' => 'ROUND_NOT_ACTIVE', 'state_rev' => (int)($meta['state_rev'] ?? 0)];
            }
            $currentRev = (int)($meta['state_rev'] ?? 1);
            $expectedRunId = (string)($meta['active_run_instance_id'] ?? '');
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return ['ok' => false, 'code' => 'REV_CONFLICT', 'state_rev' => $currentRev, 'meta' => $meta];
            }
            $phase = self::derivePhase($meta, $nowMs);
            if ($phase !== 'running') {
                return ['ok' => false, 'code' => 'NOT_RUNNING', 'state_rev' => $currentRev, 'meta' => $meta];
            }

            if (!empty($meta['is_untimed']) && ($meta['game_config']['rules_version'] ?? 0) === 12) {
                return ['ok' => false, 'code' => 'HOST_REVEAL_REQUIRED'];
            }
            $oldEndMs = (int)($meta['round_end_ms'] ?? 0);
            $newEndMs = min($oldEndMs, $nowMs + self::EARLY_STOP_NOTICE_MS);
            $newSettleMs = $newEndMs + self::DRAINING_MS;

            // P0-2：事务内严格校验轮次、开赛实例、state_rev 与合法前置态
            $tx = $this->repo->earlyStopRoundTransaction(
                $configId,
                $isRehearsal,
                $roundId,
                $expectedRunId,
                $currentRev,
                $newEndMs,
                $newSettleMs,
                $nowMs
            );
            if (!$tx['ok']) {
                return [
                    'ok' => false,
                    'code' => (string)$tx['code'],
                    'status' => (string)$tx['status'],
                    'state_rev' => (int)$tx['room_state_rev'],
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? $meta,
                ];
            }

            $nextRev = (int)$tx['room_state_rev'];
            $nextMeta = array_merge($meta, [
                'round_end_ms' => $newEndMs,
                'settle_at_ms' => $newSettleMs,
                'state_rev' => $nextRev,
            ]);
            $writeRes = $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $nextMeta, false);
            if (!$writeRes['written']) {
                return [
                    'ok' => false,
                    'code' => 'CACHE_REV_CONFLICT',
                    'state_rev' => (int)$writeRes['current_rev'],
                    'meta' => $this->store->getRoomMeta($configId, $isRehearsal) ?? $nextMeta,
                ];
            }

            return ['ok' => true, 'code' => 'OK', 'state_rev' => $nextRev, 'meta' => $nextMeta];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    /**
     * P0-1：作废操作走 DB 行锁原子事务 cancelRoundTransaction，与结算事务绝对互斥！
     */
    public function cancelRound(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        string $reason = ''
    ): array {
        $lockKey = $this->ctrlLockKey($configId, $isRehearsal);
        $lockToken = $this->store->acquireLock($lockKey, 5);
        if ($lockToken === null) {
            return ['ok' => false, 'code' => 'CONTROL_BUSY'];
        }
        try {
            $tx = $this->repo->cancelRoundTransaction($configId, $isRehearsal, $roundId, $expectedStateRev, $reason);
            if (!$tx['ok']) {
                return [
                    'ok' => false,
                    'code' => $tx['code'],
                    'status' => $tx['status'],
                    'state_rev' => $tx['room_state_rev'],
                ];
            }

            $nextRev = (int)$tx['room_state_rev'];
            $meta = $this->store->getRoomMeta($configId, $isRehearsal);
            $nextMeta = $meta ?? ['active_round_id' => $roundId];
            $cacheSynced = true;
            // P1-1 & P0-3：只要 DB 权威确认本轮是当前房间轮次，必须走版本守卫写入 cancelled，
            // 绝不因等待厅占位缓存 active_round_id 不一致而跳过导致缓存仍停留在 waiting！
            if (!empty($tx['is_room_current_round'])) {
                $nextMeta = array_merge($nextMeta, [
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => '',
                    'status' => 'cancelled',
                    'state_rev' => $nextRev,
                ]);
                $writeRes = $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $nextMeta, true);
                $cacheSynced = (bool)$writeRes['written'];
            }

            // #4 作废成功后释放该房间在全服活跃集合中的全部占用名额
            try {
                $this->store->releaseGlobalActivePlayers($configId, $isRehearsal, []);
            } catch (\Throwable $ignored) {
                // 释放全服名额失败不阻断作废返回
            }

            return ['ok' => true, 'code' => 'OK', 'state_rev' => $nextRev, 'cache_synced' => $cacheSynced, 'meta' => $nextMeta];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    /** A 类热路径：0 SQL */
    public function reportScore(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        string $openid,
        int $clientCount,
        int $nowMs,
        bool $isFinal = false,
        int $maxCps = 0
    ): array {
        if ($maxCps <= 0) {
            $meta = $this->store->getRoomMeta($configId, $isRehearsal);
            $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            if ($gameType === InteractGameRegistry::GAME_HEARTBEAT_STOP) {
                $maxCps = 0;
            } elseif ($gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN) {
                $maxCps = self::RED_PACKET_RAIN_MAX_CPS;
            } else {
                $maxCps = self::DEFAULT_MAX_CPS;
            }
        }
        return $this->store->reportScoreAtomic(
            $configId,
            $isRehearsal,
            $roundId,
            $runInstanceId,
            $openid,
            $clientCount,
            $nowMs,
            $isFinal,
            $maxCps
        );
    }

    /** A 类热路径：0 SQL */
    public function getScreenState(int $configId, bool $isRehearsal, int $nowMs, int $topLimit = 10): array
    {
        $meta = $this->store->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return ['hydrated' => false, 'result_status' => 'cache_missing', 'server_now_ms' => $nowMs];
        }

        $roundId = (int)($meta['active_round_id'] ?? 0);
        $runId = (string)($meta['active_run_instance_id'] ?? '');
        $phase = self::derivePhase($meta, $nowMs);
        $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $gameConfig = is_array($meta['game_config'] ?? null)
            ? $meta['game_config']
            : InteractGameRegistry::decodeRoundConfig($gameType, $meta['game_config'] ?? null);
        $gameState = $runId !== '' ? $this->store->getGameState($configId, $isRehearsal, $runId) : null;
        if ($gameType === InteractGameRegistry::GAME_LIGHT && $runId !== '') {
            $gameState = $phase === 'finished'
                ? ($this->store->getFinishedSnapshot($configId, $isRehearsal, $roundId)['game_state'] ?? $gameState)
                : games\LightTogetherGameHandler::progress($this->store, $configId, $isRehearsal, $meta);
        }
        if ($gameType === InteractGameRegistry::GAME_RPS_KNOCKOUT && $gameState !== null) {
            $gameState = RpsKnockoutGameHandler::projectPublicGameState($configId, $isRehearsal, $gameState, null);
        }
        $needSettle = ($phase === 'settling')
            && !in_array((string)($meta['status'] ?? ''), ['finished', 'cancelled', 'anomaly'], true);

        $top = [];
        $finalSnapshot = null;
        if ($phase === 'finished') {
            $finalSnapshot = $this->store->getFinishedSnapshot($configId, $isRehearsal, $roundId);
            if ($finalSnapshot === null) {
                return [
                    'hydrated' => false,
                    'result_status' => 'cache_missing',
                    'active_round_id' => $roundId,
                    'status' => 'finished',
                    'game_type' => $gameType,
                    'game_config' => $gameConfig,
                    'game_state' => $gameState,
                    'server_now_ms' => $nowMs,
                ];
            }
            // #1 纵深防御：剥离公开快照中的领奖码与敏感核销键
            $finalSnapshot = self::sanitizePublicSnapshot($finalSnapshot);
            $gameState = $gameState ?? $finalSnapshot['game_state'] ?? null;
            $top = $finalSnapshot['winners'] ?? [];
        } elseif ($runId !== '' && in_array($phase, ['running', 'draining', 'settling'], true)) {
            $top = $this->store->getTopScores($configId, $isRehearsal, $runId, $topLimit);
        }

        return [
            'hydrated' => true,
            'result_status' => 'ok',
            'active_round_id' => $roundId,
            'run_instance_id' => $runId,
            'status' => $phase,
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'game_type' => $gameType,
            'game_config' => $gameConfig,
            'game_state' => $gameState,
            'prepare_start_ms' => (int)($meta['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($meta['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($meta['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($meta['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($meta['settle_at_ms'] ?? 0),
            'joined_count' => $phase === 'waiting'
                ? $this->store->getJoinedCount($configId, $isRehearsal, $roundId)
                : (int)($meta['joined_count'] ?? 0),
            'top' => $top,
            'final_snapshot' => $finalSnapshot,
            'need_settle' => $needSettle,
            'server_now_ms' => $nowMs,
        ];
    }

    /**
     * A 类热路径：0 SQL。
     * P0-4：严格三态区分 finished 轮次的 cache_missing / not_participated / ok，
     * 并返回真实 final_acked（不再误将未发终值者标为 true）。
     */
    public function getGuestState(
        int $configId,
        bool $isRehearsal,
        string $openid,
        int $nowMs
    ): array {
        $meta = $this->store->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return [
                'hydrated' => false,
                'result_status' => 'cache_missing',
                'joined' => false,
                'joined_round_id' => 0,
                'in_roster' => false,
                'server_now_ms' => $nowMs,
            ];
        }

        $roundId = (int)($meta['active_round_id'] ?? 0);
        $runId = (string)($meta['active_run_instance_id'] ?? '');
        $phase = self::derivePhase($meta, $nowMs);
        $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $gameConfig = is_array($meta['game_config'] ?? null)
            ? $meta['game_config']
            : InteractGameRegistry::decodeRoundConfig($gameType, $meta['game_config'] ?? null);
        $gameState = $runId !== '' ? $this->store->getGameState($configId, $isRehearsal, $runId) : null;
        if ($gameType === InteractGameRegistry::GAME_LIGHT && $runId !== '') {
            $gameState = $phase === 'finished'
                ? ($this->store->getFinishedSnapshot($configId, $isRehearsal, $roundId)['game_state'] ?? $gameState)
                : games\LightTogetherGameHandler::progress($this->store, $configId, $isRehearsal, $meta, $openid);
        }
        if ($gameType === InteractGameRegistry::GAME_RPS_KNOCKOUT && $gameState !== null) {
            $gameState = RpsKnockoutGameHandler::projectPublicGameState($configId, $isRehearsal, $gameState, $openid);
        }

        if ($phase === 'initializing') {
            return [
                'hydrated' => false,
                'result_status' => 'round_initializing',
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'round_id' => $roundId,
                'run_instance_id' => $runId,
                'status' => 'initializing',
                'state_rev' => (int)($meta['state_rev'] ?? 0),
                'game_type' => $gameType,
                'game_config' => $gameConfig,
                'game_state' => $gameState,
                'joined' => false,
                'joined_round_id' => 0,
                'in_roster' => false,
                'server_now_ms' => $nowMs,
            ];
        }

        if ($phase === 'finished') {
            if ($gameType === 'lucky_draw' && !$gameState) {
                $gameState = $this->store->getFinishedSnapshot($configId, $isRehearsal, $roundId)['game_state'] ?? null;
            }
            $lookup = $this->store->getFinishedPlayerLookup($configId, $isRehearsal, $roundId, $openid);
            if (!$lookup['cache_ready']) {
                // P0-4：个人成绩缓存单独丢失 -> 绝不返回假 0 分或 hydrated=true！
                return [
                    'hydrated' => false,
                    'result_status' => 'cache_missing',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'round_id' => $roundId,
                    'run_instance_id' => $runId,
                    'status' => 'finished',
                    'state_rev' => (int)($meta['state_rev'] ?? 0),
                    'game_type' => $gameType,
                    'game_config' => $gameConfig,
                    'game_state' => $gameState,
                    'joined' => false,
                    'joined_round_id' => 0,
                    'in_roster' => false,
                    'server_now_ms' => $nowMs,
                ];
            }

            if (!$lookup['participated'] || $lookup['result'] === null) {
                return [
                    'hydrated' => true,
                    'result_status' => 'not_participated',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'round_id' => $roundId,
                    'run_instance_id' => $runId,
                    'status' => 'finished',
                    'state_rev' => (int)($meta['state_rev'] ?? 0),
                    'game_type' => $gameType,
                    'game_config' => $gameConfig,
                    'game_state' => $gameState,
                    'confirmed_count' => 0,
                    'raw_rank' => 0,
                    'winner_rank_no' => 0,
                    'is_winner' => 0,
                    'claim_code' => '',
                    'prize_name' => '',
                    'final_ack' => false,
                    'joined' => false,
                    'joined_round_id' => 0,
                    'in_roster' => false,
                    'server_now_ms' => $nowMs,
                ];
            }

            $finishedPlayer = $lookup['result'];
            if ($gameType === InteractGameRegistry::GAME_LIGHT) {
                $gameState['sent'] = !empty($finishedPlayer['final_acked']);
            }
            return [
                'hydrated' => true,
                'result_status' => 'ok',
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'round_id' => $roundId,
                'run_instance_id' => $runId,
                'status' => 'finished',
                'state_rev' => (int)($meta['state_rev'] ?? 0),
                'game_type' => $gameType,
                'game_config' => $gameConfig,
                'game_state' => $gameState,
                'prepare_start_ms' => (int)($meta['prepare_start_ms'] ?? 0),
                'countdown_start_ms' => (int)($meta['countdown_start_ms'] ?? 0),
                'round_start_ms' => (int)($meta['round_start_ms'] ?? 0),
                'round_end_ms' => (int)($meta['round_end_ms'] ?? 0),
                'settle_at_ms' => (int)($meta['settle_at_ms'] ?? 0),
                'detail' => $finishedPlayer['detail'] ?? [],
                'confirmed_count' => (int)($finishedPlayer['score'] ?? 0),
                'raw_rank' => (int)($finishedPlayer['raw_rank_no'] ?? 0),
                'winner_rank_no' => (int)($finishedPlayer['winner_rank_no'] ?? 0),
                'is_winner' => (int)($finishedPlayer['is_winner'] ?? 0),
                'claim_code' => (string)($finishedPlayer['claim_code'] ?? ''),
                'prize_name' => (string)($finishedPlayer['prize_name'] ?? ''),
                'final_ack' => (bool)($finishedPlayer['final_acked'] ?? false),
                'joined' => true,
                'joined_round_id' => $roundId,
                'in_roster' => true,
                'server_now_ms' => $nowMs,
            ];
        }

        $player = $runId !== ''
            ? $this->store->getPlayerRunState($configId, $isRehearsal, $runId, $openid)
            : ['in_roster' => false, 'confirmed_count' => 0, 'raw_rank' => 0, 'final_ack' => false];

        if ($phase === 'waiting') {
            $isJoined = $roundId > 0 && $this->store->isJoinedWaiting($configId, $isRehearsal, $roundId, $openid);
            $inRoster = false;
        } elseif (in_array($phase, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
            $inRoster = (bool)($player['in_roster'] ?? false);
            $isJoined = $inRoster;
        } else {
            $inRoster = (bool)($player['in_roster'] ?? false);
            $isJoined = $inRoster;
        }

        return [
            'hydrated' => true,
            'result_status' => 'ok',
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'round_id' => $roundId,
            'run_instance_id' => $runId,
            'status' => $phase,
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'game_type' => $gameType,
            'game_config' => $gameConfig,
            'game_state' => $gameState,
            'prepare_start_ms' => (int)($meta['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($meta['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($meta['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($meta['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($meta['settle_at_ms'] ?? 0),
            'meta' => $meta,
            'joined_count' => $phase === 'waiting' && $roundId
                ? $this->store->getJoinedCount($configId, $isRehearsal, $roundId) : (int)($meta['joined_count'] ?? 0),
            'gap' => $player['gap'] ?? 0,
            'detail' => $inRoster && in_array($gameType, ['red_packet_rain', 'heartbeat_stop'], true)
                ? $this->store->playerDetail($configId, $isRehearsal, $runId, $openid) : [],
            'confirmed_count' => $player['confirmed_count'],
            'raw_rank' => $player['raw_rank'],
            'final_ack' => $player['final_ack'],
            'joined' => $isJoined,
            'joined_round_id' => $isJoined ? $roundId : 0,
            'in_roster' => $inRoster,
            'server_now_ms' => $nowMs,
        ];
    }

    /**
     * C 类强一致结算（P0-1 / P0-2 / P0-3 / P0-4 全闭环）。
     */
    public function settleRound(int $roundId, int $nowMs): array
    {
        $round = $this->repo->findRound($roundId);
        if ($round === null) {
            return ['ok' => false, 'code' => 'ROUND_NOT_FOUND'];
        }

        $configId = (int)$round['config_id'];
        $isRehearsal = (bool)$round['is_rehearsal'];
        $runInstanceId = (string)($round['run_instance_id'] ?? '');
        $dbStatus = (string)($round['status'] ?? 'waiting');
        $type = (string)($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        if (!in_array($dbStatus, ['cancelled', 'finished'], true) && InteractGameRegistry::isUntimed($type)
            && ($type === InteractGameRegistry::GAME_LIGHT
                || (InteractGameRegistry::decodeRoundConfig($type, $round['game_config_json'] ?? $round['game_config'] ?? null)['rules_version'] ?? 0) === 12)) {
            return ['ok' => false, 'code' => 'HOST_REVEAL_REQUIRED'];
        }

        if ($dbStatus === 'cancelled') {
            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
            if ($dbRoom !== null && (int)$dbRoom['active_round_id'] === $roundId) {
                $cancelledMeta = $this->buildMetaFromDb($dbRoom, $round);
                $cancelledMeta['status'] = 'cancelled';
                $cancelledMeta['active_run_instance_id'] = '';
                $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $cancelledMeta, true);
            }
            return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled'];
        }

        if ($dbStatus === 'initializing') {
            $hydrated = $this->hydrateRoomFromDb($configId, $isRehearsal);
            if (empty($hydrated['hydrated']) || (string)($hydrated['status'] ?? '') === 'initializing') {
                return ['ok' => false, 'code' => 'ROUND_INITIALIZING_RETRY', 'status' => 'initializing'];
            }
            $round = $this->repo->findRound($roundId) ?? $round;
            $dbStatus = (string)($round['status'] ?? 'initializing');
            $runInstanceId = (string)($round['run_instance_id'] ?? '');
        }

        if ($dbStatus === 'finished') {
            $snapshot = (array)($round['top_snapshot'] ?? []);
            $dbRecords = $this->repo->findRoundRecords($roundId);
            $playerResults = self::buildPlayerResultsMap($dbRecords);
            $winnerOpenids = array_values(array_map(
                static fn (array $w): string => (string)$w['openid'],
                (array)($snapshot['winners'] ?? [])
            ));
            // P0-3 & 附带修复：查 DB 权威房间指针，仅本轮仍是房间当前轮次才允许恢复 meta，且绝不递增 state_rev！
            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
            $isRoomCurrentRound = ($dbRoom === null || (int)$dbRoom['active_round_id'] === $roundId);
            $authoritativeRev = $dbRoom !== null ? (int)$dbRoom['state_rev'] : 1;

            // P0-3：缓存修复失败必须如实返回 ok=false / CACHE_REPAIR_FAILED，严禁误报 REPAIRED_FROM_DB！
            $repaired = $this->repairFinishedCacheBestEffort(
                $configId,
                $isRehearsal,
                $round,
                $snapshot,
                $playerResults,
                $winnerOpenids,
                $isRoomCurrentRound,
                $authoritativeRev
            );
            return [
                'ok' => $repaired,
                'code' => $repaired ? 'REPAIRED_FROM_DB' : 'CACHE_REPAIR_FAILED',
                'cache_repaired' => $repaired,
                'status' => 'finished',
                'top_snapshot' => self::sanitizePublicSnapshot($snapshot),
                'tie_break' => (array)($round['tie_break'] ?? []),
                'tx_ms' => 0.0,
            ];
        }

            if ($dbStatus === 'anomaly') {
                $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
                if ($dbRoom !== null && (int)$dbRoom['active_round_id'] === $roundId) {
                    $anMeta = $this->buildMetaFromDb($dbRoom, $round);
                    $anMeta['status'] = 'anomaly';
                    $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $anMeta, true);
                }
                return ['ok' => false, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly'];
            }

            $settleAtMs = (int)($round['settle_at_ms'] ?? 0);
            if ($runInstanceId === '' || $settleAtMs <= 0 || $nowMs < $settleAtMs) {
                return ['ok' => false, 'code' => 'SETTLE_WINDOW_NOT_REACHED', 'status' => $dbStatus];
            }

            $lockKey = 'la:wshake:' . $configId . ':settle_lock:' . $roundId;
            $lockToken = $this->store->acquireLock($lockKey, 15);
            if ($lockToken === null) {
                return ['ok' => false, 'code' => 'SETTLE_IN_PROGRESS', 'status' => 'settling'];
            }

            try {
                // P0-1：获得结算锁后必须重新读取 DB 权威状态，绝不拿锁前旧快照继续执行冻结导致终态退回 settling！
                $freshRound = $this->repo->findRound($roundId);
                if ($freshRound === null) {
                    return ['ok' => false, 'code' => 'ROUND_NOT_FOUND'];
                }
                $round = $freshRound;
                $dbStatus = (string)($round['status'] ?? 'waiting');
                $runInstanceId = (string)($round['run_instance_id'] ?? '');

                if ($dbStatus === 'cancelled') {
                    $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
                    if ($dbRoom !== null && (int)$dbRoom['active_round_id'] === $roundId) {
                        $cancelledMeta = $this->buildMetaFromDb($dbRoom, $round);
                        $cancelledMeta['status'] = 'cancelled';
                        $cancelledMeta['active_run_instance_id'] = '';
                        $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $cancelledMeta, true);
                    }
                    return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled'];
                }

                if ($dbStatus === 'anomaly') {
                    $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
                    if ($dbRoom !== null && (int)$dbRoom['active_round_id'] === $roundId) {
                        $anMeta = $this->buildMetaFromDb($dbRoom, $round);
                        $anMeta['status'] = 'anomaly';
                        $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $anMeta, true);
                    }
                    return ['ok' => false, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly'];
                }

                if ($dbStatus === 'finished') {
                    $snapshot = (array)($round['top_snapshot'] ?? []);
                    $dbRecords = $this->repo->findRoundRecords($roundId);
                    $playerResults = self::buildPlayerResultsMap($dbRecords);
                    $winnerOpenids = array_values(array_map(
                        static fn (array $w): string => (string)$w['openid'],
                        (array)($snapshot['winners'] ?? [])
                    ));
                    $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
                    $isRoomCurrentRound = ($dbRoom === null || (int)$dbRoom['active_round_id'] === $roundId);
                    $authoritativeRev = $dbRoom !== null ? (int)$dbRoom['state_rev'] : 1;
                    $repaired = $this->repairFinishedCacheBestEffort(
                        $configId,
                        $isRehearsal,
                        $round,
                        $snapshot,
                        $playerResults,
                        $winnerOpenids,
                        $isRoomCurrentRound,
                        $authoritativeRev
                    );
                    return [
                        'ok' => $repaired,
                        'code' => $repaired ? 'REPAIRED_FROM_DB' : 'CACHE_REPAIR_FAILED',
                        'cache_repaired' => $repaired,
                        'status' => 'finished',
                        'top_snapshot' => self::sanitizePublicSnapshot($snapshot),
                        'tie_break' => (array)($round['tie_break'] ?? []),
                        'tx_ms' => 0.0,
                    ];
                }

                $settleAtMs = (int)($round['settle_at_ms'] ?? 0);
                if ($runInstanceId === '' || $settleAtMs <= 0 || $nowMs < $settleAtMs) {
                    return ['ok' => false, 'code' => 'SETTLE_WINDOW_NOT_REACHED', 'status' => $dbStatus];
                }

                $expectedJoinedCount = (int)($round['joined_count'] ?? 0);
                $freeze = $this->store->freezeRunAtomic($configId, $isRehearsal, $roundId, $runInstanceId, $nowMs, $expectedJoinedCount);
                if (!$freeze['ok']) {
                    $reason = (string)$freeze['anomaly_reason'];

                    // P0-1：终态阻断（TERMINAL_STATUS_*）与旧实例/未到窗一样，绝不写入 anomaly！
                    if (in_array($reason, [
                        'RUN_INSTANCE_MISMATCH',
                        'SETTLE_WINDOW_NOT_REACHED',
                        'TERMINAL_STATUS_FINISHED',
                        'TERMINAL_STATUS_CANCELLED',
                        'TERMINAL_STATUS_ANOMALY',
                    ], true)) {
                        $freshRound = $this->repo->findRound($roundId);
                        $freshStatus = (string)($freshRound['status'] ?? $dbStatus);
                        if ($freshStatus === 'cancelled') {
                            return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled'];
                        }
                        if ($freshStatus === 'anomaly') {
                            return ['ok' => false, 'code' => 'ALREADY_ANOMALY', 'status' => 'anomaly'];
                        }
                        if ($freshStatus === 'finished') {
                            $snap = (array)($freshRound['top_snapshot'] ?? []);
                            $dbRecs = $this->repo->findRoundRecords($roundId);
                            $pMap = self::buildPlayerResultsMap($dbRecs);
                            $wIds = array_values(array_map(static fn (array $w): string => (string)$w['openid'], (array)($snap['winners'] ?? [])));
                            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
                            $isCur = ($dbRoom === null || (int)$dbRoom['active_round_id'] === $roundId);
                            $rev = $dbRoom !== null ? (int)$dbRoom['state_rev'] : 1;
                            $rep = $this->repairFinishedCacheBestEffort($configId, $isRehearsal, $freshRound, $snap, $pMap, $wIds, $isCur, $rev);
                            return [
                                'ok' => $rep,
                                'code' => $rep ? 'REPAIRED_FROM_DB' : 'CACHE_REPAIR_FAILED',
                                'cache_repaired' => $rep,
                                'status' => 'finished',
                                'top_snapshot' => self::sanitizePublicSnapshot($snap),
                                'tie_break' => (array)($freshRound['tie_break'] ?? []),
                            ];
                        }
                        return ['ok' => false, 'code' => $reason, 'status' => $freshStatus];
                    }

                // 真实数据损坏：必须走 DB 行锁事务 markRoundAnomalyTransaction，严禁覆盖 finished/cancelled！
                $anTx = $this->repo->markRoundAnomalyTransaction(
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runInstanceId,
                    $reason
                );
                if (!$anTx['ok']) {
                    if ($anTx['status'] === 'cancelled') {
                        return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled'];
                    }
                    if ($anTx['status'] === 'finished') {
                        return ['ok' => false, 'code' => 'ALREADY_FINISHED', 'status' => 'finished'];
                    }
                    return ['ok' => false, 'code' => (string)$anTx['code'], 'status' => (string)$anTx['status']];
                }

                if (!empty($anTx['is_room_current_round'])) {
                    $meta = $this->store->getRoomMeta($configId, $isRehearsal);
                    $anMeta = ($meta !== null && (int)($meta['active_round_id'] ?? 0) === $roundId)
                        ? $meta
                        : [
                            'active_round_id' => $roundId,
                            'active_run_instance_id' => $runInstanceId,
                            'is_rehearsal' => $isRehearsal ? 1 : 0,
                        ];
                    $anMeta['status'] = 'anomaly';
                    $anMeta['state_rev'] = (int)$anTx['room_state_rev'];
                    $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $anMeta, true);
                }
                return [
                    'ok' => false,
                    'code' => 'ANOMALY_HALTED',
                    'status' => 'anomaly',
                    'anomaly_reason' => $reason,
                    'freeze' => $freeze,
                ];
            }

            $historicalWinners = array_flip($this->repo->getHistoricalWinnerOpenids($configId, $isRehearsal));
            $usedClaimCodes = array_flip($this->repo->getUsedClaimCodes($configId, $isRehearsal));
            $winnerLimit = max(1, min(20, (int)($round['winner_limit'] ?? 6)));
            $allowRepeat = (int)($round['allow_repeat_winner'] ?? 0) === 1;
            $prizeName = (string)($round['prize_name'] ?? '');
            $finalAckedSet = array_flip((array)($freeze['final_acked_openids'] ?? []));

            $scores = $freeze['scores'];
            arsort($scores, SORT_NUMERIC);

            $eligibleByScore = [];
            $rawRankMap = [];
            $rankIdx = 0;
            foreach ($scores as $openid => $score) {
                $rankIdx++;
                $rawRankMap[(string)$openid] = $rankIdx;
                if ((int)$score <= 0) {
                    continue;
                }
                if (!$allowRepeat && isset($historicalWinners[(string)$openid])) {
                    continue;
                }
                $eligibleByScore[(int)$score][] = (string)$openid;
            }
            krsort($eligibleByScore, SORT_NUMERIC);

            $winnerOpenids = [];
            $tieBreakWon = [];
            $tieBreakInfo = [];

            foreach ($eligibleByScore as $scoreVal => $group) {
                $remaining = $winnerLimit - count($winnerOpenids);
                if ($remaining <= 0) {
                    break;
                }
                sort($group, SORT_STRING);
                if (count($group) <= $remaining) {
                    foreach ($group as $oid) {
                        $winnerOpenids[] = $oid;
                    }
                } else {
                    $pool = $group;
                    $selected = [];
                    for ($i = 0; $i < $remaining; $i++) {
                        $pickIdx = (int)($this->randomInt)(0, count($pool) - 1);
                        $picked = $pool[$pickIdx];
                        $selected[] = $picked;
                        $tieBreakWon[$picked] = true;
                        array_splice($pool, $pickIdx, 1);
                    }
                    foreach ($selected as $oid) {
                        $winnerOpenids[] = $oid;
                    }
                    $tieBreakInfo = [
                        'triggered' => true,
                        'cutoff_score' => $scoreVal,
                        'slots_remaining' => $remaining,
                        'tied_count' => count($group),
                        'selected_count' => count($selected),
                        'tied_openids' => $group,
                        'selected_openids' => $selected,
                    ];
                    break;
                }
            }

            $winnerRankMap = [];
            $claimCodeMap = [];
            foreach ($winnerOpenids as $idx => $oid) {
                $winnerRankMap[$oid] = $idx + 1;
                $code = $this->allocateUniqueClaimCode($usedClaimCodes);
                $usedClaimCodes[$code] = true;
                $claimCodeMap[$oid] = $code;
            }

            $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            $gameConfig = InteractGameRegistry::decodeRoundConfig(
                $gameType,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            );
            $playerDetails = $this->store->getAllPlayerDetails($configId, $isRehearsal, $runInstanceId);

            $records = [];
            $winnersList = [];
            $top10List = [];
            foreach ($scores as $openid => $score) {
                $oid = (string)$openid;
                $isWinner = isset($winnerRankMap[$oid]);
                $detail = isset($playerDetails[$oid]) && is_array($playerDetails[$oid]) && !empty($playerDetails[$oid])
                    ? $playerDetails[$oid]
                    : null;
                $record = [
                    'config_id' => $configId,
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'openid' => $oid,
                    'score' => (int)$score,
                    'raw_rank_no' => $rawRankMap[$oid],
                    'winner_rank_no' => $isWinner ? $winnerRankMap[$oid] : 0,
                    'is_winner' => $isWinner ? 1 : 0,
                    'is_tie_break_won' => !empty($tieBreakWon[$oid]) ? 1 : 0,
                    'final_acked' => isset($finalAckedSet[$oid]) ? 1 : 0,
                    'prize_name' => $isWinner ? $prizeName : '',
                    'claim_code' => $isWinner ? $claimCodeMap[$oid] : '',
                    'active_claim_key' => $isWinner ? $claimCodeMap[$oid] : null,
                    'prize_status' => 0,
                ];
                if ($detail !== null) {
                    $record['detail'] = $detail;
                    unset($detail['hits'], $record['detail']['hits']);
                    $record['detail_json'] = (string)json_encode($detail, JSON_UNESCAPED_UNICODE);
                }
                $records[] = $record;
                if (count($top10List) < 10) {
                    $topItem = [
                        'openid' => $oid,
                        'score' => (int)$score,
                        'raw_rank_no' => $rawRankMap[$oid],
                        'winner_rank_no' => $isWinner ? $winnerRankMap[$oid] : 0,
                        'is_winner' => $isWinner ? 1 : 0,
                    ];
                    if ($detail !== null) {
                        $topItem['detail'] = $detail;
                    }
                    $top10List[] = $topItem;
                }
                if ($isWinner) {
                    $winnerItem = [
                        'openid' => $oid,
                        'score' => (int)$score,
                        'raw_rank_no' => $rawRankMap[$oid],
                        'winner_rank_no' => $winnerRankMap[$oid],
                        'is_tie_break_won' => !empty($tieBreakWon[$oid]) ? 1 : 0,
                        'prize_name' => $prizeName,
                    ];
                    if ($detail !== null) {
                        $winnerItem['detail'] = $detail;
                    }
                    $winnersList[] = $winnerItem;
                }
            }

            usort($winnersList, static fn (array $a, array $b): int => $a['winner_rank_no'] <=> $b['winner_rank_no']);

            $topSnapshot = [
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'game_type' => $gameType,
                'game_config' => $gameConfig,
                'finished_at_ms' => $nowMs,
                'roster_count' => $freeze['roster_count'],
                'active_shaker_count' => $freeze['active_shaker_count'],
                'final_ack_count' => $freeze['final_ack_count'],
                'winner_count' => count($winnersList),
                'winners' => $winnersList,
                'top10' => $top10List,
                'tie_break' => $tieBreakInfo,
            ];

            $eligibleCount = 0;
            foreach ($eligibleByScore as $grp) {
                $eligibleCount += count($grp);
            }

            $roundUpdate = [
                'status' => 'finished',
                'joined_count' => $freeze['roster_count'],
                'participant_count' => $freeze['roster_count'],
                'active_shaker_count' => $freeze['active_shaker_count'],
                'final_ack_count' => $freeze['final_ack_count'],
                'eligible_count' => $eligibleCount,
                'winner_count' => count($winnersList),
                'tie_break' => $tieBreakInfo,
                'top_snapshot' => $topSnapshot,
            ];

            // P0-1：同一 DB 行锁原子落库并校验 run_instance_id 与前置态
            $txResult = $this->repo->commitSettlementTransaction($roundId, $runInstanceId, $records, $roundUpdate);
            if ($txResult['status'] === 'cancelled') {
                return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled', 'tx_ms' => (float)($txResult['tx_ms'] ?? 0.0)];
            }
            if ($txResult['status'] !== 'finished') {
                return ['ok' => false, 'code' => (string)($txResult['code'] ?? 'SETTLE_REJECTED'), 'status' => $txResult['status'], 'tx_ms' => (float)($txResult['tx_ms'] ?? 0.0)];
            }

            $finalSnapshot = (array)$txResult['top_snapshot'];
            $finalWinnerOpenids = (array)$txResult['winner_openids'];
            $finalRecords = !empty($txResult['records']) ? (array)$txResult['records'] : $records;
            $playerResults = self::buildPlayerResultsMap($finalRecords);

            $dbRoom = $this->repo->findRoomState($configId, $isRehearsal);
            $isRoomCurrentRound = ($dbRoom === null || (int)$dbRoom['active_round_id'] === $roundId);
            $authoritativeRev = (int)($txResult['room_state_rev'] ?? ($dbRoom !== null ? (int)$dbRoom['state_rev'] : 1));

            $cacheRepaired = $this->repairFinishedCacheBestEffort(
                $configId,
                $isRehearsal,
                $round,
                $finalSnapshot,
                $playerResults,
                $finalWinnerOpenids,
                $isRoomCurrentRound,
                $authoritativeRev
            );

            // #4 结算成功后释放本轮已入场宾客在全服活跃集合中的占用名额
            try {
                $this->store->releaseGlobalActivePlayers($configId, $isRehearsal, array_keys($scores));
            } catch (\Throwable $ignored) {
                // 释放全服名额失败不阻断结算返回
            }

            return [
                'ok' => true,
                'code' => $cacheRepaired ? 'OK' : 'COMMITTED_CACHE_DEFERRED',
                'status' => 'finished',
                'top_snapshot' => self::sanitizePublicSnapshot($finalSnapshot),
                'tie_break' => (array)$txResult['tie_break'],
                'cache_repaired' => $cacheRepaired,
                'tx_ms' => (float)($txResult['tx_ms'] ?? 0.0),
            ];
        } finally {
            $this->store->releaseLock($lockKey, $lockToken);
        }
    }

    /**
     * 统一活动轮次缓存恢复与完整性守卫（hydrateRoomFromDb / startRound 共同唯一入口）：
     * 1) 检查进行中开赛实例的核心 Redis 数据是否完整；
     * 2) 赛中数据丢失时立即走 DB 行锁事务置 anomaly（MID_RACE_CACHE_LOST）并按权威版本写回；
     * 3) 赛中数据完整时，先复核 DB 权威 room state_rev 未被并发修改，再走原子版本守卫 writeRoomMetaGuarded 写回，
     *    彻底杜绝「重建旧版本覆盖已作废/已结算/新轮次」的并发窗口。
     *
     * @return array{ok:bool,code:string,status:string,state_rev:int,meta:array,written:bool}
     */
    private function recoverActiveRoundFromDbOrHalt(
        int $configId,
        bool $isRehearsal,
        array $dbRoom,
        array $dbRound
    ): array {
        $activeRoundId = (int)$dbRoom['active_round_id'];
        $expectedRev = (int)$dbRoom['state_rev'];
        $rebuiltMeta = $this->buildMetaFromDb($dbRoom, $dbRound);
        $runId = (string)($dbRound['run_instance_id'] ?? '');
        $expectedJoined = (int)($dbRound['joined_count'] ?? 0);

        if (!$this->store->isRunDataIntact($configId, $isRehearsal, $activeRoundId, $runId, $expectedJoined)) {
            $anTx = $this->repo->markRoundAnomalyTransaction(
                $configId,
                $isRehearsal,
                $activeRoundId,
                $runId,
                'MID_RACE_CACHE_LOST'
            );
            if ($anTx['ok']) {
                $anRev = (int)$anTx['room_state_rev'];
                $rebuiltMeta['status'] = 'anomaly';
                $rebuiltMeta['state_rev'] = $anRev;
                if (!empty($anTx['is_room_current_round'])) {
                    $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $rebuiltMeta, true);
                }
                return [
                    'ok' => false,
                    'code' => 'MID_RACE_CACHE_LOST',
                    'status' => 'anomaly',
                    'state_rev' => $anRev,
                    'meta' => $rebuiltMeta,
                    'written' => true,
                ];
            }

            // 期间已被并发作废或正常结算：服从 DB 终态，绝不强行置 anomaly 或恢复 running
            $latestMeta = $this->store->getRoomMeta($configId, $isRehearsal) ?? $rebuiltMeta;
            return [
                'ok' => false,
                'code' => (string)($anTx['code'] ?? 'STALE_HYDRATE_SUPERSEDED'),
                'status' => (string)($anTx['status'] ?? ($latestMeta['status'] ?? 'anomaly')),
                'state_rev' => (int)($anTx['room_state_rev'] ?? $expectedRev),
                'meta' => $latestMeta,
                'written' => false,
            ];
        }

        // 写回前复核 DB 权威房间版本（防止重建期间发生并发作废/结算/切轮）
        $latestRoom = $this->repo->findRoomState($configId, $isRehearsal);
        if ($latestRoom !== null
            && ((int)$latestRoom['state_rev'] !== $expectedRev
                || (int)$latestRoom['active_round_id'] !== $activeRoundId
                || (string)$latestRoom['active_run_instance_id'] !== (string)$dbRoom['active_run_instance_id']
                || (string)$latestRoom['status'] !== (string)$dbRoom['status'])
        ) {
            $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
            return [
                'ok' => false,
                'code' => 'STALE_HYDRATE_SUPERSEDED',
                'status' => (string)($curMeta['status'] ?? $latestRoom['status']),
                'state_rev' => (int)($curMeta['state_rev'] ?? $latestRoom['state_rev']),
                'meta' => $curMeta ?? [],
                'written' => false,
            ];
        }

        $currentMeta = $this->store->getRoomMeta($configId, $isRehearsal);
        if ($currentMeta !== null
            && (int)($currentMeta['active_round_id'] ?? 0) === $activeRoundId
            && (string)($currentMeta['active_run_instance_id'] ?? '') === $runId
            && (int)($currentMeta['state_rev'] ?? 0) === $expectedRev
            && (string)($currentMeta['status'] ?? '') === 'initializing'
            && (string)($rebuiltMeta['status'] ?? '') === 'preparing'
        ) {
            if (!$this->activateRunMeta($configId, $isRehearsal, $rebuiltMeta)) {
                return [
                    'ok' => false,
                    'code' => 'START_CACHE_ACTIVATION_RETRY',
                    'status' => 'initializing',
                    'state_rev' => $expectedRev,
                    'meta' => $currentMeta,
                    'written' => false,
                ];
            }
            return [
                'ok' => true,
                'code' => 'OK',
                'status' => 'preparing',
                'state_rev' => $expectedRev,
                'meta' => $rebuiltMeta,
                'written' => true,
            ];
        }

        $writeRes = $this->store->writeRoomMetaGuarded($configId, $isRehearsal, $rebuiltMeta, true);
        if (!$writeRes['written']) {
            $curMeta = $this->store->getRoomMeta($configId, $isRehearsal);
            return [
                'ok' => false,
                'code' => 'STALE_HYDRATE_SUPERSEDED',
                'status' => (string)($curMeta['status'] ?? $rebuiltMeta['status']),
                'state_rev' => (int)($curMeta['state_rev'] ?? $writeRes['current_rev']),
                'meta' => $curMeta ?? [],
                'written' => false,
            ];
        }

        return [
            'ok' => true,
            'code' => 'OK',
            'status' => (string)$rebuiltMeta['status'],
            'state_rev' => $expectedRev,
            'meta' => $rebuiltMeta,
            'written' => true,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $records
     * @return array<string,array<string,mixed>>
     */
    public static function buildPlayerResultsMap(array $records): array
    {
        $map = [];
        foreach ($records as $rec) {
            $oid = (string)($rec['openid'] ?? '');
            if ($oid === '') {
                continue;
            }
            $map[$oid] = [
                'detail' => $rec['detail'] ?? (json_decode((string)($rec['detail_json'] ?? ''), true) ?: []),
                'score' => (int)($rec['score'] ?? 0),
                'raw_rank_no' => (int)($rec['raw_rank_no'] ?? 0),
                'winner_rank_no' => (int)($rec['winner_rank_no'] ?? 0),
                'is_winner' => (int)($rec['is_winner'] ?? 0),
                'is_tie_break_won' => (int)($rec['is_tie_break_won'] ?? 0),
                'final_acked' => (int)($rec['final_acked'] ?? 0),
                'claim_code' => (string)($rec['claim_code'] ?? ''),
                'prize_name' => (string)($rec['prize_name'] ?? ''),
            ];
        }
        return $map;
    }

    private function checkRoomCacheReady(int $configId, bool $isRehearsal): ?array
    {
        $meta = $this->store->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return null;
        }
        $rid = (int)($meta['active_round_id'] ?? 0);
        $st = (string)($meta['status'] ?? 'waiting');
        if ($st === 'initializing') {
            return null;
        }
        if ($st === 'finished') {
            if ($this->store->getFinishedSnapshot($configId, $isRehearsal, $rid) === null) {
                return null;
            }
            if (!$this->store->getFinishedPlayerLookup($configId, $isRehearsal, $rid, '__probe__')['cache_ready']) {
                return null;
            }
        } elseif (in_array($st, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
            $runId = (string)($meta['active_run_instance_id'] ?? '');
            $expectedJoined = (int)($meta['joined_count'] ?? 0);
            if (!$this->store->isRunDataIntact($configId, $isRehearsal, $rid, $runId, $expectedJoined)) {
                return null;
            }
        }
        return [
            'hydrated' => true,
            'rebuilt' => false,
            'waited_singleflight' => false,
            'active_round_id' => $rid,
            'status' => $st,
        ];
    }

    private function buildMetaFromDb(array $room, array $round): array
    {
        $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            $gameType,
            $round['game_config_json'] ?? ($round['game_config'] ?? null)
        );
        if ($gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN) {
            $gameConfig = games\RainSequence::config($gameConfig, (string)($round['run_instance_id'] ?? ''), (int)$round['duration_sec'] * 1000);
        }
        return [
            'active_round_id' => (int)$room['active_round_id'],
            'active_run_instance_id' => (string)$room['active_run_instance_id'],
            'round_title' => (string)($round['title'] ?? ''),
            'prize_name' => (string)($round['prize_name'] ?? ''),
            'status' => (string)$round['status'],
            'state_rev' => (int)$room['state_rev'],
            'is_rehearsal' => (int)$room['is_rehearsal'],
            'game_type' => $gameType,
            'game_config' => $gameConfig,
            'is_untimed' => InteractGameRegistry::isUntimed($gameType) ? 1 : 0,
            'duration_sec' => (int)($round['duration_sec'] ?? 30),
            'winner_limit' => (int)($round['winner_limit'] ?? 6),
            'allow_repeat_winner' => (int)($round['allow_repeat_winner'] ?? 0),
            'prepare_start_ms' => (int)($round['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($round['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($round['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($round['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($round['settle_at_ms'] ?? 0),
            'joined_count' => (int)($round['joined_count'] ?? 0),
        ];
    }

    private function activateRunMeta(int $configId, bool $isRehearsal, array $meta): bool
    {
        try {
            $roundId = (int)($meta['active_round_id'] ?? 0);
            $runId = (string)($meta['active_run_instance_id'] ?? '');
            $stateRev = (int)($meta['state_rev'] ?? 0);
            $joinedCount = (int)($meta['joined_count'] ?? 0);
            $res = $this->store->activateStartRun($configId, $isRehearsal, $roundId, $runId, $stateRev, $joinedCount);
            if (empty($res['ok'])) {
                return false;
            }
            $actual = $this->store->getRoomMeta($configId, $isRehearsal);
            return $actual !== null
                && (int)($actual['active_round_id'] ?? 0) === $roundId
                && (string)($actual['active_run_instance_id'] ?? '') === $runId
                && (int)($actual['state_rev'] ?? 0) === $stateRev
                && (string)($actual['status'] ?? '') === 'preparing';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @param array<string,mixed> $usedClaimCodes */
    private function allocateUniqueClaimCode(array $usedClaimCodes): string
    {
        for ($i = 0; $i < 200; $i++) {
            $code = str_pad((string)($this->randomInt)(1, 9999), 4, '0', STR_PAD_LEFT);
            if (!isset($usedClaimCodes[$code])) {
                return $code;
            }
        }
        for ($n = 1; $n <= 9999; $n++) {
            $code = str_pad((string)$n, 4, '0', STR_PAD_LEFT);
            if (!isset($usedClaimCodes[$code])) {
                return $code;
            }
        }
        throw new \RuntimeException('领奖编号池已耗尽');
    }

    private function repairFinishedCacheBestEffort(
        int $configId,
        bool $isRehearsal,
        array $round,
        array $snapshot,
        array $playerResults,
        array $winnerOpenids,
        bool $allowWriteMeta,
        int $authoritativeRev
    ): bool {
        try {
            // #1 纵深防御：写回终态缓存前剥离历史落库可能残留的领奖码/敏感核销键
            $snapshot = self::sanitizePublicSnapshot($snapshot);
            $roundId = (int)$round['id'];
            $metaIfAllowed = null;
            if ($allowWriteMeta) {
                $existingMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                $rGameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
                $rGameConfig = InteractGameRegistry::decodeRoundConfig(
                    $rGameType,
                    $round['game_config_json'] ?? ($round['game_config'] ?? null)
                );
                $metaIfAllowed = ($existingMeta !== null && (int)($existingMeta['active_round_id'] ?? 0) === $roundId)
                    ? $existingMeta
                    : [
                        'active_round_id' => $roundId,
                        'active_run_instance_id' => (string)($round['run_instance_id'] ?? ''),
                        'is_rehearsal' => $isRehearsal ? 1 : 0,
                        'duration_sec' => (int)($round['duration_sec'] ?? 30),
                        'joined_count' => (int)($round['joined_count'] ?? 0),
                    ];
                $metaIfAllowed['active_round_id'] = $roundId;
                $metaIfAllowed['active_run_instance_id'] = (string)($round['run_instance_id'] ?? '');
                $metaIfAllowed['game_type'] = $rGameType;
                $metaIfAllowed['game_config'] = $rGameConfig;
                $metaIfAllowed['is_untimed'] = InteractGameRegistry::isUntimed($rGameType) ? 1 : 0;
                $metaIfAllowed['status'] = 'finished';
                // 严格使用 DB 权威 state_rev，重复修复绝不再递增 state_rev！
                $metaIfAllowed['state_rev'] = max(1, $authoritativeRev);
            }

            $saveRes = $this->store->saveFinishedCache(
                $configId,
                $isRehearsal,
                $roundId,
                (string)($round['run_instance_id'] ?? ''),
                $metaIfAllowed,
                $allowWriteMeta,
                $snapshot,
                $playerResults,
                $winnerOpenids
            );

            // P1-3：必须同时校验 snapshot / final_players / meta 全部写入成功且最终可读完整，绝不误报 REPAIRED_FROM_DB！
            if (empty($saveRes['ok']) || empty($saveRes['snapshot_written']) || empty($saveRes['players_written'])) {
                return false;
            }
            if ($this->store->getFinishedSnapshot($configId, $isRehearsal, $roundId) === null) {
                return false;
            }
            $probeLookup = $this->store->getFinishedPlayerLookup($configId, $isRehearsal, $roundId, '__probe__');
            if (empty($probeLookup['cache_ready'])) {
                return false;
            }

            if ($allowWriteMeta) {
                $verifyMeta = $this->store->getRoomMeta($configId, $isRehearsal);
                if ($verifyMeta === null) {
                    return false;
                }
                $verifyRoundId = (int)($verifyMeta['active_round_id'] ?? 0);
                $verifyRev = (int)($verifyMeta['state_rev'] ?? 0);
                $verifyStatus = (string)($verifyMeta['status'] ?? '');
                if ($verifyRoundId === $roundId) {
                    if (empty($saveRes['meta_written']) || $verifyStatus !== 'finished') {
                        return false;
                    }
                } elseif ($verifyRev <= $authoritativeRev) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
