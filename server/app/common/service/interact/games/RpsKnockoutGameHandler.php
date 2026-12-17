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
 * G8 全场猜拳大逃杀处理器（逐局淘汰 + 防全灭复活保护 + 自动收敛发码 + 严格零 openid 脱敏投影）。
 */
class RpsKnockoutGameHandler implements InteractGameHandlerInterface
{
    public const VALID_MOVES = ['rock', 'paper', 'scissors'];
    public const CHEER_THROTTLE_MS = 800;
    public const CHEER_PRESETS = [
        '加油冲鸭！',
        '这局稳了！',
        '新人手下留情！',
        '666 太强了！',
        '冠军非你莫属！',
        '新婚快乐，百年好合！',
    ];

    /** @var array<string,int> 无 Redis 连接时内存级 800ms 房间喝彩节流 */
    private static array $localCheerThrottleMs = [];

    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_RPS_KNOCKOUT;
    }

    /**
     * 将服务端内部 game_state 投影为严格脱敏的公开状态（绝不暴露原始 openid 列表或 choices/eliminated_at map）。
     *
     * @param array<string,mixed>|null $rawState
     * @return array<string,mixed>|null
     */
    public static function projectPublicGameState(
        int $configId,
        bool $isRehearsal,
        ?array $rawState,
        ?string $viewerOpenid = null,
        ?callable $guestKeyMapper = null
    ): ?array {
        if ($rawState === null) {
            return null;
        }
        $survivors = array_values(array_map('strval', (array)($rawState['survivors'] ?? [])));
        $choices = is_array($rawState['choices'] ?? null) ? $rawState['choices'] : [];
        $eliminatedAt = is_array($rawState['eliminated_at'] ?? null) ? $rawState['eliminated_at'] : [];
        $subPhase = (string)($rawState['sub_phase'] ?? 'choosing');

        $survivorKeys = [];
        foreach (array_slice($survivors, 0, 30) as $oid) {
            $survivorKeys[] = $guestKeyMapper !== null
                ? (string)$guestKeyMapper($oid)
                : WeddingInteractService::publicGuestKey($configId, $isRehearsal, $oid);
        }

        $public = [
            'sub_round_no' => (int)($rawState['sub_round_no'] ?? 0),
            'sub_phase' => $subPhase,
            'choice_end_ms' => (int)($rawState['choice_end_ms'] ?? 0),
            'initial_count' => (int)($rawState['initial_count'] ?? count($survivors)),
            'survivor_count' => count($survivors),
            'choice_count' => count($choices),
            'survivor_keys' => $survivorKeys,
            'host_move' => (string)($rawState['host_move'] ?? ''),
            'host_move_locked' => trim((string)($rawState['pending_host_move'] ?? '')) !== '',
            'last_result' => is_array($rawState['last_result'] ?? null) ? $rawState['last_result'] : null,
            'revived_count' => (int)($rawState['revived_count'] ?? 0),
            'history' => is_array($rawState['history'] ?? null) ? array_values($rawState['history']) : [],
        ];

        if ($viewerOpenid !== null && $viewerOpenid !== '') {
            $inSurvivors = in_array($viewerOpenid, $survivors, true);
            $wasEliminated = isset($eliminatedAt[$viewerOpenid]);
            if ($inSurvivors) {
                $myStatus = $subPhase === 'finished' ? 'champion' : 'survivor';
            } elseif ($wasEliminated) {
                $myStatus = 'eliminated';
            } else {
                $myStatus = 'spectator';
            }
            $public['my_status'] = $myStatus;
            $public['my_move'] = (string)($choices[$viewerOpenid] ?? '');
            $public['my_eliminated_at'] = $wasEliminated ? (int)$eliminatedAt[$viewerOpenid] : 0;
        }

        return $public;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $openid = trim((string)($ctx['openid'] ?? ''));
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        $redis = $rt['redis'] ?? null;

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        $roundId = (int)($payload['round_id'] ?? ($ctx['round_id'] ?? ($meta['active_round_id'] ?? 0)));
        $runInstanceId = trim((string)($payload['run_instance_id'] ?? ($ctx['run_instance_id'] ?? ($meta['active_run_instance_id'] ?? ''))));

        if ($action === 'rps_cheer') {
            $phraseIdx = (int)($payload['phrase_index'] ?? 0);
            if ($phraseIdx < 0 || $phraseIdx >= count(self::CHEER_PRESETS)) {
                $phraseIdx = 0;
            }
            $phrase = self::CHEER_PRESETS[$phraseIdx];
            $broadcasted = false;
            if ($this->tryAcquireCheerThrottle($configId, $isRehearsal, $nowMs, $redis)) {
                $profiles = $store->getGuestProfiles($configId, $isRehearsal, [$openid]);
                $prof = $profiles[$openid] ?? [];
                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'game_type' => $this->getGameType(),
                    'game_event' => 'rps_cheer',
                    'cheer' => [
                        'guest_key' => (string)($prof['guest_key'] ?? WeddingInteractService::publicGuestKey($configId, $isRehearsal, $openid)),
                        'display_nickname' => (string)($prof['display_nickname'] ?? '幸运宾客'),
                        'display_avatar' => (string)($prof['display_avatar'] ?? ''),
                        'phrase' => $phrase,
                        'phrase_index' => $phraseIdx,
                    ],
                ], $redis);
                $broadcasted = true;
            }
            return [
                'ok' => true,
                'accepted' => true,
                'code' => 'OK',
                'game_type' => $this->getGameType(),
                'phrase' => $phrase,
                'broadcasted' => $broadcasted,
                'server_now_ms' => $nowMs,
            ];
        }

        if ($action === 'rps_predict') {
            $state = $store->getGameState($configId, $isRehearsal, $runInstanceId);
            $move = (string)($payload['move'] ?? '');
            if (!in_array($move, self::VALID_MOVES, true) || ($state['sub_phase'] ?? '') !== 'choosing'
                || $nowMs >= $state['choice_end_ms'] || in_array($openid, $state['survivors'], true)
                || (int)($payload['sub_round_no'] ?? 0) !== (int)$state['sub_round_no']) {
                return ['accepted' => false, 'code' => 'NOT_CHOOSING'];
            }
            $key = $runInstanceId . ':predict:' . $state['sub_round_no'];
            $store->setPlayerDetail($configId, $isRehearsal, $key, $openid, ['move' => $move], true);
            return ['accepted' => true, 'move' => $store->playerDetail($configId, $isRehearsal, $key, $openid)['move']];
        }
        if ($action !== 'rps_choice') {
            throw new \RuntimeException('猜拳大逃杀不支持的宾客动作: ' . $action);
        }

        $move = strtolower(trim((string)($payload['move'] ?? '')));
        if (!in_array($move, self::VALID_MOVES, true)) {
            throw new \RuntimeException('无效的猜拳出招，仅支持 rock / paper / scissors');
        }

        if ($runInstanceId === '') {
            return [
                'accepted' => false,
                'code' => 'ROUND_INACTIVE',
                'game_type' => $this->getGameType(),
                'server_now_ms' => $nowMs,
            ];
        }

        $lockKey = 'la:wshake:' . $configId . ':rps_state:' . $roundId;
        $lockToken = $store->acquireLock($lockKey, 3);
        if (!$lockToken) return ['accepted' => false, 'code' => 'BUSY'];
        try {
            $state = $store->getGameState($configId, $isRehearsal, $runInstanceId);
            if ($state === null || (string)($state['sub_phase'] ?? '') !== 'choosing') {
                return [
                    'accepted' => false,
                    'code' => 'NOT_CHOOSING',
                    'sub_phase' => (string)($state['sub_phase'] ?? 'waiting'),
                    'game_type' => $this->getGameType(),
                    'server_now_ms' => $nowMs,
                ];
            }
            $survivors = array_values(array_map('strval', (array)($state['survivors'] ?? [])));
            if (!in_array($openid, $survivors, true)) {
                return [
                    'accepted' => false,
                    'code' => 'ALREADY_ELIMINATED',
                    'sub_round_no' => (int)($state['sub_round_no'] ?? 0),
                    'game_type' => $this->getGameType(),
                    'server_now_ms' => $nowMs,
                ];
            }

            if (!isset($state['choices']) || !is_array($state['choices'])) {
                $state['choices'] = [];
            }
            if (!isset($state['last_moves']) || !is_array($state['last_moves'])) {
                $state['last_moves'] = [];
            }
            if (($meta['game_config']['rules_version'] ?? 0) === 12) {
                if ($nowMs >= $state['choice_end_ms'] || (int)($payload['sub_round_no'] ?? 0) !== $state['sub_round_no']) {
                    return ['accepted' => false, 'code' => 'NOT_CHOOSING'];
                }
                $move = $state['choices'][$openid] ?? $move;
            }
            $state['choices'][$openid] = $move;
            $state['last_moves'][$openid] = $move;
            $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);

            return [
                'accepted' => true,
                'code' => 'OK',
                'game_type' => $this->getGameType(),
                'move' => $move,
                'sub_round_no' => (int)($state['sub_round_no'] ?? 0),
                'choice_end_ms' => (int)($state['choice_end_ms'] ?? 0),
                'choice_count' => count($state['choices']),
                'server_now_ms' => $nowMs,
            ];
        } finally {
            if ($lockToken !== null) {
                $store->releaseLock($lockKey, $lockToken);
            }
        }
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $roundId = (int)($ctx['round_id'] ?? 0);
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();

        if ($configId <= 0 || $roundId <= 0) {
            throw new \RuntimeException('缺少猜拳大逃杀房间或轮次参数');
        }

        switch ($action) {
            case 'rps_start':
            case 'rps_next_sub':
                $key = 'la:wshake:' . $configId . ':rps_state:' . $roundId;
                $lock = $rt['store']->acquireLock($key, 8);
                if (!$lock) return ['ok' => false, 'code' => 'BUSY'];
                try {
                    return $this->handleStartOrNextSub($configId, $isRehearsal, $roundId, $nowMs, $action, $payload, $rt);
                } finally {
                    $rt['store']->releaseLock($key, $lock);
                }
            case 'rps_host_move':
                return $this->handleHostMove($configId, $isRehearsal, $roundId, $nowMs, $payload, $rt);
            default:
                throw new \RuntimeException('猜拳大逃杀不支持的控场动作: ' . $action);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleStartOrNextSub(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $nowMs,
        string $action,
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

        $round = $this->requireRpsRound($repo, $configId, $isRehearsal, $roundId);
        $status = (string)($round['status'] ?? 'waiting');
        if (in_array($status, ['finished', 'cancelled'], true)) {
            throw new \RuntimeException('该猜拳轮次已结束，请切换或新建轮次');
        }

        $gameConfig = InteractGameRegistry::decodeRoundConfig(
            InteractGameRegistry::GAME_RPS_KNOCKOUT,
            $round['game_config_json'] ?? ($round['game_config'] ?? null)
        );
        $choiceSec = max(5, min(15, (int)($gameConfig['choice_sec'] ?? 8)));

        $freshStart = false;
        if (in_array($status, ['waiting', 'anomaly'], true)) {
            $guests = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $isRehearsal ? 1 : 0)
                ->order('seq_no', 'asc')
                ->select();
            $initialSurvivors = [];
            foreach ($guests as $g) {
                $oid = trim((string)$g->openid);
                if ($oid !== '' && !in_array($oid, $initialSurvivors, true)) {
                    $initialSurvivors[] = $oid;
                }
            }
            if (empty($initialSurvivors)) {
                throw new \RuntimeException('暂无入场宾客，无法开启猜拳大逃杀');
            }

            $expectedRev = (int)($payload['expected_state_rev'] ?? 0);
            $startRes = $engine->startRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
            if (empty($startRes['ok'])) {
                return $startRes;
            }
            $round = $repo->findRound($roundId) ?? $round;
            WeddingInteractService::setRoomScreenScenePublic($configId, $isRehearsal, 'race');
            $freshStart = true;
        }

        $runInstanceId = (string)($round['run_instance_id'] ?? '');
        if ($runInstanceId === '') {
            throw new \RuntimeException('猜拳大逃杀缺少运行实例 ID');
        }

        $state = $store->getGameState($configId, $isRehearsal, $runInstanceId);
        if ($freshStart || $state === null) {
            if (($gameConfig['rules_version'] ?? 0) === 12) {
                $initialSurvivors = $store->roster($configId, $isRehearsal, $runInstanceId);
                if (!$initialSurvivors) throw new \RuntimeException('本轮尚无人报名');
            }
            if (!isset($initialSurvivors)) {
                $guests = OrderWeddingInteractGuest::where('config_id', $configId)
                    ->where('is_rehearsal', $isRehearsal ? 1 : 0)
                    ->order('seq_no', 'asc')
                    ->select();
                $initialSurvivors = [];
                foreach ($guests as $g) {
                    $oid = trim((string)$g->openid);
                    if ($oid !== '' && !in_array($oid, $initialSurvivors, true)) {
                        $initialSurvivors[] = $oid;
                    }
                }
                if (empty($initialSurvivors)) {
                    throw new \RuntimeException('暂无入场宾客，无法开启猜拳大逃杀');
                }
            }
            $state = [
                'sub_round_no' => 1,
                'sub_phase' => 'choosing',
                'choice_end_ms' => $nowMs + $choiceSec * 1000,
                'survivors' => $initialSurvivors,
                'initial_count' => count($initialSurvivors),
                'choices' => [],
                'eliminated_at' => [],
                'last_moves' => [],
                'host_move' => '',
                'pending_host_move' => '',
                'last_result' => null,
                'revived_count' => 0,
                'history' => [],
            ];
        } else {
            if ((string)($state['sub_phase'] ?? '') === 'finished') {
                throw new \RuntimeException('猜拳大逃杀已决出最终胜者');
            }
            if ($action === 'rps_start' || (string)($state['sub_phase'] ?? '') === 'choosing') {
                $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);
                return [
                    'ok' => true,
                    'code' => 'OK',
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'running',
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_state' => $publicState,
                ];
            }
            $state['sub_round_no'] = (int)($state['sub_round_no'] ?? 0) + 1;
            $state['sub_phase'] = 'choosing';
            $state['choice_end_ms'] = $nowMs + $choiceSec * 1000;
            $state['choices'] = [];
            $state['host_move'] = '';
            $state['pending_host_move'] = '';
        }

        $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);
        $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);
        $meta = $store->getRoomMeta($configId, $isRehearsal);

        WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'running',
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'meta' => $meta,
            'game_type' => $this->getGameType(),
            'game_config' => $gameConfig,
            'game_event' => 'rps_sub_started',
            'game_state' => $publicState,
            'sub_state' => $publicState,
            'screen_scene' => 'race',
        ], $redis);

        return [
            'ok' => true,
            'code' => 'OK',
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'status' => 'running',
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'game_type' => $this->getGameType(),
            'game_config' => $gameConfig,
            'game_state' => $publicState,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleHostMove(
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

        $lockKey = 'la:wshake:' . $configId . ':rps_state:' . $roundId;
        $lockToken = $store->acquireLock($lockKey, 10);
        if ($lockToken === null) {
            return [
                'ok' => false,
                'code' => 'RPS_MOVE_BUSY',
                'round_id' => $roundId,
            ];
        }

        try {
            $round = $this->requireRpsRound($repo, $configId, $isRehearsal, $roundId);
            $status = (string)($round['status'] ?? 'waiting');
            $runInstanceId = (string)($round['run_instance_id'] ?? '');
            $gameConfig = InteractGameRegistry::decodeRoundConfig(
                InteractGameRegistry::GAME_RPS_KNOCKOUT,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            );

            if ($status === 'finished') {
                $snap = WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal, (array)($round['top_snapshot'] ?? []));
                $rawState = $runInstanceId !== '' ? $store->getGameState($configId, $isRehearsal, $runInstanceId) : null;
                return [
                    'ok' => true,
                    'code' => 'ALREADY_FINISHED',
                    'idempotent' => true,
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'finished',
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_state' => self::projectPublicGameState($configId, $isRehearsal, $rawState),
                    'top_snapshot' => $snap,
                ];
            }
            if ($status === 'cancelled' || $runInstanceId === '') {
                throw new \RuntimeException('请先开启猜拳大逃杀小局');
            }

            $state = $store->getGameState($configId, $isRehearsal, $runInstanceId);
            if ($state === null) {
                throw new \RuntimeException('请先开启猜拳大逃杀小局');
            }
            if (isset($payload['sub_round_no']) && (int)$payload['sub_round_no'] > 0 && (int)$payload['sub_round_no'] !== (int)($state['sub_round_no'] ?? 0)) {
                return ['ok' => false, 'code' => 'STALE_INSTANCE'];
            }
            $subPhase = (string)($state['sub_phase'] ?? '');
            $isAutoReveal = !empty($payload['auto_reveal']);
            if ($subPhase === 'revealing') {
                if ($isAutoReveal) {
                    return [
                        'ok' => true,
                        'code' => 'ALREADY_REVEALED',
                        'idempotent' => true,
                        'round_id' => $roundId,
                        'run_instance_id' => $runInstanceId,
                        'status' => 'running',
                        'host_move' => (string)($state['host_move'] ?? ''),
                        'game_type' => $this->getGameType(),
                        'game_state' => self::projectPublicGameState($configId, $isRehearsal, $state),
                    ];
                }
                throw new \RuntimeException('当前小局已开牌，请开启下一小局');
            }
            if (!in_array($subPhase, ['choosing', 'awaiting_host'], true)) {
                throw new \RuntimeException('当前小局已开牌，请开启下一小局');
            }

            $choiceEndMs = (int)($state['choice_end_ms'] ?? 0);
            $auto = ($gameConfig['rules_version'] ?? 0) === 12 && ($gameConfig['host_mode'] ?? '') === 'auto_random';
            $isChoosingWindow = $subPhase === 'choosing' && $choiceEndMs > 0 && $nowMs < $choiceEndMs;
            if ($isChoosingWindow) {
                if ($auto) {
                    return [
                        'ok' => false,
                        'code' => 'STILL_CHOOSING',
                        'choice_end_ms' => $choiceEndMs,
                        'remaining_ms' => max(0, $choiceEndMs - $nowMs),
                    ];
                }
                $pendingRaw = strtolower(trim((string)($payload['move'] ?? 'random')));
                if ($pendingRaw === '') {
                    $pendingRaw = 'random';
                }
                if ($pendingRaw !== 'random' && !in_array($pendingRaw, self::VALID_MOVES, true)) {
                    throw new \RuntimeException('无效的主持人出招: ' . $pendingRaw);
                }
                $state['pending_host_move'] = $pendingRaw;
                $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);
                $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);
                $meta = $store->getRoomMeta($configId, $isRehearsal);
                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'running',
                    'state_rev' => (int)($meta['state_rev'] ?? 0),
                    'meta' => $meta,
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_event' => 'rps_host_locked',
                    'game_state' => $publicState,
                    'sub_state' => $publicState,
                ], $redis);

                return [
                    'ok' => true,
                    'code' => 'HOST_MOVE_LOCKED',
                    'deferred' => true,
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'running',
                    'pending_host_move' => $pendingRaw,
                    'choice_end_ms' => $choiceEndMs,
                    'remaining_ms' => max(0, $choiceEndMs - $nowMs),
                    'game_type' => $this->getGameType(),
                    'game_state' => $publicState,
                ];
            }

            $lockedMove = strtolower(trim((string)($state['pending_host_move'] ?? '')));
            if ($auto) {
                $rawMove = 'random';
            } elseif ($isAutoReveal) {
                if ($lockedMove === '') {
                    return ['ok' => false, 'code' => 'AWAITING_HOST_MOVE'];
                }
                $rawMove = $lockedMove;
            } else {
                $passedMove = strtolower(trim((string)($payload['move'] ?? '')));
                $rawMove = $passedMove !== '' ? $passedMove : ($lockedMove !== '' ? $lockedMove : 'random');
            }
            if ($rawMove === 'random' || $rawMove === '') {
                $hostMove = self::VALID_MOVES[random_int(0, 2)];
            } elseif (in_array($rawMove, self::VALID_MOVES, true)) {
                $hostMove = $rawMove;
            } else {
                throw new \RuntimeException('无效的主持人出招: ' . $rawMove);
            }
            $state['pending_host_move'] = '';

            $advanceRule = (string)($gameConfig['advance_rule'] ?? 'win_or_draw');
            $maxSubRounds = max(2, min(15, (int)($gameConfig['max_sub_rounds'] ?? 8)));
            $winnerLimit = max(1, min(20, (int)($round['winner_limit'] ?? 3)));
            $allowRepeat = (int)($round['allow_repeat_winner'] ?? 0) === 1;
            $prizeName = (string)($round['prize_name'] ?? '');

            $subRoundNo = max(1, (int)($state['sub_round_no'] ?? 1));
            $prevSurvivors = array_values(array_map('strval', (array)($state['survivors'] ?? [])));
            $choices = is_array($state['choices'] ?? null) ? $state['choices'] : [];
            $eliminatedAt = is_array($state['eliminated_at'] ?? null) ? $state['eliminated_at'] : [];
            $lastMoves = is_array($state['last_moves'] ?? null) ? $state['last_moves'] : [];

            $counts = ['rock' => 0, 'paper' => 0, 'scissors' => 0, 'timeout' => 0];
            $nextSurvivors = [];
            $eliminatedThisSub = [];

            foreach ($prevSurvivors as $oid) {
                $choice = isset($choices[$oid]) ? strtolower((string)$choices[$oid]) : '';
                if (!in_array($choice, self::VALID_MOVES, true)) {
                    $counts['timeout']++;
                    $eliminatedThisSub[] = $oid;
                    continue;
                }
                $counts[$choice]++;
                $lastMoves[$oid] = $choice;
                $survived = $advanceRule === 'win_only'
                    ? self::beats($choice, $hostMove)
                    : ($choice === $hostMove || self::beats($choice, $hostMove));
                if ($survived) {
                    $nextSurvivors[] = $oid;
                } else {
                    $eliminatedThisSub[] = $oid;
                }
            }

            // 防全灭复活保护：若本局计算后晋级人数为 0 且局前幸存人数 > 0，保留原 survivors 不变！
            if (empty($nextSurvivors) && !empty($prevSurvivors)
                && ($gameConfig['rules_version'] ?? 0) === 12 && $subRoundNo >= $maxSubRounds) {
                // 最后一局全灭时，复活本局开场阵容，并直接按局数上限结算。
                $nextSurvivors = $prevSurvivors;
                $eliminatedThisSub = [];
                $state['revived_count'] = (int)($state['revived_count'] ?? 0) + 1;
                $revivedAtLimit = true;
            }
            if (empty($nextSurvivors) && !empty($prevSurvivors)) {
                $state['revived_count'] = (int)($state['revived_count'] ?? 0) + 1;
                $state['sub_phase'] = 'revealing';
                $state['host_move'] = $hostMove;
                $state['last_moves'] = $lastMoves;
                $lastResult = [
                    'sub_round_no' => $subRoundNo,
                    'host_move' => $hostMove,
                    'revived' => true,
                    'prev_survivor_count' => count($prevSurvivors),
                    'survivor_count' => count($prevSurvivors),
                    'eliminated_count' => 0,
                    'move_counts' => $counts,
                ];
                $state['last_result'] = $lastResult;
                $state['history'][] = $lastResult;
                $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);

                $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);
                $meta = $store->getRoomMeta($configId, $isRehearsal);
                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'running',
                    'state_rev' => (int)($meta['state_rev'] ?? 0),
                    'meta' => $meta,
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_event' => 'rps_revived',
                    'game_state' => $publicState,
                    'sub_state' => $publicState,
                ], $redis);

                return [
                    'ok' => true,
                    'code' => 'OK',
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'running',
                    'revived' => true,
                    'host_move' => $hostMove,
                    'game_type' => $this->getGameType(),
                    'game_state' => $publicState,
                ];
            }

            // 正常淘汰更新
            foreach ($eliminatedThisSub as $eOid) {
                $eliminatedAt[$eOid] = $subRoundNo;
            }
            $state['survivors'] = $nextSurvivors;
            $state['eliminated_at'] = $eliminatedAt;
            $state['last_moves'] = $lastMoves;
            $state['host_move'] = $hostMove;
            $lastResult = [
                'sub_round_no' => $subRoundNo,
                'host_move' => $hostMove,
                'revived' => $revivedAtLimit ?? false,
                'prev_survivor_count' => count($prevSurvivors),
                'survivor_count' => count($nextSurvivors),
                'eliminated_count' => count($eliminatedThisSub),
                'move_counts' => $counts,
            ];
            $state['last_result'] = $lastResult;
            $state['history'][] = $lastResult;

            // 判断终局收敛：幸存者 <= winner_limit 或达到最大局数 -> 自动结算发 4 位领奖码
            if (count($nextSurvivors) <= $winnerLimit || $subRoundNo >= $maxSubRounds) {
                $historicalWinners = $allowRepeat
                    ? []
                    : array_flip($repo->getHistoricalWinnerOpenids($configId, $isRehearsal));

                $freshPool = [];
                $repeatPool = [];
                foreach ($nextSurvivors as $sOid) {
                    if (!$allowRepeat && isset($historicalWinners[$sOid])) {
                        $repeatPool[] = $sOid;
                    } else {
                        $freshPool[] = $sOid;
                    }
                }
                $pickLimit = min($winnerLimit, count($nextSurvivors));
                $orderedPool = ($gameConfig['rules_version'] ?? 0) === 12
                    ? $this->cryptoShuffle($freshPool)
                    : array_merge($this->cryptoShuffle($freshPool), $this->cryptoShuffle($repeatPool));
                $winnerOpenids = array_values(array_slice($orderedPool, 0, $pickLimit));

                $usedClaimCodes = array_flip($repo->getUsedClaimCodes($configId, $isRehearsal));
                $winnerRankMap = [];
                $claimCodeMap = [];
                foreach ($winnerOpenids as $idx => $wOid) {
                    $winnerRankMap[$wOid] = $idx + 1;
                    $code = $this->allocateUniqueClaimCode($usedClaimCodes);
                    $usedClaimCodes[$code] = true;
                    $claimCodeMap[$wOid] = $code;
                }

                // 汇总全部参赛者并按存活局数排序生成成绩单
                $allParticipants = array_values(array_unique(array_merge($nextSurvivors, array_keys($eliminatedAt))));
                usort($allParticipants, static function (string $a, string $b) use ($winnerRankMap, $nextSurvivors, $eliminatedAt, $subRoundNo): int {
                    $aWin = $winnerRankMap[$a] ?? 9999;
                    $bWin = $winnerRankMap[$b] ?? 9999;
                    if ($aWin !== $bWin) {
                        return $aWin <=> $bWin;
                    }
                    $aSurv = in_array($a, $nextSurvivors, true) ? $subRoundNo + 1 : ((int)($eliminatedAt[$a] ?? 1) - 1);
                    $bSurv = in_array($b, $nextSurvivors, true) ? $subRoundNo + 1 : ((int)($eliminatedAt[$b] ?? 1) - 1);
                    if ($aSurv !== $bSurv) {
                        return $bSurv <=> $aSurv;
                    }
                    return strcmp($a, $b);
                });

                $records = [];
                $winnersList = [];
                foreach ($allParticipants as $idx => $oid) {
                    $rawRank = $idx + 1;
                    $isWinner = isset($winnerRankMap[$oid]);
                    $isSurvivor = in_array($oid, $nextSurvivors, true);
                    $survivedRounds = $isSurvivor ? $subRoundNo : max(0, (int)($eliminatedAt[$oid] ?? 1) - 1);
                    $score = $isWinner
                        ? (($subRoundNo + 1) * 100)
                        : max(1, $survivedRounds * 100);
                    $detail = [
                        'survived_rounds' => $survivedRounds,
                        'last_move' => (string)($lastMoves[$oid] ?? ''),
                        'status' => $isWinner ? 'champion' : 'eliminated',
                    ];
                    $detailJson = (string)json_encode($detail, JSON_UNESCAPED_UNICODE);

                    $records[] = [
                        'config_id' => $configId,
                        'is_rehearsal' => $isRehearsal ? 1 : 0,
                        'round_id' => $roundId,
                        'run_instance_id' => $runInstanceId,
                        'openid' => $oid,
                        'score' => $score,
                        'raw_rank_no' => $rawRank,
                        'winner_rank_no' => $isWinner ? $winnerRankMap[$oid] : 0,
                        'is_winner' => $isWinner ? 1 : 0,
                        'is_tie_break_won' => 0,
                        'final_acked' => 1,
                        'prize_name' => $isWinner ? $prizeName : '',
                        'claim_code' => $isWinner ? $claimCodeMap[$oid] : '',
                        'active_claim_key' => $isWinner ? $claimCodeMap[$oid] : null,
                        'prize_status' => 0,
                        'detail' => $detail,
                        'detail_json' => $detailJson,
                    ];

                    if ($isWinner) {
                        $winnersList[] = [
                            'openid' => $oid,
                            'score' => $score,
                            'raw_rank_no' => $rawRank,
                            'winner_rank_no' => $winnerRankMap[$oid],
                            'is_tie_break_won' => 0,
                            'prize_name' => $prizeName,
                            'detail' => $detail,
                        ];
                    }
                }
                usort($winnersList, static fn (array $a, array $b): int => $a['winner_rank_no'] <=> $b['winner_rank_no']);

                $topSnapshot = [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'sub_rounds_played' => $subRoundNo,
                    'revived_count' => (int)($state['revived_count'] ?? 0),
                    'roster_count' => count($allParticipants),
                    'active_shaker_count' => ($gameConfig['rules_version'] ?? 0) === 12 ? count($lastMoves) : count($allParticipants),
                    'final_ack_count' => count($allParticipants),
                    'winner_count' => count($winnersList),
                    'winners' => $winnersList,
                    'tie_break' => [],
                ];

                $roundUpdate = [
                    'status' => 'finished',
                    'joined_count' => count($allParticipants),
                    'participant_count' => count($allParticipants),
                    'active_shaker_count' => ($gameConfig['rules_version'] ?? 0) === 12 ? count($lastMoves) : count($allParticipants),
                    'final_ack_count' => count($allParticipants),
                    'eligible_count' => count($nextSurvivors),
                    'winner_count' => count($winnersList),
                    'tie_break' => [],
                    'top_snapshot' => $topSnapshot,
                ];

                $txResult = $repo->commitSettlementTransaction($roundId, $runInstanceId, $records, $roundUpdate);
                if (($txResult['status'] ?? '') !== 'finished') {
                    return [
                        'ok' => false,
                        'code' => (string)($txResult['code'] ?? 'RPS_SETTLE_FAILED'),
                        'status' => (string)($txResult['status'] ?? $status),
                        'round_id' => $roundId,
                    ];
                }

                $state['sub_phase'] = 'finished';
                $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);
                $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);

                $finalRecords = !empty($txResult['records']) ? (array)$txResult['records'] : $records;
                $playerResults = WeddingShakeEngine::buildPlayerResultsMap($finalRecords);
                foreach ($playerResults as $oid => &$pr) {
                    if ((int)($pr['is_winner'] ?? 0) === 1 && ($pr['prize_name'] ?? '') === '' && $prizeName !== '') {
                        $pr['prize_name'] = $prizeName;
                    }
                }
                unset($pr);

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
                        'game_type' => $this->getGameType(),
                        'game_config' => $gameConfig,
                        'is_untimed' => 1,
                        'duration_sec' => 0,
                        'winner_limit' => $winnerLimit,
                        'allow_repeat_winner' => $allowRepeat ? 1 : 0,
                        'status' => 'finished',
                        'state_rev' => max(1, $authoritativeRev),
                        'joined_count' => count($allParticipants),
                    ]);
                }

                $store->saveFinishedCache(
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runInstanceId,
                    $metaIfAllowed,
                    $isRoomCurrentRound,
                    WeddingShakeEngine::sanitizePublicSnapshot($topSnapshot),
                    $playerResults,
                    $winnerOpenids
                );

                WeddingInteractService::setRoomScreenScenePublic($configId, $isRehearsal, 'result');
                $enrichedSnap = WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal, $topSnapshot);

                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'round_finished', [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'finished',
                    'state_rev' => max(1, $authoritativeRev),
                    'meta' => $store->getRoomMeta($configId, $isRehearsal),
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_state' => $publicState,
                    'sub_state' => $publicState,
                    'final_snapshot' => $enrichedSnap,
                    'screen_scene' => 'result',
                ], $redis);

                return [
                    'ok' => true,
                    'code' => 'OK',
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'status' => 'finished',
                    'revived' => false,
                    'host_move' => $hostMove,
                    'state_rev' => max(1, $authoritativeRev),
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'game_state' => $publicState,
                    'top_snapshot' => $enrichedSnap,
                    'winner_count' => count($winnersList),
                ];
            }

            // 未达终局条件 -> 进入 revealing 等待主持人开下一小局
            $state['sub_phase'] = 'revealing';
            $store->setGameState($configId, $isRehearsal, $runInstanceId, $state);
            $publicState = self::projectPublicGameState($configId, $isRehearsal, $state);
            $meta = $store->getRoomMeta($configId, $isRehearsal);

            WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'status' => 'running',
                'state_rev' => (int)($meta['state_rev'] ?? 0),
                'meta' => $meta,
                'game_type' => $this->getGameType(),
                'game_config' => $gameConfig,
                'game_event' => 'rps_sub_revealed',
                'game_state' => $publicState,
                'sub_state' => $publicState,
            ], $redis);

            return [
                'ok' => true,
                'code' => 'OK',
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'status' => 'running',
                'revived' => false,
                'host_move' => $hostMove,
                'game_type' => $this->getGameType(),
                'game_state' => $publicState,
            ];
        } finally {
            $store->releaseLock($lockKey, $lockToken);
        }
    }

    private static function beats(string $playerMove, string $hostMove): bool
    {
        return ($playerMove === 'rock' && $hostMove === 'scissors')
            || ($playerMove === 'scissors' && $hostMove === 'paper')
            || ($playerMove === 'paper' && $hostMove === 'rock');
    }

    /**
     * @return array<string,mixed>
     */
    private function requireRpsRound(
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
            throw new \RuntimeException('猜拳轮次不存在或归属不匹配');
        }
        $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        if ($gameType !== InteractGameRegistry::GAME_RPS_KNOCKOUT) {
            throw new \RuntimeException('当前轮次不是全场猜拳大逃杀');
        }
        return $round;
    }

    private function tryAcquireCheerThrottle(int $configId, bool $isRehearsal, int $nowMs, ?\Redis $redis): bool
    {
        $roomKey = $configId . ':' . ($isRehearsal ? '1' : '0');
        if ($redis instanceof \Redis) {
            try {
                $key = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':rps_cheer_throttle';
                return (bool)$redis->set($key, '1', ['nx', 'px' => self::CHEER_THROTTLE_MS]);
            } catch (\Throwable $e) {
                // 回退进程内节流
            }
        }
        $last = self::$localCheerThrottleMs[$roomKey] ?? 0;
        if (($nowMs - $last) < self::CHEER_THROTTLE_MS) {
            return false;
        }
        self::$localCheerThrottleMs[$roomKey] = $nowMs;
        return true;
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
