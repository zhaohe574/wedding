<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

declare (strict_types=1);

namespace app\adminapi\controller;

use think\App;
use app\common\controller\BaseLikeAdminController;
use app\common\service\CrmAdvisorScopeService;
use app\common\service\StaffService;

/**
 * 管理元控制器基类
 * Class BaseAdminController
 * @package app\adminapi\controller
 */
class BaseAdminController extends BaseLikeAdminController
{
    protected int $adminId = 0;
    protected array $adminInfo = [];

    public function initialize()
    {
        if (isset($this->request->adminInfo) && $this->request->adminInfo) {
            $this->adminInfo = $this->request->adminInfo;
            $this->adminId = $this->request->adminInfo['admin_id'];
        }
    }

    /**
     * @notes 获取当前后台账号绑定的服务人员数据范围 ID（my* 接口必须）
     */
    protected function getRequiredStaffScopeId(): int
    {
        return StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
    }

    /**
     * @notes 获取服务人员中心缺少 staff scope 时的提示
     */
    protected function getRequiredStaffScopeDeniedMessage(): string
    {
        return StaffService::getStaffScopeAccessDeniedMessage($this->adminInfo);
    }

    /**
     * @notes 返回服务人员中心 staff scope 缺失响应
     */
    protected function failRequiredStaffScope()
    {
        return $this->fail($this->getRequiredStaffScopeDeniedMessage());
    }

    /**
     * @notes 获取CRM顾问数据范围ID（0=不限制，-1=顾问角色未绑定资料）
     */
    protected function getCrmAdvisorScopeId(): int
    {
        return CrmAdvisorScopeService::getAdvisorScopeId($this->adminId, $this->adminInfo);
    }

    /**
     * @notes 返回CRM顾问数据范围缺失响应
     */
    protected function failRequiredCrmAdvisorScope()
    {
        return $this->fail(CrmAdvisorScopeService::getAdvisorScopeAccessDeniedMessage($this->adminInfo));
    }
}
