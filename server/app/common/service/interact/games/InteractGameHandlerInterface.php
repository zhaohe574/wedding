<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

/**
 * 婚礼现场互动多游戏插件处理器契约。
 *
 * 每款非摇一摇游戏可实现本接口，接入 WeddingInteractService / ShakeWsGatewayServer 统一生命周期。
 */
interface InteractGameHandlerInterface
{
    public function getGameType(): string;

    /**
     * 处理宾客实时互动行为（WS game_action 或 HTTP guestGameAction）。
     *
     * @param array<string,mixed> $ctx     ['config_id'=>int,'is_rehearsal'=>bool,'openid'=>string,'round_id'=>int,'run_instance_id'=>string,'now_ms'=>int]
     * @param string              $action  具体动作名（如 rain_report / heartbeat_stop / rps_choice / blessing_send）
     * @param array<string,mixed> $payload 动作参数
     * @return array<string,mixed>
     */
    public function handleGuestAction(array $ctx, string $action, array $payload): array;

    /**
     * 处理主持人 / 导播台专属控场指令（screenControl 扩展动作）。
     *
     * @param array<string,mixed> $ctx     ['config_id'=>int,'is_rehearsal'=>bool,'round_id'=>int,'now_ms'=>int]
     * @param string              $action  具体控场动作（如 draw_start / draw_pick / rps_next_sub / rps_host_move / blessing_hide / blessing_draw_winners）
     * @param array<string,mixed> $payload 动作参数
     * @return array<string,mixed>
     */
    public function handleHostAction(array $ctx, string $action, array $payload): array;
}
