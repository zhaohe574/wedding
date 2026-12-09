<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端订单婚礼协同主舱控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\WeddingTimelineService;
use app\common\service\WeddingWorkspaceService;

/**
 * 订单婚礼协同主舱（新人协同侧）
 *
 * 免登录接口必须提供有效的 couple_share_token；
 * 已登录用户也可凭本人名下订单 order_id 访问。
 *
 * Class WeddingWorkspaceController
 * @package app\api\controller
 */
class WeddingWorkspaceController extends BaseApiController
{
    public array $notNeedLogin = [
        'coupleHub',
        'programDetail',
        'swapTrack',
        'sceneFeedback',
        'confirmFinal',
        'kinCard',
        'materialsAndSpeeches',
        'coupleUpdateMaterial',
        'saveSpeech',
    ];

    /**
     * @notes 新人协同首页
     */
    public function coupleHub()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::getCoupleHubData(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );
        });
    }

    /**
     * @notes 新人读取最新仪式流程
     */
    public function programDetail()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::getCoupleProgramDetail(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );
        });
    }

    /**
     * @notes 新人自助换歌
     */
    public function swapTrack()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::coupleSwapTrack(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('act_index', 0),
                (int)$this->request->param('audio_block_index', 0),
                (int)$this->request->param('candidate_track_id', 0)
            );
        });
    }

    /**
     * @notes 新人对单个场景确认 / 留批注
     */
    public function sceneFeedback()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::coupleSceneFeedback(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('scene_no', 0),
                trim((string)$this->request->param('confirm_status', '')),
                trim((string)$this->request->param('comment', ''))
            );
        });
    }

    /**
     * @notes 新人签署锁定终版
     */
    public function confirmFinal()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::coupleConfirmFinal(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                trim((string)$this->request->param('confirmed_by_name', ''))
            );
        });
    }

    /**
     * @notes 4 类免登录亲友切片卡（严格脱敏）
     */
    public function kinCard()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::getKinRoleCard(
                $this->shareTokenParam(),
                trim((string)$this->request->param('role', ''))
            );
        });
    }

    /**
     * @notes 新人读取物资清单与致辞提报箱
     */
    public function materialsAndSpeeches()
    {
        return $this->guard(function (): array {
            $workspace = WeddingWorkspaceService::resolveCoupleWorkspace(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );

            return [
                'materials' => WeddingTimelineService::listMaterials((int)$workspace->id),
                'speeches' => WeddingTimelineService::listSpeeches((int)$workspace->id),
            ];
        });
    }

    /**
     * @notes 新人更新备婚状态与保管人
     */
    public function coupleUpdateMaterial()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::coupleUpdateMaterial(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('item_id', 0),
                $this->request->post()
            );
        });
    }

    /**
     * @notes 新人提报父母致辞 / 新人誓言
     */
    public function saveSpeech()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::saveSpeechSubmission(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                $this->request->post()
            );
        });
    }

    /**
     * @notes 新人协同分享令牌（query / body 均可）
     */
    private function shareTokenParam(): string
    {
        return trim((string)$this->request->param('token', ''));
    }

    /**
     * @notes 统一守卫
     */
    private function guard(callable $handler)
    {
        try {
            return $this->data($handler());
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }
}
