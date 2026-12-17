<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

use app\common\model\wedding\OrderWeddingInteractGuest;
use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\ProductionShakeRoundRepository;
use app\common\service\interact\ShakeStoreInterface;
use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\WeddingShakeEngine;

/**
 * G5 大屏星河抽奖处理器（支持 avatar_galaxy 头像星河 / table_no 幸运桌号 / blind_box 盲盒翻牌）。
 */
class LuckyDrawGameHandler implements InteractGameHandlerInterface
{
    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_LUCKY_DRAW;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        if ($action === 'bless_tap') {
            return [
                'ok' => true,
                'code' => 'OK',
                'game_type' => $this->getGameType(),
                'action' => 'bless_tap',
                'server_now_ms' => $nowMs,
            ];
        }
        throw new \RuntimeException('大屏星河抽奖不支持的宾客动作: ' . $action);
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $roundId = (int)($ctx['round_id'] ?? 0);
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();

        if ($configId <= 0 || $roundId <= 0) {
            throw new \RuntimeException('缺少抽奖房间或轮次参数');
        }

        switch ($action) {
            case 'draw_start':
                $key = 'la:wshake:' . $configId . ':draw_pick:' . $roundId;
                $token = $rt['store']->acquireLock($key, 10);
                if (!$token) return ['ok' => false, 'code' => 'DRAW_PICK_BUSY'];
                try {
                    return $this->handleDrawStart($configId, $isRehearsal, $roundId, $nowMs, $payload, $rt);
                } finally {
                    $rt['store']->releaseLock($key, $token);
                }
            case 'draw_pick':
                return $this->handleDrawPick($configId, $isRehearsal, $roundId, $nowMs, $payload, $rt);
            case 'draw_open_box':
                $key = 'la:wshake:' . $configId . ':box:' . $roundId;
                $token = $rt['store']->acquireLock($key, 5);
                if (!$token) return ['ok' => false, 'code' => 'BUSY'];
                try {
                    return $this->handleDrawOpenBox($configId, $isRehearsal, $roundId, $nowMs, $payload, $rt);
                } finally {
                    $rt['store']->releaseLock($key, $token);
                }
            default:
                throw new \RuntimeException('大屏星河抽奖不支持的控场动作: ' . $action);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleDrawStart(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $nowMs,
        array $payload,
        array $rt
    ): array {
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        /** @var ProductionShakeRoundRepository $repo */
        $repo = $rt['repo'];
        /** @var WeddingShakeEngine $engine */
        $engine = $rt['engine'];
        $redis = $rt['redis'] ?? null;

        $round = $this->requireLuckyDrawRound($repo, $configId, $isRehearsal, $roundId);
        $status = (string)($round['status'] ?? 'waiting');
        if (in_array($status, ['finished', 'cancelled'], true)) {
            throw new \RuntimeException('该抽奖轮次已结束，请切换或新建轮次');
        }

        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            InteractGameRegistry::GAME_LUCKY_DRAW,
            $round['game_config_json'] ?? ($round['game_config'] ?? null)
        );
        $drawMode = (string)($gameConfig['draw_mode'] ?? 'avatar_galaxy');
        $v12 = ($gameConfig['rules_version'] ?? 0) === 12;
        $excluded = empty($round['allow_repeat_winner']) ? $repo->getHistoricalWinnerOpenids($configId, $isRehearsal) : [];
        $eligible = static function (array $players) use ($excluded, $drawMode, $gameConfig, $store, $configId, $isRehearsal, $roundId): array {
            $players = array_values(array_diff($players, $excluded));
            if ($drawMode !== 'table_no') return $players;
            $entries = $store->getAllPlayerDetails($configId, $isRehearsal, 'table-' . $roundId);
            $tables = [];
            foreach ($players as $oid) {
                $n = (int)($entries[$oid]['table_no'] ?? 0);
                if ($n > 0 && $n <= $gameConfig['table_count'] && !in_array($n, $gameConfig['exclude_table_nos'], true)) {
                    $tables[$n] = $n;
                }
            }
            return array_values($tables);
        };
        if (in_array($status, ['waiting', 'anomaly'], true)) {
            if ($v12 && $status === 'waiting' && !$eligible($store->waitingRoster($configId, $isRehearsal, $roundId))) {
                throw new \RuntimeException('暂无有效候选，请继续报名或检查重复中奖与桌号设置');
            }
            $expectedRev = (int)($payload['expected_state_rev'] ?? 0);
            $startRes = $engine->startRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
            if (empty($startRes['ok'])) {
                return $startRes;
            }
            $round = $repo->findRound($roundId) ?? $round;
            WeddingInteractService::setRoomScreenScenePublic($configId, $isRehearsal, 'race');
        }


        $runInstanceId = (string)($round['run_instance_id'] ?? '');

        $drawCandidates = [];
        $existing = $v12 ? $store->getGameState($configId, $isRehearsal, $runInstanceId) : null;
        if ($existing && !empty($existing['rolling'])) {
            return ['ok' => true, 'idempotent' => true, 'game_state' => $existing,
                'candidate_count' => $existing['candidate_count'], 'round_id' => $roundId,
                'run_instance_id' => $runInstanceId, 'status' => 'running'];
        }
        $tables = [];
        if ($v12) {
            $pool = $eligible($store->roster($configId, $isRehearsal, $runInstanceId));
            if ($drawMode === 'table_no') $tables = $pool;
            $store->setPlayerDetail($configId, $isRehearsal, 'pool-' . $runInstanceId, 'frozen', ['pool' => $pool], true);
        }
        if ($drawMode !== 'table_no') {
            $query = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $isRehearsal ? 1 : 0);
            if ($v12) $query->whereIn('openid', $pool ?: ['']);
            $guests = $query->order('seq_no', 'asc')->limit(60)->select();
            foreach ($guests as $guest) {
                $prof = WeddingInteractService::formatGuestProfilePublic($guest);
                $drawCandidates[] = [
                    'guest_key' => (string)($prof['guest_key'] ?? ''),
                    'seq_no' => (int)($prof['seq_no'] ?? 0),
                    'display_nickname' => (string)($prof['display_nickname'] ?? '幸运宾客'),
                    'display_avatar' => (string)($prof['display_avatar'] ?? ''),
                ];
            }
        }

        $gameState = [
            'draw_mode' => $drawMode,
            'candidate_count' => $v12 ? count($pool) : count($drawCandidates),
            'available_tables' => array_values($tables),
            'draw_candidates' => $drawCandidates,
            'rolling' => true,
            'started_at_ms' => $nowMs,
            'opened_boxes' => [],
            'box_count' => (int)($gameConfig['box_count'] ?? 9),
            'table_count' => (int)($gameConfig['table_count'] ?? 30),
            'exclude_table_nos' => (array)($gameConfig['exclude_table_nos'] ?? []),
        ];
        if ($runInstanceId !== '') {
            $store->setGameState($configId, $isRehearsal, $runInstanceId, $gameState);
        }

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'running',
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'meta' => $meta,
            'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
            'game_config' => $gameConfig,
            'game_event' => 'draw_rolling',
            'game_state' => $gameState,
            'draw_candidates' => $drawCandidates,
            'screen_scene' => 'race',
        ], $redis);

        return [
            'ok' => true,
            'code' => 'OK',
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'running',
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
            'game_config' => $gameConfig,
            'game_state' => $gameState,
            'draw_candidates' => $drawCandidates,
            'candidate_count' => $gameState['candidate_count'],
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleDrawPick(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $nowMs,
        array $payload,
        array $rt
    ): array {
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        /** @var ProductionShakeRoundRepository $repo */
        $repo = $rt['repo'];
        /** @var WeddingShakeEngine $engine */
        $engine = $rt['engine'];
        $redis = $rt['redis'] ?? null;

        $lockKey = 'la:wshake:' . $configId . ':draw_pick:' . $roundId;
        $lockToken = $store->acquireLock($lockKey, 10);
        if ($lockToken === null) {
            return [
                'ok' => false,
                'code' => 'DRAW_PICK_BUSY',
                'round_id' => $roundId,
            ];
        }

        try {
            $round = $this->requireLuckyDrawRound($repo, $configId, $isRehearsal, $roundId);
            $status = (string)($round['status'] ?? 'waiting');

            if ($status === 'finished') {
                return $this->buildIdempotentFinishedResponse($configId, $isRehearsal, $round, $store);
            }
            if ($status === 'cancelled') {
                return [
                    'ok' => false,
                    'code' => 'ROUND_CANCELLED',
                    'status' => 'cancelled',
                    'round_id' => $roundId,
                ];
            }

            if (in_array($status, ['waiting', 'anomaly'], true)) {
                $config = InteractGameRegistry::decodeRoundConfig(InteractGameRegistry::GAME_LUCKY_DRAW,
                    $round['game_config_json'] ?? ($round['game_config'] ?? null));
                if (($config['rules_version'] ?? 0) === 12) {
                    throw new \RuntimeException('请先开始滚动，锁定本轮报名名单');
                }
                $expectedRev = (int)($payload['expected_state_rev'] ?? 0);
                $startRes = $engine->startRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
                if (empty($startRes['ok'])) {
                    return $startRes;
                }
                $round = $repo->findRound($roundId) ?? $round;
            }

            $runInstanceId = (string)($round['run_instance_id'] ?? '');
            if ($runInstanceId === '') {
                throw new \RuntimeException('抽奖轮次缺少运行实例 ID');
            }

            $gameConfig = InteractGameRegistry::decodeRoundConfig(
                InteractGameRegistry::GAME_LUCKY_DRAW,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            );
            $drawMode = (string)($gameConfig['draw_mode'] ?? 'avatar_galaxy');
            $winnerLimit = max(1, min(20, (int)($round['winner_limit'] ?? 3)));
            $allowRepeat = (int)($round['allow_repeat_winner'] ?? 0) === 1;
            $prizeName = (string)($round['prize_name'] ?? '');

            $records = [];
            $winnersList = [];
            $topSnapshot = [];
            $roundUpdate = [];
            $gameState = [];
            $v12 = ($gameConfig['rules_version'] ?? 0) === 12;
            $pool = $store->playerDetail($configId, $isRehearsal, 'pool-' . $runInstanceId, 'frozen')['pool'] ?? [];
            if ($v12 && !$pool) {
                throw new \RuntimeException('本轮没有符合条件的报名，请先开放报名并开始滚动');
            }

            if ($drawMode === 'table_no') {
                $tableCount = max(2, min(200, (int)($gameConfig['table_count'] ?? 30)));
                $excludeSet = [];
                foreach ((array)($gameConfig['exclude_table_nos'] ?? []) as $t) {
                    $excludeSet[(int)$t] = true;
                }
                $available = [];
                for ($t = 1; $t <= $tableCount; $t++) {
                    if (!isset($excludeSet[$t])) {
                        $available[] = $t;
                    }
                }
                if ($v12) $available = array_values(array_intersect($available, $pool));
                if (empty($available)) {
                    throw new \RuntimeException('暂无可抽取的幸运桌号');
                }
                $shuffled = $this->cryptoShuffle($available);
                $pickCount = min($winnerLimit, count($shuffled));
                $winningTables = array_values(array_slice($shuffled, 0, $pickCount));

                $topSnapshot = [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                    'game_config' => $gameConfig,
                    'draw_mode' => 'table_no',
                    'winning_tables' => $winningTables,
                    'roster_count' => 0,
                    'active_shaker_count' => 0,
                    'final_ack_count' => 0,
                    'winner_count' => count($winningTables),
                    'winners' => [],
                    'tie_break' => [],
                ];
                $roundUpdate = [
                    'status' => 'finished',
                    'joined_count' => 0,
                    'participant_count' => 0,
                    'active_shaker_count' => 0,
                    'final_ack_count' => 0,
                    'eligible_count' => count($available),
                    'winner_count' => count($winningTables),
                    'tie_break' => [],
                    'top_snapshot' => $topSnapshot,
                ];
                $gameState = [
                    'draw_mode' => 'table_no',
                    'rolling' => false,
                    'winning_tables' => $winningTables,
                    'opened_boxes' => [],
                    'finished_at_ms' => $nowMs,
                ];
            } else {
                $query = OrderWeddingInteractGuest::where('config_id', $configId)
                    ->where('is_rehearsal', $isRehearsal ? 1 : 0);
                if ($v12) $query->whereIn('openid', $pool);
                $allGuests = $query->order('seq_no', 'asc')->select();

                $historicalWinners = $allowRepeat || $v12
                    ? []
                    : array_flip($repo->getHistoricalWinnerOpenids($configId, $isRehearsal));

                $candidates = [];
                foreach ($allGuests as $guest) {
                    $oid = (string)$guest->openid;
                    if ($oid === '') {
                        continue;
                    }
                    if (!$allowRepeat && isset($historicalWinners[$oid])) {
                        continue;
                    }
                    $candidates[] = $guest;
                }

                if (empty($candidates)) {
                    throw new \RuntimeException('暂无可中奖的候选宾客');
                }

                $shuffled = $this->cryptoShuffle($candidates);
                $positions = $this->cryptoShuffle(range(0, max(3, (int)$gameConfig['box_count']) - 1));
                $pickCount = min($winnerLimit, count($shuffled), $drawMode === 'blind_box' ? count($positions) : 20);
                $pickedGuests = array_slice($shuffled, 0, $pickCount);

                $usedClaimCodes = array_flip($repo->getUsedClaimCodes($configId, $isRehearsal));
                $boxCount = max(3, min(16, (int)($gameConfig['box_count'] ?? 9)));

                foreach ($pickedGuests as $idx => $guest) {
                    $oid = (string)$guest->openid;
                    $rankNo = $idx + 1;
                    $code = $this->allocateUniqueClaimCode($usedClaimCodes);
                    $usedClaimCodes[$code] = true;

                    $detail = ['draw_mode' => $drawMode];
                    if ($drawMode === 'blind_box') {
                        $detail['box_index'] = $v12 ? $positions[$idx] : $idx;
                    }
                    $detailJson = (string)json_encode($detail, JSON_UNESCAPED_UNICODE);

                    $records[] = [
                        'config_id' => $configId,
                        'is_rehearsal' => $isRehearsal ? 1 : 0,
                        'round_id' => $roundId,
                        'run_instance_id' => $runInstanceId,
                        'openid' => $oid,
                        'score' => 100,
                        'raw_rank_no' => $rankNo,
                        'winner_rank_no' => $rankNo,
                        'is_winner' => 1,
                        'is_tie_break_won' => 0,
                        'final_acked' => 1,
                        'prize_name' => $prizeName,
                        'claim_code' => $code,
                        'active_claim_key' => $code,
                        'prize_status' => 0,
                        'detail' => $detail,
                        'detail_json' => $detailJson,
                    ];

                    $winnerRow = [
                        'openid' => $oid,
                        'score' => 100,
                        'raw_rank_no' => $rankNo,
                        'winner_rank_no' => $rankNo,
                        'is_tie_break_won' => 0,
                        'prize_name' => $prizeName,
                        'detail' => $detail,
                    ];
                    if ($drawMode === 'blind_box') {
                        $winnerRow['box_index'] = $v12 ? $positions[$idx] : $idx;
                    }
                    $winnersList[] = $winnerRow;
                }

                $topSnapshot = [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                    'game_config' => $gameConfig,
                    'draw_mode' => $drawMode,
                    'box_count' => $boxCount,
                    'opened_boxes' => [],
                    'roster_count' => count($allGuests),
                    'active_shaker_count' => count($candidates),
                    'final_ack_count' => count($records),
                    'winner_count' => count($winnersList),
                    'winners' => $winnersList,
                    'tie_break' => [],
                ];
                $roundUpdate = [
                    'status' => 'finished',
                    'joined_count' => count($allGuests),
                    'participant_count' => count($allGuests),
                    'active_shaker_count' => count($candidates),
                    'final_ack_count' => count($records),
                    'eligible_count' => count($candidates),
                    'winner_count' => count($winnersList),
                    'tie_break' => [],
                    'top_snapshot' => $topSnapshot,
                ];
                $gameState = [
                    'draw_mode' => $drawMode,
                    'rolling' => false,
                    'box_count' => $boxCount,
                    'opened_boxes' => [],
                    'finished_at_ms' => $nowMs,
                ];
            }

            if ($v12) {
                $roster = $store->roster($configId, $isRehearsal, $runInstanceId);
                $topSnapshot['roster_count'] = $roundUpdate['joined_count'] = count($roster);
                $roundUpdate['active_shaker_count'] = count($roster);
                $gameState['candidate_count'] = count($pool);
                $gameState['reveal_count'] = $drawMode === 'table_no'
                    ? count($topSnapshot['winning_tables'] ?? []) : count($topSnapshot['winners'] ?? []);
                $topSnapshot['game_state'] = $gameState;
                foreach (array_diff($roster, array_column($records, 'openid')) as $oid) {
                    $records[] = ['config_id' => $configId, 'is_rehearsal' => (int)$isRehearsal, 'round_id' => $roundId,
                        'run_instance_id' => $runInstanceId, 'openid' => $oid, 'score' => 0, 'raw_rank_no' => 0,
                        'winner_rank_no' => 0, 'is_winner' => 0, 'final_acked' => 1, 'claim_code' => '', 'prize_name' => ''];
                }
                $roundUpdate['top_snapshot'] = $topSnapshot;
            }
            $txResult = $repo->commitSettlementTransaction($roundId, $runInstanceId, $records, $roundUpdate);
            if (($txResult['code'] ?? '') === 'ALREADY_FINISHED') {
                $freshRound = $repo->findRound($roundId) ?? $round;
                return $this->buildIdempotentFinishedResponse($configId, $isRehearsal, $freshRound, $store);
            }
            if (($txResult['status'] ?? '') !== 'finished') {
                return [
                    'ok' => false,
                    'code' => (string)($txResult['code'] ?? 'DRAW_SETTLE_FAILED'),
                    'status' => (string)($txResult['status'] ?? $status),
                    'round_id' => $roundId,
                ];
            }

            $finalSnapshot = (array)($txResult['top_snapshot'] ?? $topSnapshot);
            $finalRecords = !empty($txResult['records']) ? (array)$txResult['records'] : $records;
            $playerResults = WeddingShakeEngine::buildPlayerResultsMap($finalRecords);
            foreach ($playerResults as $oid => &$pr) {
                if ((int)($pr['is_winner'] ?? 0) === 1 && ($pr['prize_name'] ?? '') === '' && $prizeName !== '') {
                    $pr['prize_name'] = $prizeName;
                }
            }
            unset($pr);

            $winnerOpenids = (array)($txResult['winner_openids'] ?? []);
            $dbRoom = $repo->findRoomState($configId, $isRehearsal);
            $isRoomCurrentRound = ($dbRoom === null || (int)$dbRoom['active_round_id'] === $roundId);
            $authoritativeRev = (int)($txResult['room_state_rev'] ?? ($dbRoom !== null ? (int)$dbRoom['state_rev'] : 1));

            $metaIfAllowed = null;
            if ($isRoomCurrentRound) {
                $existingMeta = $store->getRoomMeta($configId, $isRehearsal) ?? [];
                $metaIfAllowed = array_merge($existingMeta, [
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => $runInstanceId,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                    'game_config' => $gameConfig,
                    'is_untimed' => 1,
                    'duration_sec' => 0,
                    'winner_limit' => $winnerLimit,
                    'allow_repeat_winner' => $allowRepeat ? 1 : 0,
                    'status' => 'finished',
                    'state_rev' => max(1, $authoritativeRev),
                    'joined_count' => (int)($roundUpdate['joined_count'] ?? 0),
                ]);
            }

            $store->setGameState($configId, $isRehearsal, $runInstanceId, $gameState);
            $store->saveFinishedCache(
                $configId,
                $isRehearsal,
                $roundId,
                $runInstanceId,
                $metaIfAllowed,
                $isRoomCurrentRound,
                WeddingShakeEngine::sanitizePublicSnapshot($finalSnapshot),
                $playerResults,
                $winnerOpenids
            );
            WeddingInteractService::setRoomScreenScenePublic($configId, $isRehearsal, 'result');
            if ($v12 && $drawMode === 'blind_box') $finalSnapshot['winners'] = [];
            $enrichedSnap = WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal, $finalSnapshot);

            WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'round_finished', [
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'status' => 'finished',
                'state_rev' => max(1, $authoritativeRev),
                'meta' => $store->getRoomMeta($configId, $isRehearsal),
                'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                'game_config' => $gameConfig,
                'game_state' => $gameState,
                'final_snapshot' => $enrichedSnap,
                'screen_scene' => 'result',
            ], $redis);

            return [
                'ok' => true,
                'code' => 'OK',
                'idempotent' => false,
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'status' => 'finished',
                'state_rev' => max(1, $authoritativeRev),
                'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                'game_config' => $gameConfig,
                'game_state' => $gameState,
                'top_snapshot' => $enrichedSnap,
                'winner_count' => (int)($roundUpdate['winner_count'] ?? 0),
            ];
        } finally {
            $store->releaseLock($lockKey, $lockToken);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleDrawOpenBox(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $nowMs,
        array $payload,
        array $rt
    ): array {
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        /** @var ProductionShakeRoundRepository $repo */
        $repo = $rt['repo'];
        $redis = $rt['redis'] ?? null;

        $round = $this->requireLuckyDrawRound($repo, $configId, $isRehearsal, $roundId);
        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            InteractGameRegistry::GAME_LUCKY_DRAW,
            $round['game_config_json'] ?? ($round['game_config'] ?? null)
        );
        $drawMode = (string)($gameConfig['draw_mode'] ?? 'avatar_galaxy');
        if ($drawMode !== 'blind_box') {
            throw new \RuntimeException('仅盲盒翻牌模式支持翻开礼盒');
        }
        if ((string)($round['status'] ?? '') !== 'finished') {
            throw new \RuntimeException('请先完成开奖抽签后再翻开盲盒');
        }

        $boxCount = max(3, min(16, (int)($gameConfig['box_count'] ?? 9)));
        $boxIndex = isset($payload['box_index']) ? (int)$payload['box_index'] : -1;
        if ($boxIndex < 0 || $boxIndex >= $boxCount) {
            throw new \RuntimeException('盲盒序号超出范围');
        }

        $runInstanceId = (string)($round['run_instance_id'] ?? '');
        $snap = json_decode((string)($round['top_snapshot_json'] ?? ''), true) ?: [];
        $gameState = $snap['game_state'] ?? ($runInstanceId !== '' ? $store->getGameState($configId, $isRehearsal, $runInstanceId) : null) ?? [
            'draw_mode' => 'blind_box',
            'rolling' => false,
            'box_count' => $boxCount,
            'opened_boxes' => [],
        ];

        $openedBoxes = [];
        foreach ((array)($gameState['opened_boxes'] ?? []) as $existingIdx) {
            $n = (int)$existingIdx;
            if ($n >= 0 && $n < $boxCount && !in_array($n, $openedBoxes, true)) {
                $openedBoxes[] = $n;
            }
        }
        if (($gameConfig['rules_version'] ?? 0) === 12) {
            $room = $repo->findRoomState($configId, $isRehearsal);
            if ((int)($room['active_round_id'] ?? 0) !== $roundId) return ['ok' => false, 'code' => 'ROUND_INACTIVE'];
            if (in_array($boxIndex, $openedBoxes, true)) {
                return ['ok' => true, 'code' => 'OK', 'idempotent' => true, 'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId, 'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
                    'box_index' => $boxIndex, 'opened_boxes' => $openedBoxes, 'game_state' => $gameState];
            }
        }
        if (!in_array($boxIndex, $openedBoxes, true)) {
            $openedBoxes[] = $boxIndex;
        }
        $gameState['draw_mode'] = 'blind_box';
        $gameState['rolling'] = false;
        $gameState['box_count'] = $boxCount;
        $gameState['opened_boxes'] = $openedBoxes;
        $gameState['last_opened_box'] = $boxIndex;
        $gameState['updated_at_ms'] = $nowMs;
        if (($gameConfig['rules_version'] ?? 0) === 12) {
            $snap['game_state'] = $gameState;
            $snap['opened_boxes'] = $openedBoxes;
            \app\common\model\wedding\OrderWeddingInteractRound::where('id', $roundId)
                ->where('run_instance_id', $runInstanceId)->update(['top_snapshot_json' => json_encode($snap, JSON_UNESCAPED_UNICODE)]);
        }

        if ($runInstanceId !== '') {
            $store->setGameState($configId, $isRehearsal, $runInstanceId, $gameState);
        }

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'finished',
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'meta' => $meta,
            'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
            'game_config' => $gameConfig,
            'game_event' => 'draw_box_opened',
            'final_snapshot' => WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal,
                $store->getFinishedSnapshot($configId, $isRehearsal, $roundId) ?? []),
            'game_state' => $gameState,
            'box_index' => $boxIndex,
            'opened_boxes' => $openedBoxes,
        ], $redis);

        return [
            'ok' => true,
            'code' => 'OK',
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
            'box_index' => $boxIndex,
            'opened_boxes' => $openedBoxes,
            'game_state' => $gameState,
        ];
    }

    /**
     * @param array<string,mixed> $round
     * @return array<string,mixed>
     */
    private function buildIdempotentFinishedResponse(
        int $configId,
        bool $isRehearsal,
        array $round,
        ShakeStoreInterface $store
    ): array {
        $roundId = (int)$round['id'];
        $runInstanceId = (string)($round['run_instance_id'] ?? '');
        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            InteractGameRegistry::GAME_LUCKY_DRAW,
            $round['game_config_json'] ?? ($round['game_config'] ?? null)
        );
        $topSnapshot = WeddingShakeEngine::visibleDraw($store, $configId, $isRehearsal, (array)($round['top_snapshot'] ?? []));
        $enrichedSnap = WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal, $topSnapshot);
        $gameState = $runInstanceId !== '' ? $store->getGameState($configId, $isRehearsal, $runInstanceId) : null;

        return [
            'ok' => true,
            'code' => 'ALREADY_FINISHED',
            'idempotent' => true,
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'finished',
            'game_type' => InteractGameRegistry::GAME_LUCKY_DRAW,
            'game_config' => $gameConfig,
            'game_state' => $gameState,
            'top_snapshot' => $enrichedSnap,
            'winner_count' => (int)($round['winner_count'] ?? count((array)($enrichedSnap['winners'] ?? []))),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function requireLuckyDrawRound(
        ProductionShakeRoundRepository $repo,
        int $configId,
        bool $isRehearsal,
        int $roundId
    ): array {
        $round = $repo->findRound($roundId);
        if ($round === null
            || (int)$round['config_id'] !== $configId
            || ((int)$round['is_rehearsal'] === 1) !== $isRehearsal
        ) {
            throw new \RuntimeException('抽奖轮次不存在或归属不匹配');
        }
        $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        if ($gameType !== InteractGameRegistry::GAME_LUCKY_DRAW) {
            throw new \RuntimeException('当前轮次不是大屏星河抽奖');
        }
        return $round;
    }

    /**
     * @template T
     * @param array<int,T> $items
     * @return array<int,T>
     */
    private function cryptoShuffle(array $items): array
    {
        $list = array_values($items);
        $count = count($list);
        for ($i = $count - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $list[$i];
            $list[$i] = $list[$j];
            $list[$j] = $tmp;
        }
        return $list;
    }

    /** @param array<string,mixed> $usedClaimCodes */
    private function allocateUniqueClaimCode(array $usedClaimCodes): string
    {
        for ($i = 0; $i < 200; $i++) {
            $code = str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT);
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
}
