<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单支付适配逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\logic;

use app\common\enum\PayEnum;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment as OrderPayment;
use app\common\service\pay\WeChatPayService;
use app\common\service\ScheduleOccupancyService;
use think\facade\Db;

/**
 * 订单支付适配逻辑
 * Class OrderPayLogic
 * @package app\common\logic
 */
class OrderPayLogic extends BaseLogic
{
    /**
     * 订单在线收款仅使用微信小程序支付
     */
    private const SUPPORTED_PAY_WAYS = [
        PayEnum::WECHAT_PAY,
    ];

    /**
     * 微信支付商品描述最大长度
     */
    private const PAY_SUBJECT_MAX_LENGTH = 127;

    /**
     * @notes 同步处理已超时的待支付订单
     * @param Order $order
     * @return bool
     */
    private static function syncExpiredOrderIfNeeded(Order $order): bool
    {
        if (Order::syncExpiredAutoCancel($order)) {
            self::setError(Order::AUTO_CANCEL_MESSAGE);
            return true;
        }

        if (
            (int)$order->order_status === Order::STATUS_CANCELLED
            && (string)($order->cancel_reason ?? '') === Order::AUTO_CANCEL_REASON
        ) {
            self::setError(Order::AUTO_CANCEL_MESSAGE);
            return true;
        }

        return false;
    }

    /**
     * @notes 构造订单支付状态响应
     * @param Order $order
     * @param float $orderAmount
     * @param string $payWay
     * @param string $payStatus
     * @param string $payTime
     * @return array
     */
    private static function buildOrderStatusPayload(
        Order $order,
        float $orderAmount,
        string $payWay,
        string $payStatus,
        string $payTime = ''
    ): array {
        $paymentSummary = Order::getPaymentSummary($order);
        $payTimeoutSummary = Order::getPayTimeoutSummary($order);

        return array_merge($paymentSummary, $payTimeoutSummary, [
            'order_id' => (int)$order->id,
            'order_sn' => (string)$order->order_sn,
            'order_amount' => round($orderAmount, 2),
            'pay_way' => $payWay,
            'pay_status' => $payStatus,
            'pay_time' => $payTime,
            'order_status' => (int)$order->order_status,
            'order_status_desc' => $order->order_status_desc,
        ]);
    }

    /**
     * @notes 构造订单支付商品名
     * @param Order $order
     * @param array $payContext
     * @return string
     */
    private static function buildPaySubject(Order $order, array $payContext): string
    {
        $packageName = self::getOrderPrimaryPackageName((int)$order->id);
        $hasPackageName = $packageName !== '';
        $baseName = $hasPackageName ? $packageName : '婚庆服务订单';

        $suffix = match ((int)($payContext['pay_type'] ?? 0)) {
            OrderPayment::TYPE_DEPOSIT => '定金',
            OrderPayment::TYPE_BALANCE => '尾款',
            default => $hasPackageName ? '订单支付' : '支付',
        };

        return self::normalizePaySubject($baseName . $suffix);
    }

    /**
     * @notes 获取订单主服务套餐名
     * @param int $orderId
     * @return string
     */
    private static function getOrderPrimaryPackageName(int $orderId): string
    {
        $query = OrderItem::where('order_id', $orderId)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED);

        $item = (clone $query)
            ->where('item_type', OrderItem::TYPE_SERVICE)
            ->where('package_name', '<>', '')
            ->order('id', 'asc')
            ->find();

        if (!$item) {
            $item = (clone $query)
                ->where('package_name', '<>', '')
                ->order('id', 'asc')
                ->find();
        }

        return self::normalizePaySubject((string)($item->package_name ?? ''));
    }

    /**
     * @notes 规范化支付商品名
     * @param string $subject
     * @return string
     */
    private static function normalizePaySubject(string $subject): string
    {
        $normalized = preg_replace('/[[:cntrl:]]+/u', '', $subject);
        $subject = trim($normalized === null ? $subject : $normalized);
        $normalized = preg_replace('/\s+/u', ' ', $subject);
        $subject = trim($normalized === null ? $subject : $normalized);

        if ($subject === '') {
            return '';
        }

        if (function_exists('mb_substr')) {
            return mb_substr($subject, 0, self::PAY_SUBJECT_MAX_LENGTH);
        }

        return substr($subject, 0, self::PAY_SUBJECT_MAX_LENGTH);
    }

    /**
     * @notes 获取可支付订单
     * @param int $userId
     * @param int $orderId
     * @param bool $lock
     * @return Order|false
     */
    public static function getPayableOrder(int $userId, int $orderId, bool $lock = false)
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_pay']) {
            self::setError($access['allowed'] ? '当前身份暂无该订单的支付权限' : '订单不存在');
            return false;
        }

        $query = Order::where('id', $orderId);
        if ($lock) {
            $query->lock(true);
        }

        $order = $query->find();
        if (!$order) {
            self::setError('订单不存在');
            return false;
        }

        if (self::syncExpiredOrderIfNeeded($order)) {
            return false;
        }

        if ((int)$order->order_status !== Order::STATUS_PENDING_PAY) {
            self::setError('订单状态不允许支付');
            return false;
        }

        if ($order->isOfflineVoucherPending() || \app\common\service\OrderReceiptService::pending((int)$order->id)) {
            self::setError('线下支付凭证审核中，请等待审核结果');
            return false;
        }

        $payContext = self::getCurrentPayContext($order);
        if ($payContext === false) {
            return false;
        }

        if ($order->canAcceptOnlinePay()) {
            if ($order->getResolvedPaymentChannel() !== Order::PAYMENT_CHANNEL_ONLINE) {
                $order->payment_channel = Order::PAYMENT_CHANNEL_ONLINE;
                $order->update_time = time();
                $order->save();
            }
        } else {
            $order->applyOfflineCollectionPaymentChannelPolicy(true);
            if ($order->getResolvedPaymentChannel() === Order::PAYMENT_CHANNEL_OFFLINE) {
                self::setError('该订单需线下付款，请上传支付凭证或联系管理员确认收款');
                return false;
            }
        }

        // 付款前校验：任一服务人员当日已有其他已付款订单时，直接拒绝并给出明确提示
        try {
            ScheduleOccupancyService::assertOrderItemsFree((int)$order->id, '支付');
        } catch (\app\common\exception\ScheduleOccupancyException $e) {
            self::setError($e->getMessage());
            return false;
        }

        return $order;
    }

    /**
     * @notes 获取当前支付阶段
     * @param Order $order
     * @return array|false
     */
    public static function getCurrentPayContext(Order $order)
    {
        if ((float)$order->deposit_amount > 0) {
            if (!(int)$order->deposit_paid) {
                return [
                    'pay_type' => OrderPayment::TYPE_DEPOSIT,
                    'pay_amount' => round((float)$order->deposit_amount, 2),
                    'need_pay' => 'deposit',
                ];
            }

            if (!(int)$order->balance_paid) {
                return [
                    'pay_type' => OrderPayment::TYPE_BALANCE,
                    'pay_amount' => round((float)$order->balance_amount, 2),
                    'need_pay' => 'balance',
                ];
            }

            self::setError('订单已完成支付');
            return false;
        }

        if ((int)$order->pay_status === Order::PAY_STATUS_PAID) {
            self::setError('订单已支付');
            return false;
        }

        $payAmount = round(max((float)$order->pay_amount - (float)($order->paid_amount ?? 0), 0), 2);
        if ($payAmount <= 0) {
            self::setError('当前订单无需支付');
            return false;
        }

        return [
            'pay_type' => OrderPayment::TYPE_FULL,
            'pay_amount' => $payAmount,
            'need_pay' => 'full',
        ];
    }

    /**
     * @notes 获取统一支付订单信息
     * @param array $params
     * @return array|false
     */
    public static function getPayOrderInfo(array $params)
    {
        $order = self::getPayableOrder((int)$params['user_id'], (int)$params['order_id']);
        if ($order === false) {
            return false;
        }

        $payContext = self::getCurrentPayContext($order);
        if ($payContext === false) {
            return false;
        }

        $payTimeoutSummary = Order::getPayTimeoutSummary($order);
        $paySubject = self::buildPaySubject($order, $payContext);

        return [
            'id' => (int)$order->id,
            'user_id' => (int)$params['user_id'],
            'payer_user_id' => (int)$params['user_id'],
            'order_user_id' => (int)$order->user_id,
            'sn' => (string)$order->order_sn,
            'order_sn' => (string)$order->order_sn,
            'order_amount' => (float)$payContext['pay_amount'],
            'pay_type' => (int)$payContext['pay_type'],
            'need_pay' => (string)$payContext['need_pay'],
            'need_pay_amount' => (float)$payContext['pay_amount'],
            'need_pay_label' => match ((string) $payContext['need_pay']) {
                'deposit' => '支付定金',
                'balance' => '支付尾款',
                default => '立即支付',
            },
            'pay_subject' => $paySubject,
            'payment_mode' => (float)($order->deposit_amount ?? 0) > 0 ? 'deposit' : 'full',
            'total_amount' => round((float)($order->total_amount ?? $order->pay_amount), 2),
            'pay_amount' => round((float)($order->pay_amount ?? 0), 2),
            'paid_amount' => round((float)($order->paid_amount ?? 0), 2),
            'unpaid_amount' => round(max((float)($order->pay_amount ?? 0) - (float)($order->paid_amount ?? 0), 0), 2),
            'deposit_amount' => round((float)($order->deposit_amount ?? 0), 2),
            'balance_amount' => round((float)($order->balance_amount ?? 0), 2),
            'deposit_paid' => (int)($order->deposit_paid ?? 0),
            'balance_paid' => (int)($order->balance_paid ?? 0),
            'deposit_remark' => (string) Order::getDepositConfig()['deposit_remark'],
            'payment_channel' => $order->getResolvedPaymentChannel(),
            'payment_channel_desc' => Order::getPaymentChannelText($order->getResolvedPaymentChannel()),
            'offline_collection_enabled' => Order::isOfflineCollectionEnabled() ? 1 : 0,
            'offline_collection_available' => Order::shouldUseOfflineCollectionForState(
                $order->toArray() + [
                    'need_pay' => (string)($payContext['need_pay'] ?? ''),
                    'current_pay_stage' => (string)($payContext['need_pay'] ?? ''),
                ]
            ) ? 1 : 0,
            'offline_collection_contact' => Order::getOfflineCollectionContact(),
            'pay_deadline_time' => (int)$payTimeoutSummary['pay_deadline_time'],
            'pay_remain_seconds' => (int)$payTimeoutSummary['pay_remain_seconds'],
        ];
    }

    /**
     * @notes 过滤订单支付方式
     * @param array $payWays
     * @return array
     */
    public static function filterPayWays(array $payWays): array
    {
        return array_values(array_filter($payWays, static function (array $item) {
            return in_array((int)($item['pay_way'] ?? 0), self::SUPPORTED_PAY_WAYS, true);
        }));
    }

    /**
     * @notes 订单支付状态
     * @param array $params
     * @return array|false
     */
    public static function getPayStatus(array $params)
    {
        try {
            $userId = (int)$params['user_id'];
            $orderId = (int)$params['order_id'];
            $paymentSn = trim((string)($params['payment_sn'] ?? ''));
            $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
            if (!$access['allowed'] || !$access['can_view_order']) {
                throw new \Exception('订单不存在');
            }
            $query = OrderPayment::where('order_id', $orderId)
                ->where('pay_way', OrderPayment::WAY_WECHAT)->whereIn('pay_status', [OrderPayment::STATUS_PENDING, OrderPayment::STATUS_FAILED]);
            if ($paymentSn !== '') {
                $query->where('payment_sn', $paymentSn);
            }
            foreach ($query->order('id', 'desc')->limit(5)->select() as $pending) {
                WeChatPayService::reconcilePayment($pending);
            }

            if ($paymentSn !== '') {
                $payment = OrderPayment::where('payment_sn', $paymentSn)
                    ->where('order_id', $orderId)
                    ->find();
                if (!$payment) {
                    throw new \Exception('支付记录不存在');
                }

                $order = Order::where('id', (int)$payment->order_id)->find();
                if (!$order) {
                    throw new \Exception('订单不存在');
                }

                Order::syncExpiredAutoCancel($order);
                $payment = OrderPayment::where('payment_sn', $paymentSn)
                    ->where('order_id', $orderId)
                    ->find();
                if (!$payment) {
                    throw new \Exception('支付记录不存在');
                }
                $order = Order::where('id', (int)$payment->order_id)->find();
                if (!$order) {
                    throw new \Exception('订单不存在');
                }

                $exceptionPayload = OrderPayment::buildPaymentExceptionPayload($payment);

                return array_merge([
                    'pay_status' => (int)$payment->pay_status === OrderPayment::STATUS_PAID ? PayEnum::ISPAID : PayEnum::UNPAID,
                    'pay_way' => self::toCommonPayWay((int)$payment->pay_way),
                    'payment' => [
                        'payment_sn' => (string)$payment->payment_sn,
                        'pay_type' => (int)$payment->pay_type,
                        'pay_type_desc' => (string)$payment->pay_type_desc,
                        'pay_status' => (int)$payment->pay_status,
                        'pay_status_desc' => (string)$payment->pay_status_desc,
                        'pay_amount' => round((float)$payment->pay_amount, 2),
                        'pay_way' => self::toCommonPayWay((int)$payment->pay_way),
                        'pay_way_desc' => (string)$payment->pay_way_desc,
                        'pay_time' => empty($payment->pay_time) ? '' : date('Y-m-d H:i:s', (int)$payment->pay_time),
                    ] + $exceptionPayload,
                    'order' => self::buildOrderStatusPayload(
                        $order,
                        (float)$payment->pay_amount,
                        $payment->pay_way_desc,
                        $payment->pay_status_desc,
                        empty($payment->pay_time) ? '' : date('Y-m-d H:i:s', (int)$payment->pay_time)
                    ) + $exceptionPayload,
                ], $exceptionPayload);
            }

            $order = Order::where('id', $orderId)->find();
            if (!$order) {
                throw new \Exception('订单不存在');
            }

            Order::syncExpiredAutoCancel($order);
            $order = Order::where('id', $orderId)->find();
            if (!$order) {
                throw new \Exception('订单不存在');
            }

            $isPaid = (int)$order->pay_status === Order::PAY_STATUS_PAID
                || ((int)$order->order_status === Order::STATUS_PENDING_SERVICE && (int)($order->deposit_paid ?? 0) === 1);

            return [
                'pay_status' => $isPaid ? PayEnum::ISPAID : PayEnum::UNPAID,
                'pay_way' => self::toCommonPayWay((int)$order->pay_type),
                'order' => self::buildOrderStatusPayload(
                    $order,
                    (float)$order->pay_amount,
                    $order->pay_type_desc,
                    $order->pay_status_desc,
                    empty($order->pay_time) ? '' : date('Y-m-d H:i:s', (int)$order->pay_time)
                ),
            ];
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 订单统一支付
     * @param int $payWay
     * @param array $order
     * @param int $terminal
     * @param string $redirectUrl
     * @return array|false
     */
    public static function pay(int $payWay, array $order, int $terminal, string $redirectUrl)
    {
        if (!in_array($payWay, self::SUPPORTED_PAY_WAYS, true)) {
            self::setError('当前订单暂不支持该支付方式');
            return false;
        }

        return self::wechatPay($order, $terminal, $redirectUrl);
    }

    /**
     * @notes 微信支付
     * @param array $orderData
     * @param int $terminal
     * @param string $redirectUrl
     * @return array|false
     */
    private static function wechatPay(array $orderData, int $terminal, string $redirectUrl)
    {
        $payment = null;
        $payAmount = 0;

        $payerUserId = (int)($orderData['payer_user_id'] ?? $orderData['user_id'] ?? 0);
        Db::startTrans();
        try {
            $order = self::getPayableOrder($payerUserId, (int)$orderData['id'], true);
            if ($order === false) {
                throw new \Exception(self::getError());
            }

            $payContext = self::getCurrentPayContext($order);
            if ($payContext === false) {
                throw new \Exception(self::getError());
            }

            $payAmount = (float)$payContext['pay_amount'];
            $paySubject = self::buildPaySubject($order, $payContext);
            $isBalancePayment = (int)$payContext['pay_type'] === OrderPayment::TYPE_BALANCE;
            $expireTime = $isBalancePayment
                ? 0
                : (int)($order->pay_deadline_time ?? 0);
            $payment = OrderPayment::createPayment(
                (int)$order->id,
                (string)$order->order_sn,
                $payerUserId,
                (int)$payContext['pay_type'],
                OrderPayment::WAY_WECHAT,
                $payAmount,
                30,
                $expireTime > 0 ? $expireTime : 0
            );

            $order->pay_type = Order::PAY_WAY_WECHAT;
            $order->update_time = time();
            $order->save();

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }

        $payload = [
            'id' => (int)$orderData['id'],
            'user_id' => $payerUserId,
            'sn' => (string)$payment->payment_sn,
            'pay_sn' => (string)$payment->payment_sn,
            'payment_sn' => (string)$payment->payment_sn,
            'order_sn' => (string)$orderData['order_sn'],
            'order_amount' => $payAmount,
            'pay_subject' => $paySubject,
            'redirect_url' => $redirectUrl,
            'pay_deadline_time' => $isBalancePayment
                ? 0
                : (int)($orderData['pay_deadline_time'] ?? 0),
        ];

        $payService = new WeChatPayService($terminal, $payerUserId);
        $result = $payService->pay('order', $payload);
        if ($result === false) {
            OrderPayment::update([
                'id' => $payment->id,
                'remark' => '预下单结果未确认，请查询支付结果后重试',
                'update_time' => time(),
            ]);
            self::setError($payService->getError());
            return false;
        }

        $result['payment_sn'] = $payment->payment_sn;
        return $result;
    }



    /**
     * @notes 将订单支付方式转换为通用支付方式
     * @param int $payWay
     * @return int
     */
    public static function toCommonPayWay(int $payWay): int
    {
        return match ($payWay) {
            Order::PAY_WAY_WECHAT, OrderPayment::WAY_WECHAT => PayEnum::WECHAT_PAY,
            default => 0,
        };
    }
}
