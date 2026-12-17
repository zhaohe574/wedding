<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\ShakeStoreInterface;
use app\common\service\interact\WeddingInteractService;

/**
 * G1 红包雨 / 喜糖雨游戏处理器。
 */
class RedPacketRainGameHandler implements InteractGameHandlerInterface
{
    public const MAX_CPS = 45;
    public const JACKPOT_THROTTLE_MS = 500;

    /** @var array<string,int> 无 Redis 连接时内存级 500ms 房间节流时间戳 */
    private static array $localJackpotThrottleMs = [];

    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_RED_PACKET_RAIN;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        if ($action !== 'rain_report') {
            throw new \RuntimeException('红包雨不支持的宾客动作: ' . $action);
        }

        $configId = (int)($ctx['config_id'] ?? 0);
        $isRehearsal = !empty($ctx['is_rehearsal']);
        $openid = trim((string)($ctx['openid'] ?? ''));
        $nowMs = (int)($ctx['now_ms'] ?? WeddingInteractService::nowMs());
        $rt = is_array($ctx['rt'] ?? null) ? $ctx['rt'] : WeddingInteractService::buildRuntime();
        /** @var ShakeStoreInterface $store */
        $store = $rt['store'];
        $redis = $rt['redis'] ?? null;

        $roundId = (int)($payload['round_id'] ?? ($ctx['round_id'] ?? 0));
        $runInstanceId = trim((string)($payload['run_instance_id'] ?? ($ctx['run_instance_id'] ?? '')));
        if ($roundId <= 0 || $runInstanceId === '') {
            $meta = $store->getRoomMeta($configId, $isRehearsal);
            if ($roundId <= 0) {
                $roundId = (int)($meta['active_round_id'] ?? 0);
            }
            if ($runInstanceId === '') {
                $runInstanceId = (string)($meta['active_run_instance_id'] ?? '');
            }
        }

        $meta = $store->getRoomMeta($configId, $isRehearsal);
        if (($meta['game_config']['rules_version'] ?? 0) === 12) {
            if ($meta['game_type'] !== $this->getGameType() || $meta['active_run_instance_id'] !== $runInstanceId
                || (int)$meta['active_round_id'] !== $roundId || $runInstanceId === '') {
                return ['accepted' => false, 'code' => 'STALE_INSTANCE'];
            }
            $key = 'la:wshake:' . $configId . ':rain:' . (int)$isRehearsal . ':' . $runInstanceId . ':' . sha1($openid);
            $lock = $store->acquireLock($key, 3);
            if (!$lock) return ['accepted' => false, 'code' => 'BUSY'];
            try {
                $previous = $store->playerDetail($configId, $isRehearsal, $runInstanceId, $openid);
                $detail = RainSequence::apply($meta, $previous, (array)($payload['hits'] ?? []), $nowMs);
                $res = $store->reportScoreAtomic($configId, $isRehearsal, $roundId, $runInstanceId, $openid,
                    $detail['score'], $nowMs, !empty($payload['is_final']), 0);
                if (!empty($res['accepted']) && empty($res['idempotent_replay'])) {
                    $store->setPlayerDetail($configId, $isRehearsal, $runInstanceId, $openid, $detail);
                    if ($detail['max_combo'] > ($previous['max_combo'] ?? 0)) {
                        $store->recordRainCombo($configId, $isRehearsal, $runInstanceId, $detail['max_combo']);
                    }
                    if ($detail['jackpot_count'] > ($previous['jackpot_count'] ?? 0)
                        && $this->tryAcquireJackpotThrottle($configId, $isRehearsal, $nowMs, $redis)) {
                        $profile = $store->getGuestProfiles($configId, $isRehearsal, [$openid])[$openid] ?? [];
                        WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                            'round_id' => $roundId, 'run_instance_id' => $runInstanceId,
                            'game_type' => $this->getGameType(), 'game_event' => 'rain_jackpot',
                            'jackpot' => ['display_nickname' => $profile['display_nickname'] ?? '幸运宾客',
                                'display_avatar' => $profile['display_avatar'] ?? '', 'bonus' => $detail['bonus'],
                                'jackpot_count' => $detail['jackpot_count']],
                        ], $redis);
                    }
                }
                return $res;
            } finally {
                $store->releaseLock($key, $lock);
            }
        }
        $score = max(0, (int)($payload['score'] ?? ($payload['count'] ?? 0)));
        $isFinal = !empty($payload['is_final']);
        $hitCount = max(0, (int)($payload['hit_count'] ?? 0));
        $jackpotCount = max(0, (int)($payload['jackpot_count'] ?? 0));
        $bombCount = max(0, (int)($payload['bomb_count'] ?? 0));
        $maxCombo = max(0, (int)($payload['max_combo'] ?? 0));
        $justHitJackpot = !empty($payload['just_hit_jackpot']);
        $bonus = max(0, (int)($payload['bonus'] ?? 0));

        $res = $store->reportScoreAtomic(
            $configId,
            $isRehearsal,
            $roundId,
            $runInstanceId,
            $openid,
            $score,
            $nowMs,
            $isFinal,
            self::MAX_CPS
        );

        $detail = [
            'hit_count' => $hitCount,
            'jackpot_count' => $jackpotCount,
            'bomb_count' => $bombCount,
            'max_combo' => $maxCombo,
        ];

        if (!empty($res['accepted']) && $runInstanceId !== '') {
            $store->setPlayerDetail($configId, $isRehearsal, $runInstanceId, $openid, $detail);

            if ($justHitJackpot && $this->tryAcquireJackpotThrottle($configId, $isRehearsal, $nowMs, $redis)) {
                $profiles = $store->getGuestProfiles($configId, $isRehearsal, [$openid]);
                $profile = $profiles[$openid] ?? [];
                $jackpot = [
                    'guest_key' => (string)($profile['guest_key'] ?? WeddingInteractService::publicGuestKey($configId, $isRehearsal, $openid)),
                    'display_nickname' => (string)($profile['display_nickname'] ?? '幸运宾客'),
                    'display_avatar' => (string)($profile['display_avatar'] ?? ''),
                    'bonus' => $bonus,
                    'jackpot_count' => $jackpotCount,
                ];
                WeddingInteractService::publishRoomEvent($configId, $isRehearsal, 'game_event', [
                    'round_id' => $roundId,
                    'run_instance_id' => $runInstanceId,
                    'game_type' => InteractGameRegistry::GAME_RED_PACKET_RAIN,
                    'game_event' => 'rain_jackpot',
                    'jackpot' => $jackpot,
                ], $redis);
            }
        }

        $res['game_type'] = InteractGameRegistry::GAME_RED_PACKET_RAIN;
        $res['detail'] = $detail;
        return $res;
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        throw new \RuntimeException('红包雨不支持专属控场动作: ' . $action);
    }

    private function tryAcquireJackpotThrottle(int $configId, bool $isRehearsal, int $nowMs, ?\Redis $redis): bool
    {
        $roomKey = $configId . ':' . ($isRehearsal ? '1' : '0');
        if ($redis instanceof \Redis) {
            try {
                $key = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live') . ':rain_jackpot_throttle';
                return (bool)$redis->set($key, '1', ['nx', 'px' => self::JACKPOT_THROTTLE_MS]);
            } catch (\Throwable $e) {
                // 回退进程内节流
            }
        }
        $last = self::$localJackpotThrottleMs[$roomKey] ?? 0;
        if (($nowMs - $last) < self::JACKPOT_THROTTLE_MS) {
            return false;
        }
        self::$localJackpotThrottleMs[$roomKey] = $nowMs;
        return true;
    }
}
