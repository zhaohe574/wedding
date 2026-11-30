<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 档期统计统一口径
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\schedule\ManualSchedule;
use app\common\model\schedule\Schedule;
use app\common\model\staff\Staff;

/**
 * 全端档期统计的单一事实源。
 *
 * 业务口径（2026-11 起）：
 *   `la_schedule` 采用稀疏存储，默认空闲可接。只要不是标明不可接
 *   （STATUS_UNAVAILABLE = 0）的日期，都算作可用档期：
 *     - 无数据库记录的日期；
 *     - 显式 STATUS_AVAILABLE = 1 的日期；
 *     - 已过期的临时锁定（STATUS_LOCKED = 3 且 lock_expire_time 已小于当前时间）。
 *
 * 所有月度占用、可约余量、成员负载、14 天可约天数都必须走本服务，
 * 禁止各业务再自行按 status 拼 count 查询。
 */
class ScheduleStatsService
{
    /**
     * @notes 单日档期状态分类（纯函数，不查库）
     *
     * 返回互斥分类：booked / reserved / locked / unavailable / available。
     * 过期临时锁（lock_expire_time > 0 且 < $now）视为无效锁，落回可用。
     *
     * @param array|null $record 档期记录（含 status、lock_expire_time），无记录传 null
     * @param bool $hasPaidOrder 该日是否有已付款订单占用
     * @param bool $hasManual 该日是否有未取消的线下档期
     * @param int $now 当前时间戳
     * @param bool $countActiveLockAsOccupied 有效临时锁是否计为占用（后台视角 true，服务人员视角 false）
     * @return string
     */
    public static function classifySlot(
        ?array $record,
        bool $hasPaidOrder,
        bool $hasManual,
        int $now,
        bool $countActiveLockAsOccupied = true
    ): string {
        $status = $record !== null
            ? (int) ($record['status'] ?? Schedule::STATUS_AVAILABLE)
            : Schedule::STATUS_AVAILABLE;
        $lockExpireTime = $record !== null ? (int) ($record['lock_expire_time'] ?? 0) : 0;
        $isActiveLock = $status === Schedule::STATUS_LOCKED
            && ($lockExpireTime === 0 || $lockExpireTime >= $now);

        if ($hasPaidOrder || $status === Schedule::STATUS_BOOKED) {
            return 'booked';
        }

        if ($hasManual || $status === Schedule::STATUS_RESERVED) {
            return 'reserved';
        }

        if ($isActiveLock) {
            return $countActiveLockAsOccupied ? 'locked' : 'available';
        }

        if ($status === Schedule::STATUS_UNAVAILABLE) {
            return 'unavailable';
        }

        return 'available';
    }

    /**
     * @notes 稀疏档期汇总（纯函数，不查库）
     *
     * 只遍历 $scheduleMap / $paidOrderMap / $manualMap 中出现过的 (staff_id, date) 并集键，
     * 复杂度为 O(稀疏记录数)，不做 N×M 全展开。
     *
     * @param int $staffCount 人员数
     * @param int $daysCount 窗口天数（含首尾）
     * @param array $scheduleMap [staff_id => [date => record]]
     * @param array $paidOrderMap [staff_id => [date => true]]
     * @param array $manualMap [staff_id => [date => true]]
     * @param int $now 当前时间戳
     * @param bool $countActiveLockAsOccupied 有效临时锁是否计为占用
     * @return array
     */
    public static function summarizeSparseSlots(
        int $staffCount,
        int $daysCount,
        array $scheduleMap,
        array $paidOrderMap,
        array $manualMap,
        int $now,
        bool $countActiveLockAsOccupied = true
    ): array {
        $calendarTotal = max(0, $staffCount) * max(0, $daysCount);

        $keys = [];
        foreach ([$scheduleMap, $paidOrderMap, $manualMap] as $map) {
            foreach ($map as $staffId => $dates) {
                if (!is_array($dates)) {
                    continue;
                }
                foreach ($dates as $date => $value) {
                    $keys[(int) $staffId . '|' . (string) $date] = [(int) $staffId, (string) $date];
                }
            }
        }

        $booked = 0;
        $reserved = 0;
        $locked = 0;
        $unavailable = 0;

        foreach ($keys as [$staffId, $date]) {
            $record = $scheduleMap[$staffId][$date] ?? null;
            $state = self::classifySlot(
                is_array($record) ? $record : null,
                !empty($paidOrderMap[$staffId][$date]),
                !empty($manualMap[$staffId][$date]),
                $now,
                $countActiveLockAsOccupied
            );

            if ($state === 'booked') {
                $booked++;
            } elseif ($state === 'reserved') {
                $reserved++;
            } elseif ($state === 'locked') {
                $locked++;
            } elseif ($state === 'unavailable') {
                $unavailable++;
            }
        }

        $occupied = $booked + $reserved + $locked;
        $total = max(0, $calendarTotal - $unavailable);
        $available = max(0, $total - $occupied);
        $bookingRate = $total > 0 ? round(min(100, $occupied / $total * 100), 1) : 0.0;
        $bookingRate2 = $total > 0 ? round(min(100, $occupied / $total * 100), 2) : 0.0;

        return [
            'calendar_total' => $calendarTotal,
            'total' => $total,
            'available' => $available,
            'booked' => $booked,
            'reserved' => $reserved,
            'locked' => $locked,
            'occupied' => $occupied,
            'unavailable' => $unavailable,
            'booking_rate' => $bookingRate,
            'booking_rate_2' => $bookingRate2,
        ];
    }

    /**
     * @notes 批量加载窗口内的档期事件（固定 3 条 SQL，无 N+1）
     *
     * @param array $staffIds
     * @param string $startDate
     * @param string $endDate
     * @return array [scheduleMap, paidOrderMap, manualMap]
     */
    public static function loadWindowEventMaps(array $staffIds, string $startDate, string $endDate): array
    {
        $staffIds = self::normalizeStaffIds($staffIds);
        if (empty($staffIds)) {
            return [[], [], []];
        }

        $scheduleRows = Schedule::whereIn('staff_id', $staffIds)
            ->whereBetween('schedule_date', [$startDate, $endDate])
            ->where('time_slot', Schedule::TIME_SLOT_ALL)
            ->field('staff_id, schedule_date, status, lock_expire_time')
            ->select()
            ->toArray();

        $scheduleMap = [];
        foreach ($scheduleRows as $row) {
            $staffId = (int) ($row['staff_id'] ?? 0);
            $date = (string) ($row['schedule_date'] ?? '');
            if ($staffId <= 0 || $date === '') {
                continue;
            }
            $scheduleMap[$staffId][$date] = $row;
        }

        $manualRows = ManualSchedule::whereIn('staff_id', $staffIds)
            ->whereBetween('schedule_date', [$startDate, $endDate])
            ->where('status', '<>', ManualSchedule::STATUS_CANCELLED)
            ->field('staff_id, schedule_date')
            ->select()
            ->toArray();

        $manualMap = [];
        foreach ($manualRows as $row) {
            $staffId = (int) ($row['staff_id'] ?? 0);
            $date = (string) ($row['schedule_date'] ?? '');
            if ($staffId <= 0 || $date === '') {
                continue;
            }
            $manualMap[$staffId][$date] = true;
        }

        $paidRows = ScheduleOccupancyService::occupancyQuery()
            ->whereIn('oi.staff_id', $staffIds)
            ->whereBetween('oi.service_date', [$startDate, $endDate])
            ->field('oi.staff_id, oi.service_date')
            ->group('oi.staff_id, oi.service_date')
            ->select()
            ->toArray();

        $paidOrderMap = [];
        foreach ($paidRows as $row) {
            $staffId = (int) ($row['staff_id'] ?? 0);
            $date = (string) ($row['service_date'] ?? '');
            if ($staffId <= 0 || $date === '') {
                continue;
            }
            $paidOrderMap[$staffId][$date] = true;
        }

        return [$scheduleMap, $paidOrderMap, $manualMap];
    }

    /**
     * @notes 当前在职、审核通过的服务人员 ID
     *
     * @return array
     */
    public static function getActiveStaffIds(): array
    {
        $ids = Staff::whereNull('delete_time')
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->column('id');

        return self::normalizeStaffIds(is_array($ids) ? $ids : []);
    }

    /**
     * @notes 区间容量统计（后台驾驶舱 / 档期日历）
     *
     * @param array $staffIds
     * @param string $startDate
     * @param string $endDate
     * @param int|null $now
     * @param bool $countActiveLockAsOccupied
     * @return array
     */
    public static function getRangeCapacityStats(
        array $staffIds,
        string $startDate,
        string $endDate,
        ?int $now = null,
        bool $countActiveLockAsOccupied = true
    ): array {
        $staffIds = self::normalizeStaffIds($staffIds);
        $daysCount = self::countDays($startDate, $endDate);
        if (empty($staffIds) || $daysCount <= 0) {
            return self::summarizeSparseSlots(0, 0, [], [], [], $now ?? time(), $countActiveLockAsOccupied);
        }

        $now = $now ?? time();
        [$scheduleMap, $paidOrderMap, $manualMap] = self::loadWindowEventMaps($staffIds, $startDate, $endDate);

        return self::summarizeSparseSlots(
            count($staffIds),
            $daysCount,
            $scheduleMap,
            $paidOrderMap,
            $manualMap,
            $now,
            $countActiveLockAsOccupied
        );
    }

    /**
     * @notes 批量统计每人窗口内已占用天数
     *
     * 过期临时锁不计入；档期记录、线下档期、已付款订单按日期去重，不重复计数。
     *
     * @param array $staffIds
     * @param string $startDate
     * @param string $endDate
     * @param int|null $now
     * @param bool $countActiveLockAsOccupied
     * @return array [staff_id => occupied_days]
     */
    public static function getStaffOccupiedCountBatch(
        array $staffIds,
        string $startDate,
        string $endDate,
        ?int $now = null,
        bool $countActiveLockAsOccupied = true
    ): array {
        $staffIds = self::normalizeStaffIds($staffIds);
        if (empty($staffIds)) {
            return [];
        }

        $result = array_fill_keys($staffIds, 0);
        $daysCount = self::countDays($startDate, $endDate);
        if ($daysCount <= 0) {
            return $result;
        }

        $now = $now ?? time();
        [$scheduleMap, $paidOrderMap, $manualMap] = self::loadWindowEventMaps($staffIds, $startDate, $endDate);

        $dates = self::buildDateRange($startDate, $daysCount);
        foreach ($staffIds as $staffId) {
            $occupied = 0;
            foreach ($dates as $date) {
                $record = $scheduleMap[$staffId][$date] ?? null;
                $state = self::classifySlot(
                    is_array($record) ? $record : null,
                    !empty($paidOrderMap[$staffId][$date]),
                    !empty($manualMap[$staffId][$date]),
                    $now,
                    $countActiveLockAsOccupied
                );
                if (in_array($state, ['booked', 'reserved', 'locked'], true)) {
                    $occupied++;
                }
            }
            $result[$staffId] = $occupied;
        }

        return $result;
    }

    /**
     * @notes 批量统计每人窗口内逐日可用状态
     *
     * 供名片海报 14 天可约、团队 14 天热力图、服务人员月度汇总与 profile.scheduleCount 复用。
     *
     * @param array $staffIds
     * @param string $startDate
     * @param string $endDate
     * @param int|null $now
     * @param bool $countActiveLockAsOccupied
     * @return array
     */
    public static function getStaffWindowAvailabilityBatch(
        array $staffIds,
        string $startDate,
        string $endDate,
        ?int $now = null,
        bool $countActiveLockAsOccupied = false
    ): array {
        $staffIds = self::normalizeStaffIds($staffIds);
        if (empty($staffIds)) {
            return [];
        }

        $daysCount = self::countDays($startDate, $endDate);
        if ($daysCount <= 0) {
            return [];
        }

        $now = $now ?? time();
        [$scheduleMap, $paidOrderMap, $manualMap] = self::loadWindowEventMaps($staffIds, $startDate, $endDate);
        $dates = self::buildDateRange($startDate, $daysCount);

        $result = [];
        foreach ($staffIds as $staffId) {
            $availableDays = 0;
            $occupiedDays = 0;
            $unavailableDays = 0;
            $dayMap = [];

            foreach ($dates as $date) {
                $record = $scheduleMap[$staffId][$date] ?? null;
                $state = self::classifySlot(
                    is_array($record) ? $record : null,
                    !empty($paidOrderMap[$staffId][$date]),
                    !empty($manualMap[$staffId][$date]),
                    $now,
                    $countActiveLockAsOccupied
                );

                if (in_array($state, ['booked', 'reserved', 'locked'], true)) {
                    $occupiedDays++;
                } elseif ($state === 'unavailable') {
                    $unavailableDays++;
                } else {
                    $availableDays++;
                }

                $dayMap[$date] = [
                    'state' => $state,
                    'available' => $state === 'available',
                ];
            }

            $result[$staffId] = [
                'available_days' => $availableDays,
                'occupied_days' => $occupiedDays,
                'unavailable_days' => $unavailableDays,
                'days' => $dayMap,
            ];
        }

        return $result;
    }

    /**
     * @notes 规范化人员 ID 为正整数去重数组
     *
     * @param array $staffIds
     * @return array
     */
    private static function normalizeStaffIds(array $staffIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $staffIds),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * @notes 计算含首尾的窗口天数
     *
     * @param string $startDate
     * @param string $endDate
     * @return int
     */
    private static function countDays(string $startDate, string $endDate): int
    {
        $startTs = strtotime($startDate);
        $endTs = strtotime($endDate);
        if ($startTs === false || $endTs === false || $endTs < $startTs) {
            return 0;
        }

        return (int) floor(($endTs - $startTs) / 86400) + 1;
    }

    /**
     * @notes 生成日期列表
     *
     * @param string $startDate
     * @param int $daysCount
     * @return array
     */
    private static function buildDateRange(string $startDate, int $daysCount): array
    {
        $dates = [];
        $startTs = strtotime($startDate);
        if ($startTs === false) {
            return $dates;
        }

        for ($i = 0; $i < $daysCount; $i++) {
            $dates[] = date('Y-m-d', $startTs + $i * 86400);
        }

        return $dates;
    }
}
