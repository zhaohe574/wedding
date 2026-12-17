<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

use app\common\service\interact\{InteractGameRegistry, ShakeStoreInterface, WeddingInteractService, WeddingShakeEngine};

final class LightTogetherGameHandler implements InteractGameHandlerInterface
{
    public function getGameType(): string
    {
        return InteractGameRegistry::GAME_LIGHT;
    }

    public static function progress(ShakeStoreInterface $store, int $id, bool $mode, array $meta, ?string $oid = null): array
    {
        $run = (string)$meta['active_run_instance_id'];
        $state = [
            'light_count' => $store->detailCount($id, $mode, $run),
            'target' => max(1, (int)ceil((int)$meta['joined_count'] * 0.8)),
        ];
        if ($oid !== null) {
            $state['sent'] = !empty($store->playerDetail($id, $mode, $run, $oid)['sent']);
        }
        return $state;
    }

    public function handleGuestAction(array $ctx, string $action, array $payload): array
    {
        $id = $ctx['config_id'];
        $mode = $ctx['is_rehearsal'];
        $store = $ctx['rt']['store'];
        $meta = $store->getRoomMeta($id, $mode);
        $run = (string)$ctx['run_instance_id'];
        if ($action !== 'light_send' || $run === '' || $ctx['openid'] === ''
            || ($meta['game_type'] ?? '') !== $this->getGameType() || $meta['active_run_instance_id'] !== $run
            || (int)$meta['active_round_id'] !== (int)$ctx['round_id']
            || WeddingShakeEngine::derivePhase($meta, $ctx['now_ms']) !== 'running'
            || $store->light($id, $mode, $run, $ctx['openid']) < 0) {
            return ['accepted' => false, 'code' => 'ROUND_INACTIVE'];
        }
        $state = self::progress($store, $id, $mode, $meta);
        // 高频送光由网关统一按房间聚合下发，单人响应带本人确认。
        return ['accepted' => true, 'code' => 'OK', 'game_state' => $state + ['sent' => true]];
    }

    public function handleHostAction(array $ctx, string $action, array $payload): array
    {
        $id = $ctx['config_id'];
        $mode = $ctx['is_rehearsal'];
        $rid = $ctx['round_id'];
        $store = $ctx['rt']['store'];
        $repo = $ctx['rt']['repo'];
        $meta = $store->getRoomMeta($id, $mode);
        if ($action !== 'light_reveal' || ($meta['game_type'] ?? '') !== $this->getGameType()
            || (int)$meta['active_round_id'] !== $rid || empty($meta['active_run_instance_id'])
            || (int)($payload['expected_state_rev'] ?? $meta['state_rev']) !== (int)$meta['state_rev']
            || WeddingShakeEngine::derivePhase($meta, $ctx['now_ms']) !== 'running') {
            return ['ok' => false, 'code' => 'ROUND_INACTIVE'];
        }
        $run = $meta['active_run_instance_id'];
        $roster = $store->roster($id, $mode, $run);
        if (count($roster) !== (int)$meta['joined_count']) {
            return ['ok' => false, 'code' => 'ROOM_STATE_RECOVERING_RETRY'];
        }
        $count = $store->light($id, $mode, $run, '');
        $details = $store->getAllPlayerDetails($id, $mode, $run);
        $state = self::progress($store, $id, $mode, $meta) + ['revealed_at_ms' => $ctx['now_ms']];
        $records = [];
        foreach ($roster as $oid) {
            $sent = isset($details[$oid]);
            $records[] = [
                'config_id' => $id, 'is_rehearsal' => (int)$mode, 'round_id' => $rid, 'run_instance_id' => $run,
                'openid' => $oid, 'score' => 0, 'raw_rank_no' => 0, 'winner_rank_no' => 0,
                'is_winner' => 0, 'final_acked' => (int)$sent, 'detail' => ['sent' => $sent],
            ];
        }
        $snap = ['round_id' => $rid, 'run_instance_id' => $run, 'game_type' => $this->getGameType(),
            'game_state' => $state, 'winners' => [], 'winner_count' => 0, 'roster_count' => count($roster)];
        $tx = $repo->commitSettlementTransaction($rid, $run, $records, [
            'status' => 'finished', 'joined_count' => count($roster), 'active_shaker_count' => $count,
            'final_ack_count' => $count, 'winner_count' => 0, 'top_snapshot' => $snap,
        ]);
        if (empty($tx['committed'])) {
            return ['ok' => $tx['status'] === 'finished', 'code' => $tx['code']];
        }
        $meta['status'] = 'finished';
        $meta['state_rev'] = $tx['room_state_rev'];
        $store->setGameState($id, $mode, $run, $state);
        $store->saveFinishedCache($id, $mode, $rid, $run, $meta, true, $snap,
            WeddingShakeEngine::buildPlayerResultsMap($records), []);
        WeddingInteractService::setRoomScreenScenePublic($id, $mode, 'result');
        $event = $snap + ['status' => 'finished', 'state_rev' => $meta['state_rev'], 'meta' => $meta,
            'screen_scene' => 'result', 'final_snapshot' => $snap];
        WeddingInteractService::publishRoomEvent($id, $mode, 'round_finished', $event, $ctx['rt']['redis'] ?? null);
        return ['ok' => true, 'code' => 'OK'] + $event;
    }
}
