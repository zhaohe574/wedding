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

namespace app\adminapi\http\middleware;

use app\common\{
    cache\AdminAuthCache,
    service\JsonService,
    service\StaffService
};
use think\helper\Str;

/**
 * 权限验证中间件
 * Class AuthMiddleware
 * @package app\adminapi\http\middleware
 */
class AuthMiddleware
{
    /**
     * @notes 权限验证
     * @param $request
     * @param \Closure $next
     * @return mixed
     * @author 令狐冲
     * @date 2021/7/2 19:29
     */
    public function handle($request, \Closure $next)
    {
        //不登录访问，无需权限验证
        if ($request->controllerObject->isNotNeedLogin()) {
            return $next($request);
        }

        if ($this->isLoginIpCheckEnabled()
            && $request->adminInfo['login_ip'] != request()->ip()
        ) {
            return JsonService::fail('ip地址发生变化，请重新登录', [], -1);
        }

        // 当前访问路径
        $accessUri = strtolower($request->controller() . '/' . $request->action());

        if ((int)($request->adminInfo['force_password_reset'] ?? 0) === 1
            && !$this->isForcePasswordResetAllowed($accessUri)
        ) {
            return JsonService::fail('当前账号必须先重置密码', ['force_password_reset' => 1]);
        }

        //系统默认超级管理员，无需权限验证
        if (1 === $request->adminInfo['root']) {
            return $next($request);
        }

        if ($this->isPublicPermission($accessUri)) {
            return $next($request);
        }
        $adminAuthCache = new AdminAuthCache($request->adminInfo['admin_id']);

        if ($this->isStaffSelfServicePermission($accessUri, $request->adminInfo ?? [])) {
            return $next($request);
        }

        // 全部路由
        $allUri = $this->formatUrl($adminAuthCache->getAllUri());

        // 未登记的接口默认拒绝，不能将菜单漏配或停用解释为公开访问。
        if (!in_array($accessUri, $allUri)) {
            return JsonService::fail('权限未登记，无法访问或操作');
        }

        // 当前管理员拥有的路由权限
        $AdminUris = $adminAuthCache->getAdminUri() ?? [];
        $AdminUris = $this->formatUrl($AdminUris);

        if (in_array($accessUri, $AdminUris)) {
            return $next($request);
        }
        return JsonService::fail('权限不足，无法访问或操作');
    }

    /**
     * @notes 是否开启后台登录 IP 变化检测
     */
    protected function isLoginIpCheckEnabled(): bool
    {
        $value = env('admin.check_login_ip', null);

        if (is_null($value)) {
            $value = env('admin_check_login_ip', null);
        }

        if (is_null($value)) {
            $value = env('admin.admin_check_login_ip', null);
        }

        if (is_null($value)) {
            $value = env('app.admin_check_login_ip', 1);
        }

        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string)$value, " \t\n\r\0\x0B\"'"));

        return !in_array($normalized, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * @notes staff 自助资料接口放行（仍要求后台账号已绑定 staff 档案）
     */
    protected function isStaffSelfServicePermission(string $accessUri, array $adminInfo): bool
    {
        $selfServiceUris = [
            // 资料 / 服务展示页初始化公共下拉：服务人员角色没有菜单授权，但页面必须能加载
            'ops.category/tree',
            'ops.category/all',
            'ops.styleTag/all',
            'ops.styleTag/typeOptions',
            'ops.staff/myProfile',
            'ops.staff/myProfileUpdate',
            'ops.staff/myProfilePackageConfig',
            'ops.staff/myProfileConfigurePackages',
            'ops.staff/myProfileUpdatePackageConfig',
            'ops.staff/myProfileCreatePackage',
            'ops.staff/myProfileUpdateStaffPackage',
            'ops.staff/myProfileDeletePackage',
            'ops.staff/myProfileAddonList',
            'ops.staff/myProfileAddonAdd',
            'ops.staff/myProfileAddonUpdate',
            'ops.staff/myProfileAddonDelete',
            'ops.staff/myProfileRegionEnabledCityOptions',
            'ops.staff/myProfileRegionDistrictOptions',
            'ops.region/enabledCityOptions',
            'ops.region/districtOptions',
            'ops.staff/myProfileBannerList',
            'ops.staff/myProfileBannerAdd',
            'ops.staff/myProfileBannerEdit',
            'ops.staff/myProfileBannerDelete',
            'ops.staff/myProfileBannerSort',
            'ops.staff/myProfileBannerConfig',
            'ops.staff/getAddonConfig',
            'ops.staff/myCoupleQuestionnaireConfig',
            'ops.staff/myCoupleQuestionnaireSave',
            'ops.staff/myCoupleQuestionnairePublish',
            'ops.staff/myCoupleQuestionnaireTasks',
            'ops.staff/myCoupleQuestionnaireTaskDetail',
            'ops.staff/myCoupleQuestionnaireSend',
            'ops.staffWork/lists',
            'ops.staffWork/detail',
            'ops.staffWork/add',
            'ops.staffWork/edit',
            'ops.staffWork/delete',
            'ops.staffWork/batchDelete',
            'ops.staffWork/changeStatus',
            'ops.staffWork/setCover',
            'ops.staffCertificate/lists',
            'ops.staffCertificate/detail',
            'ops.staffCertificate/add',
            'ops.staffCertificate/edit',
            'ops.staffCertificate/delete',
            'ops.staffCertificate/batchDelete',
            'ops.staff/myScheduleConfirmLetterConfig',
            'ops.staff/myScheduleConfirmLetterSave',
            'ops.staff/myScheduleConfirmLetterPreview',
            'ops.staff/myScheduleConfirmLetterCopy',
            'ops.staff/myScheduleConfirmLetterSetDefault',
            'ops.staff/myScheduleConfirmLetterDisable',
            'ops.staff/myScheduleConfirmLetterGenerate',
            'ops.staff/myScheduleConfirmLetterHistory',
            'ops.staff/myScheduleConfirmLetterEnable',
            'ops.staff/myScheduleConfirmLetterDetail',
            'ops.staff/myScheduleConfirmLetterAssets',
            'ops.staff/myScheduleConfirmLetterRecords',
            'ops.order/offlineMainPackages',
            'ops.order/offlineRoleCandidates',
            'ops.order/estimateOffline',
            'ops.order/addOffline',
            'ops.order/customerOptions',
            'ops.order/myOrderConfirm',
            'ops.order/myOrderStartService',
            'ops.order/myOrderComplete',
            'ops.order/myOrderDirectReschedule',
            'ops.order/addCommercial',
            'ops.order/uploadOfflineVoucher',
            'ops.order/bindUser',
            'ops.order/myOrderCancel',
            'ops.schedule/myCalendarBatchSet',
            'ops.schedule/myCalendarSetStatus',
            'ops.schedule/myCalendarUnlock',
            'ops.scheduleRule/myRuleSave',
            'ops.scheduleRule/myRuleDelete',
            'ops.scheduleRule/myRuleChangeStatus',
            'ops.booking/myBookingCancel',
            'ops.booking/myBookingConfirm',
            'ops.waitlist/myWaitlistBatchNotify',
            'ops.waitlist/myWaitlistConvert',
            'ops.waitlist/myWaitlistInvalidate',
            'ops.waitlist/myWaitlistNotify',
            'growth.dynamic/myDynamicAdd',
            'growth.dynamic/myDynamicEdit',
            'growth.dynamic/myDynamicDelete',
            'finance.settlement/myLists',
            'finance.settlement/myDetail',
            'finance.settlement/mySync',
            // 婚礼军火库（服务人员自助维护本人私有曲库与母版，查看平台公共库）
            'ops.weddingArsenal/overview',
            'ops.weddingArsenal/trackLists',
            'ops.weddingArsenal/trackSave',
            'ops.weddingArsenal/trackDelete',
            'ops.weddingArsenal/blockLists',
            'ops.weddingArsenal/blockSave',
            'ops.weddingArsenal/blockDelete',
            'ops.weddingArsenal/flowLists',
            'ops.weddingArsenal/flowSave',
            'ops.weddingArsenal/flowDelete',
            'ops.weddingArsenal/dayPlanLists',
            'ops.weddingArsenal/dayPlanSave',
            'ops.weddingArsenal/dayPlanDelete',
            'ops.weddingArsenal/cloneToStaff',
            // 婚礼方案装配台（服务人员按参与订单隔离访问）
            'ops.weddingWorkspace/orderLists',
            'ops.weddingWorkspace/detail',
            'ops.weddingWorkspace/syncQuestionnaire',
            'ops.weddingWorkspace/saveMeta',
            'ops.weddingWorkspace/applyFlowTemplate',
            'ops.weddingWorkspace/saveProgram',
            'ops.weddingWorkspace/publishProgram',
            'ops.weddingWorkspace/timelineLists',
            'ops.weddingWorkspace/applyDayPlanTemplates',
            'ops.weddingWorkspace/saveTimeline',
            'ops.weddingWorkspace/shiftTimeline',
            'ops.weddingWorkspace/resetTimelineDelay',
            'ops.weddingWorkspace/toggleTimelineDone',
            'ops.weddingWorkspace/materialLists',
            'ops.weddingWorkspace/saveMaterials',
            'ops.weddingWorkspace/speechLists',
            'ops.weddingWorkspace/generatePadCode',
            'ops.weddingWorkspace/saveMemorialPhotos',
            'ops.weddingWorkspace/publishMemorial',
            'ops.weddingWorkspace/saveAsTemplate',
            // 婚礼现场互动「摇一摇 + 多屏投屏」（服务人员按参与订单隔离访问）
            'ops.weddingInteract/detail',
            'ops.weddingInteract/saveConfig',
            'ops.weddingInteract/saveRound',
            'ops.weddingInteract/deleteRound',
            'ops.weddingInteract/reorderRounds',
            'ops.weddingInteract/switchMode',
            'ops.weddingInteract/clearRehearsal',
            'ops.weddingInteract/records',
            'ops.weddingInteract/blessings',
            'ops.weddingInteract/hideBlessing',
            'ops.weddingInteract/verifyPrize',
            'ops.weddingInteract/funnelStats',
            'ops.weddingInteract/precheck',
            'ops.weddingInteract/qrcode',
        ];

        $leaderServiceUris = [
            'ops.staff/myTeamSummary',
            'ops.staff/myTeamMembers',
            'ops.staff/myTeamMemberDetail',
            'ops.staff/myTeamMemberUpdate',
            'ops.staffWork/audit',
            'ops.staffWork/batchAudit',
            'ops.staffCertificate/audit',
            'ops.staffCertificate/batchAudit',
            'ops.staffTagReview/lists',
            'ops.staffTagReview/detail',
            'ops.staffTagReview/approve',
            'ops.staffTagReview/reject',
            'ops.staffTagReview/batchApprove',
            'ops.staffTagReview/batchReject',
            'growth.dynamic/lists',
            'growth.dynamic/detail',
            'growth.dynamic/audit',
            'growth.dynamic/typeOptions',
            'growth.dynamic/statusOptions',
        ];

        if (!in_array($accessUri, array_map(fn ($item) => strtolower(Str::camel($item)), $selfServiceUris), true)) {
            if (!in_array($accessUri, array_map(fn ($item) => strtolower(Str::camel($item)), $leaderServiceUris), true)) {
                return false;
            }
            return StaffService::isStaffTeamLeaderByAdminId((int)($adminInfo['admin_id'] ?? 0), $adminInfo);
        }

        return StaffService::getStaffScopeId((int)($adminInfo['admin_id'] ?? 0), $adminInfo) > 0;
    }

    protected function isForcePasswordResetAllowed(string $accessUri): bool
    {
        $allowedUris = [
            'auth.admin/mySelf',
            'auth.admin/editSelf',
            'login/logout',
        ];

        return in_array($accessUri, array_map(fn ($item) => strtolower(Str::camel($item)), $allowedUris), true);
    }

    /** 仅放行操作当前账号自身或按当前账号过滤的基础入口。 */
    protected function isPublicPermission(string $accessUri): bool
    {
        return $this->isForcePasswordResetAllowed($accessUri) || in_array($accessUri, [
            'auth.admin/bindingentry', 'auth.admin/bindingconfirm', 'auth.admin/bindingrevoke',
            'auth.menu/route',
            // 经营看板查看权限：任何登录管理员都只能查询"自己"是否有权，不涉及他人数据
            'workbench/dashboardpermission',
            'file/lists', 'file/listcate', 'file/addcate', 'file/editcate', 'file/delcate',
            'file/delete', 'file/move', 'file/rename', 'content.material/listcate',
            'file/saveaudiometa', 'upload/image', 'upload/video', 'upload/file', 'upload/audio',
        ], true);
    }



    /**
     * @notes 格式化URL
     * @param array $data
     * @return array|string[]
     * @author 段誉
     * @date 2022/7/7 15:39
     */
    public function formatUrl(array $data)
    {
        return array_map(function ($item) {
            return strtolower(Str::camel($item));
        }, $data);
    }

}
