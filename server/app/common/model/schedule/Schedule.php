<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 档期模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\schedule;

use app\common\model\BaseModel;
use app\common\model\order\Order;
use app\common\model\staff\Staff;
use app\common\service\RedisLockService;
use app\common\service\ScheduleOccupancyService;

/**
 * 档期模型
 * Class Schedule
 * @package app\common\model\schedule
 */
class Schedule extends BaseModel
{
    protected $name = 'schedule';

    // 时间段
    const TIME_SLOT_ALL = 0;        // 全天
    const TIME_SLOT_MORNING = 1;    // 早礼（已停用，仅兼容旧数据）
    const TIME_SLOT_AFTERNOON = 2;  // 午宴（已停用，仅兼容旧数据）
    const TIME_SLOT_EVENING = 3;    // 晚宴（已停用，仅兼容旧数据）
    const TIME_SLOT_COMMERCIAL = 9; // 商单档期（与正常全天档期隔离，同日允许 1 正常单 + 1 商单）

    // 状态
    const STATUS_UNAVAILABLE = 0;   // 不可用
    const STATUS_AVAILABLE = 1;     // 可预约
    const STATUS_BOOKED = 2;        // 已预约
    const STATUS_LOCKED = 3;        // 已锁定
    const STATUS_RESERVED = 4;      // 内部预留

    // 锁定类型
    const LOCK_TYPE_NORMAL = 0;     // 正常
    const LOCK_TYPE_VIP = 1;        // VIP锁定
    const LOCK_TYPE_INTERNAL = 2;   // 内部预留

    /**
     * @notes 关联工作人员
     * @return \think\model\relation\BelongsTo
     */
    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id', 'id');
    }

    /**
     * @notes 时间段描述获取器
     * @param mixed $value
     * @param array $data
     * @return string
     */
    public function getTimeSlotDescAttr($value, $data): string
    {
        if ((int)($data['time_slot'] ?? self::TIME_SLOT_ALL) === self::TIME_SLOT_COMMERCIAL) {
            return '商单';
        }

        return '全天';
    }

    /**
     * @notes 状态描述获取器
     * @param mixed $value
     * @param array $data
     * @return string
     */
    public function getStatusDescAttr($value, $data): string
    {
        $map = [
            self::STATUS_UNAVAILABLE => '不可用',
            self::STATUS_AVAILABLE => '可预约',
            self::STATUS_BOOKED => '已预约',
            self::STATUS_LOCKED => '已锁定',
            self::STATUS_RESERVED => '内部预留',
        ];
        return $map[(int)($data['status'] ?? self::STATUS_AVAILABLE)] ?? '未知';
    }

    /**
     * @notes 检查档期是否可预约
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @return bool
     */
    public static function isAvailable(int $staffId, string $date, int $timeSlot = 0): bool
    {
        [$available] = self::checkAvailabilityForUserWithReason($staffId, $date, 0, $timeSlot);
        return $available;
    }

    /**
     * @notes 兼容旧调用的可用性检查
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @return bool
     */
    public static function checkAvailable(int $staffId, string $date, int $timeSlot = 0): bool
    {
        return self::isAvailable($staffId, $date, $timeSlot);
    }

    /**
     * @notes 检查档期是否可预约并返回原因
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @return array
     */
    public static function checkAvailabilityWithReason(int $staffId, string $date, int $timeSlot = 0): array
    {
        return self::checkAvailabilityForUserWithReason($staffId, $date, 0, $timeSlot);
    }

    /**
     * @notes 检查档期是否可预约并返回原因（允许识别当前用户持有的有效锁）
     * @param int $staffId
     * @param string $date
     * @param int $userId
     * @param int $timeSlot
     * @return array
     */
    public static function checkAvailabilityForUserWithReason(int $staffId, string $date, int $userId = 0, int $timeSlot = 0): array
    {
        [$ruleAllowed, $ruleReason] = ScheduleRule::checkBookingRule($staffId, $date);
        if (!$ruleAllowed) {
            return [false, $ruleReason];
        }

        return self::isScheduleRecordAvailableWithReason(
            self::findDateSchedule($staffId, $date),
            $userId
        );
    }

    /**
     * @notes 使用 Redis 分布式锁安全锁定档期
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @param int $userId
     * @param int $lockType
     * @param int $lockDuration
     * @return array
     */
    public static function lockScheduleWithRedis(
        int $staffId,
        string $date,
        int $timeSlot,
        int $userId,
        int $lockType = self::LOCK_TYPE_NORMAL,
        int $lockDuration = 900,
        int $lockAcquireRetryCount = 3,
        int $lockAcquireRetryDelay = 100
    ): array
    {
        [$ruleAllowed, $ruleReason] = ScheduleRule::checkBookingRule($staffId, $date);
        if (!$ruleAllowed) {
            return [false, $ruleReason ?: '该日期不可预约'];
        }

        $schedule = self::findDateSchedule($staffId, $date);
        $renewResult = self::tryRenewOwnedLockFast($schedule, $userId, $lockType, $lockDuration);
        if ($renewResult !== null) {
            return $renewResult;
        }

        return RedisLockService::lockScheduleWithRedis(
            $staffId,
            $date,
            self::TIME_SLOT_ALL,
            $userId,
            function () use ($staffId, $date, $userId, $lockType, $lockDuration) {
                return self::lockSchedule($staffId, $date, self::TIME_SLOT_ALL, $userId, $lockType, $lockDuration);
            },
            5,
            $lockAcquireRetryCount,
            $lockAcquireRetryDelay
        );
    }

    /**
     * @notes 批量锁定档期（带 Redis 分布式锁）
     * @param array $scheduleList
     * @param int $userId
     * @param int $lockType
     * @param int $lockDuration
     * @return array
     */
    public static function batchLockWithRedis(array $scheduleList, int $userId, int $lockType = self::LOCK_TYPE_NORMAL, int $lockDuration = 900): array
    {
        $normalizedSchedules = [];
        foreach ($scheduleList as $schedule) {
            $normalizedSchedules[] = [
                (int)($schedule[0] ?? 0),
                (string)($schedule[1] ?? ''),
                self::TIME_SLOT_ALL,
            ];
        }

        return RedisLockService::batchLockSchedules(
            $normalizedSchedules,
            $userId,
            function () use ($normalizedSchedules, $userId, $lockType, $lockDuration) {
                $lockedSchedules = [];
                foreach ($normalizedSchedules as $schedule) {
                    [$success, $message] = self::lockSchedule(
                        (int)$schedule[0],
                        (string)$schedule[1],
                        self::TIME_SLOT_ALL,
                        $userId,
                        $lockType,
                        $lockDuration
                    );
                    if (!$success) {
                        foreach ($lockedSchedules as $locked) {
                            $existingSchedule = self::findDateSchedule((int)$locked[0], (string)$locked[1]);
                            if ($existingSchedule) {
                                self::releaseLock((int)$existingSchedule->id);
                            }
                        }
                        return [false, $message, []];
                    }
                    $lockedSchedules[] = $schedule;
                }

                return [true, '批量锁定成功', $lockedSchedules];
            }
        );
    }

    /**
     * @notes 锁定档期
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @param int $userId
     * @param int $lockType
     * @param int $lockDuration
     * @return array
     */
    public static function lockSchedule(int $staffId, string $date, int $timeSlot, int $userId, int $lockType = self::LOCK_TYPE_NORMAL, int $lockDuration = 900): array
    {
        [$ruleAllowed, $ruleReason] = ScheduleRule::checkBookingRule($staffId, $date);
        if (!$ruleAllowed) {
            return [false, $ruleReason ?: '该日期不可预约'];
        }

        $schedule = self::findDateSchedule($staffId, $date);
        if ($schedule) {
            if ($schedule->status == self::STATUS_LOCKED && (int)$schedule->lock_expire_time > 0 && (int)$schedule->lock_expire_time < time()) {
                self::releaseLock((int)$schedule->id);
                $schedule = self::findDateSchedule($staffId, $date);
            }

            // 历史脏数据：未付款订单遗留的「已预约」记录不再占用档期
            if (self::releaseStaleBookingRecord($schedule, 0)) {
                $schedule = self::findDateSchedule($staffId, $date);
            }

            if ($schedule && (int)$schedule->status === self::STATUS_BOOKED) {
                return [false, self::buildUnavailableReason(self::STATUS_BOOKED)];
            }

            if ($schedule && !in_array((int)$schedule->status, [self::STATUS_AVAILABLE, self::STATUS_LOCKED], true)) {
                return [false, self::buildUnavailableReason((int)$schedule->status)];
            }

            if ($schedule && (int)$schedule->status === self::STATUS_LOCKED) {
                if ((int)$schedule->lock_user_id === $userId) {
                    $schedule->save([
                        'lock_type' => $lockType,
                        'lock_user_id' => $userId,
                        'lock_expire_time' => time() + $lockDuration,
                        'update_time' => time(),
                    ]);
                    return [true, '锁定成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
                }

                return [false, '该日期已被锁定'];
            }

            $result = self::where('id', (int)$schedule->id)
                ->where('version', (int)$schedule->version)
                ->where('status', self::STATUS_AVAILABLE)
                ->update([
                    'time_slot' => self::TIME_SLOT_ALL,
                    'status' => self::STATUS_LOCKED,
                    'lock_type' => $lockType,
                    'lock_user_id' => $userId,
                    'lock_expire_time' => time() + $lockDuration,
                    'version' => (int)$schedule->version + 1,
                    'update_time' => time(),
                ]);

            if (!$result) {
                return [false, '档期已被其他用户抢占'];
            }

            return [true, '锁定成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
        }

        try {
            $schedule = self::create([
                'staff_id' => $staffId,
                'schedule_date' => $date,
                'time_slot' => self::TIME_SLOT_ALL,
                'status' => self::STATUS_LOCKED,
                'lock_type' => $lockType,
                'lock_user_id' => $userId,
                'lock_expire_time' => time() + $lockDuration,
                'version' => 1,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            return [true, '锁定成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'Duplicate') !== false || str_contains($e->getMessage(), '1062')) {
                return [false, '档期已被其他用户抢占'];
            }
            return [false, '锁定失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 临时锁定档期
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @param int $userId
     * @param int $lockDuration
     * @return array
     */
    public static function temporaryLock(int $staffId, string $date, int $timeSlot, int $userId, int $lockDuration = 900): array
    {
        [$success, $message, $scheduleId] = self::lockSchedule(
            $staffId,
            $date,
            self::TIME_SLOT_ALL,
            $userId,
            self::LOCK_TYPE_NORMAL,
            $lockDuration
        );

        return [
            'success' => $success,
            'message' => $message,
            'schedule_id' => (int)($scheduleId ?? 0),
        ];
    }

    /**
     * @notes 确认预约
     * @param int $staffId
     * @param string $date
     * @param int $timeSlot
     * @param int $orderId
     * @param int $userId
     * @return array
     */
    public static function confirmBooking(int $staffId, string $date, int $timeSlot, int $orderId, int $userId): array
    {
        // 已付款订单单日互斥：确认占用前必须确认该人员当天没有其他已付款订单
        try {
            ScheduleOccupancyService::assertDateFree($staffId, $date, $orderId, '占用该档期');
        } catch (\app\common\exception\ScheduleOccupancyException $e) {
            return [false, $e->getMessage()];
        }

        $schedule = self::findDateSchedule($staffId, $date);
        if (!$schedule) {
            try {
                $schedule = self::create([
                    'staff_id' => $staffId,
                    'schedule_date' => $date,
                    'time_slot' => self::TIME_SLOT_ALL,
                    'status' => self::STATUS_BOOKED,
                    'order_id' => $orderId,
                    'lock_type' => self::LOCK_TYPE_NORMAL,
                    'lock_user_id' => 0,
                    'lock_expire_time' => 0,
                    'version' => 1,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
                return [true, '预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'Duplicate') !== false || str_contains($e->getMessage(), '1062')) {
                    // 并发下另一笔已付款订单先落库：优先返回明确的冲突提示
                    try {
                        ScheduleOccupancyService::assertDateFree($staffId, $date, $orderId, '占用该档期');
                    } catch (\app\common\exception\ScheduleOccupancyException $conflict) {
                        return [false, $conflict->getMessage()];
                    }
                    return [false, '该日期已被其他订单占用'];
                }
                throw $e;
            }
        }

        if ($schedule->status == self::STATUS_LOCKED && (int)$schedule->lock_expire_time > 0 && (int)$schedule->lock_expire_time < time()) {
            self::releaseLock((int)$schedule->id);
            $schedule = self::findDateSchedule($staffId, $date);
        }

        // 历史脏数据：其他未付款订单遗留的「已预约」记录先释放，再判断本单
        if (self::releaseStaleBookingRecord($schedule, $orderId)) {
            $schedule = self::findDateSchedule($staffId, $date);
        }

        if ($schedule && (int)$schedule->status === self::STATUS_BOOKED && (int)$schedule->order_id === $orderId) {
            return [true, '预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
        }

        if ($schedule && (int)$schedule->status === self::STATUS_BOOKED) {
            return [false, self::buildUnavailableReason(self::STATUS_BOOKED)];
        }

        // 临时锁不阻塞已付款订单：付款是权威事件，先释放他人的 15 分钟下单锁再占用
        if ($schedule && (int)$schedule->status === self::STATUS_LOCKED && (int)$schedule->lock_user_id > 0 && (int)$schedule->lock_user_id !== $userId) {
            self::releaseLock((int)$schedule->id);
            $schedule = self::findDateSchedule($staffId, $date);
        }

        if ($schedule && (int)$schedule->status === self::STATUS_LOCKED && (int)$schedule->lock_user_id > 0 && (int)$schedule->lock_user_id !== $userId) {
            return [false, '该日期已被其他用户锁定'];
        }

        $isOwnReserved = $schedule
            && (int)$schedule->status === self::STATUS_RESERVED
            && (int)$schedule->order_id === $orderId
            && (int)$schedule->manual_schedule_id === 0;

        if ($schedule && !$isOwnReserved && !in_array((int)$schedule->status, [self::STATUS_AVAILABLE, self::STATUS_LOCKED], true)) {
            return [false, self::buildUnavailableReason((int)$schedule->status)];
        }

        $result = self::where('id', (int)$schedule->id)
            ->where('version', (int)$schedule->version)
            ->where(function ($query) use ($userId, $orderId) {
                $query->where('status', self::STATUS_AVAILABLE)
                    ->whereOr(function ($query) use ($userId) {
                        $query->where('status', self::STATUS_LOCKED)
                            ->where('lock_user_id', $userId)
                            ->where('lock_expire_time', '>', time());
                    })
                    ->whereOr(function ($query) use ($orderId) {
                        $query->where('status', self::STATUS_RESERVED)
                            ->where('order_id', $orderId)
                            ->where('manual_schedule_id', 0);
                    });
            })
            ->update([
                'time_slot' => self::TIME_SLOT_ALL,
                'status' => self::STATUS_BOOKED,
                'order_id' => $orderId,
                'lock_type' => self::LOCK_TYPE_NORMAL,
                'lock_reason' => '',
                'lock_user_id' => 0,
                'lock_expire_time' => 0,
                'version' => (int)$schedule->version + 1,
                'update_time' => time(),
            ]);

        if (!$result) {
            // 乐观锁失败：可能是并发支付先占用了档期，回查一次给出明确原因
            try {
                ScheduleOccupancyService::assertDateFree($staffId, $date, $orderId, '占用该档期');
            } catch (\app\common\exception\ScheduleOccupancyException $conflict) {
                return [false, $conflict->getMessage()];
            }

            return [false, '预约失败，请重试'];
        }

        return [true, '预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
    }

    /**
     * @notes 释放锁定/预约
     * @param int $scheduleId
     * @return bool
     */
    public static function releaseLock(
        int $scheduleId,
        bool $lockedOnly = false,
        ?int $expectedUserId = null,
        int $fallbackOrderId = 0
    ): bool {
        $schedule = self::find($scheduleId);
        if (!$schedule || (int)$schedule->manual_schedule_id > 0) {
            return false;
        }

        if ($lockedOnly && (int)$schedule->status !== self::STATUS_LOCKED) {
            return false;
        }

        if ($expectedUserId !== null && $expectedUserId > 0) {
            $lockUserId = (int)($schedule->lock_user_id ?? 0);
            if ($lockUserId !== $expectedUserId && ($fallbackOrderId <= 0 || $lockUserId !== $fallbackOrderId)) {
                return false;
            }
        }

        $query = self::where('id', $scheduleId)->where('version', (int)$schedule->version)
            ->where('manual_schedule_id', 0);
        if ($lockedOnly) {
            $query->where('status', self::STATUS_LOCKED);
        }

        return $query->update([
            'time_slot' => self::TIME_SLOT_ALL,
            'status' => self::STATUS_AVAILABLE,
            'order_id' => 0,
            'lock_type' => self::LOCK_TYPE_NORMAL,
            'lock_user_id' => 0,
            'lock_expire_time' => 0,
            'version' => (int)$schedule->version + 1,
            'update_time' => time(),
        ]) > 0;
    }

    /**
     * @notes 人工建单（管理员/服务人员）建单即预占档期（防撞单，不伪造已付款状态）
     * @param int $staffId
     * @param string $date
     * @param int $orderId
     * @param int $source
     * @return self
     */
    public static function reserveForManualOrder(
        int $staffId,
        string $date,
        int $orderId,
        int $source = Order::SOURCE_ADMIN
    ): self {
        if ($staffId <= 0 || $orderId <= 0 || trim($date) === '') {
            throw new \InvalidArgumentException('预占档期参数无效');
        }

        ScheduleOccupancyService::assertDateFree($staffId, $date, $orderId, '预占该档期', true);

        $findSchedule = static function () use ($staffId, $date): ?self {
            return self::where('staff_id', $staffId)
                ->where('schedule_date', $date)
                ->where('time_slot', self::TIME_SLOT_ALL)
                ->lock(true)
                ->find();
        };

        $schedule = $findSchedule();

        if (
            $schedule
            && (int)$schedule->status === self::STATUS_LOCKED
            && (int)$schedule->lock_expire_time > 0
            && (int)$schedule->lock_expire_time < time()
        ) {
            self::releaseLock((int)$schedule->id);
            $schedule = $findSchedule();
        }

        // 自愈清理历史脏记录：已失效订单遗留的「已预约」/「内部预留」记录不再占用档期
        if (
            $schedule
            && in_array((int)$schedule->status, [self::STATUS_BOOKED, self::STATUS_RESERVED], true)
            && self::releaseStaleBookingRecord($schedule, $orderId)
        ) {
            $schedule = $findSchedule();
        }

        if (
            $schedule
            && (int)$schedule->status === self::STATUS_RESERVED
            && (int)$schedule->order_id === $orderId
            && (int)$schedule->manual_schedule_id === 0
        ) {
            return $schedule;
        }

        if (
            $schedule
            && (
                (int)$schedule->status !== self::STATUS_AVAILABLE
                || (int)$schedule->order_id > 0
                || (int)$schedule->manual_schedule_id > 0
            )
        ) {
            if ((int)$schedule->status === self::STATUS_LOCKED) {
                throw new \RuntimeException('有客户正在提交该日期预约，请稍候或确认后再试');
            }
            if ((int)$schedule->status === self::STATUS_RESERVED && (int)$schedule->order_id > 0) {
                throw new \RuntimeException('该日期已被其他订单预占');
            }
            throw new \RuntimeException(self::buildUnavailableReason((int)$schedule->status));
        }

        $now = time();
        $payload = [
            'status' => self::STATUS_RESERVED,
            'order_id' => $orderId,
            'manual_schedule_id' => 0,
            'lock_type' => self::LOCK_TYPE_INTERNAL,
            'lock_reason' => ($source === Order::SOURCE_STAFF ? 'staff_manual_order:' : 'admin_manual_order:') . $orderId,
            'lock_user_id' => 0,
            'lock_expire_time' => 0,
            'version' => $schedule ? (int)$schedule->version + 1 : 1,
            'update_time' => $now,
        ];

        if ($schedule) {
            $changed = self::where('id', (int)$schedule->id)
                ->where('version', (int)$schedule->version)
                ->where('status', self::STATUS_AVAILABLE)
                ->where('order_id', 0)
                ->where('manual_schedule_id', 0)
                ->update($payload);
            if (!$changed) {
                throw new \RuntimeException('该日期已被占用，请刷新后重试');
            }
            return self::find((int)$schedule->id);
        }

        return self::create(array_merge($payload, [
            'staff_id' => $staffId,
            'schedule_date' => $date,
            'time_slot' => self::TIME_SLOT_ALL,
            'remark' => '',
            'create_time' => $now,
        ]));
    }

    /**
     * @notes 服务人员本人录单建单即预占档期（兼容入口）
     * @param int $staffId
     * @param string $date
     * @param int $orderId
     * @return self
     */
    public static function reserveForStaffManualOrder(int $staffId, string $date, int $orderId): self
    {
        return self::reserveForManualOrder($staffId, $date, $orderId, Order::SOURCE_STAFF);
    }

    /**
     * @notes 仅释放仍归属于指定订单的已预约或预占档期
     */
    public static function releaseBookingForOrder(int $scheduleId, int $orderId): bool
    {
        if ($scheduleId <= 0 || $orderId <= 0) {
            return false;
        }

        $schedule = self::where('id', $scheduleId)
            ->where('order_id', $orderId)
            ->whereIn('status', [self::STATUS_BOOKED, self::STATUS_RESERVED])
            ->where('manual_schedule_id', 0)
            ->lock(true)
            ->find();
        if (!$schedule) {
            return false;
        }

        return self::where('id', $scheduleId)
            ->where('order_id', $orderId)
            ->whereIn('status', [self::STATUS_BOOKED, self::STATUS_RESERVED])
            ->where('manual_schedule_id', 0)
            ->where('version', (int)$schedule->version)
            ->update([
                'status' => self::STATUS_AVAILABLE,
                'order_id' => 0,
                'lock_type' => self::LOCK_TYPE_NORMAL,
                'lock_reason' => '',
                'lock_user_id' => 0,
                'lock_expire_time' => 0,
                'version' => (int)$schedule->version + 1,
                'update_time' => time(),
            ]) > 0;
    }

    /**
     * @notes 预占商单档期（未付款商单建单即占位）
     * @param int $staffId
     * @param string $date
     * @param int $orderId
     * @return self
     */
    public static function reserveCommercialSchedule(int $staffId, string $date, int $orderId): self
    {
        if ($staffId <= 0 || $orderId <= 0 || trim($date) === '') {
            throw new \InvalidArgumentException('预占商单档期参数无效');
        }

        ScheduleOccupancyService::assertCommercialDateFree($staffId, $date, $orderId, '预占商单档期', true);

        $schedule = self::where('staff_id', $staffId)
            ->where('schedule_date', $date)
            ->where('time_slot', self::TIME_SLOT_COMMERCIAL)
            ->lock(true)
            ->find();

        if (
            $schedule
            && (int)$schedule->order_id === $orderId
            && in_array((int)$schedule->status, [self::STATUS_RESERVED, self::STATUS_BOOKED], true)
        ) {
            return $schedule;
        }

        if ($schedule && (int)$schedule->status !== self::STATUS_AVAILABLE) {
            $ownerOrderId = (int)($schedule->order_id ?? 0);
            if ($ownerOrderId > 0 && !ScheduleOccupancyService::isCommercialOrderOccupyingById($ownerOrderId)) {
                // 历史脏记录：原商单已失效，释放后重新预占
                self::releaseBookingForOrder((int)$schedule->id, $ownerOrderId);
                $schedule = self::where('staff_id', $staffId)
                    ->where('schedule_date', $date)
                    ->where('time_slot', self::TIME_SLOT_COMMERCIAL)
                    ->lock(true)
                    ->find();
            } else {
                throw new \RuntimeException('该服务人员当日已有商单，无法重复录入');
            }
        }

        $now = time();
        $payload = [
            'status' => self::STATUS_RESERVED,
            'order_id' => $orderId,
            'manual_schedule_id' => 0,
            'lock_type' => self::LOCK_TYPE_INTERNAL,
            'lock_reason' => 'commercial_order:' . $orderId,
            'lock_user_id' => 0,
            'lock_expire_time' => 0,
            'time_slot' => self::TIME_SLOT_COMMERCIAL,
            'version' => $schedule ? (int)$schedule->version + 1 : 1,
            'update_time' => $now,
        ];

        if ($schedule) {
            $changed = self::where('id', (int)$schedule->id)
                ->where('version', (int)$schedule->version)
                ->update($payload);
            if (!$changed) {
                throw new \RuntimeException('商单档期已被占用，请刷新后重试');
            }

            return self::find((int)$schedule->id);
        }

        return self::create(array_merge($payload, [
            'staff_id' => $staffId,
            'schedule_date' => $date,
            'remark' => '',
            'create_time' => $now,
        ]));
    }

    /**
     * @notes 确认占用商单档期（已付款商单锁档）
     * @param int $staffId
     * @param string $date
     * @param int $orderId
     * @return array
     */
    public static function confirmCommercialBooking(int $staffId, string $date, int $orderId): array
    {
        if ($staffId <= 0 || $orderId <= 0 || trim($date) === '') {
            return [false, '商单档期参数无效'];
        }

        try {
            ScheduleOccupancyService::assertCommercialDateFree($staffId, $date, $orderId, '占用商单档期', true);
        } catch (\app\common\exception\ScheduleOccupancyException $e) {
            return [false, $e->getMessage()];
        }

        $schedule = self::where('staff_id', $staffId)
            ->where('schedule_date', $date)
            ->where('time_slot', self::TIME_SLOT_COMMERCIAL)
            ->lock(true)
            ->find();

        if (
            $schedule
            && (int)$schedule->order_id === $orderId
            && (int)$schedule->status === self::STATUS_BOOKED
        ) {
            return [true, '商单档期预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
        }

        if ($schedule && (int)$schedule->status !== self::STATUS_AVAILABLE) {
            $isOwnReserved = (int)$schedule->order_id === $orderId
                && (int)$schedule->status === self::STATUS_RESERVED;
            if (!$isOwnReserved) {
                $ownerOrderId = (int)($schedule->order_id ?? 0);
                if ($ownerOrderId > 0 && !ScheduleOccupancyService::isCommercialOrderOccupyingById($ownerOrderId)) {
                    // 历史脏记录：原商单已失效，释放后重新占用
                    self::releaseBookingForOrder((int)$schedule->id, $ownerOrderId);
                    $schedule = self::where('staff_id', $staffId)
                        ->where('schedule_date', $date)
                        ->where('time_slot', self::TIME_SLOT_COMMERCIAL)
                        ->lock(true)
                        ->find();
                } else {
                    return [false, '该服务人员当日已有商单，无法重复占用'];
                }
            }
        }

        if (!$schedule) {
            try {
                $schedule = self::create([
                    'staff_id' => $staffId,
                    'schedule_date' => $date,
                    'time_slot' => self::TIME_SLOT_COMMERCIAL,
                    'status' => self::STATUS_BOOKED,
                    'order_id' => $orderId,
                    'lock_type' => self::LOCK_TYPE_NORMAL,
                    'lock_reason' => 'commercial_order:' . $orderId,
                    'lock_user_id' => 0,
                    'lock_expire_time' => 0,
                    'version' => 1,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'Duplicate') !== false || str_contains($e->getMessage(), '1062')) {
                    return [false, '该服务人员当日已有商单，无法重复占用'];
                }
                throw $e;
            }

            return [true, '商单档期预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
        }

        $updated = self::where('id', (int)$schedule->id)
            ->where('version', (int)$schedule->version)
            ->update([
                'time_slot' => self::TIME_SLOT_COMMERCIAL,
                'status' => self::STATUS_BOOKED,
                'order_id' => $orderId,
                'lock_type' => self::LOCK_TYPE_NORMAL,
                'lock_reason' => 'commercial_order:' . $orderId,
                'lock_user_id' => 0,
                'lock_expire_time' => 0,
                'version' => (int)$schedule->version + 1,
                'update_time' => time(),
            ]);
        if (!$updated) {
            return [false, '商单档期预约失败，请重试'];
        }

        return [true, '商单档期预约成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
    }

    /** 管理员在日历强制释放历史遗留线下档期。 */
    public static function forceReleaseManualByAdmin(int $scheduleId, int $manualId, int $version): bool
    {
        return self::where('id', $scheduleId)
            ->where('order_id', 0)
            ->where('status', self::STATUS_RESERVED)
            ->where('manual_schedule_id', $manualId)
            ->where('version', $version)
            ->update([
                'status' => self::STATUS_AVAILABLE,
                'manual_schedule_id' => 0,
                'lock_type' => self::LOCK_TYPE_NORMAL,
                'lock_reason' => '',
                'lock_user_id' => 0,
                'lock_expire_time' => 0,
                'remark' => '',
                'version' => $version + 1,
                'update_time' => time(),
            ]) > 0;
    }

    /** 以乐观锁释放指定线下档期，避免误释放平台订单。 */
    public static function releaseManual(int $scheduleId, int $manualId, int $version): bool
    {
        return self::where('id', $scheduleId)->where('order_id', 0)->where('status', self::STATUS_RESERVED)
            ->where('manual_schedule_id', $manualId)->where('lock_type', self::LOCK_TYPE_INTERNAL)
            ->where('lock_reason', 'manual_schedule:' . $manualId)->where('version', $version)
            ->update(['status' => self::STATUS_AVAILABLE, 'manual_schedule_id' => 0, 'lock_type' => self::LOCK_TYPE_NORMAL, 'lock_reason' => '', 'lock_user_id' => 0, 'lock_expire_time' => 0, 'remark' => '', 'version' => $version + 1, 'update_time' => time()]) > 0;
    }

    /**
     * @notes 释放当前用户持有的临时档期锁
     *
     * 下单成功后调用：未付款订单不占用档期，继续持有锁只会阻塞其他用户。
     * @param int $staffId
     * @param string $date
     * @param int $userId
     * @return bool
     */
    public static function releaseUserHold(int $staffId, string $date, int $userId): bool
    {
        if ($staffId <= 0 || $userId <= 0 || trim($date) === '') {
            return false;
        }

        $schedule = self::where('staff_id', $staffId)
            ->where('schedule_date', $date)
            ->where('time_slot', self::TIME_SLOT_ALL)
            ->find();
        if (!$schedule || (int)$schedule->status !== self::STATUS_LOCKED) {
            return false;
        }
        if ((int)$schedule->lock_user_id !== $userId) {
            return false;
        }

        return self::releaseLock((int)$schedule->id);
    }

    /**
     * @notes 释放「已预约 / 内部预留」状态但订单已不再占用档期的历史脏记录
     *
     * 兼容改造前未付款订单写入的 BOOKED 记录与已失效人工建单遗留的 RESERVED 记录：
     * 只有订单仍然有效（已确认且未删除，商单按商单口径）时才保留。
     * @param self|null $schedule
     * @param int $exceptOrderId 当前正在锁档的订单，不能释放
     * @return bool
     */
    public static function releaseStaleBookingRecord(?self $schedule, int $exceptOrderId = 0): bool
    {
        if (
            !$schedule
            || !in_array((int)$schedule->status, [self::STATUS_BOOKED, self::STATUS_RESERVED], true)
        ) {
            return false;
        }

        if ((int)($schedule->manual_schedule_id ?? 0) > 0) {
            return false;
        }
        if ((int)($schedule->time_slot ?? self::TIME_SLOT_ALL) === self::TIME_SLOT_COMMERCIAL) {
            return false;
        }

        $orderId = (int)($schedule->order_id ?? 0);
        if ($orderId > 0 && $orderId === $exceptOrderId) {
            return false;
        }

        if ((int)$schedule->status === self::STATUS_RESERVED) {
            // 不触碰管理员手工内部预留（order_id = 0）与仍有效订单的预占
            if ($orderId <= 0) {
                return false;
            }
            if (ScheduleOccupancyService::isOrderHoldingReservationById($orderId)) {
                return false;
            }

            return self::releaseBookingForOrder((int)$schedule->id, $orderId);
        }

        if ($orderId <= 0) {
            // 无订单归属的「已预约」记录属于脏数据（历史加项/人工改库），直接释放
            return self::releaseLock((int)$schedule->id);
        }
        if (ScheduleOccupancyService::isOrderOccupyingById($orderId)) {
            return false;
        }

        return self::releaseBookingForOrder((int)$schedule->id, $orderId);
    }

    /**
     * @notes 获取工作人员月度档期
     * @param int $staffId
     * @param int $year
     * @param int $month
     * @return array
     */
    public static function getMonthSchedule(int $staffId, int $year, int $month): array
    {
        $startDate = sprintf('%04d-%02d-01', $year, $month);
        $endDate = date('Y-m-t', strtotime($startDate));

        $schedules = self::where('staff_id', $staffId)
            ->whereBetween('schedule_date', [$startDate, $endDate])
            ->where('time_slot', self::TIME_SLOT_ALL)
            ->select()
            ->toArray();

        $result = [];
        foreach ($schedules as $schedule) {
            $result[$schedule['schedule_date']] = [
                self::TIME_SLOT_ALL => $schedule,
            ];
        }

        return $result;
    }

    /**
     * @notes 获取时间段选项
     * @return array
     */
    public static function getTimeSlotOptions(): array
    {
        return [
            ['value' => self::TIME_SLOT_ALL, 'label' => '全天'],
        ];
    }

    /**
     * @notes 获取状态选项
     * @return array
     */
    public static function getStatusOptions(): array
    {
        return [
            ['value' => self::STATUS_UNAVAILABLE, 'label' => '不可用'],
            ['value' => self::STATUS_AVAILABLE, 'label' => '可预约'],
            ['value' => self::STATUS_BOOKED, 'label' => '已预约'],
            ['value' => self::STATUS_LOCKED, 'label' => '已锁定'],
            ['value' => self::STATUS_RESERVED, 'label' => '内部预留'],
        ];
    }

    /**
     * @notes 判断单条档期记录是否可用
     * @param Schedule|null $schedule
     * @return bool
     */
    protected static function isScheduleRecordAvailable(?self $schedule): bool
    {
        if (!$schedule) {
            return true;
        }

        if ((int)$schedule->status === self::STATUS_LOCKED && (int)$schedule->lock_expire_time > 0 && (int)$schedule->lock_expire_time < time()) {
            self::releaseLock((int)$schedule->id);
            return true;
        }

        if (
            (int)$schedule->status === self::STATUS_RESERVED
            && (int)$schedule->order_id > 0
            && (int)$schedule->manual_schedule_id === 0
            && self::releaseStaleBookingRecord($schedule)
        ) {
            return true;
        }

        return in_array((int)$schedule->status, [self::STATUS_AVAILABLE, self::STATUS_BOOKED], true);
    }

    /**
     * @notes 判断单条档期记录是否可用并返回原因
     * @param Schedule|null $schedule
     * @return array
     */
    protected static function isScheduleRecordAvailableWithReason(?self $schedule, int $userId = 0): array
    {
        if (!$schedule) {
            return [true, ''];
        }

        if ((int)$schedule->status === self::STATUS_LOCKED && (int)$schedule->lock_expire_time > 0 && (int)$schedule->lock_expire_time < time()) {
            self::releaseLock((int)$schedule->id);
            return [true, ''];
        }

        if ((int)$schedule->status === self::STATUS_AVAILABLE) {
            return [true, ''];
        }

        if ((int)$schedule->status === self::STATUS_BOOKED) {
            return [true, ''];
        }

        if (
            (int)$schedule->status === self::STATUS_RESERVED
            && (int)$schedule->order_id > 0
            && (int)$schedule->manual_schedule_id === 0
        ) {
            if (self::releaseStaleBookingRecord($schedule)) {
                return [true, ''];
            }

            return [false, '该日期已被订单预占'];
        }

        if (
            (int)$schedule->status === self::STATUS_LOCKED
            && $userId > 0
            && (int)$schedule->lock_user_id === $userId
            && (int)$schedule->lock_expire_time > time()
        ) {
            return [true, ''];
        }

        return [false, self::buildUnavailableReason((int)$schedule->status)];
    }

    /**
     * @notes 生成不可用原因
     * @param int $status
     * @return string
     */
    protected static function buildUnavailableReason(int $status): string
    {
        $map = [
            self::STATUS_UNAVAILABLE => '该日期已设置为不可用',
            self::STATUS_BOOKED => '该日期已被预约',
            self::STATUS_LOCKED => '该日期已被锁定',
            self::STATUS_RESERVED => '该日期为内部预留',
        ];

        return $map[$status] ?? '该日期不可用';
    }

    /**
     * @notes 检查规则是否允许预约
     * @param int $staffId
     * @param string $date
     * @return bool
     */
    protected static function checkRuleAvailable(int $staffId, string $date): bool
    {
        [$allowed] = ScheduleRule::checkBookingRule($staffId, $date);
        return $allowed;
    }

    /**
     * @notes 查询指定人员指定日期的全天档期
     * @param int $staffId
     * @param string $date
     * @return Schedule|null
     */
    protected static function findDateSchedule(int $staffId, string $date): ?self
    {
        return self::where('staff_id', $staffId)
            ->where('schedule_date', $date)
            ->where('time_slot', self::TIME_SLOT_ALL)
            ->find();
    }

    /**
     * @notes 当前用户已持有有效锁时，直接续期，绕过分布式锁等待
     * @param Schedule|null $schedule
     * @param int $userId
     * @param int $lockType
     * @param int $lockDuration
     * @return array|null
     */
    protected static function tryRenewOwnedLockFast(
        ?self $schedule,
        int $userId,
        int $lockType,
        int $lockDuration
    ): ?array {
        if (
            !$schedule ||
            (int)$schedule->status !== self::STATUS_LOCKED ||
            (int)$schedule->lock_user_id !== $userId ||
            (int)$schedule->lock_expire_time <= time()
        ) {
            return null;
        }

        $updated = self::where('id', (int)$schedule->id)
            ->where('status', self::STATUS_LOCKED)
            ->where('lock_user_id', $userId)
            ->where('lock_expire_time', '>', time())
            ->update([
                'lock_type' => $lockType,
                'lock_user_id' => $userId,
                'lock_expire_time' => time() + $lockDuration,
                'update_time' => time(),
            ]);

        if (!$updated) {
            return null;
        }

        return [true, '锁定成功', (int)$schedule->id, 'schedule_id' => (int)$schedule->id];
    }
}
