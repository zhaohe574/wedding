<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 后台订单婚礼协同主舱控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\controller\ops;

use app\adminapi\controller\BaseAdminController;
use app\common\service\StaffService;
use app\common\service\WeddingDeliveryService;
use app\common\service\WeddingLiveExecutionService;
use app\common\service\WeddingTimelineService;
use app\common\service\WeddingWorkspaceService;

/**
 * 订单婚礼协同主舱与仪式编排（后台）
 *
 * 平台管理员可查看全部订单；服务人员仅可进入本人参与的铁三角订单。
 */
class WeddingWorkspaceController extends BaseAdminController
{
    /**
     * @notes 可访问订单列表（GET）
     */
    public function orderLists()
    {
        $staffId = $this->staffScopeId();
        $isPlatformAdmin = !StaffService::isStaffRole($this->adminInfo);
        if (!$isPlatformAdmin && $staffId <= 0) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingWorkspaceService::listAccessibleOrders(
            $staffId,
            $isPlatformAdmin,
            $this->request->param()
        ));
    }

    /**
     * @notes 主舱详情（GET）
     */
    public function detail()
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return $this->fail('请选择订单');
        }

        try {
            return $this->data(WeddingWorkspaceService::getOrInitWorkspace(
                $orderId,
                $this->staffScopeId(),
                !StaffService::isStaffRole($this->adminInfo)
            ));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * @notes 重新吸取问卷信息与避讳红线（POST）
     */
    public function syncQuestionnaire()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingWorkspaceService::syncQuestionnaire($orderId, $staffId, $isPlatformAdmin);
        });
    }

    /**
     * @notes 保存新人信息 / 头衔 / 增派队员（POST）
     */
    public function saveMeta()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingWorkspaceService::saveWorkspaceMeta(
                $orderId,
                request()->post(),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 60 秒套用整场仪式母版（POST）
     */
    public function applyFlowTemplate()
    {
        $flowTplId = (int)$this->request->param('flow_tpl_id', 0);
        if ($flowTplId <= 0) {
            return $this->fail('请选择仪式母版');
        }

        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin) use ($flowTplId): array {
            return WeddingWorkspaceService::applyFlowTemplate($orderId, $flowTplId, $staffId, $isPlatformAdmin);
        });
    }

    /**
     * @notes 保存仪式编排草稿（POST）
     */
    public function saveProgram()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingWorkspaceService::saveProgramDraft(
                $orderId,
                request()->post(),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 发布听觉彩排（POST）
     */
    public function publishProgram()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingWorkspaceService::publishProgram($orderId, $staffId, $isPlatformAdmin);
        });
    }

    /** V11 第三期：查看方案双人回执（GET） */
    public function dualReceipts()
    {
        return $this->workspaceRead(static function (array $context): array {
            return [
                'dual_receipt' => $context['dual_receipt'] ?? null,
                'merge_conflicts' => $context['merge_conflicts'] ?? [],
            ];
        });
    }

    /** V11 8.4：如实登记双人口头确认（POST） */
    public function recordVerbalConfirm()
    {
        $adminId = $this->adminId;
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin) use ($adminId): array {
            $versionNo = (int)request()->post('version_no', 0);
            $remark = trim((string)request()->post('remark', ''));
            return WeddingDeliveryService::recordVerbalDualConfirm($orderId, $versionNo, $remark, $staffId, $isPlatformAdmin ? $adminId : 0);
        });
    }

    /** V11 8.4：登记应急执行·待补确认（POST） */
    public function recordEmergencyExecute()
    {
        $adminId = $this->adminId;
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin) use ($adminId): array {
            $versionNo = (int)request()->post('version_no', 0);
            $remark = trim((string)request()->post('remark', ''));
            return WeddingDeliveryService::recordEmergencyExecute($orderId, $versionNo, $remark, $staffId, $isPlatformAdmin ? $adminId : 0);
        });
    }

    /** V11 8.2：解决多单合并双锁版冲突并指定唯一主工作台（POST） */
    public function resolveMergeConflict()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            $mergeId = (int)$this->request->post('merge_id', 0);
            $primaryWorkspaceId = (int)$this->request->post('primary_workspace_id', 0);
            $note = trim((string)$this->request->post('note', ''));
            $isPlatformAdmin = !StaffService::isStaffRole($this->adminInfo);
            $opType = $isPlatformAdmin ? 'admin' : 'staff';
            $opId = $isPlatformAdmin ? $this->adminId : $this->staffScopeId();
            return $this->success('已选定主工作台并发起双方重签', WeddingDeliveryService::resolveMergeConflict(
                $mergeId,
                $primaryWorkspaceId,
                $opType,
                $opId,
                $note
            ));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 主舱全天时间轴（GET）
     */
    public function timelineLists()
    {
        return $this->workspaceRead(static function (array $context): array {
            return ['timeline' => WeddingTimelineService::listTimeline((int)$context['workspace']['id'])];
        });
    }

    /**
     * @notes 一键装配管家全天母版（POST）
     */
    public function applyDayPlanTemplates()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::applyDayPlanTemplates(
                $orderId,
                (array)request()->post('tpl_ids', []),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 保存时间轴节点（POST）
     */
    public function saveTimeline()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::saveTimelineNodes(
                $orderId,
                (array)request()->post('nodes', []),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 一键级联顺延（POST）
     */
    public function shiftTimeline()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::shiftTimelineCascade(
                $orderId,
                (int)request()->post('from_node_id', 0),
                (int)request()->post('delta_minutes', 0),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 一键归零时间轴顺延（POST）
     */
    public function resetTimelineDelay()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::resetTimelineDelay(
                $orderId,
                (int)request()->post('from_node_id', 0),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 单节点打卡（POST）
     */
    public function toggleTimelineDone()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::toggleTimelineDone(
                $orderId,
                (int)request()->post('node_id', 0),
                (int)request()->post('is_done', 0),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 物资与道具清单（GET）
     */
    public function materialLists()
    {
        return $this->workspaceRead(static function (array $context): array {
            return WeddingTimelineService::listMaterials((int)$context['workspace']['id']);
        });
    }

    /**
     * @notes 保存物资清单（POST）
     */
    public function saveMaterials()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingTimelineService::saveMaterialsByStaff(
                $orderId,
                (array)request()->post('items', []),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 致辞提报箱（GET）
     */
    public function speechLists()
    {
        return $this->workspaceRead(function (array $context): array {
            return WeddingTimelineService::listSpeeches(
                (int)$context['workspace']['id'],
                $this->staffScopeId()
            );
        });
    }

    /**
     * @notes 生成 8 位场控口令（POST）
     */
    public function generatePadCode()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingLiveExecutionService::generatePadCode(
                $orderId,
                $staffId,
                $isPlatformAdmin,
                (int)request()->post('ttl_hours', 24)
            );
        });
    }

    /**
     * @notes 保存现场美照（POST）
     */
    public function saveMemorialPhotos()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingLiveExecutionService::saveMemorialPhotos(
                $orderId,
                (array)request()->post('photos', []),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 点亮发布声音纪念卡（POST）
     */
    public function publishMemorial()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingLiveExecutionService::publishMemorialCard($orderId, $staffId, $isPlatformAdmin);
        });
    }

    /**
     * @notes 高光仪式组合反存母版（POST）
     */
    public function saveAsTemplate()
    {
        return $this->mutateAction(static function (int $orderId, int $staffId, bool $isPlatformAdmin): array {
            return WeddingLiveExecutionService::saveProgramAsPersonalTemplate(
                $orderId,
                trim((string)request()->post('tpl_name', '')),
                trim((string)request()->post('style_tag', '')),
                $staffId,
                $isPlatformAdmin
            );
        });
    }

    /**
     * @notes 统一读取入口：校验订单 + 操作人上下文
     */
    private function workspaceRead(callable $handler)
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return $this->fail('请选择订单');
        }

        try {
            $context = WeddingWorkspaceService::getOrInitWorkspace(
                $orderId,
                $this->staffScopeId(),
                !StaffService::isStaffRole($this->adminInfo)
            );
            return $this->data($handler($context));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * @notes 统一变更入口：校验 POST + 订单 + 操作人上下文
     */
    private function mutateAction(callable $handler)
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            return $this->fail('请选择订单');
        }

        try {
            return $this->data($handler(
                $orderId,
                $this->staffScopeId(),
                !StaffService::isStaffRole($this->adminInfo)
            ));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }

    private function staffScopeId(): int
    {
        return StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
    }
}
