<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序管理员活动核销访问鉴权
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\AdminAuthCache;
use app\common\model\auth\Admin;
use think\facade\Log;

/**
 * 小程序端活动核销访问鉴权（仅限授权后台管理员，禁止普通服务人员访问）。
 *
 * 判定口径与 DashboardAccessService 保持一致：
 *   1. 小程序用户须绑定启用的后台管理员账号（la_admin.user_id = $userId && disable = 0）；
 *   2. 超级管理员（root = 1）直接放行；
 *   3. 非超管管理员须拥有后台已登记权限节点 `growth.dynamic/activityCheckin`。
 */
class ActivityCheckinAccessService
{
    /** 活动签到核销权限节点 */
    public const NODE_CHECKIN = 'growth.dynamic/activityCheckin';
    /** 活动核销预览权限节点 */
    public const NODE_PREVIEW = 'growth.dynamic/activityCheckinPreview';

    /**
     * @notes 解析具备活动核销权限的绑定后台管理员 ID；无权限返回 0
     */
    public static function resolveAdminId(int $userId, string $node = self::NODE_CHECKIN): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $adminId = DashboardAccessService::getBoundAdminId($userId);
        if ($adminId <= 0) {
            return 0;
        }

        $admin = Admin::where('id', $adminId)->find();
        if (!$admin || (int)$admin->disable === 1) {
            return 0;
        }

        if ((int)$admin->root === 1) {
            return (int)$admin->id;
        }

        $target = DashboardAccessService::normalizeUri($node);
        try {
            $authCache = new AdminAuthCache($adminId);
            $allUri = DashboardAccessService::normalizeUriList($authCache->getAllUri() ?: []);
            if (!in_array($target, $allUri, true)) {
                return 0;
            }
            $adminUri = DashboardAccessService::normalizeUriList($authCache->getAdminUri() ?: []);
            return in_array($target, $adminUri, true) ? (int)$admin->id : 0;
        } catch (\Throwable $e) {
            Log::write('活动核销权限校验失败：' . $e->getMessage());
            return 0;
        }
    }

    /**
     * @notes 判断小程序用户是否具备管理员活动核销入口权限
     */
    public static function canAccess(int $userId): bool
    {
        return self::resolveAdminId($userId, self::NODE_CHECKIN) > 0;
    }
}
