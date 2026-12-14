<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端订单婚礼协同主舱控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\common\enum\FileEnum;
use app\common\model\order\Order;
use app\common\service\UploadService;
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
        'coupleTimeline',
        'coupleSaveMeta',
        'programDetail',
        'swapTrack',
        'sceneFeedback',
        'batchConfirmScenes',
        'confirmFinal',
        'kinCard',
        'materialsAndSpeeches',
        'coupleUpdateMaterial',
        'coupleSaveTimelineNode',
        'coupleDeleteTimelineNode',
        'coupleSaveMaterial',
        'coupleDeleteMaterial',
        'coupleUploadImage',
        'saveSpeech',
        'speechSlot',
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
     * @notes 新人只读全天时间轴
     */
    public function coupleTimeline()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::getCoupleTimeline(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );
        });
    }

    /**
     * @notes 新人自助维护主舱基础信息（严格白名单）
     */
    public function coupleSaveMeta()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::coupleSaveMeta(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                $this->request->post()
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
                (int)$this->request->param('candidate_track_id', 0),
                (int)$this->request->param('expected_version_no', 0),
                trim((string)$this->request->param('expected_content_hash', ''))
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
                trim((string)$this->request->param('comment', '')),
                (int)$this->request->param('expected_version_no', 0),
                trim((string)$this->request->param('expected_content_hash', ''))
            );
        });
    }

    /**
     * @notes 新人一键将未批注场景全部标记为满意
     */
    public function batchConfirmScenes()
    {
        return $this->guard(function (): array {
            return WeddingWorkspaceService::coupleBatchConfirmScenes(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('expected_version_no', 0),
                trim((string)$this->request->param('expected_content_hash', ''))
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
                trim((string)$this->request->param('confirmed_by_name', '')),
                (int)$this->request->param('expected_version_no', 0),
                trim((string)$this->request->param('expected_content_hash', ''))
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
                trim((string)$this->request->param('role', '')),
                trim((string)$this->request->param('side', 'all'))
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

            $pcLinks = WeddingWorkspaceService::buildPcPrepLinks((string)$workspace->couple_share_token);

            return [
                'materials' => WeddingTimelineService::listMaterials((int)$workspace->id),
                'speeches' => WeddingTimelineService::listSpeeches((int)$workspace->id),
                'pc_prep_path' => $pcLinks['pc_prep_path'],
                'pc_prep_url' => $pcLinks['pc_prep_url'],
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
     * @notes 新人新增 / 编辑全天时间轴节点
     */
    public function coupleSaveTimelineNode()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::coupleSaveTimelineNode(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                $this->request->post()
            );
        });
    }

    /**
     * @notes 新人删除未打卡时间轴节点
     */
    public function coupleDeleteTimelineNode()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::coupleDeleteTimelineNode(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('node_id', 0)
            );
        });
    }

    /**
     * @notes 新人新增 / 编辑自备物资
     */
    public function coupleSaveMaterial()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::coupleSaveMaterial(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                $this->request->post()
            );
        });
    }

    /**
     * @notes 新人删除未交接的自备物资
     */
    public function coupleDeleteMaterial()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::coupleDeleteMaterial(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0),
                (int)$this->request->param('item_id', 0)
            );
        });
    }

    /**
     * @notes 新人免登录上传图片（归属订单下单用户）
     */
    public function coupleUploadImage()
    {
        return $this->guard(function (): array {
            $workspace = WeddingWorkspaceService::resolveCoupleWorkspace(
                $this->shareTokenParam(),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );
            $order = Order::find((int)$workspace->order_id);
            $ownerUserId = $order ? (int)$order->user_id : $this->userId;

            return UploadService::image(0, $ownerUserId, FileEnum::SOURCE_USER);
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
     * @notes 致辞单人定向免登读取
     */
    public function speechSlot()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::getSpeechSlotForInvite(
                $this->shareTokenParam(),
                trim((string)$this->request->param('speech_role', $this->request->param('role', '')))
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
