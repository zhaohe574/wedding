<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\logic\BaseLogic;
use app\common\logic\OrderPayLogic;
use app\common\model\aftersale\ServiceCallback;
use app\common\model\financial\FinancialFlow;
use app\common\model\order\Order;
use app\common\model\order\OrderChange;
use app\common\model\order\OrderItem;
use app\common\model\order\OrderItemAddon;
use app\common\model\order\OrderLog;
use app\common\model\order\Payment;
use app\common\service\MoneyService;
use app\common\model\service\ServicePackage;
use app\common\model\service\ServicePackageAddon;
use app\common\model\schedule\Schedule;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use app\common\service\BookingFlowService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\OrderNotificationService;
use app\common\service\OrderRefundService;
use app\common\service\PackageRegionPriceService;
use think\facade\Db;


/** 后台与服务人员共用的手动建单规则，调用方负责授权与参数限制。 */
class ManualOrderService
{
    public const PAYMENT_ENTRY_MODE_ONLINE_PENDING = 'online_pending';
    public const PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER = 'offline_voucher';
    private const PAYMENT_ENTRY_MODE_OFFLINE_PAID = 'offline_paid';

    /**
     * 按客户绑定方式解析付款录入方式，兼容未选人时按前端意图预览。
     */
    public static function resolveOfflinePaymentEntryMode(array $params): string
    {
        $bindMode = trim((string)($params['bind_mode'] ?? ''));
        $requested = trim((string)($params['payment_entry_mode'] ?? ''));
        if (
            $bindMode === 'user'
            && (int)($params['user_id'] ?? 0) <= 0
            && in_array($requested, [self::PAYMENT_ENTRY_MODE_ONLINE_PENDING, self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER], true)
        ) {
            return $requested;
        }

        return OrderCreationService::resolvePaymentEntryMode(
            $params,
            (int)($params['user_id'] ?? 0),
            Order::SOURCE_ADMIN,
            false
        );
    }

    /**
     * 严格解析付款录入方式：显式传入非法组合时直接拒绝建单。
     */
    public static function resolveStrictPaymentEntryMode(array $params, int $userId): string
    {
        return OrderCreationService::resolvePaymentEntryMode($params, $userId, Order::SOURCE_ADMIN, true);
    }

    public static function getOfflinePaymentEntryModeDesc(string $entryMode): string
    {
        return OrderCreationService::getPaymentEntryModeDesc($entryMode);
    }

    public static function buildOfflineEstimatePayload(array $summary, float $discountAmount, string $entryMode): array
    {
        $payAmount = round(max((float)$summary['total_amount'] - $discountAmount, 0), 2);
        $paymentSplit = Order::calculatePaymentSplit($payAmount);
        $depositModeEnabled = (int)$paymentSplit['deposit_mode_enabled'] === 1;
        $paymentChannel = $entryMode === self::PAYMENT_ENTRY_MODE_ONLINE_PENDING
            ? Order::PAYMENT_CHANNEL_ONLINE
            : Order::PAYMENT_CHANNEL_OFFLINE;

        return [
            'main_amount' => round((float)$summary['main_amount'], 2),
            'related_amount' => round((float)$summary['related_amount'], 2),
            'addon_amount' => round((float)$summary['addon_amount'], 2),
            'total_amount' => round((float)$summary['total_amount'], 2),
            'discount_amount' => round($discountAmount, 2),
            'pay_amount' => $payAmount,
            'payment_entry_mode' => $entryMode,
            'payment_entry_mode_desc' => self::getOfflinePaymentEntryModeDesc($entryMode),
            'payment_channel' => $paymentChannel,
            'payment_channel_desc' => Order::getPaymentChannelText($paymentChannel),
            'payment_mode' => $depositModeEnabled ? 'deposit' : 'full',
            'payment_mode_desc' => $depositModeEnabled ? '定金支付' : '全款支付',
            'deposit_amount' => round((float)$paymentSplit['deposit_amount'], 2),
            'balance_amount' => round((float)$paymentSplit['balance_amount'], 2),
            'deposit_remark' => (string)$paymentSplit['deposit_remark'],
        ];
    }

    public static function getOfflineMainPackages(array $params): array
    {
        $staffId = (int) ($params['main_staff_id'] ?? 0);
        if ($staffId <= 0) {
            return [];
        }

        $regionContext = self::resolveOfflineRegionContext($params);
        $packages = self::getOfflinePackagesByStaff($staffId, $regionContext);
        $serviceDate = trim((string) ($params['service_date'] ?? ''));
        if ($serviceDate === '') {
            return $packages;
        }

        $result = [];
        foreach ($packages as $package) {
            $availability = \app\common\model\package\PackageBooking::checkAvailability(
                (int) ($package['id'] ?? 0),
                $serviceDate,
                $staffId,
                0
            );
            $package['package_available'] = (bool) ($availability['available'] ?? false);
            $package['package_message'] = (string) ($availability['message'] ?? '');
            if ($package['package_available']) {
                $result[] = $package;
            }
        }

        return $result;
    }

    public static function getOfflineRoleCandidates(array $params): array
    {
        $mainStaffId = (int) ($params['main_staff_id'] ?? 0);
        $roleKey = trim((string) ($params['role_key'] ?? ''));
        if ($mainStaffId <= 0 || $roleKey === '') {
            return [];
        }

        $regionContext = self::resolveOfflineRegionContext($params);
        $serviceDate = (string) ($params['service_date'] ?? '');
        $candidates = BookingFlowService::getRoleCandidates(
            $mainStaffId,
            $roleKey,
            $regionContext,
            $serviceDate
        );

        $result = [];
        foreach ($candidates as $candidate) {
            $availability = \app\common\model\package\PackageBooking::checkAvailability(
                (int) ($candidate['package_id'] ?? 0),
                $serviceDate,
                (int) ($candidate['staff_id'] ?? 0),
                0
            );
            $candidate['package_available'] = (bool) ($availability['available'] ?? false);
            $candidate['package_message'] = (string) ($availability['message'] ?? '');
            if (($candidate['schedule_available'] ?? false) && $candidate['package_available']) {
                $result[] = $candidate;
            }
        }

        return $result;
    }

    public static function estimateOffline(array $params): array
    {
        $selection = self::buildOfflineSelection($params);
        $discountAmount = round(max((float) ($params['discount_amount'] ?? 0), 0), 2);
        $entryMode = self::resolveOfflinePaymentEntryMode($params);

        $quote = OrderCreationService::buildQuote($selection, $discountAmount, $entryMode, (int)($params['source'] ?? Order::SOURCE_ADMIN));
        return self::buildOfflineEstimatePayload($selection['summary'], $discountAmount, $entryMode) + ['quote_hash' => $quote['quote_hash']];
    }

    public static function create(array $params, int $source = Order::SOURCE_ADMIN, int $creatorUserId = 0): array
    {
        $userId = self::resolveOfflineOrderUserId($params);
        $receipt = null;
        if (!empty($params['receipt']) && is_array($params['receipt'])) {
            $receipt = $params['receipt'];
        } elseif (
            !empty($params['voucher'])
            && self::resolveOfflinePaymentEntryMode($params) === self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER
        ) {
            $receipt = [
                'voucher' => $params['voucher'],
                'collection_owner' => $params['collection_owner'] ?? null,
                'pay_type' => $params['pay_type'] ?? 0,
            ];
        }

        return OrderCreationService::createNormalOrder($params, [
            'source' => $source,
            'user_id' => $userId,
            'creator_user_id' => $creatorUserId,
            'admin_id' => (int)($params['admin_id'] ?? 0),
            'allow_collaborators' => $source !== Order::SOURCE_STAFF,
            'discount_amount' => $source === Order::SOURCE_ADMIN ? (float)($params['discount_amount'] ?? 0) : 0.0,
            'verify_quote_hash' => (string)($params['quote_hash'] ?? ''),
            'submit_key' => (string)($params['submit_key'] ?? ''),
            'receipt' => $receipt,
            'staff_model' => $params['_staff_model'] ?? null,
        ]);
    }

    /**
     * 录入商单：独立于正常婚庆档期，按「人员 + 日期」占用商单档期，固定为待收款。
     */
    public static function createCommercial(
        array $params,
        int $adminId,
        int $source = Order::SOURCE_ADMIN,
        int $creatorUserId = 0,
        bool $useRedisLock = true
    ): array {
        $staffId = (int)($params['staff_id'] ?? $params['main_staff_id'] ?? 0);
        $staff = $staffId > 0
            ? Staff::where('id', $staffId)->where('status', 1)->whereNull('delete_time')->find()
            : null;
        if (!$staff) {
            throw new \InvalidArgumentException('请选择有效的服务人员');
        }

        $serviceDate = trim((string)($params['service_date'] ?? ''));
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $serviceDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $serviceDate) {
            throw new \InvalidArgumentException('请选择有效的服务日期');
        }

        $commercialTitle = trim((string)($params['commercial_title'] ?? ''));
        $titleLength = mb_strlen($commercialTitle);
        if ($titleLength < 1 || $titleLength > 100) {
            throw new \InvalidArgumentException('请填写商单名称（1~100字）');
        }

        $contactName = trim((string)($params['contact_name'] ?? ''));
        $contactNameLength = mb_strlen($contactName);
        if ($contactNameLength < 1 || $contactNameLength > 50) {
            throw new \InvalidArgumentException('请填写联系人（1~50字）');
        }

        $contactMobile = trim((string)($params['contact_mobile'] ?? ''));
        $contactMobileLength = mb_strlen($contactMobile);
        if ($contactMobileLength < 5 || $contactMobileLength > 20) {
            throw new \InvalidArgumentException('请填写有效的联系电话');
        }

        $payAmount = round((float)($params['pay_amount'] ?? 0), 2);
        if ($payAmount <= 0) {
            throw new \InvalidArgumentException('商单金额必须大于0');
        }

        $payMode = trim((string)($params['commercial_pay_mode'] ?? 'pending'));
        if ($payMode === '') {
            $payMode = 'pending';
        }
        if ($payMode !== 'pending') {
            throw new \InvalidArgumentException('商单录入仅支持登记为待收款，不能直接建立已收款订单');
        }

        $adminRemark = trim((string)($params['admin_remark'] ?? ''));
        $receiptInput = !empty($params['receipt']) && is_array($params['receipt']) && !empty($params['receipt']['voucher'])
            ? $params['receipt']
            : null;
        $now = time();

        $lockKey = 'commercial_schedule:' . $staffId . ':' . $serviceDate;
        $lockToken = $useRedisLock ? RedisLockService::acquire($lockKey, 10) : false;
        $transactionStarted = false;
        try {
            Db::startTrans();
            $transactionStarted = true;

            ScheduleOccupancyService::assertCommercialDateFree($staffId, $serviceDate, 0, '录入商单', true);

            $order = Order::create([
                'order_sn' => Order::generateOrderSn(),
                'user_id' => 0,
                'order_type' => Order::TYPE_COMMERCIAL,
                'order_status' => Order::STATUS_PENDING_PAY,
                'pay_status' => Order::PAY_STATUS_UNPAID,
                'total_amount' => $payAmount,
                'addon_amount' => 0,
                'discount_amount' => 0,
                'pay_amount' => $payAmount,
                'paid_amount' => 0,
                'deposit_amount' => 0,
                'balance_amount' => 0,
                'deposit_mode_enabled' => 0,
                'deposit_paid' => 0,
                'balance_paid' => 0,
                'service_date' => $serviceDate,
                'service_time_slot' => Schedule::TIME_SLOT_COMMERCIAL,
                'service_address' => (string)($params['service_address'] ?? ''),
                'service_province_code' => (string)($params['province_code'] ?? ''),
                'service_province' => (string)($params['province_name'] ?? ''),
                'service_city_code' => (string)($params['city_code'] ?? ''),
                'service_city' => (string)($params['city_name'] ?? ''),
                'service_district_code' => (string)($params['district_code'] ?? ''),
                'service_district' => (string)($params['district_name'] ?? ''),
                'contact_name' => $contactName,
                'contact_mobile' => $contactMobile,
                'admin_remark' => $adminRemark,
                'source' => $source,
                'creator_user_id' => $creatorUserId,
                'pay_type' => Order::PAY_WAY_NONE,
                'payment_channel' => Order::PAYMENT_CHANNEL_OFFLINE,
                'pay_voucher' => '',
                'pay_voucher_status' => null,
                'pay_voucher_audit_admin_id' => 0,
                'pay_voucher_audit_time' => 0,
                'pay_time' => 0,
                'confirm_deadline_time' => 0,
                'pay_deadline_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $orderItem = OrderItem::create([
                'order_id' => (int)$order->id,
                'staff_id' => $staffId,
                'package_id' => 0,
                'schedule_id' => 0,
                'service_date' => $serviceDate,
                'time_slot' => Schedule::TIME_SLOT_COMMERCIAL,
                'staff_name' => (string)$staff->name,
                'package_name' => $commercialTitle,
                'package_description' => '商单',
                'price' => $payAmount,
                'quantity' => 1,
                'subtotal' => $payAmount,
                'item_type' => OrderItem::TYPE_SERVICE,
                'item_meta' => ['biz_type' => 'commercial'],
                'confirm_status' => 1,
                'remark' => $adminRemark,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $reserved = Schedule::reserveCommercialSchedule($staffId, $serviceDate, (int)$order->id);
            $orderItem->schedule_id = (int)$reserved->id;
            $orderItem->update_time = $now;
            $orderItem->save();

            if ($source === Order::SOURCE_STAFF) {
                OrderLog::addLog(
                    (int)$order->id,
                    OrderLog::OPERATOR_USER,
                    $creatorUserId,
                    'create_commercial',
                    0,
                    (int)$order->order_status,
                    '服务人员录入商单，待收款'
                );
            } else {
                OrderLog::addLog(
                    (int)$order->id,
                    OrderLog::OPERATOR_ADMIN,
                    $adminId,
                    'create_commercial',
                    0,
                    (int)$order->order_status,
                    '录入商单，待收款'
                );
            }

            // 商单可选随单提交全款线下收款凭证，与建单同一事务原子落库
            if ($receiptInput !== null) {
                OrderReceiptService::submitLocked(
                    $order,
                    array_merge($receiptInput, ['pay_type' => Payment::TYPE_FULL]),
                    $source === Order::SOURCE_STAFF ? OrderReceiptService::SUBMIT_ROLE_STAFF : OrderReceiptService::SUBMIT_ROLE_ADMIN,
                    $creatorUserId,
                    $adminId,
                    $staffId
                );
            }

            Db::commit();
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                Db::rollback();
            }
            throw $e;
        } finally {
            if ($lockToken !== false && $lockToken !== '') {
                RedisLockService::release($lockKey, (string)$lockToken);
            }
        }

        return [
            'order_id' => (int)$order->id,
            'order_sn' => (string)$order->order_sn,
            'order_status' => (int)$order->order_status,
        ];
    }

    /**
     * 临时客户订单绑定线上用户：后台与小程序共用同一事务口径。
     */
    public static function bindTempOrderToUser(
        int $orderId,
        int $targetUserId,
        int $operatorType = OrderLog::OPERATOR_ADMIN,
        int $operatorId = 0,
        bool $syncContact = false,
        bool $switchToOnlinePay = false
    ): array {
        if ($orderId <= 0) {
            throw new \RuntimeException('订单不存在');
        }
        if ($targetUserId <= 0) {
            throw new \RuntimeException('请选择要绑定的线上用户');
        }

        $guardLocks = [];
        try {
            $snapshot = Order::find($orderId);
            if (!$snapshot) {
                throw new \RuntimeException('订单不存在');
            }
            if ($snapshot->isCommercialOrder()) {
                throw new \RuntimeException('商单不支持绑定线上用户');
            }
            if ((int)$snapshot->user_id > 0) {
                throw new \RuntimeException('该订单已绑定线上用户，请勿重复绑定');
            }
            $guardItems = OrderItem::where('order_id', $orderId)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->field('staff_id, service_date, time_slot, item_type, staff_name')
                ->select()
                ->toArray();
            $guardLocks = UserBookingConflictService::acquireForItems($targetUserId, $guardItems);
        } catch (\Throwable $e) {
            UserBookingConflictService::releaseLocks($guardLocks);
            throw $e;
        }

        $switchedToOnlinePay = false;
        Db::startTrans();
        try {
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            if ($order->isCommercialOrder()) {
                throw new \RuntimeException('商单不支持绑定线上用户');
            }
            if ((int)$order->user_id > 0) {
                throw new \RuntimeException('该订单已绑定线上用户，请勿重复绑定');
            }
            if (in_array((int)$order->order_status, [Order::STATUS_CANCELLED, Order::STATUS_USER_DELETED, Order::STATUS_REFUNDED], true)) {
                throw new \RuntimeException('当前订单状态不允许绑定线上用户');
            }
            OrderReceiptService::assertNoPending($orderId);
            if ($order->isOfflineVoucherPending()) {
                throw new \RuntimeException('当前订单存在待审核的线下凭证，请先完成凭证审核后再绑定用户');
            }

            $user = User::where('id', $targetUserId)->where('is_disable', 0)->lock(true)->find();
            if (!$user) {
                throw new \RuntimeException('目标用户不存在或已被禁用');
            }

            $scopeOrderIds = UserBookingConflictService::lockUserScope($targetUserId);
            UserBookingConflictService::assertItemsBookable($targetUserId, $guardItems, $orderId, '绑定线上用户', $scopeOrderIds);

            $order->user_id = $targetUserId;
            if ($syncContact) {
                $nickname = trim((string)($user->nickname ?? ''));
                $mobile = trim((string)($user->mobile ?? ''));
                if ($nickname !== '') {
                    $order->contact_name = $nickname;
                }
                if ($mobile !== '') {
                    $order->contact_mobile = $mobile;
                }
            }

            if (
                $switchToOnlinePay
                && (int)$order->order_status === Order::STATUS_PENDING_PAY
                && round((float)$order->paid_amount, 2) <= 0
            ) {
                $order->payment_channel = Order::PAYMENT_CHANNEL_ONLINE;
                $order->pay_voucher = '';
                $order->pay_voucher_status = null;
                $order->pay_voucher_audit_admin_id = 0;
                $order->pay_voucher_audit_time = 0;
                $order->pay_voucher_audit_remark = '';
                $split = Order::calculatePaymentSplit((float)$order->pay_amount);
                $order->deposit_amount = round((float)$split['deposit_amount'], 2);
                $order->balance_amount = round((float)$split['balance_amount'], 2);
                $order->deposit_mode_enabled = (int)$split['deposit_mode_enabled'];
                $order->deposit_type_snapshot = (string)$split['deposit_type'];
                $order->deposit_value_snapshot = (float)$split['deposit_value'];
                $order->deposit_remark_snapshot = (string)$split['deposit_remark'];
                Order::syncPendingPayDeadline($order, time(), false);
                $switchedToOnlinePay = true;
            }

            $order->update_time = time();
            $order->save();

            foreach (['payment', 'refund', 'financial_flow', 'package_booking', 'order_change', 'order_pause', 'service_callback'] as $table) {
                Db::name($table)
                    ->where('order_id', $orderId)
                    ->where('user_id', 0)
                    ->update(['user_id' => $targetUserId]);
            }

            $prefix = $operatorType === OrderLog::OPERATOR_USER ? '服务人员绑定线上用户 ID：' : '绑定线上用户 ID：';
            $channelSuffix = $switchedToOnlinePay
                ? '，并切换为线上支付'
                : ((int)$order->payment_channel === Order::PAYMENT_CHANNEL_OFFLINE ? '，保留线下收款方式' : '');
            OrderLog::addLog(
                $orderId,
                $operatorType,
                $operatorId,
                'bind_user',
                (int)$order->order_status,
                (int)$order->order_status,
                $prefix . $targetUserId . $channelSuffix
            );

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        } finally {
            UserBookingConflictService::releaseLocks($guardLocks);
        }

        if (round((float)$order->paid_amount, 2) > 0) {
            try {
                CrmOrderSyncService::syncOnOrderPaid($orderId);
            } catch (\Throwable $e) {
                // CRM 同步失败不阻塞主流程
            }
        }

        if ($switchedToOnlinePay) {
            OrderNotificationService::notifyUserOnOrderConfirmed(
                $orderId,
                '订单已绑定到您的账号，请线上支付',
                '订单%s已关联到您的账号，请尽快完成线上支付。',
                '您有一笔待支付订单',
                'order_created'
            );
        } elseif ((int)$order->order_status === Order::STATUS_PENDING_PAY) {
            try {
                OrderNotificationService::notifyUserOnOrderConfirmed(
                    $orderId,
                    '订单已关联到您的账号',
                    '订单%s已关联到您的账号，请核对订单信息。',
                    '订单已关联',
                    'order_created'
                );
            } catch (\Throwable $e) {
                // 绑定通知失败不阻塞主流程
            }
        }

        return ['order_id' => $orderId, 'user_id' => $targetUserId, 'switched_to_online_pay' => $switchedToOnlinePay];
    }

    public static function buildOfflineSelection(array $params): array
    {
        $source = (int)($params['source'] ?? Order::SOURCE_ADMIN);

        return OrderCreationService::buildSelection($params, [
            'source' => $source,
            'user_id' => (int)($params['user_id'] ?? 0),
            'allow_collaborators' => $source !== Order::SOURCE_STAFF,
            'check_package_booking' => true,
        ]);
    }

    public static function resolveOfflineOrderUserId(array $params): int
    {
        $bindMode = trim((string) ($params['bind_mode'] ?? ''));
        if ($bindMode === 'temp') {
            return 0;
        }

        $userId = (int) ($params['user_id'] ?? 0);
        if ($userId <= 0) {
            if ($bindMode === '') {
                return 0;
            }
            throw new \InvalidArgumentException('请选择用户');
        }

        $user = User::find($userId);
        if (!$user) {
            throw new \InvalidArgumentException('用户不存在');
        }

        return $userId;
    }

    public static function getOfflinePackagesByStaff(int $staffId, array $regionContext): array
    {
        $staffName = (string) Staff::where('id', $staffId)->value('name');
        $packages = ServicePackage::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->where('is_show', 1)
            ->order('sort desc, id desc')
            ->field('id, staff_id, category_id, name, price, original_price, description, image, sort, is_show, is_recommend, include_butler, include_director')
            ->select()
            ->toArray();

        $packages = PackageRegionPriceService::applyResolvedPrices($packages, $regionContext, true);
        $packages = ServicePackageAddon::attachAddonIds($packages);
        foreach ($packages as &$package) {
            $package['staff_name'] = $staffName;
        }

        return $packages;
    }

    public static function resolveOfflineRegionContext(array $params): array
    {
        return PackageRegionPriceService::validateEnabledRegion([
            'province_code' => (string) ($params['province_code'] ?? ''),
            'province_name' => (string) ($params['province_name'] ?? ''),
            'city_code' => (string) ($params['city_code'] ?? ''),
            'city_name' => (string) ($params['city_name'] ?? ''),
            'district_code' => (string) ($params['district_code'] ?? ''),
            'district_name' => (string) ($params['district_name'] ?? ''),
        ]);
    }

    public static function recordSuccessfulPaymentFlow(Order $order, Payment $payment, int $adminId): void
    {
        if (!$payment->isPlatformCollection()) {
            return;
        }
        $exists = FinancialFlow::where('biz_type', FinancialFlow::BIZ_TYPE_ORDER_PAY)
            ->where('biz_id', (int)$payment->id)
            ->find();
        if ($exists) {
            return;
        }

        FinancialFlow::createFlow([
            'flow_type' => FinancialFlow::FLOW_TYPE_INCOME,
            'biz_type' => FinancialFlow::BIZ_TYPE_ORDER_PAY,
            'biz_id' => (int)$payment->id,
            'biz_sn' => (string)$payment->payment_sn,
            'order_id' => (int)$order->id,
            'user_id' => (int)($payment->payer_user_id ?: ($payment->user_id ?: $order->user_id)),
            'amount' => round((float)$payment->pay_amount, 2),
            'direction' => FinancialFlow::DIRECTION_IN,
            'pay_way' => FinancialFlow::PAY_WAY_OFFLINE,
            'transaction_id' => (string)($payment->transaction_id ?? ''),
            'remark' => '订单线下支付入账',
            'operator_type' => OrderLog::OPERATOR_ADMIN,
            'operator_id' => $adminId,
        ]);
    }
}
