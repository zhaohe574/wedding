<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 经营看板逻辑（后台 RBAC 侧）
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\dashboard;

use app\adminapi\logic\financial\FinancialReportLogic;
use app\adminapi\logic\order\OrderLogic as AdminOrderLogic;
use app\common\logic\BaseLogic;
use app\common\model\order\Order;
use app\common\model\schedule\Waitlist;
use app\common\model\service\ServiceCategory;
use app\common\model\staff\Staff;
use app\common\service\ScheduleStatsService;
use think\facade\Db;

/**
 * 经营看板逻辑
 * 财务数据只经后台 RBAC（AuthMiddleware + la_system_menu 节点）暴露。
 * Class DashboardLogic
 * @package app\adminapi\logic\dashboard
 */
class DashboardLogic extends BaseLogic
{
    /**
     * @notes 财务概览
     */
    public static function overview(array $params): array
    {
        return FinancialReportLogic::overview($params);
    }

    /**
     * @notes 收入趋势
     */
    public static function incomeTrend(array $params): array
    {
        return FinancialReportLogic::incomeTrend($params);
    }

    /**
     * @notes 订单统计
     */
    public static function orderStats(array $params): array
    {
        return AdminOrderLogic::statistics($params);
    }

    /**
     * @notes 团队总览
     */
    public static function teamOverview(array $params = []): array
    {
        return [
            'team' => self::getTeamStats(),
            'capacity' => self::getCapacityStats($params),
            'todo' => self::getTodoStats(),
            'members' => self::getMemberLoadList(),
        ];
    }

    /**
     * @notes 团队基础统计
     */
    private static function getTeamStats(): array
    {
        $baseQuery = Staff::whereNull('delete_time');
        $activeQuery = Staff::whereNull('delete_time')
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS);

        return [
            'total_staff' => (int) (clone $baseQuery)->count(),
            'active_staff' => (int) (clone $activeQuery)->count(),
            'recommended_staff' => (int) (clone $activeQuery)->where('is_recommend', 1)->count(),
        ];
    }

    /**
     * @notes 当前月档期占用统计
     */
    private static function getCapacityStats(array $params): array
    {
        // end_date 为空串或非法字符串时 strtotime 返回 false，直接传给 date() 会让统计退化到 1970-01
        $rawAnchor = trim((string) ($params['end_date'] ?? ''));
        $anchorTs = $rawAnchor !== '' ? strtotime($rawAnchor) : false;
        if ($anchorTs === false) {
            $anchorTs = time();
        }
        $monthStart = date('Y-m-01', $anchorTs);
        $monthEnd = date('Y-m-t', $anchorTs);

        $activeStaffIds = ScheduleStatsService::getActiveStaffIds();
        $stats = ScheduleStatsService::getRangeCapacityStats($activeStaffIds, $monthStart, $monthEnd);

        return [
            'month_label' => date('Y-m', $anchorTs),
            'month_total_slots' => $stats['total'],
            'month_available_slots' => $stats['available'],
            'month_booked_slots' => $stats['booked'],
            'month_occupied_slots' => $stats['occupied'],
            'month_unavailable_slots' => $stats['unavailable'],
            'month_reserved_slots' => $stats['reserved'],
            'month_locked_slots' => $stats['locked'],
            'month_calendar_slots' => $stats['calendar_total'],
            'booking_rate' => $stats['booking_rate'],
        ];
    }

    /**
     * @notes 团队待办统计
     */
    private static function getTodoStats(): array
    {
        $pendingConfirm = (int) Order::whereNull('delete_time')
            ->where('order_status', Order::STATUS_PENDING_CONFIRM)
            ->count();
        $pendingPay = (int) Order::whereNull('delete_time')
            ->where('order_status', Order::STATUS_PENDING_PAY)
            ->count();
        $inService = (int) Order::whereNull('delete_time')
            ->where('order_status', Order::STATUS_IN_SERVICE)
            ->count();
        $waitlistTotal = (int) Waitlist::whereIn('notify_status', [
            Waitlist::NOTIFY_STATUS_PENDING,
            Waitlist::NOTIFY_STATUS_NOTIFIED,
        ])->count();

        return [
            'pending_confirm' => $pendingConfirm,
            'pending_pay' => $pendingPay,
            'in_service' => $inService,
            'waitlist_total' => $waitlistTotal,
            'total' => $pendingConfirm + $pendingPay + $waitlistTotal,
        ];
    }

    /**
     * @notes 成员负载列表
     */
    private static function getMemberLoadList(): array
    {
        // Staff::$append 里的 category_name / tag_names 是逐行子查询（3×N N+1 风暴）。
        // 查询级 ->append([]) 会被 think-orm 的 !empty() 判断跳过，这里再对模型集合显式清空，
        // 既保留 getAvatarAttr 头像 URL 补全，也不再触发 category_name / tag_names 逐行子查询；
        // category_name 改为下方一次 whereIn 批量回填。
        $staffList = Staff::whereNull('delete_time')
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->field('id,name,avatar,category_id,is_recommend')
            ->append([])
            ->select();

        if ($staffList->isEmpty()) {
            return [];
        }

        $staffList->append([], false);
        $staffRows = $staffList->toArray();
        $staffIds = array_values(array_unique(array_map('intval', array_column($staffRows, 'id'))));

        // 分类名批量回填：单次查询替代每行的 ServiceCategory::find()
        $categoryIds = [];
        foreach ($staffRows as $staffRow) {
            $categoryId = (int) ($staffRow['category_id'] ?? 0);
            if ($categoryId > 0) {
                $categoryIds[$categoryId] = $categoryId;
            }
        }
        $categoryMap = [];
        if (!empty($categoryIds)) {
            $categoryMap = ServiceCategory::whereIn('id', array_values($categoryIds))->column('name', 'id');
        }

        $recentStartTime = strtotime(date('Y-m-d 00:00:00', strtotime('-29 days')));
        $recentEndTime = time();
        $upcomingStartDate = date('Y-m-d');
        $upcomingEndDate = date('Y-m-d', strtotime('+29 days'));

        $recentOrderMap = Db::name('order_item')
            ->alias('oi')
            ->join('order o', 'o.id = oi.order_id')
            ->whereIn('oi.staff_id', $staffIds)
            ->whereBetween('o.create_time', [$recentStartTime, $recentEndTime])
            ->whereNull('o.delete_time')
            ->group('oi.staff_id')
            ->column('COUNT(DISTINCT oi.order_id) as count', 'oi.staff_id');

        $pendingOrderMap = Db::name('order_item')
            ->alias('oi')
            ->join('order o', 'o.id = oi.order_id')
            ->whereIn('oi.staff_id', $staffIds)
            ->whereNull('o.delete_time')
            ->whereIn('o.order_status', [
                Order::STATUS_PENDING_CONFIRM,
                Order::STATUS_PENDING_PAY,
            ])
            ->group('oi.staff_id')
            ->column('COUNT(DISTINCT oi.order_id) as count', 'oi.staff_id');

        $upcomingBookedMap = ScheduleStatsService::getStaffOccupiedCountBatch(
            $staffIds,
            $upcomingStartDate,
            $upcomingEndDate
        );

        $waitlistMap = Waitlist::whereIn('staff_id', $staffIds)
            ->whereIn('notify_status', [
                Waitlist::NOTIFY_STATUS_PENDING,
                Waitlist::NOTIFY_STATUS_NOTIFIED,
            ])
            ->group('staff_id')
            ->column('COUNT(*) as count', 'staff_id');

        $members = [];
        foreach ($staffRows as $staff) {
            $staffId = (int) ($staff['id'] ?? 0);
            $recentOrderCount = (int) ($recentOrderMap[$staffId] ?? 0);
            $upcomingBookedSlots = (int) ($upcomingBookedMap[$staffId] ?? 0);
            $followUpCount = (int) ($pendingOrderMap[$staffId] ?? 0) + (int) ($waitlistMap[$staffId] ?? 0);

            $members[] = [
                'id' => $staffId,
                'name' => (string) ($staff['name'] ?? ''),
                'avatar' => (string) ($staff['avatar'] ?? ''),
                'category_name' => (string) ($categoryMap[(int) ($staff['category_id'] ?? 0)] ?? ''),
                'is_recommend' => (int) ($staff['is_recommend'] ?? 0),
                'recent_order_count' => $recentOrderCount,
                'upcoming_booked_slots' => $upcomingBookedSlots,
                'follow_up_count' => $followUpCount,
                'load_level' => self::resolveLoadLevel($recentOrderCount, $upcomingBookedSlots, $followUpCount),
            ];
        }

        usort($members, static function (array $a, array $b) {
            return [$b['upcoming_booked_slots'], $b['recent_order_count'], $b['follow_up_count']]
                <=> [$a['upcoming_booked_slots'], $a['recent_order_count'], $a['follow_up_count']];
        });

        return array_slice($members, 0, 5);
    }

    /**
     * @notes 负载等级
     */
    private static function resolveLoadLevel(int $recentOrderCount, int $upcomingBookedSlots, int $followUpCount): string
    {
        if ($upcomingBookedSlots >= 8 || $followUpCount >= 4) {
            return '高负载';
        }

        if ($upcomingBookedSlots >= 3 || $recentOrderCount >= 3) {
            return '平稳';
        }

        return '可分配';
    }
}
