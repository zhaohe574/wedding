<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 官方头衔标签控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\controller\staff;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\staff\StaffBadgeLists;
use app\adminapi\logic\staff\StaffBadgeLogic;
use app\adminapi\validate\staff\StaffBadgeValidate;
use app\common\service\StaffService;

/**
 * 官方头衔标签控制器
 */
class StaffBadgeController extends BaseAdminController
{
    /**
     * @notes 头衔标签列表
     */
    public function lists()
    {
        return $this->dataLists(new StaffBadgeLists());
    }

    /**
     * @notes 头衔标签详情
     */
    public function detail()
    {
        $params = (new StaffBadgeValidate())->get()->goCheck('detail');
        return $this->data(StaffBadgeLogic::detail((int)$params['id']));
    }

    /**
     * @notes 新增头衔标签
     */
    public function add()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可配置官方头衔标签');
        }
        $params = (new StaffBadgeValidate())->post()->goCheck('add');
        if (StaffBadgeLogic::add($params)) {
            return $this->success('添加成功');
        }
        return $this->fail(StaffBadgeLogic::getError());
    }

    /**
     * @notes 编辑头衔标签
     */
    public function edit()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可配置官方头衔标签');
        }
        $params = (new StaffBadgeValidate())->post()->goCheck('edit');
        if (StaffBadgeLogic::edit($params)) {
            return $this->success('编辑成功');
        }
        return $this->fail(StaffBadgeLogic::getError());
    }

    /**
     * @notes 删除头衔标签
     */
    public function delete()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可配置官方头衔标签');
        }
        $params = (new StaffBadgeValidate())->post()->goCheck('delete');
        if (StaffBadgeLogic::delete($params)) {
            return $this->success('删除成功');
        }
        return $this->fail(StaffBadgeLogic::getError());
    }

    /**
     * @notes 修改状态
     */
    public function changeStatus()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可配置官方头衔标签');
        }
        $params = (new StaffBadgeValidate())->post()->goCheck('status');
        if (StaffBadgeLogic::changeStatus($params)) {
            return $this->success('操作成功');
        }
        return $this->fail(StaffBadgeLogic::getError());
    }

    /**
     * @notes 全部头衔标签选项
     */
    public function all()
    {
        return $this->data(StaffBadgeLogic::getAll((array)$this->request->get()));
    }

    /**
     * @notes 预设样式选项
     */
    public function styleOptions()
    {
        return $this->data(StaffBadgeLogic::styleOptions());
    }
}
