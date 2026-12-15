<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单暂停模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\order;

use app\common\model\BaseModel;
use app\common\model\package\PackageBooking;
use app\common\model\schedule\Schedule;
use app\common\model\user\User;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\UserBookingConflictService;
use think\model\concern\SoftDelete;
use think\facade\Db;

/**
 * 订单暂停模型
 * 支持特殊情况订单暂停和恢复
 * Class OrderPause
 * @package app\common\model\order
 */
class OrderPause extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_pause';
    protected $deleteTime = 'delete_time';

    // 暂停状态
    const STATUS_PENDING = 0;       // 待审核
    const STATUS_PAUSED = 1;        // 暂停中
    const STATUS_RESUMED = 2;       // 已恢复
    const STATUS_REJECTED = 3;      // 已拒绝
    const STATUS_CANCELLED = 4;     // 已取消

    // 暂停类型
    const TYPE_EPIDEMIC = 1;        // 疫情
    const TYPE_EMERGENCY = 2;       // 突发事件
    const TYPE_PERSONAL = 3;        // 个人原因
    const TYPE_OTHER = 4;           // 其他

    /**
     * @notes 关联订单
     * @return \think\model\relation\BelongsTo
     */
    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /**
     * @notes 关联用户
     * @return \think\model\relation\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * @notes 暂停状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPauseStatusDescAttr($value, $data): string
    {
        $map = [
            self::STATUS_PENDING => '待审核',
            self::STATUS_PAUSED => '暂停中',
            self::STATUS_RESUMED => '已恢复',
            self::STATUS_REJECTED => '已拒绝',
            self::STATUS_CANCELLED => '已取消',
        ];
        return $map[$data['pause_status']] ?? '未知';
    }

    /**
     * @notes 暂停类型描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPauseTypeDescAttr($value, $data): string
    {
        $map = [
            self::TYPE_EPIDEMIC => '疫情',
            self::TYPE_EMERGENCY => '突发事件',
            self::TYPE_PERSONAL => '个人原因',
            self::TYPE_OTHER => '其他',
        ];
        return $map[$data['pause_type']] ?? '未知';
    }

    /**
     * @notes 证明材料图片获取器
     * @param $value
     * @return array
     */
    public function getProofImagesAttr($value): array
    {
        return $value ? json_decode($value, true) : [];
    }

    /**
     * @notes 证明材料图片设置器
     * @param $value
     * @return string
     */
    public function setProofImagesAttr($value): string
    {
        return is_array($value) ? json_encode($value) : $value;
    }

    /**
     * @notes 生成暂停单号
     * @return string
     */
    public static function generatePauseSn(): string
    {
        return 'PSE' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @notes 检查订单是否可暂停
     * @param int $orderId
     * @param int $userId
     * @return array [bool $canPause, string $message]
     */
    public static function checkCanPause(int $orderId, int $userId): array
    {
        $order = Order::find($orderId);
        if (!$order) {
            return [false, '订单不存在'];
        }

        // 检查所有者或共同婚礼成员高危权限
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_high_risk']) {
            return [false, $access['is_disputed'] ? '当前婚礼处于关系核实冻结中，暂不可申请暂停' : '无权操作此订单'];
        }

        // 只有已支付或服务中的订单可以暂停
        if (!in_array($order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE])) {
            return [false, '当前订单状态不支持暂停'];
        }

        // 检查是否已暂停
        if ($order->is_paused) {
            return [false, '订单已处于暂停状态'];
        }

        // 检查是否有进行中的暂停申请
        $pendingPause = self::where('order_id', $orderId)
            ->whereIn('pause_status', [self::STATUS_PENDING])
            ->find();
        if ($pendingPause) {
            return [false, '存在待审核的暂停申请'];
        }

        return [true, '可以暂停'];
    }

    /**
     * @notes 申请暂停
     * @param int $userId
     * @param int $orderId
     * @param int $pauseType 暂停类型
     * @param string $reason 暂停原因
     * @param string $startDate 暂停开始日期
     * @param string $endDate 暂停结束日期（预计）
     * @param array $proofImages 证明材料图片
     * @return array [bool $success, string $message, OrderPause|null $pause]
     */
    public static function applyPause(
        int $userId,
        int $orderId,
        int $pauseType,
        string $reason,
        string $startDate,
        string $endDate,
        array $proofImages = []
    ): array {
        // 检查是否可暂停
        [$canPause, $message] = self::checkCanPause($orderId, $userId);
        if (!$canPause) {
            return [false, $message, null];
        }

        // 验证暂停类型
        if (!in_array($pauseType, [self::TYPE_EPIDEMIC, self::TYPE_EMERGENCY, self::TYPE_PERSONAL, self::TYPE_OTHER])) {
            return [false, '无效的暂停类型', null];
        }

        // 验证日期
        if (strtotime($startDate) > strtotime($endDate)) {
            return [false, '结束日期不能早于开始日期', null];
        }

        $order = Order::find($orderId);

        Db::startTrans();
        try {
            // 计算暂停天数
            $pauseDays = (strtotime($endDate) - strtotime($startDate)) / 86400 + 1;

            // 创建暂停记录
            $pause = self::create([
                'pause_sn' => self::generatePauseSn(),
                'order_id' => $orderId,
                'order_sn' => $order->order_sn,
                'user_id' => $userId,
                'pause_status' => self::STATUS_PENDING,
                'pause_type' => $pauseType,
                'pause_reason' => $reason,
                'pause_start_date' => $startDate,
                'pause_end_date' => $endDate,
                'pause_days' => $pauseDays,
                'original_service_date' => $order->service_date,
                'proof_images' => $proofImages,
                'remind_before_days' => 3,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            // 记录日志
            $typeDesc = self::getTypeDesc($pauseType);
            OrderChangeLog::addLog(
                $orderId,
                OrderChangeLog::RELATED_TYPE_PAUSE,
                $pause->id,
                OrderChangeLog::OPERATOR_USER,
                $userId,
                'apply',
                0,
                self::STATUS_PENDING,
                "申请暂停（{$typeDesc}）：{$startDate} 至 {$endDate}"
            );

            \app\common\service\OrderNotificationService::recordPause((int)$pause->id, 'Applied');
            Db::commit();
            $partnerUid = \app\common\service\WeddingAccessService::getPartnerUserIdForOrder($orderId, $userId);
            if ($partnerUid > 0) {
                \app\common\service\StationNotificationService::send(
                    $partnerUid,
                    \app\common\model\notification\Notification::TYPE_ORDER,
                    '伴侣已发起订单暂停申请',
                    sprintf('订单 %s 已提交暂停申请（%s 至 %s），请知悉并及时核对。', (string)$order->order_sn, $startDate, $endDate),
                    'pause',
                    (int)$pause->id,
                    $userId,
                    ['event' => 'partner_order_pause_applied', 'instance' => $pause->id . ':' . $partnerUid]
                );
            }
            return [true, '暂停申请已提交，请等待审核', $pause];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '申请失败：' . $e->getMessage(), null];
        }
    }

    /**
     * @notes 审核暂停申请
     * @param int $pauseId
     * @param int $adminId
     * @param bool $approved
     * @param string $remark
     * @param string $rejectReason
     * @return array [bool $success, string $message]
     */
    public static function auditPause(
        int $pauseId,
        int $adminId,
        bool $approved,
        string $remark = '',
        string $rejectReason = ''
    ): array {
        $pause = self::find($pauseId);
        if (!$pause) {
            return [false, '暂停记录不存在'];
        }

        if ($pause->pause_status != self::STATUS_PENDING) {
            return [false, '该暂停申请已处理'];
        }

        Db::startTrans();
        try {
            $pause = self::where('id', $pauseId)->lock(true)->find();
            if (!$pause) {
                throw new \RuntimeException('暂停记录不存在');
            }
            if ((int)$pause->pause_status !== self::STATUS_PENDING) {
                throw new \RuntimeException('该暂停申请已处理');
            }

            $order = Order::where('id', (int)$pause->order_id)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            $beforeStatus = $pause->pause_status;

            if ($approved) {
                if (!in_array((int)$order->order_status, [Order::STATUS_PENDING_SERVICE, Order::STATUS_IN_SERVICE], true)) {
                    throw new \RuntimeException('当前订单状态不允许暂停');
                }
                if ((int)($order->is_paused ?? 0) === 1) {
                    throw new \RuntimeException('当前订单已处于暂停状态');
                }
                $pause->pause_status = self::STATUS_PAUSED;
                $pause->audit_remark = $remark;
                $logContent = '审核通过，订单已暂停';

                // 更新订单暂停状态
                $beforeOrderStatus = (int)$order->order_status;
                $order->is_paused = 1;
                $order->pause_id = $pauseId;
                $order->order_status = Order::STATUS_PAUSED;
                StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);
                $order->update_time = time();
                $order->save();

                // 记录订单日志
                OrderLog::addLog(
                    $order->id,
                    2, // 管理员
                    $adminId,
                    'pause',
                    $beforeOrderStatus,
                    Order::STATUS_PAUSED,
                    '订单已暂停'
                );
            } else {
                $pause->pause_status = self::STATUS_REJECTED;
                $pause->reject_reason = $rejectReason;
                $pause->audit_remark = $remark;
                $logContent = '审核拒绝：' . $rejectReason;
            }

            $pause->audit_admin_id = $adminId;
            $pause->audit_time = time();
            $pause->update_time = time();
            $pause->save();

            // 记录变更日志
            OrderChangeLog::addLog(
                $pause->order_id,
                OrderChangeLog::RELATED_TYPE_PAUSE,
                $pauseId,
                OrderChangeLog::OPERATOR_ADMIN,
                $adminId,
                'audit',
                $beforeStatus,
                $pause->pause_status,
                $logContent
            );

            \app\common\service\OrderNotificationService::recordPause($pauseId, 'Audited');
            Db::commit();
            return [true, $approved ? '审核通过' : '已拒绝'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '审核失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 恢复订单
     * @param int $pauseId
     * @param int $adminId
     * @param string $newServiceDate 新服务日期（可选）
     * @param string $remark
     * @return array [bool $success, string $message]
     */
    public static function resumeOrder(
        int $pauseId,
        int $adminId,
        string $newServiceDate = '',
        string $remark = ''
    ): array {
        $pause = self::find($pauseId);
        if (!$pause) {
            return [false, '暂停记录不存在'];
        }

        if ($pause->pause_status != self::STATUS_PAUSED) {
            return [false, '该订单未处于暂停状态'];
        }

        if ($newServiceDate !== '' && strtotime($newServiceDate) <= strtotime(date('Y-m-d'))) {
            return [false, '新服务日期必须大于今天'];
        }

        // 改期恢复：按新日期串行化，避免同一用户同日同人员重复预约
        $guardLocks = [];
        if ($newServiceDate !== '') {
            try {
                $guardUserId = (int)Order::where('id', $pause->order_id)->value('user_id');
                $guardStaffIds = OrderItem::where('order_id', $pause->order_id)
                    ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                    ->column('staff_id');
                $guardNames = [UserBookingConflictService::orderLockName((int)$pause->order_id)];
                foreach ($guardStaffIds as $guardStaffId) {
                    $guardNames[] = UserBookingConflictService::dateLockName(
                        $guardUserId,
                        (int)$guardStaffId,
                        $newServiceDate,
                        0
                    );
                }
                $guardLocks = UserBookingConflictService::acquireLocks($guardNames);
            } catch (\app\common\exception\UserBookingConflictException $e) {
                return [false, $e->getMessage()];
            }
        }

        Db::startTrans();
        try {
            $pause = self::where('id', $pauseId)->lock(true)->find();
            if (!$pause || (int)$pause->pause_status !== self::STATUS_PAUSED) {
                throw new \RuntimeException('该订单未处于暂停状态');
            }

            $order = Order::where('id', (int)$pause->order_id)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            if ((int)$order->order_status !== Order::STATUS_PAUSED) {
                throw new \RuntimeException('订单当前非暂停状态，无法恢复');
            }

            // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
            $scopeOrderIds = UserBookingConflictService::lockUserScope((int)$order->user_id);

            $beforeStatus = $pause->pause_status;
            $beforeOrderStatus = (int)$order->order_status;
            $resumeOrderStatus = (int)($order->start_service_time ?? 0) > 0
                ? Order::STATUS_IN_SERVICE
                : Order::STATUS_PENDING_SERVICE;

            // 计算实际暂停天数
            $actualDays = (time() - strtotime($pause->pause_start_date)) / 86400;

            // 更新暂停记录
            $pause->pause_status = self::STATUS_RESUMED;
            $pause->resume_time = time();
            $pause->resume_admin_id = $adminId;
            $pause->resume_remark = $remark;
            $pause->actual_pause_days = max(0, ceil($actualDays));
            if ($newServiceDate) {
                $pause->new_service_date = $newServiceDate;
            }
            $pause->update_time = time();
            $pause->save();

            $items = OrderItem::where('order_id', $order->id)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->select();

            if ($newServiceDate !== '') {
                foreach ($items as $item) {
                    // 同一用户同日同人员不可重复预约（排除当前订单）
                    UserBookingConflictService::assertBookable(
                        (int)$order->user_id,
                        (int)$item->staff_id,
                        $newServiceDate,
                        0,
                        (int)$order->id,
                        '恢复订单',
                        $scopeOrderIds
                    );

                    $available = Schedule::checkAvailable((int)$item->staff_id, $newServiceDate, 0);
                    if (!$available) {
                        $staffName = $item->staff_name ?: "人员ID:{$item->staff_id}";
                        throw new \RuntimeException("{$staffName}在新日期档期已被占用，无法恢复订单");
                    }

                    if ((int)$item->package_id > 0) {
                        $bookingCheck = PackageBooking::checkAvailability(
                            (int)$item->package_id,
                            $newServiceDate,
                            (int)$item->staff_id,
                            0
                        );
                        if (!($bookingCheck['available'] ?? false)) {
                            throw new \RuntimeException((string)($bookingCheck['message'] ?? '套餐改期锁定失败'));
                        }
                    }
                }

                foreach ($items as $item) {
                    if ((int)$item->schedule_id > 0) {
                        // 只释放仍归属本订单的档期，避免误释放他人新占用的日期
                        Schedule::releaseBookingForOrder((int)$item->schedule_id, (int)$order->id);
                    }

                    $lockResult = Schedule::confirmBooking(
                        (int)$item->staff_id,
                        $newServiceDate,
                        0,
                        (int)$order->id,
                        (int)$order->user_id
                    );
                    if (!($lockResult[0] ?? false)) {
                        throw new \RuntimeException((string)($lockResult[1] ?? '锁定新档期失败'));
                    }

                    $item->service_date = $newServiceDate;
                    $item->time_slot = 0;
                    $item->schedule_id = (int)($lockResult['schedule_id'] ?? 0);
                    $item->update_time = time();
                    $item->save();

                    if ((int)$item->package_id > 0) {
                        $confirmed = PackageBooking::confirmSelection(
                            (int)$order->user_id,
                            (int)$item->package_id,
                            (int)$item->staff_id,
                            $newServiceDate,
                            0,
                            (int)$order->id,
                            (int)$item->id
                        );
                        if (!$confirmed) {
                            throw new \RuntimeException('套餐改期锁定失败');
                        }
                    }
                }
            }

            // 更新订单状态
            $order->is_paused = 0;
            $order->pause_id = 0;
            $order->order_status = $resumeOrderStatus;
            if ($newServiceDate !== '') {
                $order->service_date = $newServiceDate;
            }
            StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);
            $order->update_time = time();
            $order->save();

            // 记录订单日志
            OrderLog::addLog(
                $order->id,
                2, // 管理员
                $adminId,
                'resume',
                $beforeOrderStatus,
                $resumeOrderStatus,
                '订单已恢复' . ($newServiceDate ? "，新服务日期：{$newServiceDate}" : '')
            );

            // 记录变更日志
            OrderChangeLog::addLog(
                $pause->order_id,
                OrderChangeLog::RELATED_TYPE_PAUSE,
                $pauseId,
                OrderChangeLog::OPERATOR_ADMIN,
                $adminId,
                'resume',
                $beforeStatus,
                self::STATUS_RESUMED,
                '订单恢复' . ($newServiceDate ? "，新服务日期：{$newServiceDate}" : '')
            );

            \app\common\service\OrderNotificationService::recordPause($pauseId, 'Resumed');
            Db::commit();
            UserBookingConflictService::releaseLocks($guardLocks);
            $guardLocks = [];
            return [true, '订单已恢复'];
        } catch (\app\common\exception\UserBookingConflictException $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '恢复失败：' . $e->getMessage()];
        } finally {
            UserBookingConflictService::releaseLocks($guardLocks);
        }
    }

    /**
     * @notes 取消暂停申请
     * @param int $pauseId
     * @param int $userId
     * @return array [bool $success, string $message]
     */
    public static function cancelPause(int $pauseId, int $userId): array
    {
        $pause = self::find($pauseId);
        if (!$pause) {
            return [false, '暂停记录不存在'];
        }

        if ($pause->user_id != $userId) {
            return [false, '无权操作此暂停申请'];
        }

        if ($pause->pause_status != self::STATUS_PENDING) {
            return [false, '只能取消待审核的申请'];
        }

        Db::startTrans();
        try {
            $pause = self::where('id', $pauseId)->lock(true)->find();
            if (!$pause) {
                throw new \RuntimeException('暂停记录不存在');
            }
            if ((int)$pause->user_id !== $userId) {
                throw new \RuntimeException('无权操作此暂停申请');
            }
            if ((int)$pause->pause_status !== self::STATUS_PENDING) {
                throw new \RuntimeException('只能取消待审核的申请');
            }
            $beforeStatus = $pause->pause_status;
            $pause->pause_status = self::STATUS_CANCELLED;
            $pause->update_time = time();
            $pause->save();

            // 记录日志
            OrderChangeLog::addLog(
                $pause->order_id,
                OrderChangeLog::RELATED_TYPE_PAUSE,
                $pauseId,
                OrderChangeLog::OPERATOR_USER,
                $userId,
                'cancel',
                $beforeStatus,
                self::STATUS_CANCELLED,
                '用户取消暂停申请'
            );

            \app\common\service\OrderNotificationService::recordPause($pauseId, 'Cancelled');
            Db::commit();
            return [true, '已取消'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '取消失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 获取即将到期的暂停订单（定时任务用）
     * @param int $days 提前天数
     * @return array
     */
    public static function getExpiringPauses(int $days = 3): array
    {
        $targetDate = date('Y-m-d', strtotime("+{$days} days"));

        return self::where('pause_status', self::STATUS_PAUSED)
            ->where('pause_end_date', '<=', $targetDate)
            ->where('reminded', 0)
            ->select()
            ->toArray();
    }

    /**
     * @notes 标记已提醒
     * @param int $pauseId
     * @return bool
     */
    public static function markReminded(int $pauseId): bool
    {
        return self::where('id', $pauseId)->update([
            'reminded' => 1,
            'remind_time' => time(),
            'update_time' => time(),
        ]) > 0;
    }

    /**
     * @notes 获取暂停类型描述
     * @param int $type
     * @return string
     */
    public static function getTypeDesc(int $type): string
    {
        $map = [
            self::TYPE_EPIDEMIC => '疫情',
            self::TYPE_EMERGENCY => '突发事件',
            self::TYPE_PERSONAL => '个人原因',
            self::TYPE_OTHER => '其他',
        ];
        return $map[$type] ?? '未知';
    }

    /**
     * @notes 获取暂停类型选项
     * @return array
     */
    public static function getTypeOptions(): array
    {
        return [
            ['value' => self::TYPE_EPIDEMIC, 'label' => '疫情'],
            ['value' => self::TYPE_EMERGENCY, 'label' => '突发事件'],
            ['value' => self::TYPE_PERSONAL, 'label' => '个人原因'],
            ['value' => self::TYPE_OTHER, 'label' => '其他'],
        ];
    }

    /**
     * @notes 获取暂停状态选项
     * @return array
     */
    public static function getStatusOptions(): array
    {
        return [
            ['value' => self::STATUS_PENDING, 'label' => '待审核'],
            ['value' => self::STATUS_PAUSED, 'label' => '暂停中'],
            ['value' => self::STATUS_RESUMED, 'label' => '已恢复'],
            ['value' => self::STATUS_REJECTED, 'label' => '已拒绝'],
            ['value' => self::STATUS_CANCELLED, 'label' => '已取消'],
        ];
    }
}
