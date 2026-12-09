<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 档期业务逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\schedule;

use app\common\logic\BaseLogic;
use app\common\model\order\Order;
use app\common\model\order\OrderLog;
use app\common\model\schedule\CalendarEvent;
use app\common\model\schedule\ManualSchedule;
use app\common\model\schedule\Schedule;
use app\common\model\schedule\ScheduleLock;
use app\common\model\schedule\ScheduleRule;
use app\common\model\schedule\Waitlist;
use app\common\model\staff\Staff;
use app\common\service\OrderReceiptService;
use app\common\service\ScheduleStatsService;
use app\common\service\StaffScheduleConfirmLetterService;
use think\facade\Db;

/**
 * 档期业务逻辑
 * Class ScheduleLogic
 * @package app\adminapi\logic\schedule
 */
class ScheduleLogic extends BaseLogic
{
    /**
     * @notes 获取档期详情
     * @param int $id
     * @return array
     */
    public static function detail(int $id): array
    {
        $schedule = Schedule::with(['staff'])->find($id);
        if (!$schedule) {
            return [];
        }
        $data = $schedule->toArray();
        $data['status_desc'] = $schedule->status_desc;
        $manualId = (int)$schedule->manual_schedule_id;
        $manual = $manualId > 0 ? \app\common\model\schedule\ManualSchedule::where('id', $manualId)
            ->where('staff_id', (int)$schedule->staff_id)->find() : null;
        $data['manual_schedule'] = $manual ? $manual->toDetail() : null;
        return $data;
    }

    /**
     * @notes 获取月度日历数据
     * @param array $params
     * @return array
     */
    public static function getMonthCalendar(array $params): array
    {
        $staffId = $params['staff_id'] ?? 0;
        $year = $params['year'] ?? date('Y');
        $month = $params['month'] ?? date('m');

        $startDate = sprintf('%04d-%02d-01', $year, $month);
        $endDate = date('Y-m-t', strtotime($startDate));

        // 获取档期数据
        $query = Schedule::whereBetween('schedule_date', [$startDate, $endDate]);
        if ($staffId > 0) {
            $query->where('staff_id', $staffId);
        }
        $schedules = $query->whereIn('time_slot', [Schedule::TIME_SLOT_ALL, Schedule::TIME_SLOT_COMMERCIAL])->select()->toArray();
        $schedules = self::attachCalendarScheduleRelations($schedules);
        $calendarEvents = CalendarEvent::getMonthCalendar((int)$year, (int)$month);

        // 按日期组织数据
        $result = [];
        $currentDate = $startDate;
        while ($currentDate <= $endDate) {
            $dayData = [
                'date' => $currentDate,
                'schedules' => [],
                'calendar' => self::buildCalendarMeta($calendarEvents[$currentDate] ?? null),
            ];

            // 筛选该日期的档期
            foreach ($schedules as $schedule) {
                if ($schedule['schedule_date'] == $currentDate) {
                    $dayData['schedules'][] = $schedule;
                }
            }

            $result[$currentDate] = $dayData;
            $currentDate = date('Y-m-d', strtotime($currentDate . ' +1 day'));
        }

        return [
            'year' => $year,
            'month' => $month,
            'days' => $result,
        ];
    }

    /**
     * @notes 设置档期状态
     * @param array $params
     * @return bool
     */
    public static function setStatus(array $params): bool
    {
        try {
            $shouldNotifyWaitlist = false;
            $schedule = Schedule::where('staff_id', $params['staff_id'])
                ->where('schedule_date', $params['date'])
                ->where('time_slot', Schedule::TIME_SLOT_ALL)
                ->find();

            if ($schedule) {
                if ((int)$schedule->order_id > 0 || (int)$schedule->manual_schedule_id > 0) {
                    self::setError('该日期已关联订单或历史线下档期，请通过释放操作或订单管理处理');
                    return false;
                }
                $previousStatus = (int)$schedule->status;
                $schedule->status = $params['status'];
                $schedule->remark = $params['remark'] ?? '';
                $schedule->update_time = time();
                $schedule->save();
                $shouldNotifyWaitlist = (int)$params['status'] === Schedule::STATUS_AVAILABLE
                    && $previousStatus !== Schedule::STATUS_AVAILABLE;
            } else {
                Schedule::create([
                    'staff_id' => $params['staff_id'],
                    'schedule_date' => $params['date'],
                    'time_slot' => Schedule::TIME_SLOT_ALL,
                    'status' => $params['status'],
                    'remark' => $params['remark'] ?? '',
                    'version' => 1,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
                $shouldNotifyWaitlist = (int)$params['status'] === Schedule::STATUS_AVAILABLE;
            }

            if ($shouldNotifyWaitlist) {
                Waitlist::notifyWaitlistUsers(
                    (int)$params['staff_id'],
                    (string)$params['date'],
                    Schedule::TIME_SLOT_ALL
                );
            }

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 批量设置档期
     * @param array $params
     * @return int|false
     */
    public static function batchSet(array $params)
    {
        Db::startTrans();
        try {
            $staffIds = $params['staff_ids'];
            $startDate = $params['start_date'];
            $endDate = $params['end_date'];
            $status = $params['status'];
            $price = $params['price'] ?? 0;
            $releaseTargets = [];

            $count = 0;
            $currentDate = $startDate;

            while ($currentDate <= $endDate) {
                // 检查是否是休息日（如果需要跳过）
                if (!empty($params['skip_rest_days'])) {
                    $weekDay = date('w', strtotime($currentDate));
                    if (in_array($weekDay, $params['skip_rest_days'])) {
                        $currentDate = date('Y-m-d', strtotime($currentDate . ' +1 day'));
                        continue;
                    }
                }

                foreach ($staffIds as $staffId) {
                    $schedule = Schedule::where('staff_id', $staffId)
                        ->where('schedule_date', $currentDate)
                        ->where('time_slot', Schedule::TIME_SLOT_ALL)
                        ->find();

                    if ($schedule) {
                        if ($schedule->status == Schedule::STATUS_BOOKED) {
                            continue;
                        }
                        $previousStatus = (int)$schedule->status;
                        $schedule->status = $status;
                        if ($price > 0) {
                            $schedule->price = $price;
                        }
                        $schedule->update_time = time();
                        $schedule->save();
                        if ((int)$status === Schedule::STATUS_AVAILABLE && $previousStatus !== Schedule::STATUS_AVAILABLE) {
                            $releaseTargets[$staffId . '|' . $currentDate] = [$staffId, $currentDate];
                        }
                    } else {
                        Schedule::create([
                            'staff_id' => $staffId,
                            'schedule_date' => $currentDate,
                            'time_slot' => Schedule::TIME_SLOT_ALL,
                            'status' => $status,
                            'price' => $price,
                            'version' => 1,
                            'create_time' => time(),
                            'update_time' => time(),
                        ]);
                        if ((int)$status === Schedule::STATUS_AVAILABLE) {
                            $releaseTargets[$staffId . '|' . $currentDate] = [$staffId, $currentDate];
                        }
                    }
                    $count++;
                }
                $currentDate = date('Y-m-d', strtotime($currentDate . ' +1 day'));
            }

            Db::commit();

            foreach ($releaseTargets as [$staffId, $date]) {
                Waitlist::notifyWaitlistUsers((int)$staffId, (string)$date, Schedule::TIME_SLOT_ALL);
            }

            return $count;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 锁定档期（管理员，使用Redis分布式锁防超卖）
     * @param array $params
     * @return bool
     */
    public static function lockSchedule(array $params): bool
    {
        Db::startTrans();
        try {
            $lockType = $params['lock_type'] ?? Schedule::LOCK_TYPE_VIP;
            
            // 使用Redis分布式锁保证并发安全
            [$success, $message] = Schedule::lockScheduleWithRedis(
                $params['staff_id'],
                $params['date'],
                Schedule::TIME_SLOT_ALL,
                0, // 管理员操作，user_id为0
                $lockType,
                86400 * 365 // 管理员锁定默认1年
            );

            if (!$success) {
                Db::rollback();
                self::setError($message);
                return false;
            }

            // 记录锁定日志
            $schedule = Schedule::where('staff_id', $params['staff_id'])
                ->where('schedule_date', $params['date'])
                ->where('time_slot', Schedule::TIME_SLOT_ALL)
                ->find();

            ScheduleLock::create([
                'schedule_id' => $schedule->id,
                'staff_id' => $params['staff_id'],
                'user_id' => 0,
                'lock_type' => $lockType,
                'lock_start_time' => time(),
                'lock_end_time' => time() + 86400 * 365,
                'lock_reason' => $params['reason'] ?? '',
                'status' => 1,
                'admin_id' => $params['admin_id'],
                'create_time' => time(),
                'update_time' => time(),
            ]);

            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 为日历档期行批量挂载订单与历史线下档期摘要，供管理端透明监管
     */
    private static function attachCalendarScheduleRelations(array $schedules): array
    {
        if (empty($schedules)) {
            return $schedules;
        }

        $orderIds = [];
        $manualIds = [];
        foreach ($schedules as $row) {
            $oid = (int)($row['order_id'] ?? 0);
            $mid = (int)($row['manual_schedule_id'] ?? 0);
            if ($oid > 0) {
                $orderIds[$oid] = $oid;
            }
            if ($mid > 0) {
                $manualIds[$mid] = $mid;
            }
        }

        $orderMap = [];
        if (!empty($orderIds)) {
            $pendingMap = OrderReceiptService::pendingMap(array_values($orderIds));
            $orders = Order::whereIn('id', array_values($orderIds))
                ->field('id, order_sn, order_type, order_status, source, contact_name, contact_mobile, pay_amount, paid_amount')
                ->select();
            $serviceTitleMap = [];
            $serviceRows = \app\common\model\order\OrderItem::whereIn('order_id', array_values($orderIds))
                ->where('item_type', \app\common\model\order\OrderItem::TYPE_SERVICE)
                ->where('item_status', '<>', \app\common\model\order\OrderItem::STATUS_CANCELLED)
                ->field('order_id, package_name')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            foreach ($serviceRows as $serviceRow) {
                $serviceOrderId = (int)$serviceRow['order_id'];
                if (!isset($serviceTitleMap[$serviceOrderId])) {
                    $serviceTitleMap[$serviceOrderId] = (string)$serviceRow['package_name'];
                }
            }
            foreach ($orders as $order) {
                $oid = (int)$order->id;
                $orderMap[$oid] = [
                    'id' => $oid,
                    'order_sn' => (string)$order->order_sn,
                    'order_type' => (int)$order->order_type,
                    'order_type_desc' => Order::getOrderTypeText((int)$order->order_type),
                    'is_commercial' => Order::isCommercialOrderType((int)$order->order_type) ? 1 : 0,
                    'service_title' => (string)($serviceTitleMap[$oid] ?? ''),
                    'order_status' => (int)$order->order_status,
                    'order_status_desc' => (string)$order->order_status_desc,
                    'source' => (int)$order->source,
                    'source_desc' => (string)$order->source_desc,
                    'contact_name' => (string)$order->contact_name,
                    'contact_mobile' => (string)$order->contact_mobile,
                    'pay_amount' => (float)$order->pay_amount,
                    'paid_amount' => (float)$order->paid_amount,
                    'receipt_pending' => !empty($pendingMap[$oid]),
                ];
            }
        }

        $manualMap = [];
        if (!empty($manualIds)) {
            $manuals = ManualSchedule::whereIn('id', array_values($manualIds))->select();
            foreach ($manuals as $manual) {
                $manualMap[(int)$manual->id] = [
                    'id' => (int)$manual->id,
                    'service_name' => (string)$manual->service_name,
                    'customer_name' => (string)$manual->customer_name,
                    'customer_mobile' => (string)$manual->customer_mobile,
                    'region_name' => (string)$manual->region_name,
                    'status' => (int)$manual->status,
                    'status_desc' => (string)$manual->status_desc,
                ];
            }
        }

        foreach ($schedules as &$row) {
            $oid = (int)($row['order_id'] ?? 0);
            $mid = (int)($row['manual_schedule_id'] ?? 0);
            $timeSlot = (int)($row['time_slot'] ?? Schedule::TIME_SLOT_ALL);
            $row['order_info'] = $oid > 0 ? ($orderMap[$oid] ?? null) : null;
            $row['manual_schedule_info'] = $mid > 0 ? ($manualMap[$mid] ?? null) : null;
            $row['is_commercial'] = $timeSlot === Schedule::TIME_SLOT_COMMERCIAL ? 1 : 0;
            $row['time_slot_desc'] = match ($timeSlot) {
                Schedule::TIME_SLOT_COMMERCIAL => '商单档期',
                default => '全天',
            };
        }
        unset($row);

        return $schedules;
    }

    /**
     * @notes 释放锁定 / 管理员强制释放未付款预占或历史线下档期
     * @param array $params
     * @return bool
     */
    public static function unlockSchedule(array $params): bool
    {
        $adminId = (int)($params['admin_id'] ?? 0);
        $allowAdminForce = !empty($params['allow_admin_force']);
        $reason = trim((string)($params['reason'] ?? ''));

        $scheduleSnapshot = Schedule::find((int)($params['id'] ?? 0));
        if (!$scheduleSnapshot) {
            self::setError('档期不存在');
            return false;
        }
        if ((int)$scheduleSnapshot->status !== Schedule::STATUS_LOCKED && (int)$scheduleSnapshot->status !== Schedule::STATUS_RESERVED) {
            self::setError('该档期未被锁定或预占');
            return false;
        }

        // 商单档期由订单管理统一取消或改期，日历不可直接释放
        if ((int)$scheduleSnapshot->time_slot === Schedule::TIME_SLOT_COMMERCIAL && (int)$scheduleSnapshot->order_id > 0) {
            self::setError('商单档期请前往订单管理（商单）执行取消或改期');
            return false;
        }

        // 场景 A：关联平台未付款本人录单预占（order_id > 0）
        $linkedOrderId = (int)$scheduleSnapshot->order_id;
        if ((int)$scheduleSnapshot->status === Schedule::STATUS_RESERVED && $linkedOrderId > 0) {
            if (!$allowAdminForce) {
                self::setError('订单预占档期请在订单管理中取消订单');
                return false;
            }
            if (OrderReceiptService::pending($linkedOrderId)) {
                self::setError('该订单存在待审核收款凭证，请先前往订单详情审核或驳回凭证后再释放');
                return false;
            }
            $cancelReason = $reason !== '' ? ('管理员日历强制释放档期：' . $reason) : '管理员日历强制释放未付款预占档期';
            [$cancelled, $cancelMsg] = Order::cancelOrder(
                $linkedOrderId,
                $adminId,
                OrderLog::OPERATOR_ADMIN,
                $cancelReason,
                static function (Order $order): array {
                    if ((float)($order->paid_amount ?? 0) > 0) {
                        return [false, '该订单已有实收款项，请在订单管理走取消/退款流程'];
                    }
                    if (!in_array((int)$order->order_status, [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY], true)) {
                        return [false, '当前订单状态不支持从日历直接释放'];
                    }
                    return [true, ''];
                }
            );
            if (!$cancelled) {
                self::setError($cancelMsg ?: '释放订单预占失败');
                return false;
            }
            Waitlist::notifyWaitlistUsers(
                (int)$scheduleSnapshot->staff_id,
                (string)$scheduleSnapshot->schedule_date,
                Schedule::TIME_SLOT_ALL
            );
            return true;
        }

        Db::startTrans();
        try {
            $schedule = Schedule::where('id', (int)$params['id'])->lock(true)->find();
            if (!$schedule) {
                self::setError('档期不存在');
                return false;
            }

            if ((int)$schedule->status !== Schedule::STATUS_LOCKED && (int)$schedule->status !== Schedule::STATUS_RESERVED) {
                self::setError('该档期未被锁定或预占');
                return false;
            }

            $manualId = (int)$schedule->manual_schedule_id;
            if ($manualId > 0) {
                if (!$allowAdminForce) {
                    throw new \RuntimeException('历史线下档期须由管理员强制释放或在原记录中取消');
                }
                $manual = ManualSchedule::where('id', $manualId)->lock(true)->find();
                if (!Schedule::forceReleaseManualByAdmin((int)$schedule->id, $manualId, (int)$schedule->version)) {
                    throw new \RuntimeException('档期已被更新，请刷新后重试');
                }
                if ($manual && (int)$manual->status === ManualSchedule::STATUS_PENDING) {
                    $manual->save([
                        'status' => ManualSchedule::STATUS_CANCELLED,
                        'cancel_time' => time(),
                        'remark' => mb_substr(
                            trim(($manual->remark ? $manual->remark . '；' : '') . '管理员强制释放' . ($reason !== '' ? '：' . $reason : '')),
                            0,
                            255
                        ),
                        'version' => (int)$manual->version + 1,
                        'update_time' => time(),
                    ]);
                }
                StaffScheduleConfirmLetterService::markOutdatedByManualId($manualId);
            } else {
                if (!Schedule::releaseLock((int)$schedule->id)) {
                    throw new \RuntimeException('档期已被更新，请刷新后重试');
                }
            }

            // 更新锁定记录
            ScheduleLock::where('schedule_id', $schedule->id)
                ->where('status', 1)
                ->update([
                    'status' => 0,
                    'active_key' => null,
                    'release_time' => time(),
                    'release_reason' => $reason !== '' ? $reason : '管理员手动释放',
                    'update_time' => time(),
                ]);

            Db::commit();

            Waitlist::notifyWaitlistUsers(
                (int)$schedule->staff_id,
                (string)$schedule->schedule_date,
                Schedule::TIME_SLOT_ALL
            );

            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 内部预留
     * @param array $params
     * @return bool
     */
    public static function reserveSchedule(array $params): bool
    {
        Db::startTrans();
        try {
            $schedule = Schedule::where('staff_id', $params['staff_id'])
                ->where('schedule_date', $params['date'])
                ->where('time_slot', Schedule::TIME_SLOT_ALL)
                ->find();

            if ($schedule) {
                if ($schedule->status == Schedule::STATUS_BOOKED) {
                    Db::rollback();
                    self::setError('该档期已被预约');
                    return false;
                }
                $schedule->status = Schedule::STATUS_RESERVED;
                $schedule->lock_type = Schedule::LOCK_TYPE_INTERNAL;
                $schedule->lock_reason = $params['reason'] ?? '';
                $schedule->update_time = time();
                $schedule->save();
            } else {
                $schedule = Schedule::create([
                    'staff_id' => $params['staff_id'],
                    'schedule_date' => $params['date'],
                    'time_slot' => Schedule::TIME_SLOT_ALL,
                    'status' => Schedule::STATUS_RESERVED,
                    'lock_type' => Schedule::LOCK_TYPE_INTERNAL,
                    'lock_reason' => $params['reason'] ?? '',
                    'version' => 1,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
            }

            // 记录锁定日志
            ScheduleLock::create([
                'schedule_id' => $schedule->id,
                'staff_id' => $params['staff_id'],
                'user_id' => 0,
                'lock_type' => Schedule::LOCK_TYPE_INTERNAL,
                'lock_start_time' => time(),
                'lock_end_time' => 0,
                'lock_reason' => $params['reason'] ?? '',
                'status' => 1,
                'admin_id' => $params['admin_id'],
                'create_time' => time(),
                'update_time' => time(),
            ]);

            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 获取锁定记录
     * @param array $params
     * @return array
     */
    public static function getLockRecords(array $params): array
    {
        $query = ScheduleLock::with(['staff']);

        if (!empty($params['staff_id'])) {
            $query->where('staff_id', $params['staff_id']);
        }

        if (!empty($params['status'])) {
            $query->where('status', $params['status']);
        }

        return $query->order('create_time', 'desc')
            ->paginate($params['page_size'] ?? 15)
            ->toArray();
    }

    /**
     * @notes 获取时间段选项
     * @return array
     */
    public static function getTimeSlotOptions(): array
    {
        return Schedule::getTimeSlotOptions();
    }

    /**
     * @notes 获取状态选项
     * @return array
     */
    public static function getStatusOptions(): array
    {
        return Schedule::getStatusOptions();
    }

    /**
     * @notes 档期统计
     * @param array $params
     * @return array
     */
    public static function statistics(array $params): array
    {
        $staffId = (int)($params['staff_id'] ?? 0);
        $year = (int)($params['year'] ?? date('Y'));
        $month = (int)($params['month'] ?? date('m'));

        $startDate = sprintf('%04d-%02d-01', $year, $month);
        $endDate = date('Y-m-t', strtotime($startDate));

        $staffIds = $staffId > 0 ? [$staffId] : ScheduleStatsService::getActiveStaffIds();
        $stats = ScheduleStatsService::getRangeCapacityStats($staffIds, $startDate, $endDate);

        return [
            'total' => $stats['total'],
            'available' => $stats['available'],
            'booked' => $stats['booked'],
            'locked' => $stats['locked'],
            'reserved' => $stats['reserved'],
            'occupied' => $stats['occupied'],
            'unavailable' => $stats['unavailable'],
            'calendar_total' => $stats['calendar_total'],
            'booking_rate' => $stats['booking_rate_2'],
        ];
    }

    /**
     * @notes 构建日历信息
     * @param array|null $event
     * @return array
     */
    private static function buildCalendarMeta(?array $event): array
    {
        $congestionLevel = (int)($event['congestion_level'] ?? 0);
        return [
            'event_date' => (string)($event['event_date'] ?? ''),
            'lunar_date' => (string)($event['lunar_date'] ?? ''),
            'is_lucky_day' => (int)($event['is_lucky_day'] ?? 0),
            'lucky_events' => (string)($event['lucky_events'] ?? ''),
            'unlucky_events' => (string)($event['unlucky_events'] ?? ''),
            'is_holiday' => (int)($event['is_holiday'] ?? 0),
            'holiday_name' => (string)($event['holiday_name'] ?? ''),
            'congestion_level' => $congestionLevel,
            'congestion_level_text' => self::getCongestionLevelText($congestionLevel),
            'remark' => (string)($event['remark'] ?? ''),
        ];
    }

    /**
     * @notes 获取拥堵等级文案
     * @param int $level
     * @return string
     */
    private static function getCongestionLevelText(int $level): string
    {
        $map = [
            CalendarEvent::CONGESTION_UNKNOWN => '未知',
            CalendarEvent::CONGESTION_LOW => '低',
            CalendarEvent::CONGESTION_MEDIUM => '中',
            CalendarEvent::CONGESTION_HIGH => '高',
        ];

        return $map[$level] ?? '未知';
    }
}
