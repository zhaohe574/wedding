<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 婚礼协同主舱权限解析服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\WeddingPadCodeSafeCache;
use app\common\model\order\OrderItem;
use app\common\model\staff\Staff;
use app\common\model\wedding\OrderWeddingWorkspace;

/**
 * 铁三角同场零配置权限解析
 *
 * 根据订单服务人员与主舱增派成员推断主持人 / 管家 / 督导角色，
 * 并校验服务人员能否进入订单婚礼协同主舱。
 *
 * Class WeddingWorkspaceAccessService
 * @package app\common\service
 */
class WeddingWorkspaceAccessService
{
    public const ROLE_MC = 'mc';
    public const ROLE_BUTLER = 'butler';
    public const ROLE_DIRECTOR = 'director';

    /**
     * @notes 按服务分类名称推断铁三角角色
     */
    public static function inferCrewRoleByCategory(string $categoryName): string
    {
        $name = trim($categoryName);
        if ($name === '') {
            return self::ROLE_MC;
        }
        if (preg_match('/管家|统筹|秘书/u', $name) === 1) {
            return self::ROLE_BUTLER;
        }
        if (preg_match('/督导|场控|音控|执行|DJ/ui', $name) === 1) {
            return self::ROLE_DIRECTOR;
        }
        return self::ROLE_MC;
    }

    /**
     * @notes 解析服务人员在目标订单中的铁三角角色与团队
     * @return array{
     *     allowed: bool,
     *     default_role: string,
     *     can_switch_roles: bool,
     *     is_lead: bool,
     *     crew_members: array
     * }
     */
    public static function resolveRole(int $staffId, int $orderId): array
    {
        $crewMembers = [];
        $seen = [];

        $items = OrderItem::where('order_id', $orderId)
            ->where('staff_id', '>', 0)
            ->whereIn('item_type', [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF])
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->field('staff_id, staff_name')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $staffInfoMap = self::loadStaffInfoMap(array_column($items, 'staff_id'));
        foreach ($items as $item) {
            $sid = (int)($item['staff_id'] ?? 0);
            if ($sid <= 0 || isset($seen[$sid])) {
                continue;
            }
            $info = $staffInfoMap[$sid] ?? [];
            $categoryName = trim((string)($info['category_name'] ?? ''));
            $crewMembers[] = [
                'staff_id' => $sid,
                'name' => trim((string)($info['name'] ?? '')) ?: trim((string)($item['staff_name'] ?? '')),
                'avatar' => (string)($info['avatar'] ?? ''),
                'mobile' => (string)($info['mobile'] ?? ''),
                'category_name' => $categoryName,
                'role' => self::inferCrewRoleByCategory($categoryName),
                'source' => 'order',
            ];
            $seen[$sid] = true;
        }

        $workspace = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        $leadStaffId = $workspace ? (int)$workspace->lead_staff_id : 0;

        if ($workspace) {
            foreach (OrderWeddingWorkspace::decodeArray($workspace->extra_collaborators_json) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $sid = (int)($item['staff_id'] ?? 0);
                if ($sid <= 0 || isset($seen[$sid])) {
                    continue;
                }
                $role = (string)($item['role'] ?? self::ROLE_MC);
                if (!in_array($role, [self::ROLE_MC, self::ROLE_BUTLER, self::ROLE_DIRECTOR], true)) {
                    $role = self::ROLE_MC;
                }
                $categoryName = trim((string)($item['category_name'] ?? ''));
                if ($categoryName === '') {
                    $categoryName = self::roleLabel($role);
                }
                $crewMembers[] = [
                    'staff_id' => $sid,
                    'name' => trim((string)($item['name'] ?? '')),
                    'avatar' => self::normalizeAvatar($item['avatar'] ?? ''),
                    'mobile' => trim((string)($item['mobile'] ?? '')),
                    'category_name' => $categoryName,
                    'role' => $role,
                    'source' => 'extra',
                ];
                $seen[$sid] = true;
            }
        }

        $defaultRole = self::ROLE_MC;
        foreach ($crewMembers as $member) {
            if ((int)$member['staff_id'] === $staffId) {
                $defaultRole = (string)$member['role'];
                break;
            }
        }

        return [
            'allowed' => $staffId > 0 && (isset($seen[$staffId]) || $leadStaffId === $staffId),
            'default_role' => $defaultRole,
            'can_switch_roles' => true,
            'is_lead' => $staffId > 0 && $leadStaffId === $staffId,
            'crew_members' => $crewMembers,
        ];
    }

    /**
     * @notes 校验服务人员能否访问订单婚礼协同主舱；平台管理员直接放行
     */
    public static function assertStaffCanAccessOrder(int $staffId, int $orderId, bool $isPlatformAdmin = false): array
    {
        if ($isPlatformAdmin) {
            $context = self::resolveRole(0, $orderId);
            $context['allowed'] = true;
            $context['default_role'] = self::ROLE_MC;
            $context['can_switch_roles'] = true;
            $context['is_lead'] = true;
            return $context;
        }

        $context = self::resolveRole($staffId, $orderId);
        if (!$context['allowed']) {
            throw new \RuntimeException('无权访问该订单的婚礼协同主舱');
        }
        return $context;
    }

    /**
     * @notes 按新人协同分享令牌定位主舱
     */
    public static function resolveWorkspaceByShareToken(string $shareToken): OrderWeddingWorkspace
    {
        $token = trim($shareToken);
        if ($token === '') {
            throw new \RuntimeException('婚礼空间链接无效或已失效');
        }
        $workspace = OrderWeddingWorkspace::where('couple_share_token', $token)->find();
        if (!$workspace) {
            throw new \RuntimeException('婚礼空间链接无效或已失效');
        }
        return $workspace;
    }

    /**
     * @notes 按 8 位数字 + 大小写字母场控口令定位主舱（校验有效期内，严格区分大小写），同一 IP 连续输错自动锁定
     */
    public static function resolveWorkspaceByPadCode(string $padCode, ?string $clientIp = null): OrderWeddingWorkspace
    {
        $guard = new WeddingPadCodeSafeCache($clientIp);
        // 已锁定直接拦截：零 DB 查询，避免计时侧信道
        $guard->assertSafe();

        $code = trim($padCode);
        $workspace = null;
        if (preg_match('/^[A-Za-z0-9]{8}$/', $code) === 1) {
            $workspace = OrderWeddingWorkspace::where('pad_console_code', $code)
                ->where('pad_console_expire_at', '>', time())
                ->find();
            // MySQL pad_console_code 为 utf8mb4_general_ci（大小写不敏感），
            // 必须在 PHP 中做严格区分大小写的常量时间比对，大小写不一致视为错误口令
            if ($workspace !== null && !hash_equals((string)$workspace->pad_console_code, $code)) {
                $workspace = null;
            }
        }

        if (!$workspace) {
            $state = $guard->recordFailure();
            if ($state['locked']) {
                throw new \RuntimeException(
                    "场控口令连续输错 5 次，已临时锁定，请 {$state['lock_minutes']} 分钟后再试"
                );
            }
            throw new \RuntimeException(
                "场控口令无效或已过期（还可尝试 {$state['remaining_attempts']} 次）"
            );
        }

        $guard->relieve();
        return $workspace;
    }

    /**
     * @notes 批量加载服务人员展示信息
     * @return array<int, array{name:string,avatar:string,mobile:string,category_name:string}>
     */
    private static function loadStaffInfoMap(array $staffIds): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (empty($staffIds)) {
            return [];
        }

        $rows = Staff::whereIn('id', $staffIds)
            ->field('id, name, avatar, mobile, category_id')
            ->append(['category_name'])
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = [
                'name' => (string)($row['name'] ?? ''),
                'avatar' => (string)($row['avatar'] ?? ''),
                'mobile' => (string)($row['mobile'] ?? ''),
                'category_name' => (string)($row['category_name'] ?? ''),
            ];
        }
        return $map;
    }

    private static function roleLabel(string $role): string
    {
        return ['mc' => '主持人', 'butler' => '管家', 'director' => '督导'][$role] ?? '主持人';
    }

    private static function normalizeAvatar($raw): string
    {
        $avatar = trim((string)$raw);
        return $avatar === '' ? '' : FileService::getFileUrl($avatar);
    }
}
