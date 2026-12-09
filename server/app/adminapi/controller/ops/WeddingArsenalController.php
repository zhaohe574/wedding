<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 后台婚礼军火库控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\controller\ops;

use app\adminapi\controller\BaseAdminController;
use app\common\service\StaffService;
use app\common\service\WeddingArsenalService;

/**
 * 我的婚礼军火库 / 门店公共母版库（后台）
 *
 * 平台管理员：维护平台公共母版（owner_type=platform）
 * 服务人员：维护本人私有母版（owner_type=staff）
 */
class WeddingArsenalController extends BaseAdminController
{
    /**
     * @notes 军火库总览
     */
    public function overview()
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingArsenalService::overview($context['owner_type'], $context['staff_id']));
    }

    /**
     * @notes 配乐曲库列表
     */
    public function trackLists()
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingArsenalService::listTracks(
            $this->request->param(),
            $context['owner_type'],
            $context['staff_id']
        ));
    }

    /**
     * @notes 保存曲目
     */
    public function trackSave()
    {
        return $this->saveAction('saveTrack');
    }

    /**
     * @notes 删除曲目
     */
    public function trackDelete()
    {
        return $this->deleteAction('deleteTrack');
    }

    /**
     * @notes 仪式环节积木列表
     */
    public function blockLists()
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingArsenalService::listBlockTpls(
            $this->request->param(),
            $context['owner_type'],
            $context['staff_id']
        ));
    }

    /**
     * @notes 保存仪式环节积木
     */
    public function blockSave()
    {
        return $this->saveAction('saveBlockTpl');
    }

    /**
     * @notes 删除仪式环节积木
     */
    public function blockDelete()
    {
        return $this->deleteAction('deleteBlockTpl');
    }

    /**
     * @notes 整场仪式组合母版列表
     */
    public function flowLists()
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingArsenalService::listFlowTpls(
            $this->request->param(),
            $context['owner_type'],
            $context['staff_id']
        ));
    }

    /**
     * @notes 保存整场仪式组合母版
     */
    public function flowSave()
    {
        return $this->saveAction('saveFlowTpl');
    }

    /**
     * @notes 删除整场仪式组合母版
     */
    public function flowDelete()
    {
        return $this->deleteAction('deleteFlowTpl');
    }

    /**
     * @notes 管家全天母版列表
     */
    public function dayPlanLists()
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }

        return $this->data(WeddingArsenalService::listDayPlanTpls(
            $this->request->param(),
            $context['owner_type'],
            $context['staff_id']
        ));
    }

    /**
     * @notes 保存管家全天母版
     */
    public function dayPlanSave()
    {
        return $this->saveAction('saveDayPlanTpl');
    }

    /**
     * @notes 删除管家全天母版
     */
    public function dayPlanDelete()
    {
        return $this->deleteAction('deleteDayPlanTpl');
    }

    /**
     * @notes 复制平台母版到我的曲库 / 母版库（仅服务人员）
     */
    public function cloneToStaff()
    {
        if (!StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅服务人员可复制母版');
        }
        $staffId = $this->staffScopeId();
        if ($staffId <= 0) {
            return $this->fail('未绑定服务人员档案');
        }

        $kind = trim((string)$this->request->param('kind', ''));
        $sourceId = (int)$this->request->param('source_id', 0);
        try {
            return $this->data(WeddingArsenalService::cloneToStaff($kind, $sourceId, $staffId));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * @notes 幂等导入平台内置母版（仅平台管理员）
     */
    public function importDefaults()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可导入内置母版');
        }

        return $this->data(WeddingArsenalService::importPlatformDefaults());
    }

    /**
     * @notes 解析当前后台账号的母版归属上下文；服务人员未绑定档案时返回 null
     * @return array{owner_type:string,staff_id:int}|null
     */
    private function resolveOwnerContext(): ?array
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            $staffId = $this->staffScopeId();
            if ($staffId <= 0) {
                return null;
            }
            return ['owner_type' => 'staff', 'staff_id' => $staffId];
        }

        return ['owner_type' => 'platform', 'staff_id' => 0];
    }

    private function staffScopeId(): int
    {
        return StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
    }

    /**
     * @notes 统一保存入口
     */
    private function saveAction(string $method)
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        try {
            return $this->data(WeddingArsenalService::$method(
                $this->request->post(),
                $context['owner_type'],
                $context['staff_id']
            ));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * @notes 统一删除入口
     */
    private function deleteAction(string $method)
    {
        $context = $this->resolveOwnerContext();
        if ($context === null) {
            return $this->fail('未绑定服务人员档案');
        }
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        try {
            WeddingArsenalService::$method(
                (int)$this->request->post('id', 0),
                $context['owner_type'],
                $context['staff_id']
            );
            return $this->success('删除成功', [], 1, 1);
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }
}
