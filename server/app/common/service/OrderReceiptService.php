<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\logic\OrderPayLogic;
use app\common\model\auth\Admin;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\OrderLog;
use app\common\model\order\Payment;
use app\common\model\staff\Staff;
use think\facade\Db;
use think\facade\Log;

/** 独立收款申请：申请本身不修改实收、支付记录或正式档期。 */
class OrderReceiptService
{
    public const SUBMIT_ROLE_USER = 1;
    public const SUBMIT_ROLE_STAFF = 2;
    public const SUBMIT_ROLE_ADMIN = 3;

    public static function pending(int $orderId): bool
    {
        return Db::name('order_receipt_request')->where('pending_order_id', $orderId)->count() > 0;
    }

    /**
     * @notes 批量判断订单是否存在审核中的收款申请（列表页用，避免逐行查询）
     * @param array $orderIds
     * @return array<int,bool> 存在审核中申请的 order_id => true
     */
    public static function pendingMap(array $orderIds): array
    {
        $ids = self::normalizeOrderIds($orderIds);
        if (empty($ids)) {
            return [];
        }

        $rows = Db::name('order_receipt_request')
            ->whereIn('pending_order_id', $ids)
            ->field('pending_order_id, COUNT(*) AS total')
            ->group('pending_order_id')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            if ((int)$row['total'] > 0) {
                $map[(int)$row['pending_order_id']] = true;
            }
        }

        return $map;
    }

    /**
     * @notes 批量获取每笔订单最新一条待审核收款申请（列表页用）
     * @param array $orderIds
     * @return array<int,array> order_id => 申请记录
     */
    public static function latestPendingMap(array $orderIds): array
    {
        $ids = self::normalizeOrderIds($orderIds);
        if (empty($ids)) {
            return [];
        }

        $rows = Db::name('order_receipt_request')
            ->whereIn('order_id', $ids)
            ->where('status', 0)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $orderId = (int)$row['order_id'];
            if (!isset($map[$orderId])) {
                $map[$orderId] = $row;
            }
        }

        return $map;
    }

    /**
     * @notes 规整订单ID集合
     * @param array $orderIds
     * @return array<int>
     */
    protected static function normalizeOrderIds(array $orderIds): array
    {
        $ids = [];
        foreach ($orderIds as $orderId) {
            $orderId = (int)$orderId;
            if ($orderId > 0) {
                $ids[$orderId] = $orderId;
            }
        }

        return array_values($ids);
    }

    public static function assertNoPending(int $orderId): void
    {
        if (self::pending($orderId)) throw new \RuntimeException('收款申请审核中，请先处理后再支付或调整订单');
    }

    public static function history(int $orderId): array
    {
        $rows = Db::name('order_receipt_request')->where('order_id', $orderId)->order('id desc')->select()->toArray();
        foreach ($rows as &$row) {
            unset($row['submit_key'], $row['request_hash'], $row['pending_order_id']);
            $row['pay_voucher'] = FileService::getFileUrl($row['pay_voucher']);
            $row['status_desc'] = ['待审核', '已通过', '已驳回'][(int)$row['status']] ?? '未知';
            $row['phase_desc'] = [1 => '定金', 2 => '尾款', 3 => '全款'][(int)$row['pay_type']] ?? '';
            $row['submit_role'] = (int)($row['submit_role'] ?? self::SUBMIT_ROLE_STAFF);
            $row['submit_role_desc'] = self::getSubmitRoleDesc($row['submit_role']);
        }
        return $rows;
    }

    public static function getSubmitRoleDesc(int $submitRole): string
    {
        return [
            self::SUBMIT_ROLE_USER => '客户上传',
            self::SUBMIT_ROLE_STAFF => '服务人员提审',
            self::SUBMIT_ROLE_ADMIN => '后台上传',
        ][$submitRole] ?? '';
    }

    /**
     * @notes 计算指定付款阶段应收金额
     *
     * 首笔未付款时允许定金或全款（无定金配置时仅全款）；
     * 服务完成尾款待付时仅允许尾款。
     * @param Order $order
     * @param int $phase 0 表示按当前支付上下文自动推导
     * @return float
     */
    public static function phaseAmount(Order $order, int $phase): float
    {
        if ((int)$order->order_status !== Order::STATUS_PENDING_PAY) {
            throw new \RuntimeException('当前订单未进入待付款阶段，尾款请在服务完成后提交');
        }

        $context = OrderPayLogic::getCurrentPayContext($order);
        if ($phase <= 0 && is_array($context)) {
            $phase = (int)$context['pay_type'];
        }

        $remaining = MoneyService::yuanToFen($order->pay_amount) - MoneyService::yuanToFen($order->paid_amount);
        if ($remaining <= 0) throw new \RuntimeException('订单已无剩余应收');

        if (MoneyService::yuanToFen($order->paid_amount) === 0) {
            if ((float)$order->deposit_amount > 0) {
                if ($phase === Payment::TYPE_DEPOSIT) {
                    return round((float)$order->deposit_amount, 2);
                }
                if ($phase === Payment::TYPE_FULL) {
                    return round($remaining / 100, 2);
                }
                throw new \RuntimeException('首笔收款仅支持提交定金或全款凭证');
            }
            if ($phase === Payment::TYPE_FULL) {
                return round($remaining / 100, 2);
            }
            throw new \RuntimeException('当前订单仅支持提交全款收款凭证');
        }

        if ($phase !== Payment::TYPE_BALANCE) {
            throw new \RuntimeException('首笔收款已完成，当前仅支持提交尾款凭证');
        }

        return round($remaining / 100, 2);
    }

    /**
     * @notes 服务人员端提交收款凭证（兼容旧入口）
     * @param int $userId
     * @param array $params
     * @return array
     */
    public static function submit(int $userId, array $params): array
    {
        return self::submitByStaff($userId, $params);
    }

    /**
     * @notes 服务人员提交收款凭证
     * @param int $userId
     * @param array $params
     * @return array
     */
    public static function submitByStaff(int $userId, array $params): array
    {
        return Db::transaction(static function () use ($userId, $params) {
            $staff = StaffManualOrderService::identity($userId, true);
            $order = Order::where('id', (int)($params['order_id'] ?? 0))->lock(true)->find();
            if (!$order) throw new \RuntimeException('订单不存在');
            if (!Order::isWholeOrderOwnedByStaff((int)$order->id, (int)$staff->id)) {
                throw new \RuntimeException('只能提交本人完整负责订单的收款申请');
            }

            return self::submitLocked(
                $order,
                $params,
                self::SUBMIT_ROLE_STAFF,
                $userId,
                (int)$staff->admin_id,
                (int)$staff->id
            );
        });
    }

    /**
     * @notes 管理员后台提交收款凭证
     * @param int $adminId
     * @param array $params
     * @param int $staffScopeId 服务人员工作台的管理员代提场景，传入对应服务人员 ID
     * @return array
     */
    public static function submitByAdmin(int $adminId, array $params, int $staffScopeId = 0): array
    {
        return Db::transaction(static function () use ($adminId, $params, $staffScopeId) {
            $order = Order::where('id', (int)($params['order_id'] ?? 0))->lock(true)->find();
            if (!$order) throw new \RuntimeException('订单不存在');

            $adminUserId = (int)Admin::where('id', $adminId)->value('user_id');
            if ($staffScopeId > 0) {
                if (!Order::isWholeOrderOwnedByStaff((int)$order->id, $staffScopeId)) {
                    throw new \RuntimeException('只能提交本人完整负责订单的收款申请');
                }
                $submitRole = self::SUBMIT_ROLE_STAFF;
                $submitUserId = $adminUserId;
                $staffId = $staffScopeId;
                $defaultOwner = Payment::COLLECTION_STAFF;
            } else {
                $submitRole = self::SUBMIT_ROLE_ADMIN;
                $submitUserId = 0;
                $staffId = (int)($params['staff_id'] ?? 0);
                $defaultOwner = Payment::COLLECTION_PLATFORM;
            }

            $params['collection_owner'] = (int)($params['collection_owner'] ?? $defaultOwner);
            if (trim((string)($params['submit_key'] ?? '')) === '') {
                $params['submit_key'] = 'adm_' . (int)$order->id . '_' . $adminId . '_' . md5(json_encode([
                    (int)($params['pay_type'] ?? 0),
                    trim((string)($params['voucher'] ?? '')),
                    (int)$params['collection_owner'],
                ], JSON_THROW_ON_ERROR));
            }

            return self::submitLocked($order, $params, $submitRole, $submitUserId, $adminId, $staffId);
        });
    }

    /**
     * @notes C 端用户提交线下收款凭证
     * @param int $userId
     * @param array $params
     * @return array
     */
    public static function submitByUser(int $userId, array $params): array
    {
        return Db::transaction(static function () use ($userId, $params) {
            $order = Order::where('id', (int)($params['order_id'] ?? 0))->lock(true)->find();
            if (!$order) throw new \RuntimeException('订单不存在');
            $access = WeddingAccessService::canAccessOrder($userId, (int)$order->id);
            if (!$access['allowed'] || !$access['can_upload_voucher']) {
                throw new \RuntimeException('当前身份无权为该订单提交收款凭证');
            }

            Order::syncExpiredAutoCancel($order);

            if (
                (int)$order->payment_channel !== Order::PAYMENT_CHANNEL_OFFLINE
                && !Order::shouldUseOfflineCollectionForState($order->toArray())
            ) {
                throw new \RuntimeException('当前订单不支持线下收款');
            }

            $phase = (int)($params['pay_type'] ?? 0);
            if ($phase <= 0) {
                $context = OrderPayLogic::getCurrentPayContext($order);
                if (is_array($context)) {
                    $phase = (int)$context['pay_type'];
                }
            }
            $params['pay_type'] = $phase;
            $params['collection_owner'] = Payment::COLLECTION_PLATFORM;

            return self::submitLocked(
                $order,
                $params,
                self::SUBMIT_ROLE_USER,
                $userId,
                0,
                self::resolveMainStaffId((int)$order->id)
            );
        });
    }

    /** 调用方必须持有订单事务锁及已完成身份与归属校验。 */
    public static function submitLocked(
        Order $order,
        array $params,
        int $submitRole = self::SUBMIT_ROLE_STAFF,
        int $submitUserId = 0,
        int $submitAdminId = 0,
        int $staffId = 0
    ): array {
        if (in_array((int)$order->order_status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_USER_DELETED], true)) {
            throw new \RuntimeException('订单已关闭，无法提交线下收款凭证');
        }
        if (!$order->canAcceptOfflineReceipt()) {
            throw new \RuntimeException('当前订单为线上支付模式，不支持提交线下收款凭证');
        }

        $key = self::resolveSubmitKey($order, $params, $submitRole, $submitUserId, $submitAdminId);
        $defaultOwner = $submitRole === self::SUBMIT_ROLE_STAFF
            ? Payment::COLLECTION_STAFF
            : Payment::COLLECTION_PLATFORM;
        $receipt = Payment::validateOfflineReceipt([
            'voucher' => $params['voucher'] ?? '',
            'collection_owner' => $params['collection_owner'] ?? $defaultOwner,
        ]);

        $phase = (int)($params['pay_type'] ?? 0);
        if ($phase <= 0) {
            $context = OrderPayLogic::getCurrentPayContext($order);
            if (is_array($context)) {
                $phase = (int)$context['pay_type'];
            }
        }
        if ($phase <= 0) throw new \RuntimeException('付款阶段已变化，请刷新订单');

        $hash = hash('sha256', json_encode([
            (int)$order->id,
            $phase,
            $receipt,
            $submitRole,
            $submitUserId,
            $submitAdminId,
        ], JSON_THROW_ON_ERROR));
        $existing = Db::name('order_receipt_request')->where('submit_key', $key)->lock(true)->find();
        if ($existing) {
            if (!hash_equals((string)$existing['request_hash'], $hash)) throw new \RuntimeException('提交标识已使用，请刷新后重试');
            return ['id' => (int)$existing['id'], 'status' => (int)$existing['status']];
        }
        self::assertNoPending((int)$order->id);
        if ($order->shouldAutoCancelExpiredUnpaid()) throw new \RuntimeException('订单支付已超时');
        if ($order->isOfflineVoucherPending()) throw new \RuntimeException('已有线下凭证待审核');
        if (Payment::where('order_id', (int)$order->id)->where('pay_status', Payment::STATUS_PENDING)->where('closed_time', 0)->lock(true)->find()) {
            throw new \RuntimeException('订单存在进行中的支付，请先核实支付结果');
        }
        $amount = self::phaseAmount($order, $phase);
        if ($staffId <= 0) {
            $staffId = self::resolveMainStaffId((int)$order->id);
        }

        $now = time();
        $payerUserId = (int)($params['payer_user_id'] ?? ($submitRole === self::SUBMIT_ROLE_USER ? $submitUserId : (int)$order->user_id));
        $payerName = trim((string)($params['payer_name'] ?? ''));
        if ($payerName === '' && $payerUserId > 0) {
            $payerName = (string)(Db::name('user')->where('id', $payerUserId)->value('nickname') ?: '');
        }
        $payerVerified = array_key_exists('payer_verified', $params)
            ? ((int)$params['payer_verified'] === 1 ? 1 : 0)
            : ($payerUserId > 0 || $payerName !== '' ? 1 : 0);

        $id = (int)Db::name('order_receipt_request')->insertGetId([
            'order_id' => (int)$order->id,
            'staff_id' => $staffId,
            'submit_user_id' => $submitUserId,
            'submit_role' => $submitRole,
            'submit_admin_id' => $submitAdminId,
            'submit_key' => $key,
            'request_hash' => $hash,
            'pay_type' => $phase,
            'amount' => $amount,
            'pay_voucher' => $receipt['pay_voucher'],
            'collection_owner' => $receipt['collection_owner'],
            'payer_user_id' => $payerUserId,
            'payer_name' => mb_substr($payerName, 0, 64),
            'payer_verified' => $payerVerified,
            'status' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        // 同步订单凭证投影字段，供列表与详情展示「待审核」入口
        $order->payment_channel = Order::PAYMENT_CHANNEL_OFFLINE;
        $order->pay_voucher = $receipt['pay_voucher'];
        $order->pay_voucher_status = Order::VOUCHER_STATUS_PENDING;
        $order->pay_voucher_audit_admin_id = 0;
        $order->pay_voucher_audit_time = 0;
        $order->pay_voucher_audit_remark = '';
        $order->update_time = $now;
        $order->save();

        [$operatorType, $operatorId, $operatorLabel] = self::resolveSubmitOperator($submitRole, $submitUserId, $submitAdminId);
        OrderLog::addLog((int)$order->id, $operatorType, $operatorId, 'receipt_submit',
            (int)$order->order_status, (int)$order->order_status, $operatorLabel . '提交收款申请，金额：' . $amount);
        $adminIds = array_map('intval', (array)ConfigService::get('order', 'receipt_audit_admin_ids', []));
        if (!$adminIds) $adminIds = Admin::where('root', 1)->where('disable', 0)->column('id');
        InternalNotificationService::send($adminIds, '收款申请待审核', '订单' . $order->order_sn . '有新的收款凭证，请前往后台核实到账。',
            'order_receipt', $id, ['event' => 'order_receipt_submitted', 'instance' => (string)$id]);

        return ['id' => $id, 'status' => 0];
    }

    public static function audit(int $orderId, int $receiptId, int $adminId, bool $approved, string $reason, ?int $collectionOwner = null): array
    {
        if (!$approved && trim($reason) === '') throw new \InvalidArgumentException('请填写驳回原因');
        if ($receiptId <= 0) {
            $receiptId = (int)Db::name('order_receipt_request')
                ->where('order_id', $orderId)
                ->where('status', 0)
                ->order('id', 'desc')
                ->value('id');
            if ($receiptId <= 0) throw new \RuntimeException('收款申请不存在');
        }
        try {
            $result = Db::transaction(static function () use ($orderId, $receiptId, $adminId, $approved, $reason, $collectionOwner) {
                $order = Order::where('id', $orderId)->lock(true)->find();
                $row = Db::name('order_receipt_request')->where('id', $receiptId)->where('order_id', $orderId)->lock(true)->find();
                if (!$order || !$row) throw new \RuntimeException('收款申请不存在');
                if (in_array((int)$order->order_status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_USER_DELETED], true)) {
                    throw new \RuntimeException('订单已关闭，无法审核线下收款');
                }
                if (!$order->canAcceptOfflineReceipt()) {
                    throw new \RuntimeException('当前订单为线上支付模式，不支持通过线下收款申请');
                }
                $resolvedCollectionOwner = $collectionOwner !== null
                    && in_array($collectionOwner, [Payment::COLLECTION_PLATFORM, Payment::COLLECTION_STAFF], true)
                    ? $collectionOwner
                    : (int)$row['collection_owner'];
                $admin = Admin::where('id', $adminId)->where('disable', 0)->find();
                if (!$admin) throw new \RuntimeException('管理员身份已失效');

                $submitRole = (int)($row['submit_role'] ?? self::SUBMIT_ROLE_STAFF);
                $submitAdminId = (int)($row['submit_admin_id'] ?? 0);
                $submitUserId = (int)($row['submit_user_id'] ?? 0);
                $isSelfSubmission = $submitUserId > 0 && (int)$admin->user_id === $submitUserId;
                if ($submitRole === self::SUBMIT_ROLE_STAFF) {
                    if (($submitAdminId > 0 && $submitAdminId === $adminId) || $isSelfSubmission) {
                        throw new \RuntimeException('不能审核本人提交的收款申请');
                    }
                } elseif ($submitRole === self::SUBMIT_ROLE_ADMIN) {
                    // 超级管理员允许单管理员工作室闭环
                    if ((int)$admin->root !== 1 && ($submitAdminId === $adminId || $isSelfSubmission)) {
                        throw new \RuntimeException('不能审核本人提交的收款申请');
                    }
                }

                if ((int)$row['status'] !== 0) {
                    if ((int)$row['status'] !== ($approved ? 1 : 2)) throw new \RuntimeException('该申请已经处理，请刷新查看');
                    return [
                        'status' => (int)$row['status'],
                        'payment_id' => (int)$row['payment_id'],
                        'did_transition' => false,
                        'phase' => (int)$row['pay_type'],
                        'completed' => false,
                        'submit_role' => $submitRole,
                    ];
                }
                $beforeStatus = (int)$order->order_status;
                $paymentId = 0;
                if ($approved) {
                    $amount = self::phaseAmount($order, (int)$row['pay_type']);
                    if (MoneyService::yuanToFen($amount) !== MoneyService::yuanToFen($row['amount'])) throw new \RuntimeException('当前应收与申请金额不一致，请核实已收款项');
                    if (Payment::where('order_id', $orderId)->where('pay_status', Payment::STATUS_PENDING)->where('closed_time', 0)->lock(true)->find()) throw new \RuntimeException('存在未核实支付，请先处理支付结果');
                    if (Order::isFirstPaidStage((int)$row['pay_type'])) Order::lockSchedulesAfterFirstPayment($order);
                    $payerUid = (int)($row['payer_user_id'] ?? 0) ?: ($submitRole === self::SUBMIT_ROLE_USER ? $submitUserId : (int)$order->user_id);
                    $payerNameVal = trim((string)($row['payer_name'] ?? ''));
                    if ($payerNameVal === '' && $payerUid > 0) {
                        $payerNameVal = (string)(Db::name('user')->where('id', $payerUid)->value('nickname') ?: '');
                    }
                    $payment = Payment::create([
                        'payment_sn' => Payment::generatePaymentSn(), 'order_id' => $orderId,
                        'order_sn' => (string)$order->order_sn, 'user_id' => $payerUid,
                        'payer_user_id' => $payerUid,
                        'payer_name' => mb_substr($payerNameVal, 0, 64),
                        'payer_verified' => (int)($row['payer_verified'] ?? ($payerUid > 0 || $payerNameVal !== '' ? 1 : 0)),
                        'uploader_user_id' => $submitUserId,
                        'pay_type' => (int)$row['pay_type'], 'pay_way' => Payment::WAY_OFFLINE,
                        'collection_owner' => $resolvedCollectionOwner, 'pay_voucher' => $row['pay_voucher'],
                        'pay_amount' => $amount, 'pay_status' => Payment::STATUS_PAID,
                        'pay_time' => time(), 'create_time' => time(), 'update_time' => time(),
                    ]);
                    $paymentId = (int)$payment->id;
                    Order::applyPaidStateAfterPayment($order, (int)$row['pay_type'], (int)$payment->pay_time);
                    $order->paid_amount = round((float)$order->paid_amount + $amount, 2);
                    $order->pay_type = Order::PAY_WAY_OFFLINE;
                    ManualOrderService::recordSuccessfulPaymentFlow($order, $payment, $adminId);
                    StaffScheduleConfirmLetterService::markOutdatedByOrderId($orderId);
                    OrderNotificationService::notifyUserAndStaffOnPaymentSuccess($orderId, (int)$row['pay_type'], true);
                } elseif (
                    $order->isManualOrder()
                    && !$order->isCommercialOrder()
                    && (int)$order->user_id > 0
                    && round((float)$order->paid_amount, 2) <= 0
                ) {
                    $order->payment_channel = Order::PAYMENT_CHANNEL_ONLINE;
                    $order->pay_deadline_time = 0;
                } elseif ($order->isInFirstPendingPaymentStage()) {
                    Order::syncPendingPayDeadline($order, time(), false);
                }

                // 审核结果同步到订单凭证投影字段
                $order->pay_voucher = (string)$row['pay_voucher'];
                $order->pay_voucher_status = $approved ? Order::VOUCHER_STATUS_APPROVED : Order::VOUCHER_STATUS_REJECTED;
                $order->pay_voucher_audit_admin_id = $adminId;
                $order->pay_voucher_audit_time = time();
                $order->pay_voucher_audit_remark = mb_substr(trim($reason), 0, 500);
                $order->update_time = time();
                $order->save();

                $receiptUpdate = [
                    'status' => $approved ? 1 : 2, 'payment_id' => $paymentId, 'audit_admin_id' => $adminId,
                    'audit_time' => time(), 'reason' => mb_substr(trim($reason), 0, 500), 'update_time' => time(),
                ];
                if ($approved) {
                    $receiptUpdate['collection_owner'] = $resolvedCollectionOwner;
                }
                Db::name('order_receipt_request')->where('id', $receiptId)->update($receiptUpdate);
                OrderLog::addLog($orderId, OrderLog::OPERATOR_ADMIN, $adminId, 'receipt_audit',
                    $beforeStatus, (int)$order->order_status, ($approved ? '收款审核通过' : '收款审核驳回') . '：' . $reason);
                if ($submitRole === self::SUBMIT_ROLE_STAFF) {
                    $staffUserId = (int)Staff::where('id', $row['staff_id'])->value('user_id');
                    BusinessNotificationService::record([
                        'event' => 'order_receipt_audited', 'instance' => (string)$receiptId, 'user_id' => $staffUserId,
                        'audience' => 'staff', 'title' => $approved ? '收款审核通过' : '收款申请已驳回',
                        'content' => '订单' . $order->order_sn . '收款审核' . ($approved ? '通过。' : '未通过：' . $reason),
                        'target_type' => StationNotificationService::TARGET_STAFF_ORDER, 'target_id' => $orderId, 'business_type' => 'order', 'business_id' => $orderId,
                        'scene' => 'staff_order', 'page' => 'packages/pkg-staff/pages/order-detail/order-detail?id=' . $orderId,
                    ]);
                }
                return [
                    'status' => $approved ? 1 : 2,
                    'payment_id' => $paymentId,
                    'did_transition' => true,
                    'phase' => (int)$row['pay_type'],
                    'completed' => (int)$order->order_status === Order::STATUS_COMPLETED,
                    'submit_role' => $submitRole,
                ];
            });
            if ($approved && !empty($result['did_transition'])) {
                try {
                    OrderNotificationService::notifyUserAndStaffOnPaymentSuccess($orderId, (int)$result['phase']);
                    if (!empty($result['completed'])) {
                        Order::handleCompletedPostCommit($orderId);
                    }
                } catch (\Throwable $e) {
                    Log::error('收款审核提交后续处理失败：' . $e->getMessage());
                }
            }
            if (!$approved && !empty($result['did_transition']) && (int)($result['submit_role'] ?? 0) === self::SUBMIT_ROLE_USER) {
                try {
                    OrderNotificationService::notifyUserOnOfflineVoucherRejected($orderId);
                } catch (\Throwable $e) {
                    Log::error('线下凭证驳回通知发送失败：' . $e->getMessage());
                }
            }
            return ['status' => (int)$result['status'], 'payment_id' => (int)$result['payment_id']];
        } catch (\Throwable $e) {
            // 失败事务完全回滚，只在仍待审核时保留核实原因。
            Db::name('order_receipt_request')->where('id', $receiptId)->where('order_id', $orderId)->where('status', 0)
                ->update(['reason' => mb_substr($e->getMessage(), 0, 500), 'update_time' => time()]);
            throw $e;
        }
    }

    /**
     * @notes 解析幂等提交标识（兼容旧的服务人员 submit_key 归一化规则）
     * @param Order $order
     * @param array $params
     * @param int $submitRole
     * @param int $submitUserId
     * @param int $submitAdminId
     * @return string
     */
    protected static function resolveSubmitKey(
        Order $order,
        array $params,
        int $submitRole,
        int $submitUserId,
        int $submitAdminId
    ): string {
        $rawKey = trim((string)($params['submit_key'] ?? ''));
        if ($rawKey === '') {
            $ownerKey = $submitRole === self::SUBMIT_ROLE_ADMIN ? 'adm' . $submitAdminId : 'u' . $submitUserId;
            $rejectedCount = (int)Db::name('order_receipt_request')
                ->where('order_id', (int)$order->id)
                ->where('status', 2)
                ->count();
            $rawKey = 'auto_' . (int)$order->id . '_' . $ownerKey . '_r' . $rejectedCount . '_' . md5(json_encode([
                (int)($params['pay_type'] ?? 0),
                trim((string)($params['voucher'] ?? '')),
                (int)($params['collection_owner'] ?? 0),
            ], JSON_THROW_ON_ERROR));
        }
        $salt = $submitRole === self::SUBMIT_ROLE_ADMIN ? $submitAdminId : $submitUserId;

        return StaffManualOrderService::submitKey($salt, $rawKey);
    }

    /**
     * @notes 解析提交人日志操作者
     * @param int $submitRole
     * @param int $submitUserId
     * @param int $submitAdminId
     * @return array [operatorType, operatorId, label]
     */
    protected static function resolveSubmitOperator(int $submitRole, int $submitUserId, int $submitAdminId): array
    {
        if ($submitRole === self::SUBMIT_ROLE_USER) {
            return [OrderLog::OPERATOR_USER, $submitUserId, '客户'];
        }
        if ($submitRole === self::SUBMIT_ROLE_STAFF) {
            return [OrderLog::OPERATOR_STAFF, $submitUserId > 0 ? $submitUserId : $submitAdminId, '服务人员'];
        }

        return [OrderLog::OPERATOR_ADMIN, $submitAdminId, '管理员'];
    }

    /**
     * @notes 解析订单主服务项服务人员
     * @param int $orderId
     * @return int
     */
    protected static function resolveMainStaffId(int $orderId): int
    {
        if ($orderId <= 0) {
            return 0;
        }

        return (int)Db::name('order_item')
            ->where('order_id', $orderId)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->where('item_type', OrderItem::TYPE_SERVICE)
            ->order('id', 'asc')
            ->value('staff_id');
    }
}
