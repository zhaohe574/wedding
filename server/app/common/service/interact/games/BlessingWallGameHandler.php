<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

use app\common\model\ContentMediaCheckTask;
use app\common\model\wedding\OrderWeddingInteractBlessing;
use app\common\model\wedding\OrderWeddingInteractGuest;
use app\common\service\MediaCheckService;
use app\common\service\WechatSecurityService;
use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\ProductionShakeRoundRepository;
use app\common\service\interact\ShakeStoreInterface;
use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\WeddingShakeEngine;

/**
 * G7 浪漫祝福弹幕墙处理器（防刷屏冷却 + 文本安全零社死 + 照片先 pending 异步图审 + 控场即时隐藏 + 弹幕抓锦鲤）。
 */
class BlessingWallGameHandler implements InteractGameHandlerInterface
{
    /** @var callable|null 测试注入自定义文本审核器 */
    private static $textModerationOverride = null;
    /** @var callable|null 测试注入自定义图片异步送审器 */
    private static $mediaSubmitOverride = null;
    /** @var array<string,int> 无 Redis 连接时单人发送冷却截止时间戳（ms） */
    private static array $localCooldownUntilMs = [];

    public static function setTextModerationOverride(?callable $fn): void
    {
        self::$textModerationOverride = $fn;
    }

    public static function setMediaSubmitOverride(?callable $fn): void
    {
        self::$mediaSubmitOverride = $fn;
    }

    public static function resetCooldowns(): void
    {
        self::$localCooldownUntilMs = [];
    }

    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_BLESSING_WALL;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        if ($action !== 'blessing_send') {
            throw new \RuntimeException('祝福弹幕墙不支持的宾客动作: ' . $action);
        }

        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $openid = trim((string)($ctx['openid'] ?? ''));
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        /** @var ProductionShakeRoundRepository $repo */
        $repo = $rt['repo'];
        $redis = $rt['redis'] ?? null;

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        $roundId = (int)($payload['round_id'] ?? ($ctx['round_id'] ?? ($meta['active_round_id'] ?? 0)));
        $round = $roundId > 0 ? $repo->findRound($roundId) : null;
        $gameConfig = $round !== null
            ? InteractGameRegistry::decodeRoundConfig(
                InteractGameRegistry::GAME_BLESSING_WALL,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            )
            : InteractGameRegistry::decodeRoundConfig(InteractGameRegistry::GAME_BLESSING_WALL, $meta['game_config'] ?? null);

        if (($gameConfig['rules_version'] ?? 0) === 12 && (
            $roundId !== (int)($meta['active_round_id'] ?? 0) || empty($meta['active_run_instance_id'])
            || !$store->getPlayerRunState($configId, $isRehearsal, $meta['active_run_instance_id'], $openid)['in_roster']
        )) return ['accepted' => false, 'code' => 'NOT_IN_ROSTER'];

        $cooldownSec = max(2, min(30, (int)($gameConfig['cooldown_sec'] ?? 5)));
        $allowPhoto = !empty($gameConfig['allow_photo']);
        $presets = is_array($gameConfig['preset_blessings'] ?? null)
            ? $gameConfig['preset_blessings']
            : InteractGameRegistry::DEFAULT_BLESSING_PRESETS;

        // 1. 单人发送冷却防刷屏
        $remainSec = $this->checkCooldown($configId, $isRehearsal, $openid, $cooldownSec, $nowMs, $redis);
        if ($remainSec > 0) {
            return [
                'ok' => false,
                'accepted' => false,
                'code' => 'COOLDOWN',
                'retry_after_sec' => $remainSec,
                'message' => "发送太快啦，请 {$remainSec} 秒后再发祝福",
                'server_now_ms' => $nowMs,
            ];
        }

        // 2. 校验祝福正文与合影路径
        $rawImageUrl = trim((string)($payload['image_url'] ?? ''));
        $imageUrl = '';
        if ($allowPhoto && $rawImageUrl !== '') {
            if (str_contains($rawImageUrl, '..')) {
                throw new \RuntimeException('图片路径不合法');
            }
            $imageUrl = mb_substr($rawImageUrl, 0, 255);
        }

        $content = trim((string)($payload['content'] ?? ''));
        if ($content === '' && $imageUrl !== '') {
            $content = '祝新人新婚快乐，百年好合！';
        }
        $contentLen = mb_strlen($content, 'UTF-8');
        if ($contentLen < 1 || $contentLen > 100) {
            throw new \RuntimeException('祝福内容长度需在 1~100 字之间');
        }

        $styleType = strtolower(trim((string)($payload['style_type'] ?? ($imageUrl !== '' ? 'photo' : 'normal'))));
        if (!in_array($styleType, ['normal', 'highlight', 'photo'], true)) {
            $styleType = $imageUrl !== '' ? 'photo' : 'normal';
        }
        if ($imageUrl !== '') {
            $styleType = 'photo';
        }

        $guest = OrderWeddingInteractGuest::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('openid', $openid)
            ->find();
        $guestId = $guest ? (int)$guest->id : 0;

        // 3. 文本内容安全校验（预设白名单直通，非预设走微信安全检测或注入审核器）
        $isPreset = in_array($content, $presets, true);
        if (!$isPreset) {
            $textCheck = $this->moderateText($openid, $content);
            $checkStatus = strtolower((string)($textCheck['check_status'] ?? 'degraded'));
            if (in_array($checkStatus, ['risky', 'rejected'], true)) {
                $now = time();
                $rejected = OrderWeddingInteractBlessing::create([
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'round_id' => $roundId,
                    'openid' => $openid,
                    'guest_id' => $guestId,
                    'content' => $content,
                    'image_url' => $imageUrl,
                    'style_type' => $styleType,
                    'audit_status' => 'rejected',
                    'audit_trace_id' => '',
                    'is_drawn_winner' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                return [
                    'ok' => false,
                    'accepted' => false,
                    'code' => 'TEXT_RISKY',
                    'audit_status' => 'rejected',
                    'blessing_id' => (int)$rejected->id,
                    'message' => '祝福内容未通过安全检测，请修改后重试',
                    'server_now_ms' => $nowMs,
                ];
            }
        }

        // 标记发送冷却（审核拒绝不占冷却，合法发送进入冷却）
        $this->markCooldown($configId, $isRehearsal, $openid, $cooldownSec, $nowMs, $redis);

        $now = time();
        // 4. 含照片：必须先以 pending 入库并提交异步图审，绝不提前推大屏！
        if ($imageUrl !== '') {
            $blessing = OrderWeddingInteractBlessing::create([
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'round_id' => $roundId,
                'openid' => $openid,
                'guest_id' => $guestId,
                'content' => $content,
                'image_url' => $imageUrl,
                'style_type' => $styleType,
                'audit_status' => 'pending',
                'audit_trace_id' => '',
                'is_drawn_winner' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $submitRes = $this->submitMediaAudit($openid, $imageUrl, (int)$blessing->id);
            $traceId = trim((string)($submitRes['trace_ids'][0] ?? ($submitRes['trace_id'] ?? '')));
            if ($traceId !== '') {
                $blessing->audit_trace_id = $traceId;
                $blessing->update_time = time();
                $blessing->save();
            }

            $fresh = OrderWeddingInteractBlessing::find((int)$blessing->id) ?? $blessing;
            return [
                'ok' => true,
                'accepted' => true,
                'code' => (string)$fresh->audit_status === 'approved' ? 'OK' : 'PENDING_MEDIA_AUDIT',
                'audit_status' => (string)$fresh->audit_status,
                'blessing_id' => (int)$fresh->id,
                'trace_id' => (string)$fresh->audit_trace_id,
                'blessing' => WeddingInteractService::formatBlessingPublic($fresh, $guest),
                'server_now_ms' => $nowMs,
            ];
        }

        // 5. 纯文本通过：立即 approved 入库并广播上墙
        $blessing = OrderWeddingInteractBlessing::create([
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'round_id' => $roundId,
            'openid' => $openid,
            'guest_id' => $guestId,
            'content' => $content,
            'image_url' => '',
            'style_type' => $styleType,
            'audit_status' => 'approved',
            'audit_trace_id' => '',
            'is_drawn_winner' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        WeddingInteractService::publishBlessingApproved($blessing, $guest, $redis);

        return [
            'ok' => true,
            'accepted' => true,
            'code' => 'OK',
            'audit_status' => 'approved',
            'blessing_id' => (int)$blessing->id,
            'blessing' => WeddingInteractService::formatBlessingPublic($blessing, $guest),
            'server_now_ms' => $nowMs,
        ];
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $roundId = (int)($ctx['round_id'] ?? 0);
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();

        if ($configId <= 0) {
            throw new \RuntimeException('缺少祝福弹幕墙房间参数');
        }

        switch ($action) {
            case 'blessing_focus':
                $store = $rt['store'];
                $meta = $store->getRoomMeta($configId, $isRehearsal);
                $bid = (int)($payload['blessing_id'] ?? 0);
                if (($meta['game_type'] ?? '') !== $this->getGameType() || (int)$meta['active_round_id'] !== $roundId
                    || empty($meta['active_run_instance_id']) || ($bid && !OrderWeddingInteractBlessing::where([
                        'id' => $bid, 'config_id' => $configId, 'is_rehearsal' => (int)$isRehearsal,
                        'round_id' => $roundId, 'audit_status' => 'approved',
                    ])->find())) throw new \RuntimeException('请选择本轮已通过审核的祝福');
                $state = ['focused_id' => $bid];
                $store->setGameState($configId, $isRehearsal, $meta['active_run_instance_id'], $state);
                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                    'round_id' => $roundId, 'run_instance_id' => $meta['active_run_instance_id'],
                    'game_type' => $this->getGameType(), 'game_event' => 'blessing_focus', 'game_state' => $state,
                ], $rt['redis'] ?? null);
                return ['ok' => true, 'game_state' => $state];
            case 'blessing_hide':
                return $this->handleBlessingHide($configId, $isRehearsal, $roundId, $payload, $rt);
            case 'blessing_draw_winners':
                return $this->handleDrawWinners($configId, $isRehearsal, $roundId, $nowMs, $payload, $rt);
            default:
                throw new \RuntimeException('祝福弹幕墙不支持的控场动作: ' . $action);
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleBlessingHide(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        array $payload,
        array $rt
    ): array {
        $blessingId = (int)($payload['blessing_id'] ?? 0);
        if ($blessingId <= 0) {
            throw new \RuntimeException('缺少祝福记录 ID');
        }
        $blessing = OrderWeddingInteractBlessing::where('id', $blessingId)
            ->where('config_id', $configId)
            ->find();
        if (!$blessing) {
            throw new \RuntimeException('祝福记录不存在');
        }
        $blessing->audit_status = 'hidden';
        $blessing->update_time = time();
        $blessing->save();

        $redis = $rt['redis'] ?? null;
        WeddingInteractService::publishRoomEvent($configId, !empty($blessing->is_rehearsal), 'game_event', [
            'round_id' => $roundId > 0 ? $roundId : (int)$blessing->round_id,
            'game_type' => $this->getGameType(),
            'game_event' => 'blessing_hidden',
            'blessing_id' => $blessingId,
        ], $redis);

        return [
            'ok' => true,
            'code' => 'OK',
            'blessing_id' => $blessingId,
            'audit_status' => 'hidden',
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $rt
     * @return array<string,mixed>
     */
    private function handleDrawWinners(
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

        if ($roundId <= 0) {
            throw new \RuntimeException('缺少祝福弹幕墙轮次 ID');
        }

        $lockKey = 'la:wshake:' . $configId . ':blessing_draw:' . $roundId;
        $lockToken = $store->acquireLock($lockKey, 10);
        if ($lockToken === null) {
            return [
                'ok' => false,
                'code' => 'BLESSING_DRAW_BUSY',
                'round_id' => $roundId,
            ];
        }

        try {
            $round = $repo->findRound($roundId);
            if ($round === null
                || (int)$round['config_id'] !== $configId
                || ((int)$round['is_rehearsal'] === 1) !== $isRehearsal
            ) {
                throw new \RuntimeException('祝福墙轮次不存在或归属不匹配');
            }
            $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            if ($gameType !== InteractGameRegistry::GAME_BLESSING_WALL) {
                throw new \RuntimeException('当前轮次不是浪漫祝福弹幕墙');
            }

            $status = (string)($round['status'] ?? 'waiting');
            $gameConfig = InteractGameRegistry::decodeRoundConfig(
                InteractGameRegistry::GAME_BLESSING_WALL,
                $round['game_config_json'] ?? ($round['game_config'] ?? null)
            );
            if ($status === 'finished') {
                $snap = WeddingInteractService::enrichPublicSnapshot($configId, $isRehearsal, (array)($round['top_snapshot'] ?? []));
                return [
                    'ok' => true,
                    'code' => 'ALREADY_FINISHED',
                    'idempotent' => true,
                    'round_id' => $roundId,
                    'run_instance_id' => (string)($round['run_instance_id'] ?? ''),
                    'status' => 'finished',
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'top_snapshot' => $snap,
                    'winner_count' => (int)($round['winner_count'] ?? count((array)($snap['winners'] ?? []))),
                ];
            }
            if ($status === 'cancelled') {
                return ['ok' => false, 'code' => 'ROUND_CANCELLED', 'status' => 'cancelled', 'round_id' => $roundId];
            }
            if (in_array($status, ['waiting', 'anomaly'], true)) {
                $expectedRev = (int)($payload['expected_state_rev'] ?? 0);
                $startRes = $engine->startRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
                if (empty($startRes['ok'])) {
                    return $startRes;
                }
                $round = $repo->findRound($roundId) ?? $round;
            }

            $runInstanceId = (string)($round['run_instance_id'] ?? '');
            $winnerLimit = max(1, min(20, (int)($round['winner_limit'] ?? 3)));
            $allowRepeat = (int)($round['allow_repeat_winner'] ?? 0) === 1;
            $prizeName = (string)($round['prize_name'] ?? '');

            $approvedBlessings = OrderWeddingInteractBlessing::where('config_id', $configId)
                ->where('is_rehearsal', $isRehearsal ? 1 : 0)
                ->where('round_id', $roundId)
                ->where('audit_status', 'approved')
                ->order('id', 'desc')
                ->select();

            $historicalWinners = $allowRepeat
                ? []
                : array_flip($repo->getHistoricalWinnerOpenids($configId, $isRehearsal));

            // 按 openid 去重（保留每人最新一条已通过祝福）
            $roster = ($gameConfig['rules_version'] ?? 0) === 12
                ? array_fill_keys($store->roster($configId, $isRehearsal, $runInstanceId), true) : null;
            $participants = [];
            $byOpenid = [];
            foreach ($approvedBlessings as $b) {
                $oid = trim((string)$b->openid);
                if ($oid === '' || isset($byOpenid[$oid]) || ($roster !== null && !isset($roster[$oid]))) {
                    continue;
                }
                $participants[$oid] = true;
                if (!$allowRepeat && isset($historicalWinners[$oid])) {
                    continue;
                }
                $byOpenid[$oid] = $b;
            }
            if (empty($byOpenid)) {
                throw new \RuntimeException('暂无可抽取的已通过祝福');
            }

            $candidates = $this->cryptoShuffle(array_values($byOpenid));
            $pickCount = min($winnerLimit, count($candidates));
            $picked = array_slice($candidates, 0, $pickCount);

            $usedClaimCodes = array_flip($repo->getUsedClaimCodes($configId, $isRehearsal));
            $records = [];
            $winnersList = [];
            $pickedBlessingIds = [];

            foreach ($picked as $idx => $b) {
                $oid = (string)$b->openid;
                $rankNo = $idx + 1;
                $code = $this->allocateUniqueClaimCode($usedClaimCodes);
                $usedClaimCodes[$code] = true;
                $pickedBlessingIds[] = (int)$b->id;

                $detail = [
                    'blessing_id' => (int)$b->id,
                    'blessing_content' => (string)$b->content,
                    'blessing_image_url' => (string)$b->image_url,
                ];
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
                $winnersList[] = [
                    'openid' => $oid,
                    'score' => 100,
                    'raw_rank_no' => $rankNo,
                    'winner_rank_no' => $rankNo,
                    'is_tie_break_won' => 0,
                    'prize_name' => $prizeName,
                    'detail' => $detail,
                ];
            }

            $joined = count($roster ?? $byOpenid);
            $active = $roster !== null ? count($participants) : count($approvedBlessings);
            if ($roster !== null) {
                // 所有报名宾客都有个人结果，只有已审核祝福参与抽奖。
                foreach (array_diff(array_keys($roster), array_column($records, 'openid')) as $oid) {
                    $records[] = [
                        'config_id' => $configId, 'is_rehearsal' => (int)$isRehearsal,
                        'round_id' => $roundId, 'run_instance_id' => $runInstanceId, 'openid' => (string)$oid,
                        'score' => 0, 'raw_rank_no' => 0, 'winner_rank_no' => 0, 'is_winner' => 0,
                        'final_acked' => (int)isset($participants[$oid]), 'claim_code' => '', 'prize_name' => '',
                    ];
                }
            }
            $topSnapshot = [
                'round_id' => $roundId,
                'run_instance_id' => $runInstanceId,
                'game_type' => $this->getGameType(),
                'game_config' => $gameConfig,
                'roster_count' => $joined,
                'active_shaker_count' => $active,
                'final_ack_count' => $roster !== null ? $active : count($records),
                'winner_count' => count($winnersList),
                'winners' => $winnersList,
                'tie_break' => [],
            ];
            $roundUpdate = [
                'status' => 'finished',
                'joined_count' => $joined,
                'participant_count' => count($byOpenid),
                'active_shaker_count' => $active,
                'final_ack_count' => $roster !== null ? $active : count($records),
                'eligible_count' => count($byOpenid),
                'winner_count' => count($winnersList),
                'tie_break' => [],
                'top_snapshot' => $topSnapshot,
            ];

            $txResult = $repo->commitSettlementTransaction($roundId, $runInstanceId, $records, $roundUpdate);
            if (($txResult['status'] ?? '') !== 'finished') {
                return [
                    'ok' => false,
                    'code' => (string)($txResult['code'] ?? 'BLESSING_DRAW_SETTLE_FAILED'),
                    'status' => (string)($txResult['status'] ?? $status),
                    'round_id' => $roundId,
                ];
            }

            if (!empty($pickedBlessingIds)) {
                OrderWeddingInteractBlessing::whereIn('id', $pickedBlessingIds)->update([
                    'is_drawn_winner' => 1,
                    'update_time' => time(),
                ]);
            }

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
                    'game_type' => $this->getGameType(),
                    'game_config' => $gameConfig,
                    'is_untimed' => 1,
                    'duration_sec' => 0,
                    'winner_limit' => $winnerLimit,
                    'allow_repeat_winner' => $allowRepeat ? 1 : 0,
                    'status' => 'finished',
                    'state_rev' => max(1, $authoritativeRev),
                    'joined_count' => $joined,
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
                'game_type' => $this->getGameType(),
                'game_config' => $gameConfig,
                'top_snapshot' => $enrichedSnap,
                'winner_count' => count($winnersList),
            ];
        } finally {
            $store->releaseLock($lockKey, $lockToken);
        }
    }

    /** @return array<string,mixed> */
    private function moderateText(string $openid, string $content): array
    {
        if (self::$textModerationOverride !== null) {
            return (array)(self::$textModerationOverride)($openid, $content);
        }
        return WechatSecurityService::checkTextByOpenidWithBudget(
            $openid,
            $content,
            WechatSecurityService::SCENE_COMMENT,
            600
        );
    }

    /** @return array<string,mixed> */
    private function submitMediaAudit(string $openid, string $imageUrl, int $blessingId): array
    {
        if (self::$mediaSubmitOverride !== null) {
            return (array)(self::$mediaSubmitOverride)($openid, $imageUrl, $blessingId);
        }
        return MediaCheckService::submitByOpenid(
            $openid,
            [$imageUrl],
            ContentMediaCheckTask::BIZ_WEDDING_INTERACT_BLESSING,
            $blessingId,
            WechatSecurityService::SCENE_COMMENT
        );
    }

    private function checkCooldown(int $configId, bool $isRehearsal, string $openid, int $cooldownSec, int $nowMs, ?\Redis $redis): int
    {
        if ($redis instanceof \Redis) {
            try {
                $key = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':bless_cd:' . sha1($openid);
                $ttl = (int)$redis->ttl($key);
                if ($ttl > 0) {
                    return $ttl;
                }
                return 0;
            } catch (\Throwable $e) {
                // 回退进程内冷却
            }
        }
        $localKey = $configId . ':' . ($isRehearsal ? '1' : '0') . ':' . $openid;
        $untilMs = self::$localCooldownUntilMs[$localKey] ?? 0;
        if ($untilMs > $nowMs) {
            return max(1, (int)ceil(($untilMs - $nowMs) / 1000));
        }
        return 0;
    }

    private function markCooldown(int $configId, bool $isRehearsal, string $openid, int $cooldownSec, int $nowMs, ?\Redis $redis): void
    {
        if ($redis instanceof \Redis) {
            try {
                $key = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':bless_cd:' . sha1($openid);
                $redis->setEx($key, max(1, $cooldownSec), '1');
                return;
            } catch (\Throwable $e) {
                // 回退进程内冷却
            }
        }
        $localKey = $configId . ':' . ($isRehearsal ? '1' : '0') . ':' . $openid;
        self::$localCooldownUntilMs[$localKey] = $nowMs + $cooldownSec * 1000;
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
