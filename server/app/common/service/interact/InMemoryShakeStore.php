<?php
declare(strict_types=1);

namespace app\common\service\interact;

/**
 * 纯内存同构存储（P0-1~P0-4 加固版，与 RedisShakeStore Lua 逐条对齐）。
 */
class InMemoryShakeStore implements ShakeStoreInterface
{
    /** @var array<string,array<string,mixed>> */
    private array $meta = [];
    /** @var array<string,array<string,int>> */
    private array $joined = [];
    /** @var array<string,array<string,bool>> */
    private array $roster = [];
    /** @var array<string,array<string,int>> */
    private array $rank = [];
    /** @var array<string,array<string,int>> */
    private array $frozenRank = [];
    /** @var array<string,array<string,array{ms:int,count:int}>> */
    private array $rate = [];
    /** @var array<string,array<string,int>> */
    private array $finalScores = [];
    /** @var array<string,array<string,bool>> */
    private array $finalAck = [];
    /** @var array<string,bool> */
    private array $initDone = [];
    /** @var array<string,bool> */
    private array $aliveMarker = [];
    /** @var array<string,array<string,bool>> */
    private array $winnersHistory = [];
    /** @var array<string,array<string,mixed>> */
    private array $finishedSnapshots = [];
    /** @var array<string,array<string,array<string,mixed>>> */
    private array $finishedPlayers = [];
    /** @var array<string,bool> 哨兵标记 */
    private array $finishedPlayersReady = [];
    /** @var array<string,int> 终态个人成绩预期条数（防单条丢失误判未参赛） */
    private array $finishedPlayersExpectedCount = [];
    /** @var array<string,int> */
    private array $locks = [];
    /** @var array<string,int> */
    private array $ttls = [];
    /** @var array<string,int> member => expireAtMs */
    private array $globalActivePlayers = [];
    /** @var array<string,array<string,array<string,mixed>>> */
    private array $guestProfiles = [];
    /** @var array<string,string> */
    private array $screenScenes = [];
    /** @var array<string,array<string,array{count:int,ts:int}>> */
    private array $workerOnline = [];
    /** @var array<string,int> */
    private array $guestSeq = [];
    /** @var array<string,array<string,mixed>> */
    private array $gameStates = [];
    /** @var array<string,array<string,array<string,mixed>>> */
    private array $playerDetails = [];

    public bool $failNextFinishedCacheWrite = false;
    public bool $failNextCasStart = false;

    private function ns(int $configId, bool $isRehearsal): string
    {
        return 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live');
    }

    public function getRoomMeta(int $configId, bool $isRehearsal): ?array
    {
        $key = $this->ns($configId, $isRehearsal) . ':meta';
        return $this->meta[$key] ?? null;
    }

    public function writeRoomMetaGuarded(
        int $configId,
        bool $isRehearsal,
        array $meta,
        bool $allowSameRevRepair = false,
        int $ttlSec = 86400
    ): array {
        $key = $this->ns($configId, $isRehearsal) . ':meta';
        $incRev = max(1, (int)($meta['state_rev'] ?? 1));
        $meta['state_rev'] = $incRev;

        if (isset($this->meta[$key])) {
            $cur = $this->meta[$key];
            $curRev = (int)($cur['state_rev'] ?? 0);
            if ($incRev < $curRev) {
                return ['written' => false, 'code' => 'STALE_REV_REJECTED', 'current_rev' => $curRev];
            }
            if ($incRev === $curRev) {
                if (!$allowSameRevRepair) {
                    return ['written' => false, 'code' => 'SAME_REV_REJECTED', 'current_rev' => $curRev];
                }
                if ((string)($cur['active_round_id'] ?? '') !== (string)($meta['active_round_id'] ?? '')
                    || (string)($cur['active_run_instance_id'] ?? '') !== (string)($meta['active_run_instance_id'] ?? '')
                    || (string)($cur['status'] ?? '') !== (string)($meta['status'] ?? '')
                ) {
                    return ['written' => false, 'code' => 'SAME_REV_STATE_MISMATCH', 'current_rev' => $curRev];
                }
            }
        }

        $this->saveRoomMetaRaw($configId, $isRehearsal, $meta, $ttlSec);
        return ['written' => true, 'code' => 'OK', 'current_rev' => $incRev];
    }

    private function saveRoomMetaRaw(int $configId, bool $isRehearsal, array $meta, int $ttlSec = 86400): void
    {
        $key = $this->ns($configId, $isRehearsal) . ':meta';
        $this->meta[$key] = $meta;
        $this->ttls[$key] = $ttlSec;
    }

    public function acquireLock(string $lockKey, int $ttlSec = 5): ?string
    {
        if (isset($this->locks[$lockKey])) {
            return null;
        }
        $token = bin2hex(random_bytes(8));
        $this->locks[$lockKey] = ['token' => $token, 'ttl' => max(1, $ttlSec)];
        $this->ttls[$lockKey] = max(1, $ttlSec);
        return $token;
    }

    public function releaseLock(string $lockKey, string $ownerToken): bool
    {
        if ($ownerToken === '' || !isset($this->locks[$lockKey])) {
            return false;
        }
        if (($this->locks[$lockKey]['token'] ?? '') !== $ownerToken) {
            return false;
        }
        unset($this->locks[$lockKey]);
        return true;
    }

    public function debugExpireLock(string $lockKey): void
    {
        unset($this->locks[$lockKey]);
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
        $joinKey = $ns . ':round:' . $roundId . ':joined';
        $meta = $this->getRoomMeta($configId, $isRehearsal);

        // P1-2：原子内部判断房间 meta 是否存在，缺失时返回 ROOM_META_MISSING 由外层恢复后重试
        if ($meta === null) {
            return [
                'joined' => false,
                'admitted_to_current_run' => false,
                'code' => 'ROOM_META_MISSING',
                'phase' => 'missing',
                'run_instance_id' => '',
                'joined_count' => 0,
            ];
        }

        $activeRoundId = (int)($meta['active_round_id'] ?? 0);
        $activeRunId = (string)($meta['active_run_instance_id'] ?? '');
        $phase = WeddingShakeEngine::derivePhase($meta, $nowMs);

        if ($activeRoundId === $roundId && $phase === 'initializing') {
            return [
                'joined' => false,
                'admitted_to_current_run' => false,
                'code' => 'ROUND_INITIALIZING_RETRY',
                'phase' => $phase,
                'run_instance_id' => $activeRunId,
                'joined_count' => count($this->joined[$joinKey] ?? []),
            ];
        }

        $isActivePhase = in_array($phase, ['preparing', 'countdown', 'running', 'draining', 'settling'], true);
        if ($isActivePhase && $activeRoundId > 0 && $activeRoundId !== $roundId) {
            return [
                'joined' => false,
                'admitted_to_current_run' => false,
                'code' => 'OTHER_ROUND_ACTIVE',
                'phase' => $phase,
                'run_instance_id' => $activeRunId,
                'joined_count' => count($this->joined[$joinKey] ?? []),
            ];
        }

        if ($activeRoundId === $roundId && in_array($phase, ['running', 'draining', 'settling', 'finished', 'anomaly', 'cancelled'], true)) {
            $rosterKey = $activeRunId !== '' ? ($ns . ':run:' . $activeRunId . ':roster') : '';
            $alreadyInRoster = $rosterKey !== '' && !empty($this->roster[$rosterKey][$openid]);
            return [
                'joined' => $alreadyInRoster,
                'admitted_to_current_run' => $alreadyInRoster,
                'code' => $alreadyInRoster ? 'ALREADY_IN_ROSTER' : 'ROUND_ALREADY_STARTED',
                'phase' => $phase,
                'run_instance_id' => $activeRunId,
                'joined_count' => $rosterKey !== '' ? count($this->roster[$rosterKey] ?? []) : count($this->joined[$joinKey] ?? []),
            ];
        }

        // 与 LUA_JOIN_ROUND 严格对齐：先判定是否进入 preparing/countdown 入场通道
        $admitRun = ($activeRoundId === $roundId
            && $activeRunId !== ''
            && in_array($phase, ['preparing', 'countdown'], true)
        );

        $alreadyInJoined = array_key_exists($openid, $this->joined[$joinKey] ?? []);
        $alreadyAdmitted = $alreadyInJoined;
        $curCount = count($this->joined[$joinKey] ?? []);
        if ($admitRun) {
            $rosterKey = $ns . ':run:' . $activeRunId . ':roster';
            $alreadyInRoster = !empty($this->roster[$rosterKey][$openid]);
            $alreadyAdmitted = $alreadyInJoined || $alreadyInRoster;
            $curCount = max($curCount, count($this->roster[$rosterKey] ?? []));
        }

        // 单场人数上限原子校验（未入场且已满立即拒绝，不写任何键）
        if ($maxPlayers > 0 && !$alreadyAdmitted && $curCount >= $maxPlayers) {
            return [
                'joined' => false,
                'admitted_to_current_run' => false,
                'code' => 'ROOM_FULL',
                'phase' => $phase,
                'run_instance_id' => $activeRunId,
                'joined_count' => $curCount,
            ];
        }

        // 全服活动人数上限原子校验（未在全服集合且已满立即拒绝，不写任何键）
        $globalMember = $ns . ':' . $openid;
        if ($globalMaxActivePlayers > 0) {
            foreach ($this->globalActivePlayers as $member => $expireAt) {
                if ($expireAt <= $nowMs) {
                    unset($this->globalActivePlayers[$member]);
                }
            }
            $inGlobal = array_key_exists($globalMember, $this->globalActivePlayers);
            if (!$inGlobal && count($this->globalActivePlayers) >= $globalMaxActivePlayers) {
                return [
                    'joined' => false,
                    'admitted_to_current_run' => false,
                    'code' => 'GLOBAL_CAPACITY_FULL',
                    'phase' => $phase,
                    'run_instance_id' => $activeRunId,
                    'joined_count' => $curCount,
                ];
            }
        }

        if (!$alreadyInJoined) {
            $this->joined[$joinKey][$openid] = $nowMs;
        }
        $this->ttls[$joinKey] = 86400;

        if ($globalWindowMs > 0) {
            $this->globalActivePlayers[$globalMember] = $nowMs + $globalWindowMs;
        }

        if ($admitRun) {
            $rosterKey = $ns . ':run:' . $activeRunId . ':roster';
            $rankKey = $ns . ':run:' . $activeRunId . ':rank';
            $this->roster[$rosterKey][$openid] = true;
            $this->ttls[$rosterKey] = 86400;
            if (!isset($this->rank[$rankKey][$openid])) {
                $this->rank[$rankKey][$openid] = 0;
            }
            $this->ttls[$rankKey] = 86400;

            $rosterCount = count($this->roster[$rosterKey]);
            $meta['joined_count'] = $rosterCount;
            $this->saveRoomMetaRaw($configId, $isRehearsal, $meta, 86400);

            return [
                'joined' => true,
                'admitted_to_current_run' => true,
                'code' => 'ADMITTED_TO_RUN',
                'phase' => $phase,
                'run_instance_id' => $activeRunId,
                'joined_count' => $rosterCount,
            ];
        }

        $waitingCount = count($this->joined[$joinKey] ?? []);
        if (($activeRoundId === $roundId || $activeRoundId <= 0) && (string)($meta['status'] ?? 'waiting') === 'waiting') {
            $meta['joined_count'] = $waitingCount;
            $this->saveRoomMetaRaw($configId, $isRehearsal, $meta, 86400);
        }

        return [
            'joined' => true,
            'admitted_to_current_run' => false,
            'code' => 'JOINED_WAITING',
            'phase' => 'waiting',
            'run_instance_id' => '',
            'joined_count' => $waitingCount,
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
        if ($this->failNextCasStart) {
            $this->failNextCasStart = false;
            throw new \RuntimeException('SIMULATED_REDIS_START_FAILURE');
        }
        $ns = $this->ns($configId, $isRehearsal);
        $currentMeta = $this->getRoomMeta($configId, $isRehearsal);
        $forcedRev = (int)($nextMeta['forced_state_rev'] ?? 0);
        $currentRev = (int)($currentMeta['state_rev'] ?? ($nextMeta['base_state_rev'] ?? 1));

        $initKey = $ns . ':run:' . $runInstanceId . ':init_done';
        $rosterKey = $ns . ':run:' . $runInstanceId . ':roster';
        $rankKey = $ns . ':run:' . $runInstanceId . ':rank';
        $markerKey = $ns . ':run:' . $runInstanceId . ':alive_marker';
        $joinKey = $ns . ':round:' . $roundId . ':joined';

        if ($forcedRev > 0) {
            if ($currentMeta !== null && $currentRev >= $forcedRev) {
                if ($currentRev === $forcedRev
                    && (int)($currentMeta['active_round_id'] ?? 0) === $roundId
                    && (string)($currentMeta['active_run_instance_id'] ?? '') === $runInstanceId
                ) {
                    return [
                        'ok' => true,
                        'code' => 'OK',
                        'initialized' => true,
                        'joined_count' => count($this->roster[$rosterKey] ?? []),
                        'state_rev' => $forcedRev,
                        'meta' => $currentMeta,
                    ];
                }
                return [
                    'ok' => false,
                    'code' => 'STALE_REV_REJECTED',
                    'initialized' => false,
                    'joined_count' => (int)($currentMeta['joined_count'] ?? 0),
                    'state_rev' => $currentRev,
                    'meta' => $currentMeta,
                ];
            }
        } else {
            if ($currentMeta !== null) {
                $currentPhase = WeddingShakeEngine::derivePhase($currentMeta, $nowMs);
                if (in_array($currentPhase, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
                    return [
                        'ok' => false,
                        'code' => 'ROUND_ALREADY_ACTIVE',
                        'initialized' => false,
                        'joined_count' => (int)($currentMeta['joined_count'] ?? 0),
                        'state_rev' => $currentRev,
                        'meta' => $currentMeta,
                    ];
                }
            }
            if ($expectedStateRev > 0 && $currentRev !== $expectedStateRev) {
                return [
                    'ok' => false,
                    'code' => 'REV_CONFLICT',
                    'initialized' => false,
                    'joined_count' => (int)($currentMeta['joined_count'] ?? 0),
                    'state_rev' => $currentRev,
                    'meta' => $currentMeta ?? [],
                ];
            }
        }

        // P0-2：init_done 与 alive_marker 严格绑定 round_id，绝不允许跨轮复用旧实例 ID
        $hadInitDone = isset($this->initDone[$initKey]);
        if ($hadInitDone) {
            if ((string)$this->initDone[$initKey] !== (string)$roundId) {
                return [
                    'ok' => false,
                    'code' => 'DUPLICATE_RUN_INSTANCE',
                    'initialized' => false,
                    'joined_count' => count($this->roster[$rosterKey] ?? []),
                    'state_rev' => $currentRev,
                    'meta' => $currentMeta ?? [],
                ];
            }
        } else {
            $this->initDone[$initKey] = (string)$roundId;
            $this->ttls[$initKey] = $ttlSec;

            $this->roster[$rosterKey] = $this->roster[$rosterKey] ?? [];
            $this->rank[$rankKey] = $this->rank[$rankKey] ?? [];
            foreach (array_keys($this->joined[$joinKey] ?? []) as $openid) {
                $this->roster[$rosterKey][$openid] = true;
                if (!isset($this->rank[$rankKey][$openid])) {
                    $this->rank[$rankKey][$openid] = 0;
                }
            }
            $this->ttls[$rosterKey] = $ttlSec;
            $this->ttls[$rankKey] = $ttlSec;

            $this->aliveMarker[$markerKey] = (string)$roundId;
            $this->ttls[$markerKey] = $ttlSec;
        }

        if ($hadInitDone
            && $currentMeta !== null
            && ((int)($currentMeta['active_round_id'] ?? 0) !== $roundId
                || (string)($currentMeta['active_run_instance_id'] ?? '') !== $runInstanceId
                || !in_array((string)($currentMeta['status'] ?? ''), ['initializing', 'preparing'], true))
        ) {
            return [
                'ok' => false,
                'code' => 'DUPLICATE_RUN_INSTANCE',
                'initialized' => false,
                'joined_count' => count($this->roster[$rosterKey] ?? []),
                'state_rev' => $currentRev,
                'meta' => $currentMeta,
            ];
        }

        $nextRev = $forcedRev > 0 ? $forcedRev : ($currentRev + 1);
        unset($nextMeta['base_state_rev'], $nextMeta['forced_state_rev']);
        $nextMeta['state_rev'] = $nextRev;
        $nextMeta['joined_count'] = count($this->roster[$rosterKey]);
        $this->saveRoomMetaRaw($configId, $isRehearsal, $nextMeta, $ttlSec);

        return [
            'ok' => true,
            'code' => 'OK',
            'initialized' => true,
            'joined_count' => $nextMeta['joined_count'],
            'state_rev' => $nextRev,
            'meta' => $nextMeta,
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
        $meta = $this->getRoomMeta($configId, $isRehearsal);
        if ($meta === null
            || (int)($meta['active_round_id'] ?? 0) !== $roundId
            || (string)($meta['active_run_instance_id'] ?? '') !== $runInstanceId
            || (int)($meta['state_rev'] ?? 0) !== $stateRev
        ) {
            return ['ok' => false, 'code' => 'RUN_INSTANCE_MISMATCH', 'state_rev' => (int)($meta['state_rev'] ?? 0)];
        }
        $status = (string)($meta['status'] ?? '');
        if ($status === 'preparing') {
            return ['ok' => true, 'code' => 'ALREADY_ACTIVE', 'state_rev' => $stateRev];
        }
        if ($status !== 'initializing') {
            return ['ok' => false, 'code' => 'INVALID_START_STATE', 'state_rev' => $stateRev];
        }
        $meta['status'] = 'preparing';
        $meta['joined_count'] = $joinedCount;
        $this->saveRoomMetaRaw($configId, $isRehearsal, $meta, 86400);
        return ['ok' => true, 'code' => 'OK', 'state_rev' => $stateRev];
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
        $meta = $this->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return $this->reject('ROOM_NOT_READY', 0, 0, 'waiting', 0, '', 0, 0, $nowMs);
        }

        $activeRoundId = (int)($meta['active_round_id'] ?? 0);
        $activeRunId = (string)($meta['active_run_instance_id'] ?? '');
        $stateRev = (int)($meta['state_rev'] ?? 0);
        $roundStartMs = (int)($meta['round_start_ms'] ?? 0);
        $roundEndMs = (int)($meta['round_end_ms'] ?? 0);
        $settleAtMs = (int)($meta['settle_at_ms'] ?? 0);
        $durationSec = max(1, (int)($meta['duration_sec'] ?? 30));
        $derivedPhase = WeddingShakeEngine::derivePhase($meta, $nowMs);

        if ($activeRoundId !== $roundId || $activeRunId === '' || $activeRunId !== $runInstanceId) {
            return $this->reject('STALE_INSTANCE', 0, 0, $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }

        $rawStatus = (string)($meta['status'] ?? 'waiting');
        if (in_array($rawStatus, ['waiting', 'initializing', 'settling', 'finished', 'cancelled', 'anomaly'], true)) {
            $cur = $this->getPlayerRunState($configId, $isRehearsal, $runInstanceId, $openid);
            return $this->reject('ROUND_INACTIVE', $cur['confirmed_count'], $cur['raw_rank'], $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }

        if ($nowMs < $roundStartMs) {
            return $this->reject('NOT_STARTED', 0, 0, $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }
        if ($nowMs >= $settleAtMs) {
            $cur = $this->getPlayerRunState($configId, $isRehearsal, $runInstanceId, $openid);
            return $this->reject('WINDOW_CLOSED', $cur['confirmed_count'], $cur['raw_rank'], $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }
        if ($nowMs >= $roundEndMs && !$isFinal) {
            $cur = $this->getPlayerRunState($configId, $isRehearsal, $runInstanceId, $openid);
            return $this->reject('DRAINING_FINAL_ONLY', $cur['confirmed_count'], $cur['raw_rank'], $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }

        $rosterKey = $ns . ':run:' . $runInstanceId . ':roster';
        if (empty($this->roster[$rosterKey][$openid])) {
            return $this->reject('NOT_IN_ROSTER', 0, 0, $derivedPhase, $stateRev, $activeRunId, $roundEndMs, $settleAtMs, $nowMs);
        }

        $rankKey = $ns . ':run:' . $runInstanceId . ':rank';
        $rateKey = $ns . ':run:' . $runInstanceId . ':rate';
        $finalScoresKey = $ns . ':run:' . $runInstanceId . ':final_scores';
        $finalAckKey = $ns . ':run:' . $runInstanceId . ':final_ack';

        if (!empty($this->finalAck[$finalAckKey][$openid])) {
            $lockedScore = (int)($this->finalScores[$finalScoresKey][$openid] ?? ($this->rank[$rankKey][$openid] ?? 0));
            return [
                'code' => 'OK',
                'accepted' => true,
                'confirmed_count' => $lockedScore,
                'raw_rank' => $this->computeRawRank($this->rank[$rankKey] ?? [], $openid),
                'final_ack' => true,
                'idempotent_replay' => true,
                'status' => $derivedPhase,
                'state_rev' => $stateRev,
                'run_instance_id' => $activeRunId,
                'round_end_ms' => $roundEndMs,
                'settle_at_ms' => $settleAtMs,
                'server_now_ms' => $nowMs,
            ];
        }

        $currentRankScore = (int)($this->rank[$rankKey][$openid] ?? 0);
        $rateState = $this->rate[$rateKey][$openid] ?? null;
        $lastMs = $rateState !== null ? (int)$rateState['ms'] : $roundStartMs;
        $lastCount = $rateState !== null ? max($currentRankScore, (int)$rateState['count']) : $currentRankScore;

        $reqCount = max(0, $clientCount);
        if ($maxCps <= 0) {
            if ($reqCount <= $lastCount) {
                $accepted = $lastCount;
            } else {
                $effectiveNowMs = min($nowMs, $roundEndMs);
                $accepted = $reqCount;
                $this->rate[$rateKey][$openid] = ['ms' => $effectiveNowMs, 'count' => $accepted];
            }
        } else {
            $hardCap = $durationSec * $maxCps;

            if ($reqCount <= $lastCount) {
                $accepted = $lastCount;
            } else {
                $effectiveNowMs = min($nowMs, $roundEndMs);
                $elapsedSec = max(0.2, ($effectiveNowMs - $roundStartMs) / 1000.0);
                $cumulativeCap = min((int)ceil($elapsedSec * $maxCps) + 2, $hardCap);
                if ($rateState !== null && $effectiveNowMs <= $lastMs && !$isFinal) {
                    $accepted = $lastCount;
                } else {
                    $rawDt = ($effectiveNowMs - $lastMs) / 1000.0;
                    $dtSec = max(0.2, $rawDt);
                    if ($isFinal && $dtSec < 1.5) {
                        $dtSec = min(1.5, $elapsedSec);
                    }
                    $maxDelta = (int)ceil($dtSec * $maxCps) + 2;
                    $accepted = min($reqCount, $lastCount + $maxDelta, $cumulativeCap, $hardCap);
                    $this->rate[$rateKey][$openid] = ['ms' => $effectiveNowMs, 'count' => $accepted];
                }
            }
        }

        $accepted = max($currentRankScore, $accepted);
        $this->rank[$rankKey][$openid] = $accepted;
        $this->ttls[$rankKey] = 86400;
        $this->ttls[$rateKey] = 7200;

        $finalAcked = false;
        if ($isFinal) {
            $this->finalScores[$finalScoresKey][$openid] = $accepted;
            $this->finalAck[$finalAckKey][$openid] = true;
            $this->ttls[$finalScoresKey] = 86400;
            $this->ttls[$finalAckKey] = 86400;
            $finalAcked = true;
        }

        return [
            'code' => 'OK',
            'accepted' => true,
            'confirmed_count' => $accepted,
            'raw_rank' => $this->computeRawRank($this->rank[$rankKey], $openid, $gap),
            'gap' => $gap,
            'final_ack' => $finalAcked,
            'idempotent_replay' => false,
            'status' => $derivedPhase,
            'state_rev' => $stateRev,
            'run_instance_id' => $activeRunId,
            'round_end_ms' => $roundEndMs,
            'settle_at_ms' => $settleAtMs,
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
        $meta = $this->getRoomMeta($configId, $isRehearsal);
        if ($meta === null) {
            return $this->anomalyFreeze('ROOM_META_MISSING');
        }
        if ((int)($meta['active_round_id'] ?? 0) !== $roundId || (string)($meta['active_run_instance_id'] ?? '') !== $runInstanceId) {
            return $this->anomalyFreeze('RUN_INSTANCE_MISMATCH');
        }
        $curStatus = (string)($meta['status'] ?? 'waiting');
        if (in_array($curStatus, ['finished', 'cancelled', 'anomaly'], true)) {
            return $this->anomalyFreeze('TERMINAL_STATUS_' . strtoupper($curStatus));
        }
        $settleAtMs = (int)($meta['settle_at_ms'] ?? 0);
        if ($nowMs < $settleAtMs) {
            return $this->anomalyFreeze('SETTLE_WINDOW_NOT_REACHED');
        }

        $meta['status'] = 'settling';
        $this->saveRoomMetaRaw($configId, $isRehearsal, $meta, 86400);

        $markerKey = $ns . ':run:' . $runInstanceId . ':alive_marker';
        $rosterKey = $ns . ':run:' . $runInstanceId . ':roster';
        $rankKey = $ns . ':run:' . $runInstanceId . ':rank';
        $frozenKey = $ns . ':run:' . $runInstanceId . ':frozen_rank';
        $finalScoresKey = $ns . ':run:' . $runInstanceId . ':final_scores';
        $finalAckKey = $ns . ':run:' . $runInstanceId . ':final_ack';

        if (!isset($this->frozenRank[$frozenKey])) {
            $this->frozenRank[$frozenKey] = $this->rank[$rankKey] ?? [];
            $this->ttls[$frozenKey] = 86400;
        }

        $frozen = $this->frozenRank[$frozenKey];
        $rosterExists = array_key_exists($rosterKey, $this->roster);
        $roster = $this->roster[$rosterKey] ?? [];
        $rosterCount = count($roster);
        $finalScores = $this->finalScores[$finalScoresKey] ?? [];
        $finalAckMap = $this->finalAck[$finalAckKey] ?? [];
        $finalAckedOpenids = array_keys($finalAckMap);
        $finalAckCount = count($finalAckedOpenids);

        // 综合权威下界：取 DB expectedJoinedCount 与 meta.joined_count 的较大值
        $requiredCount = max($expectedJoinedCount, (int)($meta['joined_count'] ?? 0));

        $activeShakerCount = 0;
        foreach ($frozen as $score) {
            if ((int)$score > 0) {
                $activeShakerCount++;
            }
        }

        // 核验 1：alive_marker 必存在
        if (empty($this->aliveMarker[$markerKey])) {
            return $this->anomalyFreeze('ALIVE_MARKER_MISSING', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }
        if ((string)$this->aliveMarker[$markerKey] !== (string)$roundId) {
            return $this->anomalyFreeze('RUN_ROUND_MISMATCH', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }

        // 核验 2（P0-2）：花名册键缺失或人数低于权威入场数 -> 立即熔断
        if ($requiredCount > 0 && (!$rosterExists || $rosterCount < $requiredCount)) {
            return $this->anomalyFreeze('ROSTER_MISSING_OR_TRUNCATED', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }

        // 核验 2b（P0-2）：冻结榜人数与花名册人数必须严格一致（且不得低于权威入场数）
        if (count($frozen) < max($requiredCount, $rosterCount)) {
            return $this->anomalyFreeze('RANK_COUNT_UNDERFLOW', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }
        if (count($frozen) > $rosterCount) {
            return $this->anomalyFreeze('RANK_EXTRA_MEMBER', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }

        // 核验 3（P0-2）：roster 与 frozen_rank 成员双向完全一致（既防缺人，又防混入未报名成员）
        $missingRosterCount = 0;
        foreach (array_keys($roster) as $openid) {
            if (!array_key_exists($openid, $frozen)) {
                $missingRosterCount++;
            }
        }
        if ($missingRosterCount > 0) {
            return $this->anomalyFreeze(
                'ROSTER_MEMBER_MISSING',
                $frozen,
                $finalAckedOpenids,
                $rosterCount,
                $activeShakerCount,
                $finalAckCount,
                $missingRosterCount,
                0
            );
        }
        foreach (array_keys($frozen) as $openid) {
            if (!array_key_exists($openid, $roster)) {
                return $this->anomalyFreeze('RANK_EXTRA_MEMBER', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
            }
        }

        // 核验 4（P0-2）：final_ack 与 final_scores 双向完全一致，且冻结分数与已确认终值严格相等（==）
        if (count($finalAckMap) !== count($finalScores)) {
            $reason = count($finalAckMap) > count($finalScores)
                ? 'FINAL_SCORES_MIRROR_MISSING'
                : 'FINAL_ACK_SET_MISSING_OR_MISMATCH';
            return $this->anomalyFreeze($reason, $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
        }

        $mismatchFinalCount = 0;
        foreach ($finalAckedOpenids as $openid) {
            if (!array_key_exists($openid, $finalScores)) {
                return $this->anomalyFreeze('FINAL_SCORES_MIRROR_MISSING', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
            }
            $ackScore = (int)$finalScores[$openid];
            $frozenScore = $frozen[$openid] ?? null;
            if ($frozenScore === null || (int)$frozenScore !== $ackScore) {
                $mismatchFinalCount++;
            }
        }
        foreach ($finalScores as $openid => $ackScore) {
            if (!array_key_exists($openid, $finalAckMap)) {
                return $this->anomalyFreeze('FINAL_ACK_SET_MISSING_OR_MISMATCH', $frozen, $finalAckedOpenids, $rosterCount, $activeShakerCount, $finalAckCount);
            }
            $frozenScore = $frozen[$openid] ?? null;
            if ($frozenScore === null || (int)$frozenScore !== (int)$ackScore) {
                $mismatchFinalCount++;
            }
        }
        if ($mismatchFinalCount > 0) {
            return $this->anomalyFreeze(
                'FINAL_SCORE_MISMATCH',
                $frozen,
                $finalAckedOpenids,
                $rosterCount,
                $activeShakerCount,
                $finalAckCount,
                0,
                $mismatchFinalCount
            );
        }

        return [
            'ok' => true,
            'anomaly_reason' => '',
            'scores' => $frozen,
            'final_acked_openids' => $finalAckedOpenids,
            'roster_count' => $rosterCount,
            'active_shaker_count' => $activeShakerCount,
            'final_ack_count' => $finalAckCount,
            'missing_roster_count' => 0,
            'regressed_final_count' => 0,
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
        $markerKey = $ns . ':run:' . $runInstanceId . ':alive_marker';
        $rosterKey = $ns . ':run:' . $runInstanceId . ':roster';
        $rankKey = $ns . ':run:' . $runInstanceId . ':rank';
        if (!isset($this->aliveMarker[$markerKey]) || (string)$this->aliveMarker[$markerKey] !== (string)$roundId) {
            return false;
        }
        $rosterCnt = count($this->roster[$rosterKey] ?? []);
        $rankCnt = count($this->rank[$rankKey] ?? []);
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
        $scores = $this->rank[$rankKey] ?? [];
        $sorted = $this->sortScores($scores);
        $result = [];
        $rank = 0;
        foreach ($sorted as $openid => $score) {
            $rank++;
            if ($rank > $limit) {
                break;
            }
            $result[] = ['openid' => $openid, 'score' => (int)$score, 'raw_rank' => $rank];
        }
        return $result;
    }

    public function getPlayerRunState(int $configId, bool $isRehearsal, string $runInstanceId, string $openid): array
    {
        $ns = $this->ns($configId, $isRehearsal);
        $rosterKey = $ns . ':run:' . $runInstanceId . ':roster';
        $rankKey = $ns . ':run:' . $runInstanceId . ':rank';
        $finalAckKey = $ns . ':run:' . $runInstanceId . ':final_ack';
        $scores = $this->rank[$rankKey] ?? [];
        $inRoster = !empty($this->roster[$rosterKey][$openid]);
        $confirmed = (int)($scores[$openid] ?? 0);
        return [
            'in_roster' => $inRoster,
            'confirmed_count' => $confirmed,
            'raw_rank' => $inRoster ? $this->computeRawRank($scores, $openid, $gap) : 0,
            'gap' => $gap ?? 0,
            'final_ack' => !empty($this->finalAck[$finalAckKey][$openid]),
        ];
    }

    public function waitingRoster(int $id, bool $mode, int $roundId): array
    {
        $key = $this->ns($id, $mode) . ':round:' . $roundId . ':joined';
        return array_map('strval', array_keys($this->joined[$key] ?? []));
    }

    public function roster(int $id, bool $mode, string $run): array
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':roster';
        return array_map('strval', array_keys($this->roster[$key] ?? []));
    }

    public function playerDetail(int $id, bool $mode, string $run, string $oid): array
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':player_detail';
        return $this->playerDetails[$key][$oid] ?? [];
    }

    public function light(int $id, bool $mode, string $run, string $oid): int
    {
        if ($oid === '') {
            $this->setGameState($id, $mode, $run . ':sealed', ['sealed' => true]);
        } elseif ($this->getGameState($id, $mode, $run . ':sealed') || !in_array($oid, $this->roster($id, $mode, $run), true)) {
            return -1;
        } else {
            $this->setPlayerDetail($id, $mode, $run, $oid, ['sent' => true], true);
        }
        return $this->detailCount($id, $mode, $run);
    }

    public function recordRainCombo(int $id, bool $mode, string $run, int $combo): void
    {
        $state = $this->getGameState($id, $mode, $run) ?? [];
        if (($state['max_combo'] ?? 0) < $combo) {
            $state['max_combo'] = $combo;
            $this->setGameState($id, $mode, $run, $state);
        }
    }

    public function detailCount(int $id, bool $mode, string $run): int
    {
        $key = $this->ns($id, $mode) . ':run:' . $run . ':player_detail';
        return count($this->playerDetails[$key] ?? []);
    }

    public function getJoinedCount(int $configId, bool $isRehearsal, int $roundId): int
    {
        $joinKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':joined';
        return count($this->joined[$joinKey] ?? []);
    }

    public function isJoinedWaiting(int $configId, bool $isRehearsal, int $roundId, string $openid): bool
    {
        if ($roundId <= 0 || trim($openid) === '') {
            return false;
        }
        $joinKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':joined';
        return isset($this->joined[$joinKey][$openid]);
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
        if ($this->failNextFinishedCacheWrite) {
            $this->failNextFinishedCacheWrite = false;
            throw new \RuntimeException('SIMULATED_REDIS_WRITE_FAILURE');
        }
        $ns = $this->ns($configId, $isRehearsal);

        $snapKey = $ns . ':round:' . $roundId . ':final_snapshot';
        $this->finishedSnapshots[$snapKey] = $finalSnapshot;
        $this->ttls[$snapKey] = $ttlSec;

        $playersKey = $ns . ':round:' . $roundId . ':final_players';
        $this->finishedPlayers[$playersKey] = $playerResults;
        $this->finishedPlayersReady[$playersKey] = true;
        $this->finishedPlayersExpectedCount[$playersKey] = count($playerResults);
        $this->ttls[$playersKey] = $ttlSec;

        $winKey = $ns . ':winners_history';
        foreach ($newWinnerOpenids as $openid) {
            $this->winnersHistory[$winKey][$openid] = true;
        }
        $this->ttls[$winKey] = $ttlSec;

        // 统一走版本约束写入器 writeRoomMetaGuarded：绝不允许旧版本覆盖新状态或新轮次，并如实回传写入结果
        $metaWritten = true;
        $metaCode = 'META_SKIPPED';
        if ($allowWriteMeta && $metaIfAllowed !== null) {
            $metaRes = $this->writeRoomMetaGuarded($configId, $isRehearsal, $metaIfAllowed, true, $ttlSec);
            $metaWritten = (bool)$metaRes['written'];
            $metaCode = (string)$metaRes['code'];
        }

        return [
            'ok' => !$allowWriteMeta || $metaWritten,
            'snapshot_written' => true,
            'players_written' => true,
            'meta_written' => $metaWritten,
            'code' => $metaCode,
        ];
    }

    public function getFinishedSnapshot(int $configId, bool $isRehearsal, int $roundId): ?array
    {
        $snapKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_snapshot';
        return WeddingShakeEngine::visibleDraw($this, $configId, $isRehearsal, $this->finishedSnapshots[$snapKey] ?? null);
    }

    public function getFinishedPlayerLookup(int $configId, bool $isRehearsal, int $roundId, string $openid): array
    {
        $playersKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_players';
        if (empty($this->finishedPlayersReady[$playersKey])) {
            return ['cache_ready' => false, 'participated' => false, 'result' => null];
        }
        // P0-3：核验全员条目数完整，防止单条冠军记录被删除而 __ready__ 仍在时误判未参赛
        $expectedCnt = $this->finishedPlayersExpectedCount[$playersKey] ?? -1;
        $actualCnt = count($this->finishedPlayers[$playersKey] ?? []);
        if ($expectedCnt < 0 || $actualCnt !== $expectedCnt) {
            return ['cache_ready' => false, 'participated' => false, 'result' => null];
        }
        if (!array_key_exists($openid, $this->finishedPlayers[$playersKey] ?? [])) {
            return ['cache_ready' => true, 'participated' => false, 'result' => null];
        }
        return [
            'cache_ready' => true,
            'participated' => true,
            'result' => WeddingShakeEngine::visiblePlayer($this, $configId, $isRehearsal, $roundId, $this->finishedPlayers[$playersKey][$openid]),
        ];
    }

    public function releaseGlobalActivePlayers(int $configId, bool $isRehearsal, array $openids = []): void
    {
        $ns = $this->ns($configId, $isRehearsal);
        if (!empty($openids)) {
            foreach ($openids as $oid) {
                unset($this->globalActivePlayers[$ns . ':' . $oid]);
            }
            return;
        }
        foreach (array_keys($this->globalActivePlayers) as $member) {
            if (str_starts_with((string)$member, $ns . ':')) {
                unset($this->globalActivePlayers[$member]);
            }
        }
    }

    public function clearRehearsalNamespace(int $configId): void
    {
        $prefix = $this->ns($configId, true);
        foreach ([
            &$this->meta,
            &$this->joined,
            &$this->roster,
            &$this->rank,
            &$this->frozenRank,
            &$this->rate,
            &$this->finalScores,
            &$this->finalAck,
            &$this->initDone,
            &$this->aliveMarker,
            &$this->winnersHistory,
            &$this->finishedSnapshots,
            &$this->finishedPlayers,
            &$this->finishedPlayersReady,
            &$this->guestProfiles,
            &$this->screenScenes,
            &$this->workerOnline,
            &$this->guestSeq,
            &$this->gameStates,
            &$this->playerDetails,
            &$this->ttls,
        ] as &$bucket) {
            foreach (array_keys($bucket) as $key) {
                if (str_starts_with((string)$key, $prefix)) {
                    unset($bucket[$key]);
                }
            }
        }
        unset($bucket);
        $this->releaseGlobalActivePlayers($configId, true, []);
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
        $this->guestProfiles[$key][$openid] = [
            'guest_key' => (string)($profile['guest_key'] ?? ''),
            'seq_no' => (int)($profile['seq_no'] ?? 0),
            'display_nickname' => (string)($profile['display_nickname'] ?? '幸运宾客'),
            'display_avatar' => (string)($profile['display_avatar'] ?? ''),
        ];
        $this->ttls[$key] = max(60, $ttlSec);
    }

    public function getGuestProfiles(int $configId, bool $isRehearsal, array $openids): array
    {
        $key = $this->ns($configId, $isRehearsal) . ':profiles';
        $bucket = $this->guestProfiles[$key] ?? [];
        $out = [];
        foreach ($openids as $oid) {
            $oid = (string)$oid;
            if (isset($bucket[$oid])) {
                $out[$oid] = $bucket[$oid];
            }
        }
        return $out;
    }

    public function setRoomScreenScene(int $configId, bool $isRehearsal, string $scene, int $ttlSec = 86400): void
    {
        $scene = trim($scene);
        if ($configId <= 0 || $scene === '') {
            return;
        }
        $key = $this->ns($configId, $isRehearsal) . ':screen_scene';
        $this->screenScenes[$key] = $scene;
        $this->ttls[$key] = max(60, $ttlSec);
    }

    public function getRoomScreenScene(int $configId, bool $isRehearsal): ?string
    {
        $key = $this->ns($configId, $isRehearsal) . ':screen_scene';
        return isset($this->screenScenes[$key]) && $this->screenScenes[$key] !== '' ? $this->screenScenes[$key] : null;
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
            unset($this->workerOnline[$key][$workerTag]);
            return;
        }
        $this->workerOnline[$key][$workerTag] = ['count' => $count, 'ts' => time()];
        $this->ttls[$key] = max(5, $ttlSec * 2);
    }

    public function getRoomOnlineGuests(int $configId, bool $isRehearsal, int $fallbackCount = 0): int
    {
        $key = $this->ns($configId, $isRehearsal) . ':ws_online';
        $now = time();
        $total = 0;
        foreach (($this->workerOnline[$key] ?? []) as $tag => $entry) {
            if (($now - (int)$entry['ts']) <= 12) {
                $total += max(0, (int)$entry['count']);
            } else {
                unset($this->workerOnline[$key][$tag]);
            }
        }
        return max($total, max(0, $fallbackCount));
    }

    public function nextGuestSeqNo(int $configId, bool $isRehearsal, int $dbMaxSeqNo = 0): int
    {
        $key = $this->ns($configId, $isRehearsal) . ':guest_seq';
        $cur = max($dbMaxSeqNo, (int)($this->guestSeq[$key] ?? 0));
        $next = $cur + 1;
        $this->guestSeq[$key] = $next;
        $this->ttls[$key] = 86400;
        return $next;
    }

    // ------------------------------------------------------------------
    // 故障注入辅助方法（全面覆盖 P0-2 / P0-3 / P0-4）
    // ------------------------------------------------------------------

    public function debugInjectDeleteRankMember(int $configId, bool $isRehearsal, string $runInstanceId, string $openid): void
    {
        unset($this->rank[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':rank'][$openid]);
    }

    public function debugInjectReplaceRankMember(int $configId, bool $isRehearsal, string $runInstanceId, string $oldOpenid, string $newOpenid, int $score): void
    {
        $rankKey = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':rank';
        unset($this->rank[$rankKey][$oldOpenid]);
        $this->rank[$rankKey][$newOpenid] = $score;
    }

    public function debugInjectResetRankScore(int $configId, bool $isRehearsal, string $runInstanceId, string $openid, int $score): void
    {
        $this->rank[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':rank'][$openid] = $score;
    }

    public function debugInjectDropAliveMarker(int $configId, bool $isRehearsal, string $runInstanceId): void
    {
        unset($this->aliveMarker[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':alive_marker']);
    }

    public function debugInjectDropRoster(int $configId, bool $isRehearsal, string $runInstanceId): void
    {
        unset($this->roster[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':roster']);
    }

    public function debugInjectDropFinalScoresMirror(int $configId, bool $isRehearsal, string $runInstanceId): void
    {
        unset($this->finalScores[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':final_scores']);
    }

    public function debugInjectDropFinalAckSet(int $configId, bool $isRehearsal, string $runInstanceId): void
    {
        unset($this->finalAck[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':final_ack']);
    }

    public function debugInjectExtraRankMember(int $configId, bool $isRehearsal, string $runInstanceId, string $fakeOpenid, int $score): void
    {
        $this->rank[$this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':rank'][$fakeOpenid] = $score;
    }

    public function debugInjectDeleteSingleFinishedPlayer(int $configId, bool $isRehearsal, int $roundId, string $openid): void
    {
        $playersKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_players';
        unset($this->finishedPlayers[$playersKey][$openid]);
    }

    public function debugInjectDropRoomMeta(int $configId, bool $isRehearsal): void
    {
        unset($this->meta[$this->ns($configId, $isRehearsal) . ':meta']);
    }

    public function debugInjectDropFinishedPlayersOnly(int $configId, bool $isRehearsal, int $roundId): void
    {
        $playersKey = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':final_players';
        unset($this->finishedPlayers[$playersKey], $this->finishedPlayersReady[$playersKey], $this->finishedPlayersExpectedCount[$playersKey]);
    }

    public function debugWipeAllCache(): void
    {
        $this->meta = [];
        $this->joined = [];
        $this->roster = [];
        $this->rank = [];
        $this->frozenRank = [];
        $this->aliveMarker = [];
        $this->finalScores = [];
        $this->finalAck = [];
        $this->finishedSnapshots = [];
        $this->finishedPlayers = [];
        $this->finishedPlayersReady = [];
        $this->finishedPlayersExpectedCount = [];
        $this->winnersHistory = [];
        $this->rate = [];
        $this->initDone = [];
        $this->locks = [];
        $this->guestProfiles = [];
        $this->screenScenes = [];
        $this->workerOnline = [];
        $this->guestSeq = [];
        $this->gameStates = [];
        $this->playerDetails = [];
        $this->ttls = [];
    }

    /** @return array<string,int> */
    public function debugGetTtls(): array
    {
        return $this->ttls;
    }

    private function reject(
        string $code,
        int $confirmedCount,
        int $rawRank,
        string $status,
        int $stateRev,
        string $runInstanceId,
        int $roundEndMs,
        int $settleAtMs,
        int $nowMs
    ): array {
        return [
            'code' => $code,
            'accepted' => false,
            'confirmed_count' => $confirmedCount,
            'raw_rank' => $rawRank,
            'final_ack' => false,
            'idempotent_replay' => false,
            'status' => $status,
            'state_rev' => $stateRev,
            'run_instance_id' => $runInstanceId,
            'round_end_ms' => $roundEndMs,
            'settle_at_ms' => $settleAtMs,
            'server_now_ms' => $nowMs,
        ];
    }

    private function anomalyFreeze(
        string $reason,
        array $scores = [],
        array $finalAckedOpenids = [],
        int $rosterCount = 0,
        int $activeShakerCount = 0,
        int $finalAckCount = 0,
        int $missingRosterCount = 0,
        int $regressedFinalCount = 0
    ): array {
        return [
            'ok' => false,
            'anomaly_reason' => $reason,
            'scores' => $scores,
            'final_acked_openids' => $finalAckedOpenids,
            'roster_count' => $rosterCount,
            'active_shaker_count' => $activeShakerCount,
            'final_ack_count' => $finalAckCount,
            'missing_roster_count' => $missingRosterCount,
            'regressed_final_count' => $regressedFinalCount,
        ];
    }

    /** @var array<string,float> */
    private array $waitingDbSyncThrottleAt = [];

    public function shouldSyncWaitingJoinedCountToDb(int $configId, bool $isRehearsal, int $roundId, int $throttleMs = 500): bool
    {
        $key = $this->ns($configId, $isRehearsal) . ':round:' . $roundId . ':waiting_db_sync';
        $now = microtime(true) * 1000.0;
        $last = $this->waitingDbSyncThrottleAt[$key] ?? 0.0;
        if (($now - $last) < max(100, $throttleMs)) {
            return false;
        }
        $this->waitingDbSyncThrottleAt[$key] = $now;
        return true;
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
        $this->gameStates[$key] = $state;
        $this->ttls[$key] = max(60, $ttlSec);
        return true;
    }

    public function getGameState(int $configId, bool $isRehearsal, string $runInstanceId): ?array
    {
        $runInstanceId = trim($runInstanceId);
        if ($configId <= 0 || $runInstanceId === '') {
            return null;
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':game_state';
        return $this->gameStates[$key] ?? null;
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
        if ($onlyIfAbsent && isset($this->playerDetails[$key][$openid])) {
            return false;
        }
        $this->playerDetails[$key][$openid] = $detail;
        $this->ttls[$key] = max(60, $ttlSec);
        return true;
    }

    public function getAllPlayerDetails(int $configId, bool $isRehearsal, string $runInstanceId): array
    {
        $runInstanceId = trim($runInstanceId);
        if ($configId <= 0 || $runInstanceId === '') {
            return [];
        }
        $key = $this->ns($configId, $isRehearsal) . ':run:' . $runInstanceId . ':player_detail';
        return $this->playerDetails[$key] ?? [];
    }

    /** @param array<string,int> $scores */
    private function sortScores(array $scores): array
    {
        uksort($scores, static function (string $a, string $b) use ($scores): int {
            $cmp = ((int)$scores[$b]) <=> ((int)$scores[$a]);
            return $cmp !== 0 ? $cmp : strcmp($a, $b);
        });
        return $scores;
    }

    /** @param array<string,int> $scores */
    private function computeRawRank(array $scores, string $targetOpenid, ?int &$gap = null): int
    {
        if (!array_key_exists($targetOpenid, $scores)) {
            return 0;
        }
        $targetScore = (int)$scores[$targetOpenid];
        $gap = PHP_INT_MAX;
        $higher = 0;
        foreach ($scores as $openid => $score) {
            if ((int)$score > $targetScore) {
                $gap = min($gap, (int)$score - $targetScore);
                $higher++;
            } elseif ((int)$score === $targetScore && strcmp((string)$openid, $targetOpenid) > 0) {
                $gap = 0;
                $higher++;
            }
        }
        if (!$higher) $gap = 0;
        return $higher + 1;
    }
}
