<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\order;

use app\common\exception\ScheduleOccupancyException;
use app\common\model\BaseModel;
use app\common\service\OrderExecutionService;
use app\common\service\StaffService;
use app\common\model\user\User;
use app\common\model\schedule\Schedule;
use app\common\model\schedule\Waitlist;
use app\common\model\package\PackageBooking;
use app\common\service\ConfigService;
use app\common\service\CoupleQuestionnaireService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\OrderNotificationService;
use app\common\service\ScheduleOccupancyService;
use app\common\service\UserBookingConflictService;
use think\model\concern\SoftDelete;
use think\facade\Db;
use think\facade\Log;

/**
 * 订单模型
 * Class Order
 * @package app\common\model\order
 */
class Order extends BaseModel
{
    use SoftDelete;

    protected $name = 'order';
    protected $deleteTime = 'delete_time';

    public static function onBeforeUpdate(self $order): void
    {
        $changed = $order->getChangedData();
        if (array_intersect(array_keys($changed), ['pay_amount', 'total_amount', 'discount_amount', 'deposit_amount', 'balance_amount', 'service_date'])) {
            \app\common\service\OrderReceiptService::assertNoPending((int)$order->id);
        }
    }

    public static function onAfterUpdate(self $order): void
    {
        $changed = array_keys($order->getChangedData());
        if (array_intersect($changed, ['order_status', 'pay_status', 'service_date', 'delete_time'])) {
            \app\common\service\WeddingAccessService::syncWeddingLifecycleByOrderId((int)$order->id);
        }
    }

    // 订单类型
    const TYPE_NORMAL = 1;      // 普通订单
    const TYPE_PACKAGE = 2;     // 套餐订单
    const TYPE_COMBO = 3;       // 组合订单
    const TYPE_COMMERCIAL = 4;  // 商单

    // 订单状态
    const STATUS_PENDING_CONFIRM = 0; // 待确认
    const STATUS_PENDING_PAY = 1;     // 待支付
    const STATUS_PENDING_SERVICE = 2; // 待服务
    const STATUS_PAID = self::STATUS_PENDING_SERVICE; // 兼容历史常量，等同待服务
    const STATUS_IN_SERVICE = 3;      // 服务中
    const STATUS_COMPLETED = 4;       // 已完成
    const STATUS_REVIEWED = 5;        // 已评价
    const STATUS_CANCELLED = 6;       // 已取消
    const STATUS_PAUSED = 7;          // 已暂停
    const STATUS_REFUNDED = 8;        // 已退款
    const STATUS_USER_DELETED = 9;    // 用户已删除
    const STATUS_REFUNDING = 10;      // 退款中

    // 支付状态
    const PAY_STATUS_UNPAID = 0;        // 未支付
    const PAY_STATUS_PAID = 1;          // 已支付
    const PAY_STATUS_PARTIAL_REFUND = 2; // 部分退款
    const PAY_STATUS_FULL_REFUND = 3;   // 全额退款

    // 支付方式
    const PAY_WAY_NONE = 0;        // 未支付
    const PAY_WAY_WECHAT = 1;      // 微信
    const PAY_WAY_OFFLINE = 4;     // 线下

    // 支付渠道
    const PAYMENT_CHANNEL_ONLINE = 1;  // 线上支付
    const PAYMENT_CHANNEL_OFFLINE = 2; // 线下支付

    // 线下支付凭证状态
    const VOUCHER_STATUS_PENDING = 0;  // 待审核
    const VOUCHER_STATUS_APPROVED = 1; // 已通过
    const VOUCHER_STATUS_REJECTED = 2; // 已拒绝

    // 订单来源
    const SOURCE_MINIAPP = 1;   // 小程序
    const SOURCE_ADMIN = 3;     // 后台
    const SOURCE_STAFF = 4;     // 服务人员录入

    const AUTO_CANCEL_REASON = '支付超时自动取消';
    const AUTO_CANCEL_MESSAGE = '订单支付超时，已自动取消';
    const BALANCE_PAYMENT_TIMEOUT_MESSAGE = '尾款支付已超时，请联系管理员处理';
    const STAFF_CONFIRM_TIMEOUT_CANCEL_REASON = '服务人员确认超时自动取消';
    const STAFF_CONFIRM_TIMEOUT_CANCEL_MESSAGE = '订单因服务人员确认超时，已自动取消';
    const STAFF_CONFIRM_TIMEOUT_AUTO_CONFIRM_REASON = '服务人员确认超时自动同意';
    const STAFF_CONFIRM_TIMEOUT_AUTO_CONFIRM_MESSAGE = '订单因服务人员确认超时，系统已自动同意';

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
     * @return \think\model\relation\HasMany
     */
    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'id');
    }

    /**
     * @notes 关联支付记录
     * @return \think\model\relation\HasMany
     */
    public function payments()
    {
        return $this->hasMany(Payment::class, 'order_id', 'id');
    }

    /**
     * @notes 关联退款记录
     * @return \think\model\relation\HasMany
     */
    public function refunds()
    {
        return $this->hasMany(Refund::class, 'order_id', 'id');
    }

    /**
     * @notes 关联订单日志
     * @return \think\model\relation\HasMany
     */
    public function logs()
    {
        return $this->hasMany(OrderLog::class, 'order_id', 'id');
    }

    /**
     * @notes 订单状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getOrderStatusDescAttr($value, $data): string
    {
        return self::getStatusText((int)($data['order_status'] ?? -1));
    }

    /**
     * @notes 支付状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPayStatusDescAttr($value, $data): string
    {
        return self::getPayStatusText((int)($data['pay_status'] ?? -1));
    }

    /**
     * @notes 支付方式描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPayTypeDescAttr($value, $data): string
    {
        return self::getPayWayText((int)($data['pay_type'] ?? -1));
    }

    /**
     * @notes 获取订单状态文案
     * @param int $status
     * @return string
     */
    public static function getStatusText(int $status): string
    {
        $map = [
            self::STATUS_PENDING_CONFIRM => '待确认',
            self::STATUS_PENDING_PAY => '待支付',
            self::STATUS_PENDING_SERVICE => '待服务',
            self::STATUS_IN_SERVICE => '服务中',
            self::STATUS_COMPLETED => '已完成',
            self::STATUS_REVIEWED => '已评价',
            self::STATUS_CANCELLED => '已取消',
            self::STATUS_PAUSED => '已暂停',
            self::STATUS_REFUNDED => '已退款',
            self::STATUS_USER_DELETED => '用户已删除',
            self::STATUS_REFUNDING => '退款中',
        ];

        return $map[$status] ?? '未知';
    }

    /**
     * @notes 是否为商单类型
     * @param int $orderType
     * @return bool
     */
    public static function isCommercialOrderType(int $orderType): bool
    {
        return $orderType === self::TYPE_COMMERCIAL;
    }

    /**
     * @notes 当前订单是否为商单
     * @return bool
     */
    public function isCommercialOrder(): bool
    {
        return self::isCommercialOrderType((int)($this->order_type ?? self::TYPE_NORMAL));
    }

    /**
     * @notes 获取订单类型文案
     * @param int $orderType
     * @return string
     */
    public static function getOrderTypeText(int $orderType): string
    {
        $map = [
            self::TYPE_NORMAL => '普通订单',
            self::TYPE_PACKAGE => '套餐订单',
            self::TYPE_COMBO => '组合订单',
            self::TYPE_COMMERCIAL => '商单',
        ];

        return $map[$orderType] ?? '未知';
    }

    /**
     * @notes 获取订单类型选项
     * @return array
     */
    public static function getOrderTypeOptions(): array
    {
        return [
            ['value' => self::TYPE_NORMAL, 'label' => '普通订单'],
            ['value' => self::TYPE_PACKAGE, 'label' => '套餐订单'],
            ['value' => self::TYPE_COMBO, 'label' => '组合订单'],
            ['value' => self::TYPE_COMMERCIAL, 'label' => '商单'],
        ];
    }

    /**
     * @notes 订单类型描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getOrderTypeDescAttr($value, $data): string
    {
        return self::getOrderTypeText((int)($data['order_type'] ?? self::TYPE_NORMAL));
    }

    /**
     * @notes 获取支付状态文案
     * @param int $status
     * @return string
     */
    public static function getPayStatusText(int $status): string
    {
        $map = [
            self::PAY_STATUS_UNPAID => '未支付',
            self::PAY_STATUS_PAID => '已支付',
            self::PAY_STATUS_PARTIAL_REFUND => '部分退款',
            self::PAY_STATUS_FULL_REFUND => '全额退款',
        ];

        return $map[$status] ?? '未知';
    }

    /** 已结清订单允许保留部分退款事实。 */
    public static function isSettled(array $state): bool
    {
        return in_array((int)($state['pay_status'] ?? -1), [self::PAY_STATUS_PAID, self::PAY_STATUS_PARTIAL_REFUND], true)
            && ((float)($state['balance_amount'] ?? 0) <= 0 || !empty($state['balance_paid']));
    }

    public static function itemsReady(array $items): bool
    {
        $found = false;
        foreach ($items as $item) {
            if ((int)$item['item_status'] === OrderItem::STATUS_CANCELLED
                || (int)$item['item_type'] === OrderItem::TYPE_CUSTOM_OPTION) continue;
            if ((int)$item['item_status'] !== OrderItem::STATUS_COMPLETED) return false;
            $found = true;
        }
        return $found;
    }

    /** 保留原交易枚举，分别读取履约事实、应收阶段及当前可执行动作。 */
    public static function tracks(array $state): array
    {
        $status = (int)($state['order_status'] ?? -1);
        $pay = (int)($state['pay_status'] ?? self::PAY_STATUS_UNPAID);
        $settled = self::isSettled($state);
        $deposit = !empty($state['deposit_paid']);
        $hasBalance = (float)($state['balance_amount'] ?? 0) > 0 && empty($state['balance_paid']);
        $balance = $status === self::STATUS_PENDING_PAY && $deposit && $hasBalance;
        $closed = in_array($status, [self::STATUS_CANCELLED, self::STATUS_REFUNDED, self::STATUS_USER_DELETED], true);
        $paused = !empty($state['is_paused']) || $status === self::STATUS_PAUSED;
        $finished = $balance || (int)($state['complete_time'] ?? 0) > 0
            || in_array($status, [self::STATUS_COMPLETED, self::STATUS_REVIEWED], true);
        $checking = !empty($state['receipt_pending']) || ($status === self::STATUS_PENDING_PAY && !empty($state['pay_voucher'])
            && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING);
        [$fulfillment, $label] = match (true) {
            $finished => ['finished', '服务已完成'],
            $closed => ['cancelled', '已取消'],
            $paused => ['paused', '已暂停'],
            $status === self::STATUS_PENDING_CONFIRM => ['confirm', '待接单'],
            $status === self::STATUS_PENDING_PAY => ['locking', '待锁档'],
            $status === self::STATUS_PENDING_SERVICE => ['scheduled', '待服务'],
            $status === self::STATUS_IN_SERVICE => ['serving', '服务中'],
            default => ['unknown', '待核实'],
        };
        [$collection, $paymentLabel] = match (true) {
            $pay === self::PAY_STATUS_FULL_REFUND || $status === self::STATUS_REFUNDED => ['refunded', '已全额退款'],
            $status === self::STATUS_REFUNDING => ['refunding', '退款中'],
            $pay === self::PAY_STATUS_PARTIAL_REFUND => ['partial_refund', '部分退款'],
            $settled => ['paid', '已付清'],
            $closed => ['closed', '已关闭'],
            $checking => ['checking', '凭证核验中'],
            $balance => ['balance', '待付尾款'],
            $finished => ['verify', '款项待核实'],
            $deposit => ['deposit_paid', '定金已付'],
            (float)($state['deposit_amount'] ?? 0) > 0 => ['deposit', '待付定金'],
            default => ['full', '待付全款'],
        };
        $active = in_array($status, [self::STATUS_PENDING_SERVICE, self::STATUS_IN_SERVICE,
            self::STATUS_COMPLETED, self::STATUS_REVIEWED], true) || $balance;
        return [
            'fulfillment' => $fulfillment, 'fulfillment_text' => $label,
            'collection' => $collection, 'collection_text' => $paymentLabel,
            'service_completed' => $finished, 'settled' => $settled,
            'can_access_wedding' => $active && !$paused && $pay !== self::PAY_STATUS_FULL_REFUND
                && ScheduleOccupancyService::isOrderOccupying($state),
            'can_pay_now' => $status === self::STATUS_PENDING_PAY && !$paused
                && in_array($collection, ['deposit', 'balance', 'full'], true),
            'can_review' => in_array($status, [self::STATUS_COMPLETED, self::STATUS_REVIEWED], true) && $settled,
        ];
    }

    /** 当天优先，其次最近待服务，最后回到最近一笔已履约待尾款的婚礼。 */
    public static function weddingForUser(int $userId): ?self
    {
        if ($userId <= 0) return null;
        $orderIds = \app\common\service\WeddingAccessService::getActiveCoupleOrderIds($userId);
        if (empty($orderIds)) return null;
        $today = date('Y-m-d');
        return self::whereIn('id', $orderIds)
            ->where('order_type', '<>', self::TYPE_COMMERCIAL)
            ->where('pay_status', '<>', self::PAY_STATUS_FULL_REFUND)
            ->where('is_paused', 0)
            ->whereNotNull('service_date')
            ->where(function ($query) use ($today) {
                $query->where(function ($active) use ($today) {
                    $active->whereIn('order_status', [self::STATUS_PENDING_SERVICE, self::STATUS_IN_SERVICE])
                        ->where('service_date', '>=', $today)
                        ->where(function ($payment) {
                            $payment->where('deposit_paid', 1)
                                ->whereOr('pay_status', self::PAY_STATUS_PAID)
                                ->whereOr('paid_amount', '>', 0);
                        });
                })->whereOr(function ($balance) {
                    $balance->where('order_status', self::STATUS_PENDING_PAY)->where('deposit_paid', 1)
                        ->where('balance_amount', '>', 0)->where('balance_paid', 0);
                });
            })
            ->orderRaw("CASE WHEN service_date >= '{$today}' THEN service_date END IS NULL, CASE WHEN service_date >= '{$today}' THEN service_date END ASC, service_date DESC, id DESC")
            ->find();
    }

    public static function buildPayStatusDisplayFromState(array $state): array
    {
        $payStatus = (int)($state['pay_status'] ?? self::PAY_STATUS_UNPAID);
        if ($payStatus === self::PAY_STATUS_PARTIAL_REFUND) {
            return ['key' => 'partial_refund', 'desc' => '部分退款'];
        }

        if ($payStatus === self::PAY_STATUS_FULL_REFUND) {
            return ['key' => 'full_refund', 'desc' => '全额退款'];
        }

        $payAmount = round((float)($state['pay_amount'] ?? 0), 2);
        $paidAmount = round((float)($state['paid_amount'] ?? 0), 2);
        $depositAmount = round((float)($state['deposit_amount'] ?? 0), 2);
        $depositPaid = (int)($state['deposit_paid'] ?? 0) === 1;
        $balancePaid = (int)($state['balance_paid'] ?? 0) === 1;

        if ($depositAmount > 0) {
            if ($depositPaid && !$balancePaid) {
                return ['key' => 'deposit_paid', 'desc' => '已付定金'];
            }

            if ($depositPaid && ($balancePaid || ($payAmount > 0 && $paidAmount >= $payAmount))) {
                return ['key' => 'paid', 'desc' => '已支付'];
            }

            return ['key' => 'unpaid', 'desc' => '未支付'];
        }

        if ($payStatus === self::PAY_STATUS_PAID || ($payAmount > 0 && $paidAmount >= $payAmount)) {
            return ['key' => 'paid', 'desc' => '已支付'];
        }

        return ['key' => 'unpaid', 'desc' => '未支付'];
    }

    /**
     * @notes 获取支付方式文案
     * @param int $payWay
     * @return string
     */
    public static function getPayWayText(int $payWay): string
    {
        $map = [
            self::PAY_WAY_NONE => '未支付',
            self::PAY_WAY_WECHAT => '微信支付',
            self::PAY_WAY_OFFLINE => '线下支付',
        ];

        return $map[$payWay] ?? '未知';
    }

    /**
     * @notes 支付渠道描述获取器
     * @param mixed $value
     * @param array $data
     * @return string
     */
    public function getPaymentChannelDescAttr($value, $data): string
    {
        return self::getPaymentChannelText(self::resolvePaymentChannel(
            $data['payment_channel'] ?? null,
            $data['pay_type'] ?? null,
            $data['pay_voucher'] ?? ''
        ));
    }

    /**
     * @notes 线下凭证状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPayVoucherStatusDescAttr($value, $data): string
    {
        if (empty($data['pay_voucher'] ?? '')) {
            return '未上传';
        }
        $map = [
            self::VOUCHER_STATUS_PENDING => '待审核',
            self::VOUCHER_STATUS_APPROVED => '已通过',
            self::VOUCHER_STATUS_REJECTED => '已拒绝',
        ];
        return $map[$data['pay_voucher_status']] ?? '未知';
    }

    /**
     * @notes 服务地区文本获取器
     * @param mixed $value
     * @param array $data
     * @return string
     */
    public function getServiceRegionTextAttr($value, $data): string
    {
        $names = array_filter([
            trim((string)($data['service_province'] ?? '')),
            trim((string)($data['service_city'] ?? '')),
            trim((string)($data['service_district'] ?? '')),
        ]);

        return implode(' ', $names);
    }

    /**
     * @notes 生成订单号
     * @return string
     */
    public static function generateOrderSn(): string
    {
        return date('YmdHis') . str_pad((string)mt_rand(1, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * @notes 是否启用未支付自动取消
     * @return bool
     */
    public static function isUnpaidAutoCancelEnabled(): bool
    {
        return (int)ConfigService::get('transaction', 'cancel_unpaid_orders', 1) === 1;
    }

    /**
     * @notes 获取未支付自动取消分钟数
     * @return int
     */
    public static function getUnpaidAutoCancelMinutes(): int
    {
        return max((int)ConfigService::get('transaction', 'cancel_unpaid_orders_times', 30), 1);
    }

    /**
     * @notes 是否启用服务人员确认超时
     * @return bool
     */
    public static function isStaffConfirmTimeoutEnabled(): bool
    {
        return (int)ConfigService::get('transaction', 'staff_confirm_timeout_enabled', 0) === 1;
    }

    /**
     * @notes C 端是否跳过服务人员确认
     * @return bool
     */
    public static function isCEndSkipConfirmEnabled(): bool
    {
        return (int)ConfigService::get('transaction', 'c_end_skip_confirm', 0) === 1;
    }

    /**
     * @notes 获取服务人员确认超时分钟数
     * @return int
     */
    public static function getStaffConfirmTimeoutMinutes(): int
    {
        return max((int)ConfigService::get('transaction', 'staff_confirm_timeout_minutes', 60), 1);
    }

    /**
     * @notes 获取服务人员确认超时动作
     * @return string
     */
    public static function getStaffConfirmTimeoutAction(): string
    {
        $action = (string)ConfigService::get('transaction', 'staff_confirm_timeout_action', 'cancel');
        return in_array($action, ['cancel', 'auto_confirm'], true) ? $action : 'cancel';
    }

    /**
     * @notes 获取服务人员确认超时动作文案
     * @param string|null $action
     * @return string
     */
    public static function getStaffConfirmTimeoutActionDesc(?string $action = null): string
    {
        $resolvedAction = $action ?: self::getStaffConfirmTimeoutAction();
        $map = [
            'cancel' => '自动取消',
            'auto_confirm' => '自动同意',
        ];

        return $map[$resolvedAction] ?? '自动取消';
    }

    /**
     * @notes 获取待支付超时动作文案
     * @return string
     */
    public static function getPayTimeoutActionDesc(): string
    {
        return '自动取消';
    }

    /**
     * @notes 获取定金配置
     * @return array
     */
    public static function getDepositConfig(): array
    {
        $enabled = (int) ConfigService::get('order_payment', 'enable_deposit_mode', 0) === 1;
        $type = (string) ConfigService::get('order_payment', 'deposit_type', 'ratio');
        $value = round((float) ConfigService::get('order_payment', 'deposit_value', 30), 2);
        $roundingUnit = (int) ConfigService::get('order_payment', 'deposit_rounding_unit', 1);

        if (!in_array($type, ['fixed', 'ratio'], true)) {
            $type = 'ratio';
        }

        if (!in_array($roundingUnit, [1, 10, 100], true)) {
            $roundingUnit = 1;
        }

        if ($value < 0) {
            $value = 0;
        }

        return [
            'enabled' => $enabled,
            'deposit_type' => $type,
            'deposit_value' => $value,
            'deposit_remark' => (string) ConfigService::get('order_payment', 'deposit_remark', ''),
            'deposit_rounding_enabled' => (int) ConfigService::get('order_payment', 'deposit_rounding_enabled', 0) === 1,
            'deposit_rounding_unit' => $roundingUnit,
        ];
    }

    /**
     * @notes 将比例拆分后的尾款向上凑到指定人民币金额单位
     */
    protected static function roundBalanceAmountUp(float $amount, int $unit): float
    {
        $normalizedUnit = in_array($unit, [1, 10, 100], true) ? $unit : 1;
        if ($amount <= 0) {
            return 0.0;
        }

        return round(ceil($amount / $normalizedUnit) * $normalizedUnit, 2);
    }

    /**
     * @notes 按尾款凑整结果反推比例定金
     */
    protected static function roundRatioPaymentSplitByBalance(float $payAmount, float $depositAmount, int $unit): array
    {
        $normalizedPayAmount = round(max($payAmount, 0), 2);
        if ($normalizedPayAmount <= 0) {
            return [0.0, 0.0];
        }

        $rawBalanceAmount = round(max($normalizedPayAmount - $depositAmount, 0), 2);
        $balanceAmount = self::roundBalanceAmountUp($rawBalanceAmount, $unit);
        if ($balanceAmount >= $normalizedPayAmount) {
            return [0.0, $normalizedPayAmount];
        }

        $depositAmount = round($normalizedPayAmount - $balanceAmount, 2);
        return [
            $depositAmount,
            round($balanceAmount, 2),
        ];
    }

    /**
     * @notes 是否允许用户完成服务
     * @return bool
     */
    public static function canUserCompleteService(): bool
    {
        return (int) ConfigService::get('feature_switch', 'order_complete_by_user', 0) === 1;
    }

    /**
     * @notes 是否允许服务人员完成服务
     * @return bool
     */
    public static function canStaffCompleteService(): bool
    {
        return (int) ConfigService::get('feature_switch', 'order_complete_by_staff', 0) === 1;
    }

    /**
     * @notes 获取完成服务开关配置
     * @return array
     */
    public static function getCompleteServiceSwitchConfig(): array
    {
        return [
            'order_complete_by_user' => self::canUserCompleteService() ? 1 : 0,
            'order_complete_by_staff' => self::canStaffCompleteService() ? 1 : 0,
        ];
    }

    /**
     * @notes 计算订单定金与尾款金额
     * @param float $payAmount
     * @return array
     */
    public static function calculatePaymentSplit(float $payAmount): array
    {
        $normalizedPayAmount = round(max($payAmount, 0), 2);
        $config = self::getDepositConfig();

        $depositAmount = 0.0;
        if ($config['enabled'] && $normalizedPayAmount > 0) {
            if ($config['deposit_type'] === 'fixed') {
                $depositAmount = min($config['deposit_value'], $normalizedPayAmount);
            } else {
                $ratio = min(max($config['deposit_value'], 0), 99.99);
                $depositAmount = round($normalizedPayAmount * $ratio / 100, 2);
                if ($config['deposit_rounding_enabled']) {
                    [$depositAmount, $balanceAmount] = self::roundRatioPaymentSplitByBalance(
                        $normalizedPayAmount,
                        $depositAmount,
                        (int)$config['deposit_rounding_unit']
                    );
                }
            }
        }

        $depositAmount = round(max($depositAmount, 0), 2);
        $balanceAmount = isset($balanceAmount)
            ? round(max($balanceAmount, 0), 2)
            : round(max($normalizedPayAmount - $depositAmount, 0), 2);

        if ($depositAmount >= $normalizedPayAmount) {
            $depositAmount = $normalizedPayAmount;
            $balanceAmount = 0.0;
        }

        return [
            'deposit_amount' => $depositAmount,
            'balance_amount' => $balanceAmount,
            'deposit_mode_enabled' => $depositAmount > 0 ? 1 : 0,
            'deposit_type' => $config['deposit_type'],
            'deposit_value' => $config['deposit_value'],
            'deposit_remark' => $config['deposit_remark'],
        ];
    }

    /**
     * @notes 获取订单支付摘要
     * @param Order $order
     * @return array
     */
    public static function buildPaymentSummaryFromState(array $state): array
    {
        $payAmount = round((float) ($state['pay_amount'] ?? 0), 2);
        $depositAmount = round((float) ($state['deposit_amount'] ?? 0), 2);
        $balanceAmount = round((float) ($state['balance_amount'] ?? 0), 2);
        $paidAmount = round((float) ($state['paid_amount'] ?? 0), 2);
        $unpaidAmount = round(max($payAmount - $paidAmount, 0), 2);
        $orderStatus = (int) ($state['order_status'] ?? self::STATUS_PENDING_CONFIRM);
        $payStatus = (int) ($state['pay_status'] ?? self::PAY_STATUS_UNPAID);
        $paymentMode = $depositAmount > 0 ? 'deposit' : 'full';
        $needPay = 'none';
        $needPayAmount = 0.0;
        $needPayLabel = '无需支付';
        $currentPayStage = 'paid';

        if ($depositAmount > 0) {
            if (!(int) ($state['deposit_paid'] ?? 0)) {
                $needPay = 'deposit';
                $needPayAmount = $depositAmount;
                $needPayLabel = '支付定金';
                $currentPayStage = 'deposit';
            } elseif (!(int) ($state['balance_paid'] ?? 0)) {
                $needPayAmount = $balanceAmount;
                if ($orderStatus === self::STATUS_PENDING_PAY) {
                    $needPay = 'balance';
                    $needPayLabel = '支付尾款';
                    $currentPayStage = 'balance';
                } else {
                    $needPayLabel = '服务完成后支付尾款';
                    $currentPayStage = 'balance_after_service';
                }
            }
        } elseif ($payStatus !== self::PAY_STATUS_PAID && $payAmount > 0) {
            $needPay = 'full';
            $needPayAmount = $unpaidAmount > 0 ? $unpaidAmount : $payAmount;
            $needPayLabel = '立即支付';
            $currentPayStage = 'full';
        }

        $descMap = [
            'deposit' => '待支付定金',
            'balance' => '待支付尾款',
            'balance_after_service' => '定金已支付，服务完成后支付尾款',
            'full' => '待全额支付',
            'paid' => '已完成支付',
        ];

        $paymentPolicyState = $state + [
            'need_pay' => $needPay,
            'current_pay_stage' => $currentPayStage,
        ];
        $offlineCollectionEnabled = self::shouldUseOfflineCollectionForState($paymentPolicyState);
        $paymentChannel = self::resolvePaymentChannelByOfflineCollectionPolicy(
            $paymentPolicyState,
            self::PAYMENT_CHANNEL_ONLINE
        );

        return [
            'payment_channel' => $paymentChannel,
            'payment_channel_desc' => self::getPaymentChannelText($paymentChannel),
            'payment_mode' => $paymentMode,
            'payment_mode_desc' => $paymentMode === 'deposit' ? '定金支付' : '全款支付',
            'total_amount' => round((float) ($state['total_amount'] ?? $payAmount), 2),
            'pay_amount' => $payAmount,
            'paid_amount' => $paidAmount,
            'unpaid_amount' => $unpaidAmount,
            'deposit_amount' => $depositAmount,
            'balance_amount' => $balanceAmount,
            'deposit_paid' => (int) ($state['deposit_paid'] ?? 0),
            'balance_paid' => (int) ($state['balance_paid'] ?? 0),
            'need_pay' => $needPay,
            'need_pay_amount' => round($needPayAmount, 2),
            'need_pay_label' => $needPayLabel,
            'current_pay_stage' => $currentPayStage,
            'current_pay_stage_desc' => $descMap[$currentPayStage] ?? '待支付',
            'deposit_remark' => (string) ($state['deposit_remark_snapshot'] ?? ConfigService::get('order_payment', 'deposit_remark', '')),
            'offline_collection_enabled' => self::isOfflineCollectionEnabled() ? 1 : 0,
            'offline_collection_available' => $paymentChannel === self::PAYMENT_CHANNEL_OFFLINE ? 1 : 0,
            'offline_collection_contact' => self::getOfflineCollectionContact(),
        ];
    }

    public static function getPaymentSummary(self $order): array
    {
        return self::buildPaymentSummaryFromState($order->toArray()) + [
            'receipt_pending' => \app\common\service\OrderReceiptService::pending((int)$order->id),
        ];
    }

    /**
     * @notes 获取服务人员确认超时摘要
     * @param Order $order
     * @return array
     */
    public static function getConfirmTimeoutSummary(self $order): array
    {
        $action = self::getStaffConfirmTimeoutAction();

        return [
            'confirm_deadline_time' => (int)($order->confirm_deadline_time ?? 0),
            'confirm_remain_seconds' => $order->getConfirmRemainSeconds(),
            'confirm_timeout_action' => $action,
            'confirm_timeout_action_desc' => $order->shouldDisplayConfirmCountdown()
                ? self::getStaffConfirmTimeoutActionDesc($action)
                : '',
        ];
    }

    /**
     * @notes 根据状态构造服务人员确认超时摘要
     * @param int $orderStatus
     * @param int $confirmDeadlineTime
     * @return array
     */
    public static function buildConfirmTimeoutSummaryFromState(int $orderStatus, int $confirmDeadlineTime): array
    {
        $action = self::getStaffConfirmTimeoutAction();
        $shouldDisplay = self::isStaffConfirmTimeoutEnabled()
            && $orderStatus === self::STATUS_PENDING_CONFIRM
            && $confirmDeadlineTime > 0;

        return [
            'confirm_deadline_time' => $shouldDisplay ? $confirmDeadlineTime : 0,
            'confirm_remain_seconds' => $shouldDisplay ? max($confirmDeadlineTime - time(), 0) : 0,
            'confirm_timeout_action' => $action,
            'confirm_timeout_action_desc' => $shouldDisplay ? self::getStaffConfirmTimeoutActionDesc($action) : '',
        ];
    }

    /**
     * @notes 获取待支付超时摘要
     * @param Order $order
     * @return array
     */
    public static function getPayTimeoutSummary(self $order): array
    {
        $shouldDisplay = $order->shouldDisplayPayCountdown();
        $actionDesc = $shouldDisplay
            ? self::resolvePayTimeoutActionDescFromState($order->toArray())
            : '';

        return [
            'pay_deadline_time' => $shouldDisplay ? (int)($order->pay_deadline_time ?? 0) : 0,
            'pay_remain_seconds' => $order->getPayRemainSeconds(),
            'pay_timeout_action' => 'cancel',
            'pay_timeout_action_desc' => $actionDesc,
        ];
    }

    /**
     * @notes 根据状态构造待支付超时摘要
     * @param int $orderStatus
     * @param int $payDeadlineTime
     * @return array
     */
    public static function buildPayTimeoutSummaryFromState(int $orderStatus, int $payDeadlineTime, array $state = []): array
    {
        $state = $state + [
            'order_status' => $orderStatus,
            'pay_deadline_time' => $payDeadlineTime,
        ];
        $shouldDisplay = self::shouldApplyUnpaidAutoCancelForState($state)
            && self::isFirstPendingPaymentStageFromState($state)
            && $payDeadlineTime > 0;

        return [
            'pay_deadline_time' => $shouldDisplay ? $payDeadlineTime : 0,
            'pay_remain_seconds' => $shouldDisplay ? max($payDeadlineTime - time(), 0) : 0,
            'pay_timeout_action' => 'cancel',
            'pay_timeout_action_desc' => $shouldDisplay ? self::resolvePayTimeoutActionDescFromState($state + ['order_status' => $orderStatus]) : '',
        ];
    }

    /**
     * @notes 根据订单状态推导支付超时动作文案
     * @param array $state
     * @return string
     */
    protected static function resolvePayTimeoutActionDescFromState(array $state): string
    {
        return self::isFirstPendingPaymentStageFromState($state)
            ? self::getPayTimeoutActionDesc()
            : '';
    }

    /**
     * @notes 根据状态判断是否处于首笔待支付阶段
     * @param array $state
     * @return bool
     */
    protected static function isFirstPendingPaymentStageFromState(array $state): bool
    {
        if ((int)($state['order_status'] ?? self::STATUS_PENDING_CONFIRM) !== self::STATUS_PENDING_PAY) {
            return false;
        }

        if ((float)($state['deposit_amount'] ?? 0) > 0) {
            return (int)($state['deposit_paid'] ?? 0) === 0;
        }

        if ((int)($state['pay_status'] ?? self::PAY_STATUS_UNPAID) === self::PAY_STATUS_PAID) {
            return false;
        }

        return round(max((float)($state['pay_amount'] ?? 0) - (float)($state['paid_amount'] ?? 0), 0), 2) > 0;
    }

    /**
     * @notes 是否为线下凭证待审核
     * @return bool
     */
    public function isOfflineVoucherPending(): bool
    {
        if (\app\common\service\OrderReceiptService::pending((int)$this->id)) return true;
        return $this->getResolvedPaymentChannel() === self::PAYMENT_CHANNEL_OFFLINE
            && !empty($this->pay_voucher)
            && (int)($this->pay_voucher_status ?? -1) === self::VOUCHER_STATUS_PENDING;
    }

    /**
     * @notes 获取当前订单解析后的支付渠道
     * @return int
     */
    public function getResolvedPaymentChannel(): int
    {
        return self::resolvePaymentChannel(
            $this->payment_channel ?? null,
            $this->pay_type ?? null,
            $this->pay_voucher ?? ''
        );
    }

    /**
     * @notes 是否处于待服务状态
     * @return bool
     */
    public function isPendingServiceStage(): bool
    {
        return (int)($this->order_status ?? -1) === self::STATUS_PENDING_SERVICE;
    }

    /**
     * @notes 是否允许开始服务
     * @return bool
     */
    public function canStartService(): bool
    {
        return $this->isPendingServiceStage();
    }

    /**
     * @notes 判断整单是否全部归属于同一服务人员（排除已取消订单项）
     * @param int $orderId
     * @param int $staffId
     * @return bool
     */
    public static function isWholeOrderOwnedByStaff(int $orderId, int $staffId): bool
    {
        if ($orderId <= 0 || $staffId <= 0) {
            return false;
        }

        $totalCount = OrderItem::where('order_id', $orderId)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->count();
        if ($totalCount <= 0) {
            // 整单取消时所有订单项均为已取消，回退统计全部订单项判断归属
            $allCount = OrderItem::where('order_id', $orderId)->count();
            if ($allCount <= 0) {
                return false;
            }
            $allOwnedCount = OrderItem::where('order_id', $orderId)
                ->where('staff_id', $staffId)
                ->count();

            return $allCount === $allOwnedCount;
        }

        $ownedCount = OrderItem::where('order_id', $orderId)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->where('staff_id', $staffId)
            ->count();

        return $totalCount === $ownedCount;
    }

    /**
     * @notes 是否处于首笔待支付阶段
     * @return bool
     */
    public function isInFirstPendingPaymentStage(): bool
    {
        if ((int)$this->order_status !== self::STATUS_PENDING_PAY) {
            return false;
        }

        if ((float)$this->deposit_amount > 0) {
            return !(int)$this->deposit_paid;
        }

        if ((int)$this->pay_status === self::PAY_STATUS_PAID) {
            return false;
        }

        return round(max((float)$this->pay_amount - (float)($this->paid_amount ?? 0), 0), 2) > 0;
    }

    /**
     * @notes 用户端线下收款入口是否开启
     * @return bool
     */
    public static function isOfflineCollectionEnabled(): bool
    {
        return (int)ConfigService::get('order_payment', 'offline_collection_enabled', 1) === 1;
    }

    /**
     * @notes 当前支付阶段是否允许用户端线下收款
     * @param string $needPay
     * @param string $currentPayStage
     * @return bool
     */
    public static function isOfflineCollectionAvailableForStage(string $needPay, string $currentPayStage = ''): bool
    {
        if (!self::isOfflineCollectionEnabled()) {
            return false;
        }

        $stage = trim($needPay) !== '' ? trim($needPay) : trim($currentPayStage);
        return in_array($stage, ['balance', 'full'], true);
    }

    /**
     * @notes 是否为用户端订单来源
     * @param mixed $source
     * @return bool
     */
    public static function isUserSideOrderSource($source): bool
    {
        return (int)$source === self::SOURCE_MINIAPP;
    }

    /**
     * @notes 是否为人工录单来源（后台/服务人员）
     * @param mixed $source
     * @return bool
     */
    public static function isManualOrderSource($source): bool
    {
        return in_array((int)$source, [self::SOURCE_ADMIN, self::SOURCE_STAFF], true);
    }

    /**
     * @notes 当前订单是否为人工录单
     * @return bool
     */
    public function isManualOrder(): bool
    {
        return self::isManualOrderSource($this->source ?? 0);
    }

    /**
     * @notes 当前状态是否适用未支付自动取消
     * @param array $state
     * @return bool
     */
    public static function shouldApplyUnpaidAutoCancelForState(array $state): bool
    {
        if (self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))) {
            return false;
        }
        if (self::isManualOrderSource($state['source'] ?? 0)) {
            return false;
        }
        return self::isUnpaidAutoCancelEnabled();
    }

    /**
     * @notes 当前状态是否允许补传线下收款凭证
     * @param array $state
     * @return bool
     */
    public static function canAcceptOfflineReceiptForState(array $state): bool
    {
        if ((int)($state['order_status'] ?? -1) !== self::STATUS_PENDING_PAY) {
            return false;
        }
        if (self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))) {
            return true;
        }
        if (self::isManualOrderSource($state['source'] ?? 0)) {
            return true;
        }
        return self::resolvePaymentChannel(
            $state['payment_channel'] ?? null,
            $state['pay_type'] ?? null,
            (string)($state['pay_voucher'] ?? '')
        ) === self::PAYMENT_CHANNEL_OFFLINE || self::shouldUseOfflineCollectionForState($state);
    }

    /**
     * @notes 当前订单是否允许补传线下收款凭证
     * @return bool
     */
    public function canAcceptOfflineReceipt(): bool
    {
        return self::canAcceptOfflineReceiptForState($this->toArray());
    }

    /**
     * @notes 当前状态是否允许线上微信支付
     * @param array $state
     * @return bool
     */
    public static function canAcceptOnlinePayForState(array $state): bool
    {
        if (self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))) {
            return false;
        }
        if ((int)($state['user_id'] ?? 0) <= 0 || (int)($state['order_status'] ?? -1) !== self::STATUS_PENDING_PAY) {
            return false;
        }
        if (
            !empty($state['receipt_pending'])
            || (
                trim((string)($state['pay_voucher'] ?? '')) !== ''
                && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING
            )
        ) {
            return false;
        }
        if (self::isManualOrderSource($state['source'] ?? 0) && round((float)($state['paid_amount'] ?? 0), 2) <= 0) {
            return true;
        }
        return self::resolvePaymentChannelByOfflineCollectionPolicy($state, self::PAYMENT_CHANNEL_ONLINE)
            === self::PAYMENT_CHANNEL_ONLINE;
    }

    /**
     * @notes 当前订单是否允许线上微信支付
     * @return bool
     */
    public function canAcceptOnlinePay(): bool
    {
        return self::canAcceptOnlinePayForState($this->toArray() + [
            'receipt_pending' => \app\common\service\OrderReceiptService::pending((int)$this->id),
        ]);
    }

    /**
     * @notes 是否存在未关闭的线下待支付流水
     * @param array $state
     * @return bool
     */
    protected static function hasUnclosedOfflinePendingPaymentForState(array $state): bool
    {
        $orderId = (int)($state['id'] ?? 0);
        if ($orderId <= 0) {
            return false;
        }
        return (bool)Payment::where('order_id', $orderId)
            ->where('pay_way', Payment::WAY_OFFLINE)
            ->where('pay_status', Payment::STATUS_PENDING)
            ->where('closed_time', 0)
            ->find();
    }

    /**
     * @notes 人工录单待支付且已绑用户、未收款、无待审凭证/线下流水时优先线上支付
     * @param array $state
     * @return bool
     */
    protected static function shouldPreferOnlineForManualOrderState(array $state): bool
    {
        if (
            !self::isManualOrderSource($state['source'] ?? 0)
            || self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))
        ) {
            return false;
        }
        if ((int)($state['user_id'] ?? 0) <= 0 || round((float)($state['paid_amount'] ?? 0), 2) > 0) {
            return false;
        }
        if (
            !empty($state['receipt_pending'])
            || (
                trim((string)($state['pay_voucher'] ?? '')) !== ''
                && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING
            )
        ) {
            return false;
        }
        if (self::hasUnclosedOfflinePendingPaymentForState($state)) {
            return false;
        }
        return self::resolvePaymentChannel(
            $state['payment_channel'] ?? null,
            $state['pay_type'] ?? null,
            (string)($state['pay_voucher'] ?? '')
        ) === self::PAYMENT_CHANNEL_ONLINE;
    }

    /**
     * @notes 从订单状态推导当前支付阶段
     * @param array $state
     * @return array [string $needPay, string $currentPayStage]
     */
    protected static function resolveOfflineCollectionStageFromState(array $state): array
    {
        $stateNeedPay = trim((string)($state['need_pay'] ?? ''));
        $stateCurrentPayStage = trim((string)($state['current_pay_stage'] ?? ''));
        if ($stateNeedPay !== '' || $stateCurrentPayStage !== '') {
            return [$stateNeedPay, $stateCurrentPayStage];
        }

        $payAmount = round((float)($state['pay_amount'] ?? 0), 2);
        $depositAmount = round((float)($state['deposit_amount'] ?? 0), 2);
        $balanceAmount = round((float)($state['balance_amount'] ?? 0), 2);
        $paidAmount = round((float)($state['paid_amount'] ?? 0), 2);
        $unpaidAmount = round(max($payAmount - $paidAmount, 0), 2);
        $orderStatus = (int)($state['order_status'] ?? self::STATUS_PENDING_CONFIRM);
        $payStatus = (int)($state['pay_status'] ?? self::PAY_STATUS_UNPAID);

        $needPay = 'none';
        $currentPayStage = 'paid';
        if ($depositAmount > 0) {
            if (!(int)($state['deposit_paid'] ?? 0)) {
                $needPay = 'deposit';
                $currentPayStage = 'deposit';
            } elseif (!(int)($state['balance_paid'] ?? 0) && $balanceAmount > 0) {
                if ($orderStatus === self::STATUS_PENDING_PAY) {
                    $needPay = 'balance';
                    $currentPayStage = 'balance';
                } else {
                    $currentPayStage = 'balance_after_service';
                }
            }
        } elseif ($payStatus !== self::PAY_STATUS_PAID && ($unpaidAmount > 0 || $payAmount > 0)) {
            $needPay = 'full';
            $currentPayStage = 'full';
        }

        return [$needPay, $currentPayStage];
    }

    /**
     * @notes 用户端订单当前阶段是否应使用线下收款渠道
     * @param array $state
     * @return bool
     */
    public static function shouldUseOfflineCollectionForState(array $state): bool
    {
        if (
            self::isManualOrderSource($state['source'] ?? 0)
            && !self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))
        ) {
            if (
                !empty($state['receipt_pending'])
                || (
                    trim((string)($state['pay_voucher'] ?? '')) !== ''
                    && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING
                )
            ) {
                return true;
            }
            if (self::shouldPreferOnlineForManualOrderState($state)) {
                return false;
            }
        }

        $resolvedChannel = self::resolvePaymentChannel(
            $state['payment_channel'] ?? null,
            $state['pay_type'] ?? null,
            (string)($state['pay_voucher'] ?? '')
        );
        [$needPay, $currentPayStage] = self::resolveOfflineCollectionStageFromState($state);
        $isUserSide = self::isUserSideOrderSource($state['source'] ?? null);

        // 已明确落盘为线下渠道的人工建单（后台/服务人员线下凭证单，无论是否已绑定线上用户）保持线下收款；
        // 仅 C 端首笔定金仍强制走线上支付。
        if ($resolvedChannel === self::PAYMENT_CHANNEL_OFFLINE) {
            return !($isUserSide && trim($needPay) === 'deposit');
        }

        if (!$isUserSide && (int)($state['user_id'] ?? 0) <= 0) {
            return false;
        }

        // 后台/服务人员为线上用户创建的待支付单：首笔全款保持建单时明确选择的线上支付，仅尾款阶段跟随开关
        $source = (int)($state['source'] ?? 0);
        if (
            in_array($source, [self::SOURCE_ADMIN, self::SOURCE_STAFF], true)
            && trim($needPay) === 'full'
            && round((float)($state['deposit_amount'] ?? 0), 2) <= 0
        ) {
            return false;
        }

        return self::isOfflineCollectionAvailableForStage($needPay, $currentPayStage);
    }

    /**
     * @notes 按用户端线下收款策略解析支付渠道
     * @param array $state
     * @param mixed $defaultPaymentChannel
     * @return int
     */
    public static function resolvePaymentChannelByOfflineCollectionPolicy(array $state, $defaultPaymentChannel = null): int
    {
        if (
            self::isManualOrderSource($state['source'] ?? 0)
            && !self::isCommercialOrderType((int)($state['order_type'] ?? self::TYPE_NORMAL))
        ) {
            if (
                !empty($state['receipt_pending'])
                || (
                    trim((string)($state['pay_voucher'] ?? '')) !== ''
                    && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING
                )
            ) {
                return self::PAYMENT_CHANNEL_OFFLINE;
            }
            if (self::shouldPreferOnlineForManualOrderState($state)) {
                return self::PAYMENT_CHANNEL_ONLINE;
            }
        }

        $resolvedChannel = self::resolvePaymentChannel(
            $state['payment_channel'] ?? $defaultPaymentChannel,
            $state['pay_type'] ?? null,
            (string)($state['pay_voucher'] ?? '')
        );
        [$needPay] = self::resolveOfflineCollectionStageFromState($state);
        $isUserSide = self::isUserSideOrderSource($state['source'] ?? null);

        // 已明确落盘为线下渠道的人工建单保持线下，不再被策略误改回线上；C 端首笔定金除外。
        if ($resolvedChannel === self::PAYMENT_CHANNEL_OFFLINE) {
            return $isUserSide && trim($needPay) === 'deposit'
                ? self::PAYMENT_CHANNEL_ONLINE
                : self::PAYMENT_CHANNEL_OFFLINE;
        }

        if (!$isUserSide && (int)($state['user_id'] ?? 0) <= 0) {
            return $resolvedChannel;
        }

        $stage = $needPay;
        if (trim((string)($state['pay_voucher'] ?? '')) !== ''
            && (int)($state['pay_voucher_status'] ?? -1) === self::VOUCHER_STATUS_PENDING) {
            return self::PAYMENT_CHANNEL_OFFLINE;
        }
        $payType = ['deposit' => Payment::TYPE_DEPOSIT, 'balance' => Payment::TYPE_BALANCE, 'full' => Payment::TYPE_FULL][$stage] ?? 0;
        if ((int)($state['id'] ?? 0) > 0 && $payType > 0) {
            $pending = Payment::where('order_id', (int)$state['id'])->where('pay_type', $payType)
                ->where('pay_status', Payment::STATUS_PENDING)->where('closed_time', 0)->order('id', 'desc')->find();
            if ($pending) {
                return (int)$pending->pay_way === Payment::WAY_OFFLINE
                    ? self::PAYMENT_CHANNEL_OFFLINE : self::PAYMENT_CHANNEL_ONLINE;
            }
        }
        return self::shouldUseOfflineCollectionForState($state)
            ? self::PAYMENT_CHANNEL_OFFLINE : self::PAYMENT_CHANNEL_ONLINE;
    }

    /**
     * @notes 应用用户端线下收款支付渠道策略
     * @param bool $persist
     * @return int
     */
    public function applyOfflineCollectionPaymentChannelPolicy(bool $persist = true): int
    {
        $paymentChannel = self::resolvePaymentChannelByOfflineCollectionPolicy(
            $this->toArray(),
            $this->payment_channel ?? self::PAYMENT_CHANNEL_ONLINE
        );

        if ((int)($this->payment_channel ?? 0) !== $paymentChannel) {
            $this->payment_channel = $paymentChannel;
            if ($persist) {
                $this->update_time = time();
                $this->save();
            }
        }

        return $paymentChannel;
    }

    /**
     * @notes 用户端线下收款联系入口
     * @return array
     */
    public static function getOfflineCollectionContact(): array
    {
        return [
            'scene' => 'order_detail',
            'entry_path' => '/packages/pages/customer_service/customer_service',
            'api_path' => '/customer_service/startConsult',
            'title' => '联系顾问',
            'tips' => '请联系顾问确认线下收款方式，顾问确认收款后订单会自动更新。',
        ];
    }

    /**
     * @notes 是否为订单首笔收款
     * @param int $payType
     * @return bool
     */
    public static function isFirstPaidStage(int $payType): bool
    {
        return in_array($payType, [Payment::TYPE_DEPOSIT, Payment::TYPE_FULL], true);
    }

    /**
     * @notes 首笔收款后锁定订单档期与套餐
     * @throws \RuntimeException
     */
    public static function lockSchedulesAfterFirstPayment(self $order): void
    {
        $items = OrderItem::where('order_id', (int)$order->id)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->order('staff_id asc, service_date asc, id asc')
            ->lock(true)
            ->select();

        $existingScheduleIds = Schedule::where('order_id', (int)$order->id)
            ->where('status', Schedule::STATUS_BOOKED)
            ->column('id');
        $existingPackageBookingIds = PackageBooking::where('order_id', (int)$order->id)
            ->where('status', PackageBooking::STATUS_CONFIRMED)
            ->column('id');

        $isCommercialOrder = $order->isCommercialOrder();

        $lockItems = [];
        foreach ($items as $item) {
            if (!self::orderItemRequiresScheduleLock($item)) {
                continue;
            }

            $staffId = (int)$item->staff_id;
            $serviceDate = trim((string)$item->service_date);
            if ($staffId <= 0 || $serviceDate === '') {
                throw new \RuntimeException('订单缺少可锁定的服务人员或服务日期');
            }

            if ($isCommercialOrder) {
                // 商单与正常全天档期隔离：只校验当日是否已有其他商单
                ScheduleOccupancyService::assertCommercialDateFree($staffId, $serviceDate, (int)$order->id, '占用商单档期', true);
                $lockItems[] = $item;
                continue;
            }

            // 已付款订单单日互斥：锁档前再校验一次（支付回调在事务内，防并发重复占用）
            ScheduleOccupancyService::assertDateFree($staffId, $serviceDate, (int)$order->id, '占用该档期');

            self::assertScheduleCanBeBookedForOrder($staffId, $serviceDate, (int)$order->id, (int)$order->user_id);
            if ((int)($item->package_id ?? 0) <= 0) {
                $lockItems[] = $item;
                continue;
            }

            self::assertPackageCanBeBookedForOrder(
                (int)$item->package_id,
                $staffId,
                $serviceDate,
                (int)$order->user_id,
                (int)$order->id,
                (int)$item->id
            );
            $lockItems[] = $item;
        }

        try {
            foreach ($lockItems as $item) {
                if (!$isCommercialOrder) {
                    self::confirmOrderItemScheduleAndPackage($order, $item);
                    continue;
                }

                $scheduleResult = Schedule::confirmCommercialBooking(
                    (int)$item->staff_id,
                    trim((string)$item->service_date),
                    (int)$order->id
                );
                if (!($scheduleResult[0] ?? false)) {
                    throw new \RuntimeException((string)($scheduleResult[1] ?? '商单档期锁定失败'));
                }

                $scheduleId = (int)($scheduleResult['schedule_id'] ?? ($scheduleResult[2] ?? 0));
                $item->schedule_id = $scheduleId;
                $item->time_slot = Schedule::TIME_SLOT_COMMERCIAL;
                $item->update_time = time();
                $item->save();
            }
        } catch (\Throwable $e) {
            if ($e instanceof \think\db\exception\DbException || $e instanceof \PDOException) {
                throw $e;
            }
            self::releaseFirstPaymentLocksForOrder(
                (int)$order->id,
                array_values(array_unique(array_map('intval', $existingScheduleIds))),
                array_values(array_unique(array_map('intval', $existingPackageBookingIds)))
            );
            throw $e;
        }
    }

    /**
     * @notes 首个订单支付锁档后，让同档期未支付冲突订单失效
     */
    public static function cancelUnpaidConflictingOrdersAfterScheduleBooked(self $order, array $lockItems): void
    {
        // 商单与正常订单档期隔离：商单锁档绝不影响任何正常订单
        if ($order->isCommercialOrder()) {
            return;
        }

        $orderId = (int)$order->id;
        $conflictPairs = [];

        foreach ($lockItems as $item) {
            if (!$item instanceof OrderItem || !self::orderItemRequiresScheduleLock($item)) {
                continue;
            }

            $staffId = (int)$item->staff_id;
            $serviceDate = trim((string)$item->service_date);
            if ($staffId <= 0 || $serviceDate === '') {
                continue;
            }

            $conflictPairs[$staffId . '|' . $serviceDate] = [
                'staff_id' => $staffId,
                'service_date' => $serviceDate,
            ];
        }

        if (empty($conflictPairs)) {
            return;
        }

        $conflictOrderIds = [];
        foreach ($conflictPairs as $pair) {
            $ids = OrderItem::alias('oi')
                ->leftJoin('order o', 'o.id = oi.order_id')
                ->where('oi.staff_id', (int)$pair['staff_id'])
                ->where('oi.service_date', (string)$pair['service_date'])
                ->whereIn('oi.item_type', [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF])
                ->where('oi.item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->where('oi.order_id', '<>', $orderId)
                ->where('o.order_type', '<>', self::TYPE_COMMERCIAL)
                ->whereIn('o.order_status', [self::STATUS_PENDING_CONFIRM, self::STATUS_PENDING_PAY])
                ->where('o.paid_amount', '<=', 0)
                ->whereNull('o.delete_time')
                ->column('oi.order_id');

            foreach ($ids as $id) {
                $conflictOrderIds[(int)$id] = (int)$id;
            }
        }

        foreach (array_values($conflictOrderIds) as $conflictOrderId) {
            [$cancelled, $message] = self::cancelUnpaidConflictOrder(
                $conflictOrderId,
                '档期已被其他订单支付锁定，订单自动失效'
            );

            if (!$cancelled) {
                Log::warning('自动取消冲突未支付订单失败：订单ID ' . $conflictOrderId . '，原因：' . $message);
            }
        }
    }

    /**
     * @notes 仅在订单仍未支付时，将冲突订单标记为失效
     */
    protected static function cancelUnpaidConflictOrder(int $orderId, string $reason): array
    {
        if ($orderId <= 0) {
            return [false, '订单不存在'];
        }

        Db::startTrans();
        try {
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            if (\app\common\service\OrderReceiptService::pending($orderId)) {
                Db::name('order_receipt_request')->where('pending_order_id', $orderId)->update([
                    'reason' => '档期已被其他订单占用，请核实已收款事项后处理', 'update_time' => time(),
                ]);
                Db::commit();
                return [false, '保留待审核收款事项，不自动取消'];
            }

            if (!in_array((int)$order->order_status, [self::STATUS_PENDING_CONFIRM, self::STATUS_PENDING_PAY], true)) {
                throw new \RuntimeException('订单状态已变更');
            }

            if ((float)($order->paid_amount ?? 0) > 0) {
                throw new \RuntimeException('订单已支付或支付处理中');
            }

            $hasPaidPayment = Payment::where('order_id', $orderId)
                ->where('pay_status', Payment::STATUS_PAID)
                ->count() > 0;
            if ($hasPaidPayment) {
                throw new \RuntimeException('订单已支付或支付处理中');
            }

            $beforeStatus = (int)$order->order_status;
            $order->order_status = self::STATUS_CANCELLED;
            $order->cancel_reason = $reason;
            $order->cancel_time = time();
            $order->confirm_deadline_time = 0;
            $order->pay_deadline_time = 0;
            StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);
            $order->update_time = time();
            $order->save();

            $now = time();
            $items = OrderItem::where('order_id', $orderId)->select();
            foreach ($items as $item) {
                if ((int)($item->schedule_id ?? 0) > 0) {
                    Schedule::releaseBookingForOrder((int)$item->schedule_id, $orderId);
                }
            }
            OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->update([
                    'item_status' => OrderItem::STATUS_CANCELLED,
                    'confirm_status' => 1,
                    'update_time' => $now,
                ]);

            PackageBooking::releaseByOrderId($orderId);
            Payment::markOrderPendingAsFailed($orderId);
            CoupleQuestionnaireService::cancelTasksByOrder($orderId, $reason);

            OrderLog::addLog(
                $orderId,
                OrderLog::OPERATOR_SYSTEM,
                0,
                'schedule_conflict_cancel',
                $beforeStatus,
                self::STATUS_CANCELLED,
                '取消订单：' . $reason
            );

            OrderNotificationService::notifyUserAndStaffOnOrderCancelled(
                $orderId,
                OrderLog::OPERATOR_SYSTEM,
                $reason
            );

            Db::commit();

            return [true, '订单已取消'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 判断订单项是否需要锁档
     */
    protected static function orderItemRequiresScheduleLock(OrderItem $item): bool
    {
        return (int)($item->staff_id ?? 0) > 0
            && trim((string)($item->service_date ?? '')) !== ''
            && in_array(
                (int)($item->item_type ?? OrderItem::TYPE_SERVICE),
                [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF],
                true
            );
    }

    /**
     * @notes 锁档前确认未被其他订单占用
     */
    protected static function assertScheduleCanBeBookedForOrder(int $staffId, string $date, int $orderId, int $userId): void
    {
        $schedule = Schedule::where('staff_id', $staffId)
            ->where('schedule_date', $date)
            ->where('time_slot', 0)
            ->lock(true)
            ->find();
        if (!$schedule) {
            return;
        }

        if (
            (int)$schedule->status === Schedule::STATUS_LOCKED
            && (int)$schedule->lock_expire_time > 0
            && (int)$schedule->lock_expire_time < time()
        ) {
            Schedule::releaseLock((int)$schedule->id);
            return;
        }

        if ((int)$schedule->status === Schedule::STATUS_BOOKED && (int)$schedule->order_id === $orderId) {
            return;
        }

        if (
            (int)$schedule->status === Schedule::STATUS_RESERVED
            && (int)$schedule->order_id === $orderId
            && (int)$schedule->manual_schedule_id === 0
        ) {
            return;
        }

        // 已失效订单遗留的脏预占记录：自愈释放后允许新订单占用
        if (
            (int)$schedule->status === Schedule::STATUS_RESERVED
            && (int)$schedule->order_id > 0
            && (int)$schedule->order_id !== $orderId
            && (int)$schedule->manual_schedule_id === 0
        ) {
            if (Schedule::releaseStaleBookingRecord($schedule, $orderId)) {
                return;
            }
            throw new \RuntimeException('该日期已被其他订单预占');
        }

        if ((int)$schedule->status === Schedule::STATUS_BOOKED) {
            // 历史脏数据：占位订单已不再「已确认且已付款」时释放，避免误伤新订单
            if (!ScheduleOccupancyService::isOrderOccupyingById((int)$schedule->order_id)) {
                Schedule::releaseBookingForOrder((int)$schedule->id, (int)$schedule->order_id);
                return;
            }

            throw new \RuntimeException('该日期已有已付款订单，无法重复占用');
        }

        if ((int)$schedule->status === Schedule::STATUS_LOCKED && (int)$schedule->lock_user_id === $userId) {
            return;
        }

        // 临时锁不阻塞已付款订单：释放他人的下单锁，付款后以档期记录为准
        if ((int)$schedule->status === Schedule::STATUS_LOCKED && (int)$schedule->lock_user_id > 0) {
            Schedule::releaseLock((int)$schedule->id);
            return;
        }

        if ((int)$schedule->status === Schedule::STATUS_AVAILABLE) {
            return;
        }

        throw new \RuntimeException('该日期已被其他订单占用');
    }

    /**
     * @notes 锁套餐前确认未被其他订单占用
     */
    protected static function assertPackageCanBeBookedForOrder(
        int $packageId,
        int $staffId,
        string $date,
        int $userId,
        int $orderId,
        int $orderItemId
    ): void {
        PackageBooking::clearExpiredLocks();

        $query = PackageBooking::where('package_id', $packageId)
            ->where('staff_id', $staffId)
            ->where('booking_date', $date)
            ->where('time_slot', 0)
            ->whereIn('status', [PackageBooking::STATUS_TEMP_LOCK, PackageBooking::STATUS_CONFIRMED])
            ->lock(true);

        $booking = $query->find();
        if (!$booking) {
            return;
        }

        if (
            (int)$booking->status === PackageBooking::STATUS_CONFIRMED
            && (int)($booking->order_id ?? 0) === $orderId
        ) {
            return;
        }

        if (
            (int)$booking->status === PackageBooking::STATUS_TEMP_LOCK
            && (int)($booking->user_id ?? 0) === $userId
            && (
                (int)($booking->order_id ?? 0) === $orderId
                || (int)($booking->order_item_id ?? 0) === $orderItemId
                || (int)($booking->order_id ?? 0) === 0
            )
        ) {
            return;
        }

        throw new \RuntimeException('该套餐在所选日期已被其他订单占用');
    }

    /**
     * @notes 确认单个订单项的档期和套餐
     */
    protected static function confirmOrderItemScheduleAndPackage(self $order, OrderItem $item): void
    {
        $staffId = (int)$item->staff_id;
        $serviceDate = trim((string)$item->service_date);

        $scheduleResult = Schedule::confirmBooking(
            $staffId,
            $serviceDate,
            0,
            (int)$order->id,
            (int)$order->user_id
        );
        if (!($scheduleResult[0] ?? false)) {
            throw new \RuntimeException((string)($scheduleResult[1] ?? '档期锁定失败'));
        }

        $scheduleId = (int)($scheduleResult['schedule_id'] ?? ($scheduleResult[2] ?? 0));
        if ($scheduleId > 0 && (int)($item->schedule_id ?? 0) !== $scheduleId) {
            $item->schedule_id = $scheduleId;
            $item->time_slot = 0;
            $item->update_time = time();
            $item->save();
        }

        if ((int)($item->package_id ?? 0) <= 0) {
            return;
        }

        $confirmed = PackageBooking::confirmSelection(
            (int)$order->user_id,
            (int)$item->package_id,
            $staffId,
            $serviceDate,
            0,
            (int)$order->id,
            (int)$item->id
        );
        if (!$confirmed) {
            throw new \RuntimeException('套餐预订锁定失败，请刷新后重试');
        }
    }

    /**
     * @notes 首笔锁档失败时释放本订单已占用资源
     */
    protected static function releaseFirstPaymentLocksForOrder(
        int $orderId,
        array $existingScheduleIds = [],
        array $existingPackageBookingIds = []
    ): void
    {
        $scheduleQuery = Schedule::where('order_id', $orderId)
            ->where('status', Schedule::STATUS_BOOKED);
        if (!empty($existingScheduleIds)) {
            $scheduleQuery->whereNotIn('id', $existingScheduleIds);
        }
        $scheduleIds = array_values(array_unique(array_map('intval', $scheduleQuery->column('id'))));
        foreach ($scheduleIds as $scheduleId) {
            Schedule::releaseBookingForOrder($scheduleId, $orderId);
        }

        if (!empty($scheduleIds)) {
            OrderItem::where('order_id', $orderId)
                ->whereIn('schedule_id', $scheduleIds)
                ->update([
                    'schedule_id' => 0,
                    'time_slot' => 0,
                    'update_time' => time(),
                ]);
        }

        $bookingQuery = PackageBooking::where('order_id', $orderId)
            ->where('status', PackageBooking::STATUS_CONFIRMED);
        if (!empty($existingPackageBookingIds)) {
            $bookingQuery->whereNotIn('id', $existingPackageBookingIds);
        }
        $bookingQuery->update([
            'status' => PackageBooking::STATUS_RELEASED,
            'lock_expire_time' => null,
            'update_time' => time(),
        ]);
    }

    /**
     * @notes 是否处于尾款待支付阶段
     * @return bool
     */
    public function isInBalancePendingPaymentStage(): bool
    {
        return (int)$this->order_status === self::STATUS_PENDING_PAY
            && (float)$this->deposit_amount > 0
            && (int)($this->deposit_paid ?? 0) === 1
            && (int)($this->balance_paid ?? 0) === 0
            && round((float)($this->balance_amount ?? 0), 2) > 0;
    }

    /**
     * @notes 是否处于任意待支付阶段
     * @return bool
     */
    public function isInPendingPaymentStage(): bool
    {
        return $this->isInFirstPendingPaymentStage();
    }

    /**
     * @notes 是否展示支付倒计时
     * @return bool
     */
    public function shouldDisplayPayCountdown(): bool
    {
        return self::shouldApplyUnpaidAutoCancelForState($this->toArray())
            && $this->isInPendingPaymentStage()
            && (int)($this->pay_deadline_time ?? 0) > 0;
    }

    /**
     * @notes 是否展示服务人员确认倒计时
     * @return bool
     */
    public function shouldDisplayConfirmCountdown(): bool
    {
        return self::isStaffConfirmTimeoutEnabled()
            && (int)($this->order_status ?? self::STATUS_PENDING_CONFIRM) === self::STATUS_PENDING_CONFIRM
            && (int)($this->confirm_deadline_time ?? 0) > 0;
    }

    /**
     * @notes 获取服务人员确认剩余秒数
     * @return int
     */
    public function getConfirmRemainSeconds(): int
    {
        if (
            (int)($this->order_status ?? self::STATUS_PENDING_CONFIRM) !== self::STATUS_PENDING_CONFIRM
            || (int)($this->confirm_deadline_time ?? 0) <= 0
        ) {
            return 0;
        }

        return max((int)($this->confirm_deadline_time ?? 0) - time(), 0);
    }

    /**
     * @notes 获取支付剩余秒数
     * @return int
     */
    public function getPayRemainSeconds(): int
    {
        if (!$this->shouldDisplayPayCountdown()) {
            return 0;
        }

        return max((int)($this->pay_deadline_time ?? 0) - time(), 0);
    }

    /**
     * @notes 是否符合自动取消未支付条件
     * @return bool
     */
    public function shouldAutoCancelExpiredUnpaid(): bool
    {
        return self::shouldApplyUnpaidAutoCancelForState($this->toArray())
            && $this->isInFirstPendingPaymentStage()
            && (int)($this->pay_deadline_time ?? 0) > 0
            && (int)$this->pay_deadline_time <= time()
            && !\app\common\service\OrderReceiptService::pending((int)$this->id)
            && !$this->isOfflineVoucherPending();
    }

    /**
     * @notes 是否符合尾款超时自动收口条件
     * @return bool
     */
    public function shouldAutoCloseExpiredBalancePayment(): bool
    {
        return false;
    }

    /**
     * @notes 是否符合服务人员确认超时自动处理条件
     * @return bool
     */
    public function shouldAutoHandleExpiredConfirm(): bool
    {
        return self::isStaffConfirmTimeoutEnabled()
            && (int)($this->order_status ?? self::STATUS_PENDING_CONFIRM) === self::STATUS_PENDING_CONFIRM
            && (int)($this->confirm_deadline_time ?? 0) > 0
            && (int)($this->confirm_deadline_time ?? 0) <= time();
    }

    /**
     * @notes 构建支付截止时间
     * @param int $startTime
     * @return int
     */
    public static function buildPayDeadlineTime(int $startTime): int
    {
        if (!self::isUnpaidAutoCancelEnabled()) {
            return 0;
        }

        return $startTime + self::getUnpaidAutoCancelMinutes() * 60;
    }

    /**
     * @notes 构建服务人员确认截止时间
     * @param int $startTime
     * @return int
     */
    public static function buildConfirmDeadlineTime(int $startTime): int
    {
        if (!self::isStaffConfirmTimeoutEnabled()) {
            return 0;
        }

        return $startTime + self::getStaffConfirmTimeoutMinutes() * 60;
    }

    /**
     * @notes 同步待确认截止时间
     * @param Order $order
     * @param int|null $startTime
     * @param bool $persist
     * @return int
     */
    public static function syncPendingConfirmDeadline(self $order, ?int $startTime = null, bool $persist = true): int
    {
        $deadlineTime = 0;
        if (
            self::isStaffConfirmTimeoutEnabled()
            && (int)($order->order_status ?? self::STATUS_PENDING_CONFIRM) === self::STATUS_PENDING_CONFIRM
        ) {
            $deadlineTime = self::buildConfirmDeadlineTime($startTime ?? time());
        }

        $order->confirm_deadline_time = $deadlineTime;

        if ($persist) {
            $order->update_time = time();
            $order->save();
        }

        return $deadlineTime;
    }

    /**
     * @notes 清空服务人员确认截止时间
     * @param Order $order
     * @param bool $persist
     * @return void
     */
    public static function clearConfirmDeadline(self $order, bool $persist = true): void
    {
        $order->confirm_deadline_time = 0;

        if ($persist) {
            $order->update_time = time();
            $order->save();
        }
    }

    /**
     * @notes 同步待支付截止时间
     * @param Order $order
     * @param int|null $startTime
     * @param bool $persist
     * @return int
     */
    public static function syncPendingPayDeadline(self $order, ?int $startTime = null, bool $persist = true): int
    {
        $deadlineTime = 0;
        if (self::shouldApplyUnpaidAutoCancelForState($order->toArray()) && $order->isInPendingPaymentStage()) {
            $deadlineTime = self::buildPayDeadlineTime($startTime ?? time());
        }

        $order->pay_deadline_time = $deadlineTime;
        $order->applyOfflineCollectionPaymentChannelPolicy(false);

        if ($persist) {
            $order->update_time = time();
            $order->save();
        }

        return $deadlineTime;
    }

    /**
     * @notes 清空支付截止时间
     * @param Order $order
     * @param bool $persist
     * @return void
     */
    public static function clearPayDeadline(self $order, bool $persist = true): void
    {
        $order->pay_deadline_time = 0;

        if ($persist) {
            $order->update_time = time();
            $order->save();
        }
    }

    /**
     * @notes 用数据库最新状态刷新运行时订单对象，避免并发下继续使用旧状态
     * @param Order $target
     * @param Order $source
     * @return void
     */
    protected static function refreshRuntimeState(self $target, self $source): void
    {
        foreach ([
            'order_status',
            'pay_status',
            'pay_type',
            'payment_channel',
            'pay_time',
            'confirm_deadline_time',
            'pay_deadline_time',
            'cancel_reason',
            'cancel_time',
            'deposit_paid',
            'balance_paid',
            'paid_amount',
            'update_time',
        ] as $field) {
            $target->{$field} = $source->{$field};
        }
    }

    /**
     * @notes 同步触发超时取消
     * @param Order $order
     * @return bool
     */
    public static function syncExpiredAutoCancel(self $order): bool
    {
        if (!$order->shouldAutoCancelExpiredUnpaid()) {
            return false;
        }

        [$success, ] = self::autoCancelExpiredOrder((int)$order->id);
        if ($success) {
            $order->order_status = self::STATUS_CANCELLED;
            $order->cancel_reason = self::AUTO_CANCEL_REASON;
            $order->cancel_time = time();
            $order->confirm_deadline_time = 0;
            $order->pay_deadline_time = 0;
            $order->pay_status = self::PAY_STATUS_UNPAID;
            return true;
        }

        $latestOrder = self::find((int)$order->id);
        if ($latestOrder) {
            self::refreshRuntimeState($order, $latestOrder);
        }

        return false;
    }

    /**
     * @notes 自动取消超时未支付订单
     * @param int $orderId
     * @param string $reason
     * @return array
     */
    public static function autoCancelExpiredOrder(int $orderId, string $reason = self::AUTO_CANCEL_REASON): array
    {
        $order = self::find($orderId);
        if (!$order) {
            return [false, '订单不存在'];
        }

        if (!$order->shouldAutoCancelExpiredUnpaid()) {
            return [false, '订单未达到自动取消条件'];
        }

        [$success, $message] = self::cancelOrder(
            $orderId,
            0,
            OrderLog::OPERATOR_SYSTEM,
            $reason,
            static function (self $lockedOrder): array {
                if (!$lockedOrder->shouldAutoCancelExpiredUnpaid()) {
                    return [false, '订单未达到自动取消条件'];
                }
                return [true, ''];
            }
        );
        if (!$success) {
            return [$success, $message];
        }

        Payment::markOrderPendingAsFailed($orderId);
        return [true, $message];
    }

    /**
     * @notes 自动收口超时未支付尾款订单
     * @param int $orderId
     * @return array
     */
    public static function autoCloseExpiredBalancePayment(int $orderId): array
    {
        Db::startTrans();
        try {
            /** @var Order|null $order */
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if (!$order->shouldAutoCloseExpiredBalancePayment()) {
                throw new \RuntimeException('订单未达到尾款超时收口条件');
            }

            $beforeStatus = (int)$order->order_status;
            $order->order_status = self::STATUS_COMPLETED;
            $order->pay_deadline_time = 0;
            if ((int)($order->complete_time ?? 0) <= 0) {
                $order->complete_time = time();
            }
            $order->update_time = time();
            $order->save();

            OrderLog::addLog(
                (int)$order->id,
                OrderLog::OPERATOR_SYSTEM,
                0,
                'balance_timeout_close',
                $beforeStatus,
                self::STATUS_COMPLETED,
                self::BALANCE_PAYMENT_TIMEOUT_MESSAGE
            );

            Db::commit();
            self::handleCompletedPostCommit($orderId, ['exclude_steps' => [\app\common\service\OrderCompletionService::STEP_COMPLETED_NOTICE]]);
            return [true, self::BALANCE_PAYMENT_TIMEOUT_MESSAGE];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 自动处理首笔超时待支付订单
     * @param int $orderId
     * @return array
     */
    public static function autoHandleExpiredPendingPay(int $orderId): array
    {
        $order = self::find($orderId);
        if (!$order) {
            return [false, '订单不存在'];
        }

        if ($order->shouldAutoCancelExpiredUnpaid()) {
            return self::autoCancelExpiredOrder($orderId);
        }

        return [false, '订单未达到待支付超时处理条件'];
    }

    /**
     * @notes 自动处理超时未确认订单
     * @param int $orderId
     * @return array
     */
    public static function autoHandleExpiredPendingConfirm(int $orderId): array
    {
        $order = self::find($orderId);
        if (!$order) {
            return [false, '订单不存在'];
        }

        if (!$order->shouldAutoHandleExpiredConfirm()) {
            return [false, '订单未达到确认超时处理条件'];
        }

        $action = self::getStaffConfirmTimeoutAction();
        if ($action === 'auto_confirm') {
            return self::autoConfirmExpiredOrder($orderId);
        }

        return self::autoCancelExpiredPendingConfirm($orderId);
    }

    /**
     * @notes 自动取消超时未确认订单
     * @param int $orderId
     * @return array
     */
    public static function autoCancelExpiredPendingConfirm(int $orderId): array
    {
        return self::cancelOrder(
            $orderId,
            0,
            OrderLog::OPERATOR_SYSTEM,
            self::STAFF_CONFIRM_TIMEOUT_CANCEL_REASON,
            static function (self $lockedOrder): array {
                if (!$lockedOrder->shouldAutoHandleExpiredConfirm()) {
                    return [false, '订单未达到确认超时处理条件'];
                }
                return [true, ''];
            }
        );
    }

    /**
     * @notes 自动同意超时未确认订单
     * @param int $orderId
     * @return array
     */
    public static function autoConfirmExpiredOrder(int $orderId): array
    {
        $shouldNotifyUser = false;

        try {
            $result = Db::transaction(function () use ($orderId, &$shouldNotifyUser) {
                /** @var Order|null $order */
                $order = self::where('id', $orderId)->lock(true)->find();
                if (!$order) {
                    throw new \RuntimeException('订单不存在');
                }

                if (!$order->shouldAutoHandleExpiredConfirm()) {
                    throw new \RuntimeException('订单未达到确认超时处理条件');
                }

                ScheduleOccupancyService::assertOrderItemsFree($orderId, '自动确认订单');

                $beforeStatus = (int)$order->order_status;
                $pendingItems = OrderItem::where('order_id', $orderId)
                    ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                    ->where('confirm_status', 0)
                    ->select();

                foreach ($pendingItems as $item) {
                    $item->confirm_status = 1;
                    $item->update_time = time();
                    $item->save();
                }

                $remain = OrderItem::where('order_id', $orderId)
                    ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                    ->where('confirm_status', 0)
                    ->count();

                if ($remain > 0) {
                    throw new \RuntimeException('仍存在未确认订单项');
                }

                $order->order_status = self::STATUS_PENDING_PAY;
                $order->confirm_deadline_time = 0;
                $order->update_time = time();
                $order->save();

                self::syncPendingPayDeadline($order);
                $shouldNotifyUser = true;

                OrderLog::addLog(
                    $orderId,
                    OrderLog::OPERATOR_SYSTEM,
                    0,
                    'auto_confirm_timeout',
                    $beforeStatus,
                    self::STATUS_PENDING_PAY,
                    self::STAFF_CONFIRM_TIMEOUT_AUTO_CONFIRM_REASON
                );

                return true;
            });

            if ($result && $shouldNotifyUser) {
                OrderNotificationService::notifyUserOnOrderConfirmed(
                    $orderId,
                    '服务人员确认超时，系统已自动同意订单',
                    '订单%s因服务人员确认超时，系统已自动同意，请尽快完成支付。',
                    '订单已自动同意，请支付'
                );
                OrderNotificationService::notifyStaffOnOrderAutoConfirmed($orderId);
            }

            return [true, '订单已自动同意'];
        } catch (ScheduleOccupancyException $e) {
            return self::cancelOrder(
                $orderId,
                0,
                OrderLog::OPERATOR_SYSTEM,
                '档期冲突自动取消：' . $e->getMessage(),
                static function (self $lockedOrder): array {
                    if (!$lockedOrder->shouldAutoHandleExpiredConfirm()) {
                        return [false, '订单未达到确认超时处理条件'];
                    }
                    return [true, ''];
                }
            );
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 创建订单
     * @param int $userId
     * @param array $selectedItems 已选服务项
     * @param array $orderInfo 订单信息
     * @return array [bool $success, string $message, Order|null $order]
     */
    public static function createOrder(int $userId, array $selectedItems, array $orderInfo): array
    {
        return self::createOrderInsideAvailabilityCheck($userId, $selectedItems, $orderInfo);
    }

    /**
     * @notes 创建未支付订单，仅做档期可用性校验，不锁定档期
     * @param int $userId
     * @param array $selectedItems
     * @param array $orderInfo
     * @return array [bool $success, string $message, Order|null $order]
     */
    protected static function createOrderInsideAvailabilityCheck(int $userId, array $selectedItems, array $orderInfo): array
    {
        Db::startTrans();
        try {
            // 当前读锁定用户订单范围，避免事务快照看不到并发提交的重复预约
            $scopeOrderIds = UserBookingConflictService::lockUserScope($userId);

            self::assertSelectedSchedulesAvailableForOrderCreation($selectedItems, $userId);
            // 同一用户同日同人员不可重复预约（含同一请求内重复选择）
            UserBookingConflictService::assertItemsBookable($userId, $selectedItems, 0, '创建预约', $scopeOrderIds);

            // 计算订单金额
            $serviceAmount = 0;
            $addonAmount = 0;
            foreach ($selectedItems as $item) {
                $itemAmount = round((float)$item['price'] * (int)($item['quantity'] ?? 1), 2);
                if ((int)($item['item_type'] ?? OrderItem::TYPE_SERVICE) === OrderItem::TYPE_SERVICE) {
                    $serviceAmount += $itemAmount;
                } else {
                    $addonAmount += $itemAmount;
                }

                foreach (($item['addons'] ?? []) as $addon) {
                    $addonAmount += (float)($addon['price'] ?? 0) * (int)($addon['quantity'] ?? 1);
                }
            }
            $serviceAmount = round($serviceAmount, 2);
            $addonAmount = round($addonAmount, 2);
            $totalAmount = round($serviceAmount + $addonAmount, 2);

            // 计算优惠
            $discountAmount = round(max((float)($orderInfo['discount_amount'] ?? 0), 0), 2);
            $payAmount = round(max($totalAmount - $discountAmount, 0), 2);

            $paymentSplit = self::calculatePaymentSplit((float) $payAmount);
            $depositAmount = (float) $paymentSplit['deposit_amount'];
            $balanceAmount = (float) $paymentSplit['balance_amount'];
            $source = (int)($orderInfo['source'] ?? self::SOURCE_MINIAPP);
            $initialPaymentChannel = self::resolvePaymentChannelByOfflineCollectionPolicy([
                'source' => $source,
                'order_status' => self::STATUS_PENDING_CONFIRM,
                'pay_status' => self::PAY_STATUS_UNPAID,
                'pay_amount' => $payAmount,
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
                'paid_amount' => 0,
                'deposit_paid' => 0,
                'balance_paid' => 0,
                'payment_channel' => $orderInfo['payment_channel'] ?? self::PAYMENT_CHANNEL_ONLINE,
                'pay_type' => self::PAY_WAY_NONE,
            ], self::PAYMENT_CHANNEL_ONLINE);

            $confirmLockDuration = 3600;
            $createdLegacyAddonSnapshots = false;

            // 创建订单
            $order = self::create([
                'order_sn' => self::generateOrderSn(),
                'user_id' => $userId,
                'order_type' => $orderInfo['order_type'] ?? self::TYPE_NORMAL,
                'order_status' => self::STATUS_PENDING_CONFIRM,
                'pay_status' => self::PAY_STATUS_UNPAID,
                'paid_amount' => 0,
                'total_amount' => $totalAmount,
                'addon_amount' => $addonAmount,
                'discount_amount' => $discountAmount,
                'pay_amount' => $payAmount,
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
                'deposit_mode_enabled' => (int) $paymentSplit['deposit_mode_enabled'],
                'deposit_type_snapshot' => (string) $paymentSplit['deposit_type'],
                'deposit_value_snapshot' => (float) $paymentSplit['deposit_value'],
                'deposit_remark_snapshot' => (string) $paymentSplit['deposit_remark'],
                'service_date' => $orderInfo['date'] ?? $orderInfo['service_date'] ?? ($selectedItems[0]['schedule_date'] ?? null),
                'service_time_slot' => 0,
                'service_address' => $orderInfo['service_address'] ?? '',
                'service_province_code' => $orderInfo['province_code'] ?? '',
                'service_province' => $orderInfo['province_name'] ?? '',
                'service_city_code' => $orderInfo['city_code'] ?? '',
                'service_city' => $orderInfo['city_name'] ?? '',
                'service_district_code' => $orderInfo['district_code'] ?? '',
                'service_district' => $orderInfo['district_name'] ?? '',
                'contact_name' => $orderInfo['contact_name'] ?? '',
                'contact_mobile' => $orderInfo['contact_mobile'] ?? '',
                'user_remark' => $orderInfo['remark'] ?? '',
                'source' => $source,
                'pay_type' => self::PAY_WAY_NONE,
                'payment_channel' => $initialPaymentChannel,
                'confirm_deadline_time' => self::buildConfirmDeadlineTime(time()),
                'create_time' => time(),
                'update_time' => time(),
            ]);

            // 创建订单项
            foreach ($selectedItems as $item) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'staff_id' => $item['staff_id'],
                    'package_id' => $item['package_id'] ?? 0,
                    'schedule_id' => 0,
                    'service_date' => $item['schedule_date'],
                    'time_slot' => 0,
                    'staff_name' => $item['staff']['name'] ?? ($item['staff_name'] ?? ''),
                    'package_name' => $item['package']['name'] ?? ($item['package_name'] ?? ''),
                    'package_description' => OrderItem::resolvePackageDescription(
                        (int)($item['package_id'] ?? 0),
                        (string)($item['package']['description'] ?? ($item['package_description'] ?? ''))
                    ),
                    'price' => $item['price'],
                    'quantity' => (int)($item['quantity'] ?? 1),
                    'subtotal' => round((float)$item['price'] * (int)($item['quantity'] ?? 1), 2),
                    'item_type' => (int)($item['item_type'] ?? OrderItem::TYPE_SERVICE),
                    'item_meta' => $item['item_meta'] ?? [],
                    'confirm_status' => (int)($item['confirm_status'] ?? ((int)($item['staff_id'] ?? 0) > 0 ? 0 : 1)),
                    'remark' => $item['remark'] ?? '',
                    'create_time' => time(),
                    'update_time' => time(),
                ]);

                if (!empty($item['addons']) && is_array($item['addons'])) {
                    OrderItemAddon::createSnapshots(
                        (int)$order->id,
                        (int)$orderItem->id,
                        $item['addons'],
                        OrderItemAddon::SOURCE_ORDER
                    );
                    $createdLegacyAddonSnapshots = true;
                }
            }

            if ($createdLegacyAddonSnapshots) {
                OrderItemAddon::refreshOrderAmounts((int)$order->id);
            }

            // 记录订单日志
            OrderLog::addLog($order->id, 1, $userId, 'create', 0, self::STATUS_PENDING_CONFIRM, '创建订单');

            $waitlistId = (int)($orderInfo['waitlist_id'] ?? 0);
            if ($waitlistId > 0) {
                $primaryServiceItem = null;
                foreach ($selectedItems as $selectedItem) {
                    if ((int)($selectedItem['item_type'] ?? OrderItem::TYPE_SERVICE) === OrderItem::TYPE_SERVICE) {
                        $primaryServiceItem = $selectedItem;
                        break;
                    }
                }

                if (!$primaryServiceItem) {
                    throw new \RuntimeException('候补转正失败：缺少主服务信息');
                }

                [$consumed, $consumeMessage] = Waitlist::consumeForOrder(
                    $waitlistId,
                    (int)$order->id,
                    $userId,
                    (int)($primaryServiceItem['staff_id'] ?? 0),
                    (string)($primaryServiceItem['schedule_date'] ?? '')
                );

                if (!$consumed) {
                    throw new \RuntimeException($consumeMessage ?: '候补转正失败');
                }

                OrderLog::addLog(
                    (int)$order->id,
                    OrderLog::OPERATOR_SYSTEM,
                    0,
                    'waitlist_convert',
                    self::STATUS_PENDING_CONFIRM,
                    self::STATUS_PENDING_CONFIRM,
                    '候补转正式预约，候补ID：' . $waitlistId
                );
            }

            Db::commit();

            // 未付款订单不占用档期：下单成功后释放用户下单时持有的临时锁，
            // 否则该档期会在锁 TTL（默认 15 分钟）内继续阻塞其他用户。
            self::releaseOrderCreationHolds($selectedItems, $userId);

            return [true, '订单创建成功', $order];
        } catch (\app\common\exception\UserBookingConflictException $e) {
            Db::rollback();
            return [false, $e->getMessage(), null];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '订单创建失败：' . $e->getMessage(), null];
        }
    }

    /**
     * @notes 释放下单用户为所选人员/日期持有的临时档期锁
     * @param array $selectedItems
     * @param int $userId
     * @return void
     */
    protected static function releaseOrderCreationHolds(array $selectedItems, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        foreach ($selectedItems as $item) {
            if (!self::selectedItemRequiresScheduleLock($item)) {
                continue;
            }

            try {
                ScheduleOccupancyService::releaseUserHold(
                    (int)($item['staff_id'] ?? 0),
                    (string)($item['schedule_date'] ?? $item['service_date'] ?? ''),
                    $userId
                );
            } catch (\Throwable $e) {
                // 释放失败不影响下单结果，锁会按 TTL 自然过期
                Log::warning('下单后释放档期临时锁失败：' . $e->getMessage());
            }
        }
    }

    /**
     * @notes 订单创建阶段只读确认档期未被占用
     */
    protected static function assertSelectedSchedulesAvailableForOrderCreation(array $selectedItems, int $userId): void
    {
        foreach ($selectedItems as $item) {
            if (!self::selectedItemRequiresScheduleLock($item)) {
                continue;
            }

            [$available, $reason] = Schedule::checkAvailabilityForUserWithReason(
                (int)($item['staff_id'] ?? 0),
                (string)($item['schedule_date'] ?? $item['service_date'] ?? ''),
                $userId,
                Schedule::TIME_SLOT_ALL
            );
            if (!$available) {
                throw new \RuntimeException($reason ?: '请重新确认预约信息');
            }
        }
    }

    /**
     * @notes 判断已选服务项是否需要创建阶段档期可用性校验
     */
    protected static function selectedItemRequiresScheduleLock(array $item): bool
    {
        return (int)($item['staff_id'] ?? 0) > 0
            && trim((string)($item['schedule_date'] ?? $item['service_date'] ?? '')) !== ''
            && in_array(
                (int)($item['item_type'] ?? OrderItem::TYPE_SERVICE),
                [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF],
                true
            );
    }

    /**
     * @notes 取消订单
     * @param int $orderId
     * @param int $operatorId
     * @param int $operatorType
     * @param string $reason
     * @return array [bool $success, string $message]
     */
    public static function cancelOrder(
        int $orderId,
        int $operatorId,
        int $operatorType = 1,
        string $reason = '',
        ?callable $guardCallback = null
    ): array {
        $createdRefundId = 0;
        Db::startTrans();
        try {
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if ($guardCallback !== null) {
                [$guardPassed, $guardMessage] = $guardCallback($order);
                if (!$guardPassed) {
                    throw new \RuntimeException((string)($guardMessage ?: '订单状态已变化'));
                }
            }

            \app\common\service\OrderReceiptService::assertNoPending($orderId);

            if (!in_array($order->order_status, [self::STATUS_PENDING_CONFIRM, self::STATUS_PENDING_PAY, self::STATUS_PENDING_SERVICE], true)) {
                throw new \RuntimeException('当前订单状态不可取消');
            }

            if ((int)$order->complete_time > 0) {
                throw new \RuntimeException('服务已完成，尾款应收不可取消，请通过售后处理');
            }

            $beforeStatus = $order->order_status;
            $now = time();

            // 更新订单状态
            $order->order_status = self::STATUS_CANCELLED;
            $order->cancel_reason = $reason;
            $order->cancel_time = $now;
            $order->confirm_deadline_time = 0;
            $order->pay_deadline_time = 0;
            StaffScheduleConfirmLetterService::markOutdatedByOrderId((int)$order->id);
            $order->update_time = $now;
            $order->save();

            // 释放仍归属于本订单的档期（含已预约与待付预占），避免取消/回调竞态释放其他订单重新占用的档期
            $items = OrderItem::where('order_id', $orderId)->select();
            foreach ($items as $item) {
                if ($item->schedule_id > 0) {
                    Schedule::releaseBookingForOrder((int)$item->schedule_id, $orderId);
                }
            }
            $orphanSchedules = Schedule::where('order_id', $orderId)
                ->whereIn('status', [Schedule::STATUS_BOOKED, Schedule::STATUS_RESERVED])
                ->where('manual_schedule_id', 0)
                ->column('id');
            foreach ($orphanSchedules as $orphanScheduleId) {
                Schedule::releaseBookingForOrder((int)$orphanScheduleId, $orderId);
            }
            OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->update([
                    'item_status' => OrderItem::STATUS_CANCELLED,
                    'confirm_status' => 1,
                    'update_time' => $now,
                ]);

            // 释放套餐预订锁并关闭待支付流水
            PackageBooking::releaseByOrderId($orderId);
            Payment::markOrderPendingAsFailed($orderId);

            // 关闭该订单尚未处理的变更/暂停申请
            OrderChange::where('order_id', $orderId)
                ->where('change_status', OrderChange::STATUS_PENDING)
                ->update([
                    'change_status' => OrderChange::STATUS_CANCELLED,
                    'audit_remark' => '订单取消自动关闭',
                    'update_time' => $now,
                ]);
            OrderPause::where('order_id', $orderId)
                ->where('pause_status', OrderPause::STATUS_PENDING)
                ->update([
                    'pause_status' => OrderPause::STATUS_CANCELLED,
                    'audit_remark' => '订单取消自动关闭',
                    'update_time' => $now,
                ]);
            CoupleQuestionnaireService::cancelTasksByOrder($orderId, $reason);

            // 记录日志
            OrderLog::addLog($orderId, $operatorType, $operatorId, 'cancel', $beforeStatus, self::STATUS_CANCELLED, '取消订单：' . $reason);

            // 已支付订单自动创建退款申请
            if (
                (int)$beforeStatus === self::STATUS_PENDING_SERVICE
                && (float)($order->paid_amount ?? 0) > 0
            ) {
                $refundResult = Refund::createSystemRefund(
                    $orderId,
                    $operatorId,
                    $order->paid_amount > 0 ? $order->paid_amount : $order->pay_amount,
                    '订单取消自动退款：' . $reason,
                    $operatorType == OrderLog::OPERATOR_USER ? Refund::TYPE_USER : Refund::TYPE_ADMIN
                );
                
                if (!$refundResult[0]) {
                    throw new \RuntimeException('自动退款创建失败：' . $refundResult[1]);
                } elseif (!empty($refundResult[2])) {
                    $createdRefundId = (int)$refundResult[2]->id;
                }
            }

            OrderNotificationService::notifyUserAndStaffOnOrderCancelled($orderId, $operatorType, $reason);
            if ($createdRefundId > 0) {
                OrderNotificationService::notifyUserAndStaffOnRefundApplied($createdRefundId);
            }
            Db::commit();
            return [true, '订单已取消'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 协作服务人员取消本人协作订单项（不影响主服务与整单）
     * @param int $orderId
     * @param int $staffId
     * @param int $operatorId
     * @param int $operatorType
     * @param string $reason
     * @param callable|null $guardCallback
     * @return array [bool $success, string $message]
     */
    public static function cancelCollaboratorItems(
        int $orderId,
        int $staffId,
        int $operatorId,
        int $operatorType = OrderLog::OPERATOR_STAFF,
        string $reason = '',
        ?callable $guardCallback = null
    ): array {
        $cancelledSummaries = [];
        Db::startTrans();
        try {
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if ($guardCallback !== null) {
                [$guardPassed, $guardMessage] = $guardCallback($order);
                if (!$guardPassed) {
                    throw new \RuntimeException((string)($guardMessage ?: '订单状态已变化'));
                }
            }

            \app\common\service\OrderReceiptService::assertNoPending($orderId);

            if (!in_array((int)$order->order_status, [self::STATUS_PENDING_CONFIRM, self::STATUS_PENDING_PAY], true)) {
                throw new \RuntimeException('当前订单状态不可取消协作服务');
            }

            if ((int)($order->complete_time ?? 0) > 0) {
                throw new \RuntimeException('服务已完成，尾款应收不可取消，请通过售后处理');
            }

            if (round((float)($order->paid_amount ?? 0), 2) > 0.01) {
                throw new \RuntimeException('买家已支付款项，如需取消请联系管理员处理退款');
            }

            $mainServiceCount = OrderItem::where('order_id', $orderId)
                ->where('item_type', OrderItem::TYPE_SERVICE)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->count();
            if ($mainServiceCount <= 0) {
                throw new \RuntimeException('当前订单已无主服务项，请走整单取消');
            }

            $targetItems = OrderItem::where('order_id', $orderId)
                ->where('staff_id', $staffId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->where('item_type', OrderItem::TYPE_RELATED_STAFF)
                ->select();
            if ($targetItems->isEmpty()) {
                throw new \RuntimeException('当前订单没有您可取消的协作服务项');
            }

            $beforeStatus = (int)$order->order_status;
            $now = time();

            foreach ($targetItems as $item) {
                if ((int)$item->schedule_id > 0) {
                    Schedule::releaseBookingForOrder((int)$item->schedule_id, $orderId);
                }
                PackageBooking::releaseByOrderItemId((int)$item->id);

                $meta = $item->item_meta;
                if (!is_array($meta)) {
                    $meta = json_decode((string)$meta, true) ?: [];
                }
                $roleLabel = (string)($meta['role_label'] ?? ($item->item_type_desc ?? '协作服务'));

                $meta['cancelled_by_staff'] = true;
                $meta['cancel_reason'] = $reason;
                $meta['cancel_time'] = $now;
                $meta['reselect_status'] = 'pending';
                $meta['reselect_role_key'] = (string)($meta['role_key'] ?? '');
                $meta['reselect_role_label'] = $roleLabel;
                $meta['original_staff_id'] = (int)$item->staff_id;
                $meta['original_staff_name'] = (string)($item->staff_name ?? '');

                $item->item_meta = $meta;
                $item->item_status = OrderItem::STATUS_CANCELLED;
                $item->confirm_status = 1;
                $item->update_time = $now;
                $item->save();

                $cancelledSummaries[] = [
                    'order_item_id' => (int)$item->id,
                    'staff_id' => (int)$item->staff_id,
                    'staff_name' => (string)($item->staff_name ?? ''),
                    'role_key' => (string)($meta['role_key'] ?? ''),
                    'role_label' => $roleLabel,
                ];
            }

            OrderItemAddon::refreshOrderAmounts($orderId);
            Payment::markOrderPendingAsFailed($orderId);
            StaffScheduleConfirmLetterService::markOutdatedByOrderId($orderId);

            // refreshOrderAmounts 会回写订单金额，重新加载以拿到最新字段
            $order = self::where('id', $orderId)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if ($beforeStatus === self::STATUS_PENDING_CONFIRM) {
                $pendingConfirmCount = OrderItem::where('order_id', $orderId)
                    ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                    ->where('confirm_status', 0)
                    ->count();
                if ($pendingConfirmCount === 0) {
                    $order->order_status = self::STATUS_PENDING_PAY;
                    $order->confirm_deadline_time = 0;
                    $order->update_time = $now;
                    $order->save();
                    self::syncPendingPayDeadline($order);
                }
            }

            OrderLog::addLog($orderId, $operatorType, $operatorId, 'cancel_collaborator', $beforeStatus, (int)$order->order_status, '协作人员取消：' . $reason);

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }

        try {
            OrderNotificationService::notifyUserOnCollaboratorCancelled($orderId, $cancelledSummaries, $reason);
        } catch (\Throwable $e) {
            Log::error('协作人员取消通知失败：' . $e->getMessage());
        }

        return [true, '已取消协作服务'];
    }

    /**
     * @notes 支付成功后同步订单状态
     * @param Order $order
     * @param int $payType
     * @param int|null $paidAt
     * @return int
     */
    public static function applyPaidStateAfterPayment(self $order, int $payType, ?int $paidAt = null): int
    {
        $resolvedPaidAt = $paidAt ?: time();
        $hasBalance = round((float)($order->balance_amount ?? 0), 2) > 0;

        $order->confirm_deadline_time = 0;
        $order->pay_deadline_time = 0;
        $order->pay_time = $resolvedPaidAt;

        if ($payType === Payment::TYPE_DEPOSIT) {
            $order->deposit_paid = 1;
            $order->order_status = self::STATUS_PENDING_SERVICE;
            $order->pay_status = $hasBalance ? self::PAY_STATUS_UNPAID : self::PAY_STATUS_PAID;
            $order->complete_time = 0;
            if (!$hasBalance) {
                $order->balance_paid = 1;
            }
            return (int)$order->order_status;
        }

        if ($payType === Payment::TYPE_BALANCE) {
            $order->balance_paid = 1;
            $order->pay_status = self::PAY_STATUS_PAID;
            $order->order_status = self::STATUS_COMPLETED;
            $order->complete_time = (int)($order->complete_time ?? 0) > 0
                ? (int)$order->complete_time
                : $resolvedPaidAt;
            return (int)$order->order_status;
        }

        if ((float)($order->deposit_amount ?? 0) > 0) {
            $order->deposit_paid = 1;
        }
        $order->balance_paid = 1;

        $order->pay_status = self::PAY_STATUS_PAID;
        $order->order_status = self::STATUS_PENDING_SERVICE;
        $order->complete_time = 0;
        return (int)$order->order_status;
    }

    /**
     * @notes 完成订单
     * @param int $orderId
     * @param int $operatorId
     * @param int $operatorType
     * @return array [bool $success, string $message]
     */
    public static function completeOrder(int $orderId, int $operatorId, int $operatorType = OrderLog::OPERATOR_ADMIN,
        string $triggerRole = 'admin', string $version = '', bool $handover = false): array
    {
        Db::startTrans();
        try {
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            $items = OrderExecutionService::items([$orderId], true)[$orderId] ?? [];
            $data = $order->getData();
            if ($triggerRole === 'user' && ((int)$order->user_id !== $operatorId || !self::canUserCompleteService())) {
                throw new \RuntimeException('当前不可确认完成服务');
            }
            if ($triggerRole === 'staff') {
                $staffId = $operatorType === OrderLog::OPERATOR_ADMIN
                    ? StaffService::getStaffIdByAdminId($operatorId) : StaffService::getStaffIdByUserId($operatorId);
                $execution = OrderExecutionService::summary($data, $items, $staffId);
                if (!$execution['responsible']) throw new \RuntimeException('仅本单负责人可完工');
            } elseif ($triggerRole === 'admin' && $operatorType === OrderLog::OPERATOR_ADMIN) {
                $execution = OrderExecutionService::summary($data, $items, 0, true);
            } elseif ($triggerRole !== 'user') {
                throw new \RuntimeException('无权核对本单');
            }
            if ($order->isInBalancePendingPaymentStage() || in_array((int)$order->order_status, [self::STATUS_COMPLETED, self::STATUS_REVIEWED], true)) {
                Db::commit();
                return [true, '本单已完成服务'];
            }
            if ((int)$order->order_status !== self::STATUS_IN_SERVICE || $order->is_paused) {
                throw new \RuntimeException('当前订单状态不可完成');
            }
            if (!self::itemsReady($items)) throw new \RuntimeException('请先完成全部有效服务项');
            if ($triggerRole !== 'user') {
                if (!$execution['can_complete']) throw new \RuntimeException($execution['blocked_reason']);
                if (!$handover || !hash_equals($execution['version'], $version)) {
                    throw new \RuntimeException('请重新核对本单服务项、交接及尾款');
                }
            }
            if (!self::isSettled($data) && (empty($data['deposit_paid']) || (float)$order->balance_amount <= 0 || $order->balance_paid)) {
                throw new \RuntimeException('订单收款状态待核实');
            }

            $beforeStatus = (int)$order->order_status;
            $now = time();
            $hasPendingBalance = round((float)($order->balance_amount ?? 0), 2) > 0
                && !(int)($order->balance_paid ?? 0);
            $afterStatus = self::STATUS_COMPLETED;
            $message = '订单已完成';
            $logContent = '订单完成';

            if ($hasPendingBalance) {
                $afterStatus = self::STATUS_PENDING_PAY;
                $message = '服务已完成，待支付尾款';
                $logContent = '服务完成，进入尾款待支付';
            }
            $order->complete_time = $now;

            $order->order_status = $afterStatus;
            $order->update_time = $now;
            $order->save();

            self::syncPendingPayDeadline($order, $now);

            OrderLog::addLog($orderId, $operatorType, $operatorId, 'complete', $beforeStatus, $afterStatus, $logContent);

            Db::commit();

            // 事务提交后执行，后置失败不得回滚或重复完工。
            self::handleCompletedPostCommit($orderId);

            return [true, $message];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 订单流转至已完成后的统一后置动作（统计刷新、结算生成、售后回访、完成通知、声音纪念卡草稿）
     */
    public static function handleCompletedPostCommit(int $orderId, array $options = []): void
    {
        try {
            \app\common\service\OrderCompletionService::handlePostCommit($orderId, $options);
        } catch (\Throwable $e) {
            Log::error('订单完工后置动作待重试 order_id=' . $orderId . ' ' . $e->getMessage());
        }
    }

    /**
     * @notes 开始服务
     * @param int $orderId
     * @param int $operatorId
     * @param int $operatorType
     * @param string $logContent
     * @return array [bool $success, string $message]
     */
    public static function startService(
        int $orderId,
        int $operatorId,
        int $operatorType = OrderLog::OPERATOR_ADMIN,
        string $logContent = '开始服务',
        bool $staffBackend = false
    ): array {
        Db::startTrans();
        try {
            $order = self::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }

            if ($operatorType === OrderLog::OPERATOR_STAFF || $staffBackend) {
                $staffId = $staffBackend ? StaffService::getStaffIdByAdminId($operatorId)
                    : StaffService::getStaffIdByUserId($operatorId);
                $items = OrderExecutionService::items([$orderId], true)[$orderId] ?? [];
                $execution = OrderExecutionService::summary($order->getData(), $items, $staffId);
                if (!$execution['can_start']) throw new \RuntimeException('仅本单负责人可开工，请刷新核对');
            }
            if (!$order->canStartService() || $order->is_paused) {
                throw new \RuntimeException('只有待服务的订单才能开始服务');
            }

            $beforeStatus = (int)$order->order_status;
            $now = time();

            $order->order_status = self::STATUS_IN_SERVICE;
            $order->start_service_time = $now;
            $order->update_time = $now;
            $order->save();

            OrderLog::addLog(
                $orderId,
                $operatorType,
                $operatorId,
                'start_service',
                $beforeStatus,
                self::STATUS_IN_SERVICE,
                $logContent
            );

            Db::commit();
            return [true, '开始服务成功'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage()];
        }
    }

    /**
     * @notes 获取订单状态选项
     * @return array
     */
    public static function getStatusOptions(): array
    {
        return [
            ['value' => self::STATUS_PENDING_CONFIRM, 'label' => '待确认'],
            ['value' => self::STATUS_PENDING_PAY, 'label' => '待支付'],
            ['value' => self::STATUS_PENDING_SERVICE, 'label' => '待服务'],
            ['value' => self::STATUS_IN_SERVICE, 'label' => '服务中'],
            ['value' => self::STATUS_COMPLETED, 'label' => '已完成'],
            ['value' => self::STATUS_REVIEWED, 'label' => '已评价'],
            ['value' => self::STATUS_CANCELLED, 'label' => '已取消'],
            ['value' => self::STATUS_PAUSED, 'label' => '已暂停'],
            ['value' => self::STATUS_REFUNDING, 'label' => '退款中'],
            ['value' => self::STATUS_REFUNDED, 'label' => '已退款'],
            ['value' => self::STATUS_USER_DELETED, 'label' => '用户已删除'],
        ];
    }

    /**
     * @notes 获取支付方式选项
     * @return array
     */
    public static function getPayWayOptions(): array
    {
        return [
            ['value' => self::PAY_WAY_WECHAT, 'label' => '微信支付'],
            ['value' => self::PAY_WAY_OFFLINE, 'label' => '线下支付'],
        ];
    }

    /**
     * @notes 解析支付渠道，兼容历史数据
     * @param mixed $paymentChannel
     * @param mixed $payType
     * @param string $payVoucher
     * @return int
     */
    public static function resolvePaymentChannel($paymentChannel, $payType = null, string $payVoucher = ''): int
    {
        $resolvedChannel = (int)$paymentChannel;
        if (in_array($resolvedChannel, [self::PAYMENT_CHANNEL_ONLINE, self::PAYMENT_CHANNEL_OFFLINE], true)) {
            return $resolvedChannel;
        }

        if ((int)$payType === self::PAY_WAY_OFFLINE || trim($payVoucher) !== '') {
            return self::PAYMENT_CHANNEL_OFFLINE;
        }

        return self::PAYMENT_CHANNEL_ONLINE;
    }

    /**
     * @notes 获取支付渠道文案
     * @param int $paymentChannel
     * @return string
     */
    public static function getPaymentChannelText(int $paymentChannel): string
    {
        return match ($paymentChannel) {
            self::PAYMENT_CHANNEL_OFFLINE => '线下支付',
            default => '线上支付',
        };
    }

    /**
     * @notes 关联变更记录
     * @return \think\model\relation\HasMany
     */
    public function orderChanges()
    {
        return $this->hasMany(OrderChange::class, 'order_id', 'id');
    }

    /**
     * @notes 关联暂停记录
     * @return \think\model\relation\HasOne
     */
    public function orderPause()
    {
        return $this->hasOne(OrderPause::class, 'order_id', 'id')
            ->where('pause_status', OrderPause::STATUS_PAUSED);
    }

    /**
     * @notes 关联所有暂停记录
     * @return \think\model\relation\HasMany
     */
    public function orderPauses()
    {
        return $this->hasMany(OrderPause::class, 'order_id', 'id');
    }

    /**
     * @notes 关联变更日志
     * @return \think\model\relation\HasMany
     */
    public function changeLogs()
    {
        return $this->hasMany(OrderChangeLog::class, 'order_id', 'id');
    }

    /**
     * @notes 是否暂停描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getIsPausedDescAttr($value, $data): string
    {
        return ($data['is_paused'] ?? 0) ? '暂停中' : '正常';
    }

    /**
     * @notes 检查订单是否可变更
     * @return array [bool $canChange, string $message]
     */
    public function canChange(): array
    {
        return OrderChange::checkCanChange($this->id);
    }

    /**
     * @notes 检查订单是否可暂停
     * @return array [bool $canPause, string $message]
     */
    public function canPause(): array
    {
        return OrderPause::checkCanPause($this->id, $this->user_id);
    }

    /**
     * @notes 获取订单的变更统计
     * @return array
     */
    public function getChangeStatistics(): array
    {
        $changes = OrderChange::where('order_id', $this->id)->select();
        
        $stats = [
            'total' => count($changes),
            'date_change' => 0,
            'staff_change' => 0,
            'add_item' => 0,
            'addon_change' => 0,
            'pending' => 0,
            'approved' => 0,
            'executed' => 0,
        ];

        foreach ($changes as $change) {
            switch ($change->change_type) {
                case OrderChange::TYPE_DATE:
                    $stats['date_change']++;
                    break;
                case OrderChange::TYPE_STAFF:
                    $stats['staff_change']++;
                    break;
                case OrderChange::TYPE_ADD_ITEM:
                    $stats['add_item']++;
                    break;
                case OrderChange::TYPE_ADDON:
                    $stats['addon_change']++;
                    break;
            }

            switch ($change->change_status) {
                case OrderChange::STATUS_PENDING:
                    $stats['pending']++;
                    break;
                case OrderChange::STATUS_APPROVED:
                    $stats['approved']++;
                    break;
                case OrderChange::STATUS_EXECUTED:
                    $stats['executed']++;
                    break;
            }
        }

        return $stats;
    }
}
