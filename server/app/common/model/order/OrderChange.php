<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单变更模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\order;

use app\common\model\BaseModel;
use app\common\model\package\PackageBooking;
use app\common\model\schedule\Schedule;
use app\common\model\service\ServicePackage;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use app\common\service\CoupleQuestionnaireService;
use app\common\service\ScheduleOccupancyService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\UserBookingConflictService;
use think\model\concern\SoftDelete;
use think\facade\Db;
use think\facade\Log;

/**
 * 订单变更模型
 * 支持改期、加项、附加服务变更
 * Class OrderChange
 * @package app\common\model\order
 */
class OrderChange extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_change';
    protected $deleteTime = 'delete_time';

    // 变更类型
    const TYPE_DATE = 1;        // 改期
    const TYPE_ADD_ITEM = 3;    // 加项
    const TYPE_ADDON = 4;       // 附加服务变更

    // 附加服务动作
    const ADDON_ACTION_ADD = 1;      // 新增
    const ADDON_ACTION_REMOVE = 2;   // 移除

    // 变更状态
    const STATUS_PENDING = 0;       // 待审核
    const STATUS_APPROVED = 1;      // 审核通过
    const STATUS_REJECTED = 2;      // 审核拒绝
    const STATUS_EXECUTED = 3;      // 已执行
    const STATUS_CANCELLED = 4;     // 已取消

    // 时间段
    const TIME_SLOT_ALL = 0;        // 全天
    const TIME_SLOT_MORNING = 1;    // 早礼
    const TIME_SLOT_AFTERNOON = 2;  // 午宴
    const TIME_SLOT_EVENING = 3;    // 晚宴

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
     * @notes 关联订单项
     * @return \think\model\relation\BelongsTo
     */
    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id', 'id');
    }



    /**
     * @notes 关联新增工作人员
     * @return \think\model\relation\BelongsTo
     */
    public function addStaff()
    {
        return $this->belongsTo(Staff::class, 'add_staff_id', 'id');
    }

    /**
     * @notes 关联附加服务变更明细
     * @return \think\model\relation\HasMany
     */
    public function addonItems()
    {
        return $this->hasMany(OrderChangeAddon::class, 'change_id', 'id')
            ->order('id', 'asc');
    }

    /**
     * @notes 变更类型描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getChangeTypeDescAttr($value, $data): string
    {
        $map = [
            self::TYPE_DATE => '改期',
            self::TYPE_ADD_ITEM => '加项',
            self::TYPE_ADDON => '附加服务变更',
        ];
        return $map[$data['change_type']] ?? '未知';
    }

    /**
     * @notes 变更状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getChangeStatusDescAttr($value, $data): string
    {
        $map = [
            self::STATUS_PENDING => '待审核',
            self::STATUS_APPROVED => '审核通过',
            self::STATUS_REJECTED => '审核拒绝',
            self::STATUS_EXECUTED => '已执行',
            self::STATUS_CANCELLED => '已取消',
        ];
        return $map[$data['change_status']] ?? '未知';
    }

    /**
     * @notes 附加服务动作描述获取器
     * @param mixed $value
     * @param array $data
     * @return string
     */
    public function getAddonActionDescAttr($value, $data): string
    {
        $map = [
            self::ADDON_ACTION_ADD => '新增附加服务',
            self::ADDON_ACTION_REMOVE => '移除附加服务',
        ];

        return $map[(int)($data['addon_action'] ?? 0)] ?? '';
    }

    /**
     * @notes 时间段描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getTimeSlotDescAttr($value, $data): string
    {
        return '全天';
    }

    /**
     * @notes 附件图片获取器
     * @param $value
     * @return array
     */
    public function getAttachImagesAttr($value): array
    {
        return $value ? json_decode($value, true) : [];
    }

    /**
     * @notes 附件图片设置器
     * @param $value
     * @return string
     */
    public function setAttachImagesAttr($value): string
    {
        return is_array($value) ? json_encode($value) : $value;
    }

    /**
     * @notes 生成变更单号
     * @return string
     */
    public static function generateChangeSn(): string
    {
        return 'CHG' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @notes 检查订单是否可变更
     * @param int $orderId
     * @return array [bool $canChange, string $message]
     */
    public static function checkCanChange(int $orderId): array
    {
        $order = Order::find($orderId);
        if (!$order) {
            return [false, '订单不存在'];
        }

        // 只有已支付或服务中的订单可以变更
        if (!in_array($order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE])) {
            return [false, '当前订单状态不支持变更'];
        }

        // 检查是否有未处理的变更申请
        $pendingChange = self::where('order_id', $orderId)
            ->whereIn('change_status', [self::STATUS_PENDING, self::STATUS_APPROVED])
            ->find();
        if ($pendingChange) {
            return [false, '存在未处理的变更申请，请等待处理完成后再申请'];
        }

        // 检查是否暂停中
        if ($order->is_paused) {
            return [false, '订单已暂停，请先恢复订单'];
        }

        return [true, '可以变更'];
    }

    /**
     * @notes 检查订单是否存在待处理变更
     * @param int $orderId
     * @return bool
     */
    public static function hasPendingChange(int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }

        return self::where('order_id', $orderId)
            ->whereIn('change_status', [self::STATUS_PENDING, self::STATUS_APPROVED])
            ->count() > 0;
    }

    /**
     * @notes 根据订单状态判断是否允许后台直接改期
     * @param int $orderStatus
     * @param bool $isPaused
     * @param bool $hasPendingChange
     * @param int $staffScopeId
     * @param bool $canManageWholeOrder
     * @return bool
     */
    public static function canDirectRescheduleByState(
        int $orderStatus,
        bool $isPaused,
        bool $hasPendingChange,
        int $staffScopeId = 0,
        bool $canManageWholeOrder = true
    ): bool {
        if (!in_array($orderStatus, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true)) {
            return false;
        }

        if ($isPaused || $hasPendingChange) {
            return false;
        }

        if ($staffScopeId > 0 && !$canManageWholeOrder) {
            return false;
        }

        return true;
    }

    /**
     * @notes 后台直接执行整单改期
     * @param int $orderId
     * @param string $newDate
     * @param int $adminId
     * @param string $reason
     * @param int $staffScopeId
     * @return array [bool $success, string $message, int $changeId]
     */
    public static function directDateReschedule(
        int $orderId,
        string $newDate,
        int $adminId,
        string $reason = '',
        int $staffScopeId = 0
    ): array {
        $newDate = trim($newDate);
        $reason = trim($reason);
        if ($newDate === '' || strtotime($newDate) === false) {
            return [false, '请选择新服务日期', 0];
        }

        $newDate = date('Y-m-d', strtotime($newDate));
        if (strtotime($newDate) <= strtotime(date('Y-m-d'))) {
            return [false, '新服务日期必须大于今天', 0];
        }

        // 同一用户同日同人员不可重复预约：按新日期串行化
        $guardLocks = [];
        try {
            $guardUserId = (int)Order::where('id', $orderId)->value('user_id');
            $guardStaffIds = OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->column('staff_id');
            $guardNames = [UserBookingConflictService::orderLockName($orderId)];
            foreach ($guardStaffIds as $guardStaffId) {
                $guardNames[] = UserBookingConflictService::dateLockName($guardUserId, (int)$guardStaffId, $newDate, 0);
            }
            $guardLocks = UserBookingConflictService::acquireLocks($guardNames);
        } catch (\app\common\exception\UserBookingConflictException $e) {
            return [false, $e->getMessage(), 0];
        }

        Db::startTrans();
        try {
            // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
            UserBookingConflictService::lockUserScope($guardUserId);

            /** @var Order|null $order */
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if (!in_array((int)$order->order_status, $order->isCommercialOrder()
                ? [Order::STATUS_PENDING_PAY, Order::STATUS_PAID, Order::STATUS_IN_SERVICE]
                : [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true)) {
                throw new \RuntimeException('当前订单状态不支持变更');
            }

            if ((int)$order->is_paused === 1) {
                throw new \RuntimeException('订单已暂停，请先恢复订单');
            }

            if (self::hasPendingChange($orderId)) {
                throw new \RuntimeException('存在未处理的变更申请，请等待处理完成后再申请');
            }

            if ($staffScopeId > 0 && !Order::isWholeOrderOwnedByStaff($orderId, $staffScopeId)) {
                throw new \RuntimeException('共享订单不支持服务人员直接改期，请联系管理员处理');
            }

            $items = OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->lock(true)
                ->select();
            if ($items->isEmpty()) {
                throw new \RuntimeException('订单项不存在');
            }

            $firstItem = $items[0] ?? null;
            $oldServiceDate = (string)($firstItem->service_date ?? $order->service_date ?? '');
            if ($oldServiceDate === $newDate) {
                throw new \RuntimeException('新服务日期不能与当前服务日期相同');
            }

            $now = time();
            $change = self::create([
                'change_sn' => self::generateChangeSn(),
                'order_id' => $orderId,
                'order_sn' => $order->order_sn,
                'user_id' => $order->user_id,
                'change_type' => self::TYPE_DATE,
                'change_status' => self::STATUS_APPROVED,
                'old_service_date' => $oldServiceDate ?: null,
                'new_service_date' => $newDate,
                'old_time_slot' => $order->isCommercialOrder() ? Schedule::TIME_SLOT_COMMERCIAL : 0,
                'new_time_slot' => $order->isCommercialOrder() ? Schedule::TIME_SLOT_COMMERCIAL : 0,
                'apply_reason' => $reason,
                'audit_admin_id' => $adminId,
                'audit_time' => $now,
                'audit_remark' => '后台直接改期，无需审核',
                'attach_images' => [],
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $result = self::executeDateChange($change, $order);
            if (!$result['success']) {
                Db::rollback();
                return [false, (string)($result['message'] ?? '改期失败'), 0];
            }

            StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);

            $change->change_status = self::STATUS_EXECUTED;
            $change->execute_time = time();
            $change->execute_admin_id = $adminId;
            $change->update_time = time();
            $change->save();

            Order::where('id', $orderId)->inc('change_count')->update([
                'has_changed' => 1,
                'update_time' => time(),
            ]);

            $logContent = "后台直接改期：{$oldServiceDate} → {$newDate}";
            if ($reason !== '') {
                $logContent .= "，原因：{$reason}";
            }

            OrderChangeLog::addLog(
                $orderId,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                (int)$change->id,
                OrderChangeLog::OPERATOR_ADMIN,
                $adminId,
                'execute',
                self::STATUS_APPROVED,
                self::STATUS_EXECUTED,
                $logContent
            );

            OrderLog::addLog(
                $orderId,
                OrderLog::OPERATOR_ADMIN,
                $adminId,
                'direct_reschedule',
                (int)$order->order_status,
                (int)$order->order_status,
                $logContent
            );

            \app\common\service\OrderNotificationService::recordChange((int)$change->id, 'Executed');
            Db::commit();
            UserBookingConflictService::releaseLocks($guardLocks);
            $guardLocks = [];
            return [true, '改期成功', (int)$change->id];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage(), 0];
        } finally {
            UserBookingConflictService::releaseLocks($guardLocks);
        }
    }

    /**
     * @notes 申请改期
     * @param int $userId
     * @param int $orderId
     * @param string $newDate 新服务日期
     * @param int $newTimeSlot 新时间段
     * @param string $reason 申请原因
     * @param array $attachImages 附件图片
     * @return array [bool $success, string $message, OrderChange|null $change]
     */
    public static function applyDateChange(
        int $userId,
        int $orderId,
        string $newDate,
        int $newTimeSlot,
        string $reason = '',
        array $attachImages = []
    ): array {
        // 检查是否可变更
        [$canChange, $message] = self::checkCanChange($orderId);
        if (!$canChange) {
            return [false, $message, null];
        }

        $order = Order::with(['items'])->find($orderId);
        
        // 检查订单所有者
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_high_risk']) {
            return [false, $access['is_disputed'] ? '当前婚礼处于关系核实冻结中，暂不可申请改期' : '无权操作此订单', null];
        }

        // 验证新日期
        if (strtotime($newDate) <= strtotime(date('Y-m-d'))) {
            return [false, '新服务日期必须大于今天', null];
        }

        $newTimeSlot = self::normalizeTimeSlot($newTimeSlot);

        Db::startTrans();
        try {
            // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
            $scopeOrderIds = UserBookingConflictService::lockUserScope($userId);
            // 锁内重新加载订单与有效订单项，避免使用事务外的旧快照
            $order = Order::where('id', $orderId)->lock(true)->find();
            $lockedAccess = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
            if (!$order || !$lockedAccess['allowed'] || !$lockedAccess['can_high_risk']) {
                throw new \RuntimeException('无权操作此订单');
            }
            if (!in_array((int)$order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true) || (int)($order->is_paused ?? 0) === 1) {
                throw new \RuntimeException('当前订单状态不可申请变更');
            }
            $activeItems = OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->select();

            // 获取原服务日期（取第一个有效订单项的日期）
            $firstItem = $activeItems[0] ?? null;
            if (!$firstItem) {
                Db::rollback();
                return [false, '订单项不存在', null];
            }

            // 检查所有订单项的新档期是否可用
            UserBookingConflictService::assertNoDuplicateStaffInItems(
                array_map(static fn ($item): array => [
                    'staff_id' => (int)$item->staff_id,
                    'staff_name' => (string)$item->staff_name,
                ], $activeItems->all()),
                $newDate
            );

            foreach ($activeItems as $item) {
                // 同一用户同日同人员不可重复预约（排除当前订单）
                UserBookingConflictService::assertBookable(
                    $userId,
                    (int)$item->staff_id,
                    $newDate,
                    $newTimeSlot,
                    $orderId,
                    '申请改期',
                    $scopeOrderIds
                );

                $available = Schedule::checkAvailable((int)$item->staff_id, $newDate, 0);
                if (!$available) {
                    Db::rollback();
                    $staffName = $item->staff_name ?: "人员ID:{$item->staff_id}";
                    return [false, "{$staffName}在{$newDate}档期不可用", null];
                }
            }

            // 创建变更记录
            $change = self::create([
                'change_sn' => self::generateChangeSn(),
                'order_id' => $orderId,
                'order_sn' => $order->order_sn,
                'user_id' => $userId,
                'change_type' => self::TYPE_DATE,
                'change_status' => self::STATUS_PENDING,
                'old_service_date' => $firstItem->service_date,
                'new_service_date' => $newDate,
                'old_time_slot' => 0,
                'new_time_slot' => 0,
                'apply_reason' => $reason,
                'attach_images' => $attachImages,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            // 记录变更日志
            OrderChangeLog::addLog(
                $orderId,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                $change->id,
                OrderChangeLog::OPERATOR_USER,
                $userId,
                'apply',
                0,
                self::STATUS_PENDING,
                "申请改期：{$firstItem->service_date} → {$newDate}"
            );

            \app\common\service\OrderNotificationService::recordChange((int)$change->id, 'Applied');
            Db::commit();
            if ((int)($lockedAccess['partner_user_id'] ?? 0) > 0) {
                \app\common\service\StationNotificationService::send(
                    (int)$lockedAccess['partner_user_id'],
                    \app\common\model\notification\Notification::TYPE_ORDER,
                    '伴侣已发起订单改期申请',
                    sprintf('订单 %s 已提交改期申请（%s → %s），请知悉并及时核对。', (string)$order->order_sn, (string)$firstItem->service_date, $newDate),
                    'change',
                    (int)$change->id,
                    $userId,
                    ['event' => 'partner_order_change_applied', 'instance' => $change->id . ':' . $lockedAccess['partner_user_id']]
                );
            }
            return [true, '改期申请已提交，请等待审核', $change];
        } catch (\app\common\exception\UserBookingConflictException $e) {
            Db::rollback();
            return [false, $e->getMessage(), null];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '申请失败：' . $e->getMessage(), null];
        }
    }


    /**
     * @notes 申请加项
     * @param int $userId
     * @param int $orderId
     * @param int $staffId 新增工作人员ID
     * @param int $packageId 新增套餐ID
     * @param string $serviceDate 服务日期
     * @param int $timeSlot 时间段
     * @param string $reason 申请原因
     * @return array [bool $success, string $message, OrderChange|null $change]
     */
    public static function applyAddItem(
        int $userId,
        int $orderId,
        int $staffId,
        int $packageId,
        string $serviceDate,
        int $timeSlot,
        string $reason = ''
    ): array {
        $timeSlot = self::normalizeTimeSlot($timeSlot);
        // 检查是否可变更
        [$canChange, $message] = self::checkCanChange($orderId);
        if (!$canChange) {
            return [false, $message, null];
        }

        $order = Order::find($orderId);
        $addAccess = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$order || !$addAccess['allowed'] || !$addAccess['can_high_risk']) {
            return [false, '无权操作此订单', null];
        }

        // 检查人员
        $staff = Staff::find($staffId);
        if (!$staff || $staff->status != 1) {
            return [false, '工作人员不存在或已停用', null];
        }

        // 检查套餐
        $package = ServicePackage::find($packageId);
        if (!$package) {
            return [false, '服务套餐不存在', null];
        }

        // 验证日期
        if (strtotime($serviceDate) <= strtotime(date('Y-m-d'))) {
            return [false, '服务日期必须大于今天', null];
        }

        // 检查档期
        $available = Schedule::checkAvailable($staffId, $serviceDate, 0);
        if (!$available) {
            return [false, '该人员在指定日期档期不可用', null];
        }

        Db::startTrans();
        try {
            // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
            $scopeOrderIds = UserBookingConflictService::lockUserScope($userId);
            $order = Order::where('id', $orderId)->lock(true)->find();
            $addLockedAccess = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
            if (!$order || !$addLockedAccess['allowed'] || !$addLockedAccess['can_high_risk']) {
                throw new \RuntimeException('无权操作此订单');
            }
            if (!in_array((int)$order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true) || (int)($order->is_paused ?? 0) === 1) {
                throw new \RuntimeException('当前订单状态不可申请变更');
            }

            // 同一用户同日同人员不可重复预约（排除当前订单）
            UserBookingConflictService::assertBookable($userId, $staffId, $serviceDate, 0, $orderId, '申请加项', $scopeOrderIds);

            // 获取价格
            $price = self::resolveOrderItemPrice($staffId, $packageId, 0);
            if ($price <= 0) {
                Db::rollback();
                return [false, '当前套餐未配置有效价格', null];
            }

            // 临时锁定档期
            $lockResult = Schedule::temporaryLock($staffId, $serviceDate, 0, $userId, 15 * 60);
            if (!$lockResult['success']) {
                Db::rollback();
                return [false, '锁定档期失败：' . $lockResult['message'], null];
            }

            // 创建变更记录
            $change = self::create([
                'change_sn' => self::generateChangeSn(),
                'order_id' => $orderId,
                'order_sn' => $order->order_sn,
                'user_id' => $userId,
                'change_type' => self::TYPE_ADD_ITEM,
                'change_status' => self::STATUS_PENDING,
                'add_staff_id' => $staffId,
                'add_package_id' => $packageId,
                'add_staff_name' => $staff->name,
                'add_package_name' => $package->name,
                'add_service_date' => $serviceDate,
                'add_time_slot' => 0,
                'add_price' => $price,
                'add_schedule_id' => $lockResult['schedule_id'] ?? 0,
                'apply_reason' => $reason,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            // 记录日志
            OrderChangeLog::addLog(
                $orderId,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                $change->id,
                OrderChangeLog::OPERATOR_USER,
                $userId,
                'apply',
                0,
                self::STATUS_PENDING,
                "申请加项：新增{$staff->name}（{$package->name}），价格{$price}元"
            );

            \app\common\service\OrderNotificationService::recordChange((int)$change->id, 'Applied');
            Db::commit();
            return [true, '加项申请已提交，请等待审核', $change];
        } catch (\app\common\exception\UserBookingConflictException $e) {
            Db::rollback();
            return [false, $e->getMessage(), null];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '申请失败：' . $e->getMessage(), null];
        }
    }

    /**
     * @notes 解析订单项价格（使用统一价格服务）
     * @param int $staffId
     * @param int $packageId
     * @param int $timeSlot
     * @param float $fallbackPrice
     * @return float
     */
    protected static function resolveOrderItemPrice(
        int $staffId,
        int $packageId,
        int $timeSlot = 0,
        float $fallbackPrice = 0.0
    ): float {
        $price = \app\common\service\StaffPriceService::calculateOrderItemPrice($staffId, $packageId, 0);
        return $price > 0 ? $price : round($fallbackPrice, 2);
    }

    /**
     * @notes 审核变更申请
     * @param int $changeId
     * @param int $adminId
     * @param bool $approved 是否通过
     * @param string $remark 审核备注
     * @param string $rejectReason 拒绝原因
     * @return array [bool $success, string $message]
     */
    public static function auditChange(
        int $changeId,
        int $adminId,
        bool $approved,
        string $remark = '',
        string $rejectReason = ''
    ): array {
        $change = self::find($changeId);
        if (!$change) {
            return [false, '变更记录不存在'];
        }

        if ($change->change_status != self::STATUS_PENDING) {
            return [false, '该变更申请已处理'];
        }

        Db::startTrans();
        try {
            $change = self::where('id', $changeId)->lock(true)->find();
            if (!$change) {
                throw new \RuntimeException('变更记录不存在');
            }
            if ((int)$change->change_status !== self::STATUS_PENDING) {
                throw new \RuntimeException('该变更申请已处理');
            }
            $order = Order::where('id', (int)$change->order_id)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            if ($approved && (!in_array((int)$order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true) || (int)($order->is_paused ?? 0) === 1)) {
                throw new \RuntimeException('当前订单状态不允许审核通过变更');
            }

            $beforeStatus = $change->change_status;

            if ($approved) {
                $change->change_status = self::STATUS_APPROVED;
                $change->audit_remark = $remark;
                $logContent = '审核通过' . ($remark ? "：{$remark}" : '');
            } else {
                $change->change_status = self::STATUS_REJECTED;
                $change->reject_reason = $rejectReason;
                $change->audit_remark = $remark;
                $logContent = '审核拒绝：' . $rejectReason;

                // 仅释放仍为临时锁且归属该用户的档期，绝不误释放他人已付款预订
                if ($change->change_type == self::TYPE_ADD_ITEM && $change->add_schedule_id > 0) {
                    Schedule::releaseLock((int)$change->add_schedule_id, true, (int)$change->user_id, (int)$change->order_id);
                }
            }

            $change->audit_admin_id = $adminId;
            $change->audit_time = time();
            $change->update_time = time();
            $change->save();

            // 记录日志
            OrderChangeLog::addLog(
                $change->order_id,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                $changeId,
                OrderChangeLog::OPERATOR_ADMIN,
                $adminId,
                'audit',
                $beforeStatus,
                $change->change_status,
                $logContent
            );

            \app\common\service\OrderNotificationService::recordChange($changeId, 'Audited');
            Db::commit();
            return [true, $approved ? '审核通过' : '已拒绝'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '审核失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 执行变更
     * @param int $changeId
     * @param int $adminId
     * @return array [bool $success, string $message]
     */
    public static function executeChange(int $changeId, int $adminId): array
    {
        $change = self::find($changeId);
        if (!$change) {
            return [false, '变更记录不存在'];
        }

        if ($change->change_status != self::STATUS_APPROVED) {
            return [false, '该变更申请未审核通过或已执行'];
        }

        // 同一用户同日同人员不可重复预约：按新日期串行化，再执行变更
        try {
            $guardLocks = self::acquireChangeGuardLocks($change);
        } catch (\app\common\exception\UserBookingConflictException $e) {
            return [false, $e->getMessage()];
        }

        Db::startTrans();
        try {
            $order = Order::where('id', (int)$change->order_id)->lock(true)->find();
            $change = self::where('id', $changeId)->lock(true)->find();
            if (!$order || !$change) {
                throw new \RuntimeException('订单或变更记录不存在');
            }
            if ((int)$change->change_status !== self::STATUS_APPROVED) {
                throw new \RuntimeException('该变更申请未审核通过或已执行');
            }
            if (!in_array((int)$order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true) || (int)($order->is_paused ?? 0) === 1) {
                throw new \RuntimeException('当前订单状态不允许执行变更');
            }
            $beforeStatus = $change->change_status;

            // 根据变更类型执行不同的操作
            switch ($change->change_type) {
                case self::TYPE_DATE:
                    // 改期：更新所有订单项的服务日期
                    $result = self::executeDateChange($change, $order);
                    break;
                case self::TYPE_ADD_ITEM:
                    // 加项：创建新的订单项
                    $result = self::executeAddItem($change, $order);
                    break;
                case self::TYPE_ADDON:
                    // 附加服务变更：新增或移除订单项附加服务
                    $result = self::executeAddonChange($change, $order);
                    break;
                default:
                    Db::rollback();
                    return [false, '未知的变更类型'];
            }

            if (empty($result['success'])) {
                Db::rollback();
                return [false, (string)($result['message'] ?? '变更执行失败')];
            }

            StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);

            // 更新变更状态
            $change->change_status = self::STATUS_EXECUTED;
            $change->execute_time = time();
            $change->execute_admin_id = $adminId;
            $change->update_time = time();
            $change->save();

            // 更新订单变更标记与次数
            Order::where('id', $change->order_id)->inc('change_count')->update([
                'has_changed' => 1,
                'update_time' => time(),
            ]);

            // 记录日志
            OrderChangeLog::addLog(
                $change->order_id,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                $changeId,
                OrderChangeLog::OPERATOR_ADMIN,
                $adminId,
                'execute',
                $beforeStatus,
                self::STATUS_EXECUTED,
                '执行变更完成'
            );

            \app\common\service\OrderNotificationService::recordChange($changeId, 'Executed');
            Db::commit();
            UserBookingConflictService::releaseLocks($guardLocks);
            $guardLocks = [];
            return [true, '变更执行成功'];
        } catch (\app\common\exception\UserBookingConflictException $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '执行失败：' . $e->getMessage()];
        } finally {
            UserBookingConflictService::releaseLocks($guardLocks);
        }
    }

    /**
     * @notes 为改期/加项变更获取互斥锁（日期维度 + 订单维度）
     * @param self $change
     * @return array
     */
    private static function acquireChangeGuardLocks(self $change): array
    {
        $userId = (int)Order::where('id', $change->order_id)->value('user_id');
        if ($userId <= 0) {
            return [];
        }

        $names = [UserBookingConflictService::orderLockName((int)$change->order_id)];
        if ((int)$change->change_type === self::TYPE_DATE) {
            $staffIds = OrderItem::where('order_id', $change->order_id)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->column('staff_id');
            foreach ($staffIds as $staffId) {
                $names[] = UserBookingConflictService::dateLockName(
                    $userId,
                    (int)$staffId,
                    (string)$change->new_service_date,
                    (int)$change->new_time_slot
                );
            }
        } elseif ((int)$change->change_type === self::TYPE_ADD_ITEM) {
            $names[] = UserBookingConflictService::dateLockName(
                $userId,
                (int)$change->add_staff_id,
                (string)$change->add_service_date,
                (int)$change->add_time_slot
            );
        }

        return UserBookingConflictService::acquireLocks($names);
    }

    /**
     * @notes 执行改期变更
     */
    private static function executeDateChange(OrderChange $change, Order $order): array
    {
        // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
        $scopeOrderIds = UserBookingConflictService::lockUserScope((int)$order->user_id);
        $isCommercialOrder = $order->isCommercialOrder();

        $items = OrderItem::where('order_id', $order->id)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->select();
        if ($items->isEmpty()) {
            return ['success' => false, 'message' => '订单项不存在'];
        }

        // 二次验证所有订单项的新档期可用性
        UserBookingConflictService::assertNoDuplicateStaffInItems(
            array_map(static fn ($item): array => [
                'staff_id' => (int)$item->staff_id,
                'staff_name' => (string)$item->staff_name,
            ], $items->all()),
            (string)$change->new_service_date
        );

        foreach ($items as $item) {
            // 同一用户同日同人员不可重复预约（排除当前订单）
            UserBookingConflictService::assertBookable(
                (int)$order->user_id,
                (int)$item->staff_id,
                (string)$change->new_service_date,
                (int)$change->new_time_slot,
                (int)$order->id,
                '执行改期',
                $scopeOrderIds
            );

            if ($isCommercialOrder) {
                // 商单与正常全天档期隔离：只校验当日是否已有其他商单
                ScheduleOccupancyService::assertCommercialDateFree(
                    (int)$item->staff_id,
                    (string)$change->new_service_date,
                    (int)$order->id,
                    '执行改期',
                    true
                );
                continue;
            }

            $available = Schedule::checkAvailable((int)$item->staff_id, (string)$change->new_service_date, 0);
            if (!$available) {
                $staffName = $item->staff_name ?: "人员ID:{$item->staff_id}";
                return ['success' => false, 'message' => "{$staffName}在新日期档期已被占用，无法执行改期"];
            }

            // 如果有套餐，验证套餐可用性
            if ($item->package_id > 0) {
                $bookingCheck = PackageBooking::checkAvailability(
                    (int)$item->package_id,
                    (string)$change->new_service_date,
                    (int)$item->staff_id,
                    0
                );
                if (!$bookingCheck['available']) {
                    return ['success' => false, 'message' => $bookingCheck['message']];
                }
            }
        }

        $isPaidCommercialOrder = $isCommercialOrder
            && ((float)$order->paid_amount > 0 || (int)$order->pay_status === Order::PAY_STATUS_PAID);

        foreach ($items as $item) {
            // 释放原档期（只释放仍归属本订单的记录，避免误释放他人新占用的档期）
            if ($item->schedule_id > 0) {
                Schedule::releaseBookingForOrder((int)$item->schedule_id, (int)$order->id);
            }

            if ($isCommercialOrder) {
                if ($isPaidCommercialOrder) {
                    $lockResult = Schedule::confirmCommercialBooking(
                        (int)$item->staff_id,
                        (string)$change->new_service_date,
                        (int)$order->id
                    );
                } else {
                    try {
                        $reservedSchedule = Schedule::reserveCommercialSchedule(
                            (int)$item->staff_id,
                            (string)$change->new_service_date,
                            (int)$order->id
                        );
                        $lockResult = [true, '商单档期预占成功', (int)$reservedSchedule->id, 'schedule_id' => (int)$reservedSchedule->id];
                    } catch (\Throwable $e) {
                        return ['success' => false, 'message' => $e->getMessage()];
                    }
                }
                if (!($lockResult[0] ?? false)) {
                    return ['success' => false, 'message' => (string)($lockResult[1] ?? '锁定商单档期失败')];
                }

                $item->service_date = $change->new_service_date;
                $item->time_slot = Schedule::TIME_SLOT_COMMERCIAL;
                $item->schedule_id = (int)($lockResult['schedule_id'] ?? ($lockResult[2] ?? 0));
                $item->update_time = time();
                $item->save();
                continue;
            }

            // 锁定新档期
            $lockResult = Schedule::confirmBooking(
                (int)$item->staff_id,
                (string)$change->new_service_date,
                0,
                (int)$order->id,
                (int)$order->user_id
            );
            if (!($lockResult[0] ?? false)) {
                return ['success' => false, 'message' => (string)($lockResult[1] ?? '锁定新档期失败')];
            }

            // 更新订单项
            $item->service_date = $change->new_service_date;
            $item->time_slot = 0;
            $item->schedule_id = $lockResult['schedule_id'] ?? 0;
            $item->update_time = time();
            $item->save();

            if ((int)$item->package_id > 0) {
                $confirmed = PackageBooking::confirmSelection(
                    (int)$order->user_id,
                    (int)$item->package_id,
                    (int)$item->staff_id,
                    (string)$change->new_service_date,
                    0,
                    (int)$order->id,
                    (int)$item->id
                );
                if (!$confirmed) {
                    return ['success' => false, 'message' => '套餐改期锁定失败'];
                }
            }
        }

        // 更新订单服务日期
        $order->service_date = $change->new_service_date;
        $order->service_time_slot = $isCommercialOrder ? Schedule::TIME_SLOT_COMMERCIAL : 0;
        $order->update_time = time();
        $order->save();

        try {
            CoupleQuestionnaireService::syncPlannedSendTimeOnOrderReschedule((int)$order->id, (string)$change->new_service_date);
        } catch (\Throwable $e) {
            Log::warning('订单改期同步问卷计划推送时间失败：' . $e->getMessage());
        }

        return ['success' => true];
    }


    /**
     * @notes 执行加项变更
     */
    private static function executeAddItem(OrderChange $change, Order $order): array
    {
        // 当前读锁定用户订单范围，防止事务快照看不到并发提交的重复预约
        $scopeOrderIds = UserBookingConflictService::lockUserScope((int)$order->user_id);

        // 确认档期：执行前再校验该人员当日没有其他已付款订单
        if ($change->add_schedule_id > 0) {
            try {
                UserBookingConflictService::assertNoIntraOrderDuplicate(
                    (int)$order->id,
                    (int)$change->add_staff_id,
                    (string)$change->add_service_date,
                    (int)$change->add_time_slot
                );

                UserBookingConflictService::assertBookable(
                    (int)$order->user_id,
                    (int)$change->add_staff_id,
                    (string)$change->add_service_date,
                    (int)$change->add_time_slot,
                    (int)$order->id,
                    '执行加项',
                    $scopeOrderIds
                );

                \app\common\service\ScheduleOccupancyService::assertDateFree(
                    (int)$change->add_staff_id,
                    (string)$change->add_service_date,
                    (int)$order->id,
                    '执行加项'
                );
            } catch (\app\common\exception\UserBookingConflictException | \app\common\exception\ScheduleOccupancyException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }

            $lockResult = Schedule::confirmBooking(
                (int)$change->add_staff_id,
                (string)$change->add_service_date,
                0,
                (int)$order->id,
                (int)$order->user_id
            );
            if (!($lockResult[0] ?? false)) {
                return ['success' => false, 'message' => (string)($lockResult[1] ?? '锁定加项档期失败')];
            }
            $confirmedScheduleId = (int)($lockResult['schedule_id'] ?? $change->add_schedule_id);
        } else {
            $confirmedScheduleId = 0;
        }

        // 创建新订单项
        $newItem = OrderItem::create([
            'order_id' => $order->id,
            'staff_id' => $change->add_staff_id,
            'package_id' => $change->add_package_id,
            'schedule_id' => $confirmedScheduleId,
            'service_date' => $change->add_service_date,
            'time_slot' => 0,
            'staff_name' => $change->add_staff_name,
            'package_name' => $change->add_package_name,
            'package_description' => OrderItem::resolvePackageDescription((int)$change->add_package_id),
            'price' => $change->add_price,
            'quantity' => 1,
            'subtotal' => $change->add_price,
            'is_changed' => 1,
            'change_id' => $change->id,
            'create_time' => time(),
            'update_time' => time(),
        ]);

        // 更新变更记录
        $change->add_order_item_id = $newItem->id;
        $change->save();

        if ((int)$change->add_package_id > 0) {
            $confirmed = PackageBooking::confirmSelection(
                (int)$order->user_id,
                (int)$change->add_package_id,
                (int)$change->add_staff_id,
                (string)$change->add_service_date,
                0,
                (int)$order->id,
                (int)$newItem->id
            );
            if (!$confirmed) {
                return ['success' => false, 'message' => '加项套餐锁定失败'];
            }
        }

        OrderItemAddon::refreshOrderAmounts((int)$order->id);

        return ['success' => true];
    }

    /**
     * @notes 执行附加服务变更
     * @param OrderChange $change
     * @param Order $order
     * @return array
     */
    private static function executeAddonChange(OrderChange $change, Order $order): array
    {
        $changeAddonItems = OrderChangeAddon::where('change_id', (int)$change->id)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        if (empty($changeAddonItems)) {
            return ['success' => false, 'message' => '附加服务变更明细不存在'];
        }

        if ((int)$change->addon_action === self::ADDON_ACTION_ADD) {
            $pendingAddonIds = array_values(array_unique(array_map('intval', array_column($changeAddonItems, 'addon_id'))));
            $activeAddonIds = OrderItemAddon::getActiveAddonIds((int)$change->order_item_id);
            if (!empty(array_intersect($pendingAddonIds, $activeAddonIds))) {
                return ['success' => false, 'message' => '部分附加服务已存在，无法重复执行'];
            }

            $createdItems = OrderItemAddon::createSnapshots(
                (int)$order->id,
                (int)$change->order_item_id,
                array_map(static function (array $item) {
                    return [
                        'id' => (int)($item['addon_id'] ?? 0),
                        'name' => (string)($item['addon_name'] ?? ''),
                        'price' => (float)($item['price'] ?? 0),
                        'quantity' => 1,
                    ];
                }, $changeAddonItems),
                OrderItemAddon::SOURCE_CHANGE,
                (int)$change->id
            );

            $createdMap = [];
            foreach ($createdItems as $createdItem) {
                $createdMap[(int)$createdItem->addon_id] = (int)$createdItem->id;
            }

            foreach ($changeAddonItems as $item) {
                $addonId = (int)($item['addon_id'] ?? 0);
                if (isset($createdMap[$addonId])) {
                    OrderChangeAddon::where('id', (int)$item['id'])->update([
                        'order_item_addon_id' => $createdMap[$addonId],
                        'update_time' => time(),
                    ]);
                }
            }
        } else {
            $addonIds = array_column($changeAddonItems, 'addon_id');
            $affected = OrderItemAddon::markRemoved(
                (int)$change->order_item_id,
                $addonIds,
                (int)$change->id
            );
            if ($affected !== count(array_unique(array_map('intval', $addonIds)))) {
                return ['success' => false, 'message' => '部分附加服务已被移除，无法重复执行'];
            }
        }

        OrderItemAddon::refreshOrderAmounts((int)$order->id);
        return ['success' => true];
    }

    /**
     * @notes 取消变更申请
     * @param int $changeId
     * @param int $userId
     * @return array [bool $success, string $message]
     */
    public static function cancelChange(int $changeId, int $userId): array
    {
        $change = self::find($changeId);
        if (!$change) {
            return [false, '变更记录不存在'];
        }

        if ($change->user_id != $userId) {
            return [false, '无权操作此变更申请'];
        }

        if ($change->change_status != self::STATUS_PENDING) {
            return [false, '只能取消待审核的申请'];
        }

        Db::startTrans();
        try {
            $change = self::where('id', $changeId)->lock(true)->find();
            if (!$change) {
                throw new \RuntimeException('变更记录不存在');
            }
            if ((int)$change->user_id !== $userId) {
                throw new \RuntimeException('无权操作此变更申请');
            }
            if ((int)$change->change_status !== self::STATUS_PENDING) {
                throw new \RuntimeException('只能取消待审核的申请');
            }
            $beforeStatus = $change->change_status;
            $change->change_status = self::STATUS_CANCELLED;
            $change->update_time = time();
            $change->save();

            // 仅释放仍为临时锁且归属该用户的档期，绝不误释放他人已付款预订
            if ($change->change_type == self::TYPE_ADD_ITEM && $change->add_schedule_id > 0) {
                Schedule::releaseLock((int)$change->add_schedule_id, true, $userId, (int)$change->order_id);
            }

            // 记录日志
            OrderChangeLog::addLog(
                $change->order_id,
                OrderChangeLog::RELATED_TYPE_CHANGE,
                $changeId,
                OrderChangeLog::OPERATOR_USER,
                $userId,
                'cancel',
                $beforeStatus,
                self::STATUS_CANCELLED,
                '用户取消变更申请'
            );

            \app\common\service\OrderNotificationService::recordChange($changeId, 'Cancelled');
            Db::commit();
            return [true, '已取消'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '取消失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 获取变更类型选项
     * @return array
     */
    public static function getTypeOptions(): array
    {
        return [
            ['value' => self::TYPE_DATE, 'label' => '改期'],
            ['value' => self::TYPE_ADD_ITEM, 'label' => '加项'],
            ['value' => self::TYPE_ADDON, 'label' => '附加服务变更'],
        ];
    }

    /**
     * @notes 获取变更状态选项
     * @return array
     */
    public static function getStatusOptions(): array
    {
        return [
            ['value' => self::STATUS_PENDING, 'label' => '待审核'],
            ['value' => self::STATUS_APPROVED, 'label' => '审核通过'],
            ['value' => self::STATUS_REJECTED, 'label' => '审核拒绝'],
            ['value' => self::STATUS_EXECUTED, 'label' => '已执行'],
            ['value' => self::STATUS_CANCELLED, 'label' => '已取消'],
        ];
    }

    /**
     * @notes 全量归一到全天
     * @param int $timeSlot
     * @return int
     */
    protected static function normalizeTimeSlot(int $timeSlot): int
    {
        return 0;
    }

}
