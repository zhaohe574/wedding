<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 活动报名服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\PayEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\model\dynamic\ActivityPayment;
use app\common\model\dynamic\ActivityRefund;
use app\common\model\dynamic\ActivityRegistration;
use app\common\model\dynamic\ActivityTicket;
use app\common\model\dynamic\Dynamic;
use app\common\model\financial\FinancialFlow;
use app\common\model\user\User;
use app\common\service\pay\WeChatPayService;
use app\common\service\MoneyService;
use think\facade\Db;
use think\facade\Log;

/**
 * 活动报名服务
 */
class ActivityRegistrationService
{
    const PAY_FROM = 'activity_registration';
    const DEFAULT_PAY_EXPIRE_MINUTES = 30;
    protected static string $error = '';

    public static function getError(): string
    {
        return self::$error;
    }

    /**
     * @notes 批量释放已超时的活动报名待支付记录
     */
    public static function expirePendingRegistrations(int $limit = 200): array
    {
        $limit = min(max($limit, 1), 1000);
        $now = time();

        $paymentRegistrationIds = ActivityPayment::where('pay_status', ActivityPayment::STATUS_PENDING)
            ->where('expire_time', '>', 0)
            ->where('expire_time', '<=', $now)
            ->limit($limit)
            ->column('registration_id');

        $remainingLimit = max($limit - count($paymentRegistrationIds), 0);
        $fallbackRegistrationIds = [];
        if ($remainingLimit > 0) {
            $fallbackDeadline = $now - self::DEFAULT_PAY_EXPIRE_MINUTES * 60;
            $fallbackQuery = ActivityRegistration::where('registration_status', ActivityRegistration::STATUS_PENDING_PAY)
                ->where('pay_status', ActivityRegistration::PAY_STATUS_UNPAID)
                ->where('create_time', '<=', $fallbackDeadline);
            $excludedRegistrationIds = array_filter(array_map('intval', $paymentRegistrationIds));
            if (!empty($excludedRegistrationIds)) {
                $fallbackQuery->whereNotIn('id', $excludedRegistrationIds);
            }
            $fallbackRegistrationIds = $fallbackQuery->limit($remainingLimit)->column('id');
        }

        $registrationIds = array_values(array_unique(array_filter(array_map('intval', array_merge(
            $paymentRegistrationIds,
            $fallbackRegistrationIds
        )))));

        $expired = 0;
        $failed = 0;
        foreach ($registrationIds as $registrationId) {
            if (self::syncPendingRegistrationExpired($registrationId)) {
                $expired++;
            } else {
                $failed++;
            }
        }

        return [
            'scanned' => count($registrationIds),
            'expired' => $expired,
            'failed' => $failed,
        ];
    }

    protected static function setError(string $error): void
    {
        self::$error = $error;
    }

    /**
     * @notes 获取活动报名展示摘要
     */
    public static function buildActivitySummary(array $dynamic, int $userId = 0): array
    {
        $activityId = (int)($dynamic['id'] ?? 0);
        if ($activityId <= 0 || (int)($dynamic['dynamic_type'] ?? 0) !== Dynamic::TYPE_ACTIVITY) {
            return [
                'activity_enabled' => 0,
                'activity_status_text' => '',
                'tickets' => [],
            ];
        }

        $userRegistration = $userId > 0 ? self::getUserRegistration($activityId, $userId) : null;
        if ($userRegistration && (int)$userRegistration->registration_status === ActivityRegistration::STATUS_PENDING_PAY) {
            self::syncPendingRegistrationExpired((int)$userRegistration->id);
            $userRegistration = self::getUserRegistration($activityId, $userId);
            $dynamic = Dynamic::where('id', $activityId)->findOrEmpty()->getData();
        }

        $tickets = self::getTicketOptions($activityId, true);
        $minPrice = null;
        $hasFree = false;
        $fallbackMinPrice = null;
        $fallbackHasFree = false;
        $ticketRemaining = 0;
        foreach ($tickets as $ticket) {
            $price = round((float)($ticket['price'] ?? 0), 2);
            $remaining = max((int)($ticket['remaining_count'] ?? 0), 0);
            $ticketRemaining += $remaining;
            if ($price <= 0) {
                $fallbackHasFree = true;
            }
            if ($fallbackMinPrice === null || $price < $fallbackMinPrice) {
                $fallbackMinPrice = $price;
            }
            if ((int)($ticket['can_buy'] ?? 0) === 1 && $remaining > 0) {
                if ($minPrice === null || $price < $minPrice) {
                    $minPrice = $price;
                }
                if ($price <= 0) {
                    $hasFree = true;
                }
            }
        }
        if ($minPrice === null) {
            $minPrice = $fallbackMinPrice;
            $hasFree = $fallbackHasFree;
        }

        // 总名额不再单独配置：全部票种库存之和（含停用票的历史名额）
        $totalQuota = self::getTotalQuotaByDynamicId($activityId);
        $registeredCount = (int)($dynamic['activity_registered_count'] ?? 0);
        $quotaRemaining = max($totalQuota - $registeredCount, 0);
        $totalRemaining = min($quotaRemaining, $ticketRemaining);
        [$canRegister, $reason] = self::checkActivityAvailable($dynamic, $tickets);

        return [
            'activity_enabled' => 1,
            'activity_start_time' => (int)($dynamic['activity_start_time'] ?? 0),
            'activity_end_time' => (int)($dynamic['activity_end_time'] ?? 0),
            'activity_signup_deadline' => (int)($dynamic['activity_signup_deadline'] ?? 0),
            'activity_signup_enabled' => (int)($dynamic['activity_signup_enabled'] ?? 0),
            'activity_total_quota' => $totalQuota,
            'activity_registered_count' => $registeredCount,
            'activity_remaining_count' => max($totalRemaining, 0),
            'activity_price_label' => self::buildPriceLabel($hasFree, $minPrice),
            'activity_can_register' => $canRegister ? 1 : 0,
            'activity_disabled_reason' => $reason,
            'activity_registration_status' => $userRegistration
                ? (int)$userRegistration->registration_status
                : -1,
            'activity_registration_status_text' => $userRegistration
                ? ActivityRegistration::getStatusText((int)$userRegistration->registration_status)
                : '未报名',
            'activity_registration_id' => $userRegistration ? (int)$userRegistration->id : 0,
            'activity_has_registered' => $userRegistration ? 1 : 0,
            'tickets' => $tickets,
        ];
    }

    /**
     * @notes 单个活动的总名额 = 全部票种库存之和（含停用票种，停用票仍占用历史名额）
     */
    public static function getTotalQuotaByDynamicId(int $dynamicId): int
    {
        return (int)ActivityTicket::where('dynamic_id', $dynamicId)->sum('stock');
    }

    /**
     * @notes 批量汇总各活动总名额，供后台列表展示（避免逐行查询）
     * @param array<int> $dynamicIds
     * @return array<int, int>
     */
    public static function getTotalQuotaMap(array $dynamicIds): array
    {
        if (empty($dynamicIds)) {
            return [];
        }
        $rows = ActivityTicket::whereIn('dynamic_id', $dynamicIds)
            ->field(['dynamic_id', 'stock'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $id = (int)$row['dynamic_id'];
            $map[$id] = ($map[$id] ?? 0) + max((int)$row['stock'], 0);
        }
        return $map;
    }

    /**
     * @notes 保存活动票种
     */
    public static function saveTickets(int $dynamicId, array $tickets): void
    {
        $now = time();
        $existingTickets = ActivityTicket::where('dynamic_id', $dynamicId)->select();
        $existingIds = [];
        foreach ($existingTickets as $existingTicket) {
            $existingIds[] = (int)$existingTicket->id;
        }

        $submittedIds = [];
        $sort = 1;
        foreach ($tickets as $ticket) {
            $name = trim((string)($ticket['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $price = round((float)($ticket['price'] ?? 0), 2);
            $stock = (int)($ticket['stock'] ?? 0);
            if ($stock < 1) {
                throw new \InvalidArgumentException('票种库存必须大于等于 1');
            }
            $saleStartTime = max(0, (int)($ticket['sale_start_time'] ?? 0));
            $saleEndTime = max(0, (int)($ticket['sale_end_time'] ?? 0));
            $ticketId = (int)($ticket['id'] ?? 0);
            $status = (int)($ticket['status'] ?? ActivityTicket::STATUS_ENABLED) === ActivityTicket::STATUS_DISABLED
                ? ActivityTicket::STATUS_DISABLED
                : ActivityTicket::STATUS_ENABLED;
            $ticketData = [
                'dynamic_id' => $dynamicId,
                'name' => mb_substr($name, 0, 80),
                'price' => $price,
                'stock' => $stock,
                'sale_start_time' => $saleStartTime,
                'sale_end_time' => $saleEndTime,
                'status' => $status,
                'sort' => (int)($ticket['sort'] ?? $sort),
                'update_time' => $now,
            ];

            if ($ticketId > 0 && in_array($ticketId, $existingIds, true)) {
                /** @var ActivityTicket|null $ticketModel */
                $ticketModel = ActivityTicket::where('dynamic_id', $dynamicId)
                    ->where('id', $ticketId)
                    ->find();
                if ($ticketModel) {
                    // 常规校验：库存不能小于已报名人数，否则剩余票量为负
                    if ($stock < (int)$ticketModel->sold_count) {
                        throw new \InvalidArgumentException('票种库存不能小于已报名人数');
                    }
                    $registrationCount = ActivityRegistration::where('ticket_id', $ticketId)->count();
                    if ($registrationCount > 0) {
                        $oldName = (string)$ticketModel->name;
                        $oldPrice = round((float)$ticketModel->price, 2);
                        if ($oldName !== mb_substr($name, 0, 80) || abs($oldPrice - $price) >= 0.01) {
                            throw new \InvalidArgumentException('已有报名的票种不能修改名称或价格，请新增票种并停用旧票种');
                        }
                    }
                    $ticketModel->save($ticketData);
                    $submittedIds[] = $ticketId;
                    $sort++;
                    continue;
                }
            }

            $ticketData['sold_count'] = 0;
            $ticketData['create_time'] = $now;
            ActivityTicket::create($ticketData);
            $sort++;
        }

        $removedIds = array_values(array_diff($existingIds, $submittedIds));
        foreach ($removedIds as $removedId) {
            $registrationCount = ActivityRegistration::where('ticket_id', $removedId)->count();
            if ($registrationCount > 0) {
                ActivityTicket::where('id', $removedId)->update([
                    'status' => ActivityTicket::STATUS_DISABLED,
                    'update_time' => $now,
                ]);
                continue;
            }
            ActivityTicket::where('id', $removedId)->delete();
        }

        // 总名额是派生值：票种保存后立即回写，保证 DB/接口/后台列表同一口径
        Dynamic::where('id', $dynamicId)->update([
            'activity_total_quota' => self::getTotalQuotaByDynamicId($dynamicId),
            'update_time' => $now,
        ]);
    }

    /**
     * @notes 获取票种列表
     */
    public static function getTicketOptions(int $dynamicId, bool $enabledOnly = false): array
    {
        $query = ActivityTicket::where('dynamic_id', $dynamicId);
        if ($enabledOnly) {
            $query->where('status', ActivityTicket::STATUS_ENABLED);
        }
        $tickets = $query->order(['sort' => 'asc', 'id' => 'asc'])->select()->toArray();
        foreach ($tickets as &$ticket) {
            $stock = max((int)$ticket['stock'], 0);
            $ticket['remaining_count'] = max($stock - (int)$ticket['sold_count'], 0);
            $ticket['price_label'] = round((float)$ticket['price'], 2) <= 0
                ? '免费'
                : '¥' . number_format((float)$ticket['price'], 2, '.', '');
            [$canBuy, $buyReason] = self::checkTicketBuyable($ticket);
            $ticket['can_buy'] = $canBuy ? 1 : 0;
            $ticket['buy_disabled_reason'] = $buyReason;
            $ticket['sale_time_text'] = self::buildTicketSaleTimeText($ticket);
        }
        unset($ticket);
        return $tickets;
    }

    /**
     * @notes 提交报名
     */
    public static function register(int $dynamicId, int $ticketId, int $userId, array $params): array
    {
        Db::startTrans();
        try {
            /** @var Dynamic|null $dynamic */
            $dynamic = Dynamic::where('id', $dynamicId)->lock(true)->find();
            if (!$dynamic || (int)$dynamic->dynamic_type !== Dynamic::TYPE_ACTIVITY) {
                Db::rollback();
                return [false, '活动不存在', []];
            }

            $dynamicData = $dynamic->getData();
            $existing = self::getUserRegistration($dynamicId, $userId, true);
            if ($existing) {
                if (self::isPendingRegistrationExpired($existing)) {
                    ActivityPayment::where('registration_id', (int)$existing->id)
                        ->where('pay_status', ActivityPayment::STATUS_PENDING)
                        ->update([
                            'pay_status' => ActivityPayment::STATUS_FAILED,
                            'update_time' => time(),
                        ]);
                    $existing->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
                    self::releaseRegistrationQuota($existing, false);
                    $dynamicData['activity_registered_count'] = max((int)($dynamicData['activity_registered_count'] ?? 0) - 1, 0);
                    $dynamic->activity_registered_count = $dynamicData['activity_registered_count'];
                } else {
                    Db::rollback();
                    return [false, '你已提交过该活动报名', ['registration_id' => (int)$existing->id]];
                }
            }

            $ticketsSnapshot = self::getTicketOptions($dynamicId, true);
            [$available, $reason] = self::checkActivityAvailable($dynamicData, $ticketsSnapshot);
            if (!$available) {
                Db::rollback();
                return [false, $reason, []];
            }

            /** @var ActivityTicket|null $ticket */
            $ticket = ActivityTicket::where('id', $ticketId)
                ->where('dynamic_id', $dynamicId)
                ->where('status', ActivityTicket::STATUS_ENABLED)
                ->lock(true)
                ->find();
            if (!$ticket) {
                Db::rollback();
                return [false, '票种不存在或已停用', []];
            }

            // 常规库存校验：库存必须大于等于 1，且已售数量不能达到库存
            $stock = (int)$ticket->stock;
            if ($stock < 1 || (int)$ticket->sold_count >= $stock) {
                Db::rollback();
                return [false, '该票种已售罄', []];
            }
            [$ticketCanBuy, $ticketReason] = self::checkTicketBuyable($ticket->getData());
            if (!$ticketCanBuy) {
                Db::rollback();
                return [false, $ticketReason ?: '该票种暂不可购买', []];
            }

            $totalQuota = self::getTotalQuotaByDynamicId($dynamicId);
            if ($totalQuota > 0 && (int)($dynamicData['activity_registered_count'] ?? 0) >= $totalQuota) {
                Db::rollback();
                return [false, '活动名额已满', []];
            }

            $price = round((float)$ticket->price, 2);
            $now = time();
            $registration = ActivityRegistration::create([
                'dynamic_id' => $dynamicId,
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'contact_name' => mb_substr(trim((string)($params['contact_name'] ?? '')), 0, 50),
                'contact_mobile' => mb_substr(trim((string)($params['contact_mobile'] ?? '')), 0, 30),
                'remark' => mb_substr(trim((string)($params['remark'] ?? '')), 0, 255),
                'quantity' => 1,
                'ticket_name' => (string)$ticket->name,
                'ticket_price' => $price,
                'pay_amount' => $price,
                'checkin_code' => $price <= 0 ? self::generateUniqueCheckinCode() : '',
                'checkin_status' => ActivityRegistration::CHECKIN_STATUS_PENDING,
                'registration_status' => $price <= 0
                    ? ActivityRegistration::STATUS_REGISTERED
                    : ActivityRegistration::STATUS_PENDING_PAY,
                'pay_status' => $price <= 0
                    ? ActivityRegistration::PAY_STATUS_PAID
                    : ActivityRegistration::PAY_STATUS_UNPAID,
                'cancel_status' => ActivityRegistration::CANCEL_STATUS_NONE,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            // 待支付报名也占用库存，避免超卖；取消或退款完成后释放。
            $ticket->sold_count = (int)$ticket->sold_count + 1;
            $ticket->update_time = $now;
            $ticket->save();

            $dynamic->activity_registered_count = (int)($dynamicData['activity_registered_count'] ?? 0) + 1;
            $dynamic->update_time = $now;
            $dynamic->save();

            self::notifyRegistration($registration, $price <= 0 ? '活动报名成功' : '活动报名待付款', 'activity_registered');
            Db::commit();
            return [true, $price <= 0 ? '报名成功' : '报名已提交，请完成支付', [
                'registration_id' => (int)$registration->id,
                'need_pay' => $price > 0 ? 1 : 0,
            ]];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '报名失败：' . $e->getMessage(), []];
        }
    }

    /**
     * @notes 获取报名支付方式数据
     */
    public static function getPayWay(int $registrationId, int $userId, int $terminal): array|false
    {
        self::setError('');
        $registration = self::findUserRegistration($registrationId, $userId);
        if (!$registration) {
            self::setError('报名记录不存在');
            return false;
        }
        if (self::syncPendingRegistrationExpired($registrationId)) {
            self::setError('报名支付已超时，请重新报名');
            return false;
        }
        if ((int)$registration->registration_status !== ActivityRegistration::STATUS_PENDING_PAY) {
            self::setError('报名记录不可支付');
            return false;
        }

        $payWays = \app\common\model\pay\PayWay::alias('pw')
            ->join('dev_pay_config dp', 'pw.pay_config_id = dp.id')
            ->where(['pw.scene' => $terminal, 'pw.status' => 1])
            ->where('dp.pay_way', PayEnum::WECHAT_PAY)
            ->field('dp.id,dp.name,dp.pay_way,dp.icon,dp.sort,dp.remark,pw.is_default')
            ->order('pw.is_default desc,dp.sort desc,id asc')
            ->select()
            ->toArray();

        foreach ($payWays as &$item) {
            $item['extra'] = '微信支付';
        }
        unset($item);

        if (empty($payWays)) {
            self::setError('当前终端暂未开启可用支付方式');
            return false;
        }

        $payDeadlineTime = self::getPendingPayDeadline($registration);

        return [
            'lists' => $payWays,
            'order_amount' => round((float)$registration->pay_amount, 2),
            'pay_deadline_time' => $payDeadlineTime,
            'pay_remain_seconds' => max($payDeadlineTime - time(), 0),
            'total_amount' => round((float)$registration->pay_amount, 2),
            'pay_amount' => round((float)$registration->pay_amount, 2),
            'paid_amount' => 0,
            'unpaid_amount' => round((float)$registration->pay_amount, 2),
            'need_pay_amount' => round((float)$registration->pay_amount, 2),
            'need_pay_label' => '支付报名费',
            'pay_subject' => '活动报名：' . (string)$registration->ticket_name,
            'payment_mode' => 'activity',
            'payment_channel' => 1,
        ];
    }

    /**
     * @notes 发起活动报名支付
     */
    public static function prepay(int $registrationId, int $userId, int $payWay, int $terminal, string $redirectUrl = ''): array|false
    {
        if ($payWay !== PayEnum::WECHAT_PAY || $terminal !== UserTerminalEnum::WECHAT_MMP) {
            self::setError('活动报名仅支持微信小程序支付');
            return false;
        }
        self::setError('');
        Db::startTrans();
        try {
            $registration = ActivityRegistration::where('id', $registrationId)
                ->where('user_id', $userId)
                ->lock(true)
                ->find();
            if (!$registration) {
                Db::rollback();
                return false;
            }
            if (self::isPendingRegistrationExpired($registration)) {
                ActivityPayment::where('registration_id', $registrationId)
                    ->where('pay_status', ActivityPayment::STATUS_PENDING)
                    ->update([
                        'pay_status' => ActivityPayment::STATUS_FAILED,
                        'update_time' => time(),
                    ]);
                $registration->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
                self::releaseRegistrationQuota($registration, false);
                Db::commit();
                return false;
            }
            if ((int)$registration->registration_status !== ActivityRegistration::STATUS_PENDING_PAY) {
                Db::rollback();
                return false;
            }
            if ((float)$registration->pay_amount <= 0) {
                Db::rollback();
                return false;
            }

            $payment = ActivityPayment::where('registration_id', $registrationId)
                ->where('pay_status', ActivityPayment::STATUS_PENDING)->where('closed_time', 0)
                ->lock(true)->order('id', 'desc')->find();
            if (!$payment) {
                $payment = ActivityPayment::create([
                'payment_sn' => ActivityPayment::generatePaymentSn(),
                'registration_id' => $registrationId,
                'dynamic_id' => (int)$registration->dynamic_id,
                'ticket_id' => (int)$registration->ticket_id,
                'user_id' => $userId,
                'pay_way' => $payWay,
                'pay_terminal' => $terminal,
                'pay_amount' => round((float)$registration->pay_amount, 2),
                'pay_status' => ActivityPayment::STATUS_PENDING,
                'expire_time' => self::getPendingPayDeadline($registration),
                'create_time' => time(),
                'update_time' => time(),
                ]);
            }
            self::notifyRegistration($registration, '活动报名付款成功', 'activity_paid');

            Db::commit();

            $order = [
                'id' => (int)$registration->id,
                'sn' => (string)$payment->payment_sn,
                'pay_sn' => (string)$payment->payment_sn,
                'payment_sn' => (string)$payment->payment_sn,
                'user_id' => $userId,
                'order_amount' => round((float)$payment->pay_amount, 2),
                'pay_subject' => '活动报名：' . (string)$registration->ticket_name,
                'redirect_url' => MiniappPagePathService::normalize((string) ($redirectUrl ?: '/packages/pkg-user/pages/activity/activity'), true),
                'pay_deadline_time' => (int)$payment->expire_time,
            ];

            $service = new WeChatPayService($terminal, $userId);
            $result = $service->pay(self::PAY_FROM, $order);

            if ($result === false) {
                self::setError($service && method_exists($service, 'getError') ? (string)$service->getError() : '发起支付失败');
                return false;
            }

            $result['payment_sn'] = (string)$payment->payment_sn;
            $result['registration_id'] = (int)$registration->id;
            return $result;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            Log::write('活动报名预支付失败：' . $e->getMessage());
            return false;
        }
    }

    /**
     * @notes 支付成功回调
     */
    public static function paySuccess(string $paymentSn, string $transactionId, array $callbackData = []): array
    {
        Db::startTrans();
        try {
            /** @var ActivityPayment|null $payment */
            $payment = ActivityPayment::where('payment_sn', $paymentSn)->lock(true)->find();
            if (!$payment) {
                Db::rollback();
                return [false, '支付记录不存在', []];
            }

            $error = self::validatePaidCallback($payment, $callbackData, $transactionId);
            if ($error !== '') {
                throw new \RuntimeException($error);
            }
            if (in_array((int)$payment->pay_status, [
                ActivityPayment::STATUS_PAID, ActivityPayment::STATUS_EXCEPTION, ActivityPayment::STATUS_REFUNDED,
            ], true)) {
                Db::commit();
                return [true, '已处理', ['registration_id' => (int)$payment->registration_id]];
            }

            if (!in_array((int)$payment->pay_status, [ActivityPayment::STATUS_PENDING, ActivityPayment::STATUS_FAILED], true)) {
                Db::rollback();
                return [false, '支付记录状态不允许处理回调', []];
            }

            $duplicateError = self::validateUniqueTransactionId($payment, $transactionId);
            if ($duplicateError !== '') {
                Db::rollback();
                return [false, $duplicateError, []];
            }

            /** @var ActivityRegistration|null $registration */
            $registration = ActivityRegistration::where('id', (int)$payment->registration_id)->lock(true)->find();
            if (!$registration) {
                Db::rollback();
                return [false, '报名记录不存在', []];
            }

            if (self::shouldTreatAsExceptionalPayment($registration, $payment)) {
                $refund = self::recordExceptionalPaidPayment($payment, $registration, $transactionId, $callbackData);
                Db::commit();
                return [true, '报名已失效，支付已登记为异常并进入退款处理', [
                    'registration_id' => (int)$registration->id,
                    'payment_id' => (int)$payment->id,
                    'refund_id' => (int)$refund->id,
                ]];
            }

            $payment->pay_status = ActivityPayment::STATUS_PAID;
            $payment->transaction_id = trim($transactionId) !== '' ? $transactionId : null;
            $payment->pay_time = time();
            $payment->callback_time = time();
            $payment->callback_data = json_encode($callbackData, JSON_UNESCAPED_UNICODE);
            $payment->update_time = time();
            $payment->save();

            $registration->payment_sn = (string)$payment->payment_sn;
            $registration->pay_status = ActivityRegistration::PAY_STATUS_PAID;
            $registration->pay_time = time();
            $registration->update_time = time();

            if ((int)$registration->cancel_status === ActivityRegistration::CANCEL_STATUS_PENDING
                || (int)$registration->registration_status === ActivityRegistration::STATUS_CANCEL_APPLY
            ) {
                ActivityRefund::where('registration_id', (int)$registration->id)
                    ->where('refund_status', ActivityRefund::STATUS_PENDING)
                    ->where('payment_id', 0)
                    ->update([
                        'payment_id' => (int)$payment->id,
                        'refund_amount' => round((float)$payment->pay_amount, 2),
                        'update_time' => time(),
                    ]);
            } elseif ((int)$registration->registration_status === ActivityRegistration::STATUS_PENDING_PAY) {
                $registration->registration_status = ActivityRegistration::STATUS_REGISTERED;
                if (trim((string)$registration->checkin_code) === '') {
                    $registration->checkin_code = self::generateUniqueCheckinCode();
                }
            }
            $registration->save();

            self::recordPaymentFlow($payment);

            Db::commit();
            return [true, '支付成功', ['registration_id' => (int)$registration->id]];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, $e->getMessage(), []];
        }
    }

    protected static function shouldTreatAsExceptionalPayment(ActivityRegistration $registration, ActivityPayment $payment): bool
    {
        if ((int)$registration->pay_status === ActivityRegistration::PAY_STATUS_PAID
            && (string)$registration->payment_sn !== (string)$payment->payment_sn) {
            return true;
        }
        if ((int)$registration->registration_status !== ActivityRegistration::STATUS_PENDING_PAY) {
            return !in_array((int)$registration->registration_status, [
                ActivityRegistration::STATUS_REGISTERED,
                ActivityRegistration::STATUS_CANCEL_APPLY,
            ], true);
        }

        $expireTime = (int)($payment->expire_time ?? 0);
        return $expireTime > 0 && $expireTime <= time();
    }

    protected static function recordExceptionalPaidPayment(
        ActivityPayment $payment,
        ActivityRegistration $registration,
        string $transactionId,
        array $callbackData
    ): ActivityRefund {
        $now = time();
        $payment->pay_status = ActivityPayment::STATUS_EXCEPTION;
        $payment->transaction_id = trim($transactionId) !== '' ? $transactionId : null;
        $payment->pay_time = $now;
        $payment->callback_time = $now;
        $payment->callback_data = json_encode($callbackData, JSON_UNESCAPED_UNICODE);
        $payment->update_time = $now;
        $payment->save();

        // 异常实收只归属原付款流水，不覆盖仍然有效的报名。
        if ((int)$registration->registration_status === ActivityRegistration::STATUS_PENDING_PAY) {
            self::releaseRegistrationQuota($registration, false);
        }

        $refund = ActivityRefund::where('payment_id', (int)$payment->id)
            ->whereIn('refund_status', [
                ActivityRefund::STATUS_PENDING,
                ActivityRefund::STATUS_APPROVED,
                ActivityRefund::STATUS_PROCESSING,
            ])
            ->lock(true)
            ->find();

        if (!$refund) {
            $refund = ActivityRefund::create([
                'refund_sn' => ActivityRefund::generateRefundSn(),
                'registration_id' => (int)$registration->id,
                'payment_id' => (int)$payment->id,
                'dynamic_id' => (int)$registration->dynamic_id,
                'ticket_id' => (int)$registration->ticket_id,
                'user_id' => (int)$registration->user_id,
                'refund_amount' => round((float)$payment->pay_amount, 2),
                'actual_refund_amount' => 0,
                'refund_status' => ActivityRefund::STATUS_APPROVED,
                'is_compensation' => 1,
                'refund_reason' => '报名失效或重复付款，系统登记实收并原路退款',
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }

        self::recordPaymentFlow($payment);
        Log::write(sprintf(
            '活动报名异常支付：payment_sn=%s registration_id=%d refund_id=%d',
            (string)$payment->payment_sn,
            (int)$registration->id,
            (int)$refund->id
        ));

        return $refund;
    }

    public static function getPayStatus(int $registrationId, int $userId, string $paymentSn = ''): array|false
    {
        $registration = self::findUserRegistration($registrationId, $userId);
        if (!$registration) {
            return false;
        }
        if (self::syncPendingRegistrationExpired($registrationId)) {
            $registration = self::findUserRegistration($registrationId, $userId);
            if (!$registration) {
                return false;
            }
        }
        $query = ActivityPayment::where('registration_id', $registrationId);
        if ($paymentSn !== '') {
            $query->where('payment_sn', $paymentSn);
        }
        $payment = $query->order('id', 'desc')->find();
        if ($payment) {
            WeChatPayService::reconcilePayment($payment);
            $payment = ActivityPayment::find((int)$payment->id);
            $registration = self::findUserRegistration($registrationId, $userId);
        }
        $payDeadlineTime = $payment ? (int)($payment->expire_time ?? 0) : 0;
        $payRemainSeconds = $payDeadlineTime > 0 ? max($payDeadlineTime - time(), 0) : 0;

        return [
            'pay_status' => (int)$registration->pay_status,
            'order' => [
                'id' => (int)$registration->id,
                'order_status' => 0,
                'pay_deadline_time' => $payDeadlineTime,
                'pay_remain_seconds' => $payRemainSeconds,
            ],
            'registration' => self::formatRegistration($registration),
            'payment' => $payment ? self::formatPayment($payment) : null,
        ];
    }

    /**
     * @notes 用户提交取消申请
     */
    public static function applyCancel(int $registrationId, int $userId, string $reason = ''): array
    {
        Db::startTrans();
        try {
            $reason = mb_substr(trim($reason), 0, 255);
            $registration = ActivityRegistration::where('id', $registrationId)
                ->where('user_id', $userId)
                ->lock(true)
                ->find();
            if (!$registration) {
                Db::rollback();
                return [false, '报名记录不存在'];
            }
            if (self::isPendingRegistrationExpired($registration)) {
                ActivityPayment::where('registration_id', $registrationId)
                    ->where('pay_status', ActivityPayment::STATUS_PENDING)
                    ->update([
                        'pay_status' => ActivityPayment::STATUS_FAILED,
                        'update_time' => time(),
                    ]);
                $registration->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
                self::releaseRegistrationQuota($registration, false);
                Db::commit();
                return [false, '报名支付已超时，请重新报名'];
            }
            $status = (int)$registration->registration_status;
            if (!in_array($status, [
                ActivityRegistration::STATUS_PENDING_PAY,
                ActivityRegistration::STATUS_REGISTERED,
                ActivityRegistration::STATUS_REFUND_FAILED,
            ], true)) {
                Db::rollback();
                return [false, '当前状态不可申请取消'];
            }
            if ((int)$registration->cancel_status === ActivityRegistration::CANCEL_STATUS_PENDING) {
                Db::rollback();
                return [false, '取消申请已提交，请等待审核'];
            }

            $now = time();

            // 1. 待支付直接取消：立即释放名额，不走人工审核
            if ($status === ActivityRegistration::STATUS_PENDING_PAY) {
                ActivityPayment::where('registration_id', $registrationId)
                    ->where('pay_status', ActivityPayment::STATUS_PENDING)
                    ->update([
                        'pay_status' => ActivityPayment::STATUS_FAILED,
                        'update_time' => $now,
                    ]);
                $registration->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
                $registration->cancel_reason = $reason !== '' ? $reason : '未支付主动取消';
                $registration->cancel_apply_time = $now;
                self::releaseRegistrationQuota($registration, true);
                Db::commit();
                return [true, '已取消报名，名额已释放'];
            }

            // 2. 已报名状态校验签到与活动开始时间
            if ($status === ActivityRegistration::STATUS_REGISTERED) {
                if ((int)($registration->checkin_status ?? 0) === ActivityRegistration::CHECKIN_STATUS_DONE) {
                    Db::rollback();
                    return [false, '已签到核销，不可取消报名'];
                }
                $dynamic = Dynamic::where('id', (int)$registration->dynamic_id)->find();
                $startTime = $dynamic ? (int)$dynamic->getData('activity_start_time') : 0;
                if ($startTime > 0 && $now >= $startTime) {
                    Db::rollback();
                    return [false, '活动已开始，不可取消报名'];
                }
            }

            $payment = ActivityPayment::where('registration_id', $registrationId)
                ->where('pay_status', ActivityPayment::STATUS_PAID)
                ->order('id', 'desc')
                ->find();

            // 3. 免费票直接取消：无已支付流水且金额<=0，立即释放名额
            $isFree = !$payment && round((float)$registration->pay_amount, 2) <= 0;
            if ($status === ActivityRegistration::STATUS_REGISTERED && $isFree) {
                $registration->cancel_reason = $reason !== '' ? $reason : '用户主动取消';
                $registration->cancel_apply_time = $now;
                self::releaseRegistrationQuota($registration, true);
                Db::commit();
                return [true, '已取消报名，名额已释放'];
            }

            // 4. 付费票 / 退款失败重提：必须填写取消原因，进入后台审核与原路退款
            if ($reason === '') {
                Db::rollback();
                return [false, '请填写取消原因'];
            }

            $registration->cancel_status = ActivityRegistration::CANCEL_STATUS_PENDING;
            $registration->cancel_reason = $reason;
            $registration->cancel_reject_reason = '';
            $registration->cancel_apply_time = $now;
            $registration->registration_status = ActivityRegistration::STATUS_CANCEL_APPLY;
            $registration->update_time = $now;
            $registration->save();

            $existsRefund = ActivityRefund::where('registration_id', $registrationId)
                ->where('is_compensation', 0)
                ->whereIn('refund_status', [
                    ActivityRefund::STATUS_PENDING,
                    ActivityRefund::STATUS_APPROVED,
                    ActivityRefund::STATUS_PROCESSING,
                    ActivityRefund::STATUS_FAILED,
                ])
                ->order('id', 'desc')
                ->lock(true)
                ->find();
            if ($existsRefund) {
                if ((int)$existsRefund->refund_status === ActivityRefund::STATUS_FAILED) {
                    $existsRefund->refund_status = ActivityRefund::STATUS_PENDING;
                    $existsRefund->refund_reason = $reason;
                    $existsRefund->refund_msg = '';
                    $existsRefund->audit_remark = '';
                    $existsRefund->update_time = $now;
                    $existsRefund->save();
                }
            } else {
                ActivityRefund::create([
                    'refund_sn' => ActivityRefund::generateRefundSn(),
                    'registration_id' => $registrationId,
                    'payment_id' => $payment ? (int)$payment->id : 0,
                    'dynamic_id' => (int)$registration->dynamic_id,
                    'ticket_id' => (int)$registration->ticket_id,
                    'user_id' => $userId,
                    'refund_amount' => $payment ? round((float)$payment->pay_amount, 2) : round((float)$registration->pay_amount, 2),
                    'actual_refund_amount' => 0,
                    'refund_status' => ActivityRefund::STATUS_PENDING,
                    'refund_reason' => $reason,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }

            Db::commit();
            return [true, '取消申请已提交，等待审核退款'];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '提交失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 后台审核取消/退款申请
     */
    public static function auditCancel(int $refundId, int $adminId, bool $approved, string $remark = ''): array
    {
        Db::startTrans();
        try {
            /** @var ActivityRefund|null $refund */
            $refund = ActivityRefund::where('id', $refundId)->lock(true)->find();
            if (!$refund) {
                Db::rollback();
                return [false, '退款申请不存在'];
            }
            if ((int)$refund->refund_status !== ActivityRefund::STATUS_PENDING) {
                Db::rollback();
                return [false, '当前状态不可审核'];
            }

            /** @var ActivityRegistration|null $registration */
            $registration = ActivityRegistration::where('id', (int)$refund->registration_id)->lock(true)->find();
            if (!$registration) {
                Db::rollback();
                return [false, '报名记录不存在'];
            }

            $refund->audit_admin_id = $adminId;
            $refund->audit_time = time();
            $refund->audit_remark = mb_substr(trim($remark), 0, 255);
            $refund->update_time = time();

            if (!$approved) {
                $refund->refund_status = ActivityRefund::STATUS_REJECTED;
                $refund->save();

                $registration->cancel_status = ActivityRegistration::CANCEL_STATUS_REJECTED;
                $registration->cancel_reject_reason = mb_substr(trim($remark), 0, 255);
                $registration->registration_status = (int)$registration->pay_status === ActivityRegistration::PAY_STATUS_PAID
                    ? ActivityRegistration::STATUS_REGISTERED
                    : ActivityRegistration::STATUS_PENDING_PAY;
                $registration->update_time = time();
                $registration->save();

                Db::commit();
                return [true, '已拒绝'];
            }

            $payment = ActivityPayment::where('id', (int)$refund->payment_id)->lock(true)->find();
            if (!$payment || (float)$refund->refund_amount <= 0) {
                $refund->refund_status = ActivityRefund::STATUS_COMPLETED;
                $refund->actual_refund_amount = 0;
                $refund->refund_time = time();
                $refund->save();

                self::releaseRegistrationQuota($registration);
                Db::commit();
                return [true, '已取消报名'];
            }

            $refund->refund_status = ActivityRefund::STATUS_APPROVED;
            $refund->save();
            $registration->registration_status = ActivityRegistration::STATUS_REFUNDING;
            $registration->update_time = time();
            $registration->save();

            [$success, $message] = self::executeRefund($refund, $payment);
            Db::commit();
            return [$success, $message];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '审核失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 报名列表
     */
    public static function registrationList(array $params): array
    {
        $pageSize = max(1, (int)($params['page_size'] ?? $params['limit'] ?? 15));
        $query = ActivityRegistration::with(['dynamic', 'ticket', 'user']);
        self::applyRegistrationFilters($query, $params);
        $list = $query->order('id', 'desc')->paginate($pageSize)->toArray();
        $list['data'] = self::formatRegistrationList($list['data'] ?? []);
        return $list;
    }

    /**
     * @notes 取消/退款申请列表
     */
    public static function refundList(array $params): array
    {
        $pageSize = max(1, (int)($params['page_size'] ?? $params['limit'] ?? 15));
        $query = ActivityRefund::with([
            'registration' => function ($query) {
                $query->with(['dynamic', 'ticket', 'user']);
            },
            'payment'
        ]);
        if (isset($params['refund_status']) && $params['refund_status'] !== '') {
            $query->where('refund_status', (int)$params['refund_status']);
        }
        if (!empty($params['dynamic_id'])) {
            $query->where('dynamic_id', (int)$params['dynamic_id']);
        }
        $list = $query->order('id', 'desc')->paginate($pageSize)->toArray();
        $registrations = [];
        foreach ($list['data'] as $index => $item) {
            if (!empty($item['registration'])) {
                $registrations[$index] = $item['registration'];
            }
        }
        $formattedRegistrations = self::formatRegistrationList(array_values($registrations));
        $formattedRegistrationIndex = 0;
        foreach ($list['data'] as &$item) {
            $item['refund_status_desc'] = ActivityRefund::getStatusText((int)$item['refund_status']);
            if (!empty($item['registration'])) {
                $item['registration'] = $formattedRegistrations[$formattedRegistrationIndex] ?? self::formatRegistrationArray($item['registration']);
                $formattedRegistrationIndex++;
            }
        }
        unset($item);
        return $list;
    }


    public static function myRegistrations(int $userId, array $params): array
    {
        $pageSize = min(max(1, (int)($params['page_size'] ?? 15)), 50);
        $statusGroup = (string)($params['status_group'] ?? 'all');
        $now = time();

        // 先对当前用户待支付单做超时校准，保证计数与列表完全一致
        $pendingIds = ActivityRegistration::where('user_id', $userId)
            ->where('registration_status', ActivityRegistration::STATUS_PENDING_PAY)
            ->column('id');
        foreach ($pendingIds as $pendingId) {
            self::syncPendingRegistrationExpired((int)$pendingId);
        }

        $query = ActivityRegistration::alias('ar')
            ->leftJoin('dynamic d', 'd.id = ar.dynamic_id')
            ->field('ar.*')
            ->with(['dynamic', 'ticket'])
            ->where('ar.user_id', $userId);
        self::applyMyRegistrationStatusGroupFilter($query, $statusGroup, $now);

        $list = $query->order('ar.id', 'desc')
            ->paginate($pageSize)
            ->toArray();
        $list['data'] = self::formatRegistrationList($list['data'] ?? []);
        $list['counts'] = self::getMyRegistrationCounts($userId, $now);
        $list['next_up'] = self::getMyNextUpcomingRegistration($userId, $now);
        return $list;
    }

    protected static function applyMyRegistrationStatusGroupFilter($query, string $statusGroup, ?int $now = null): void
    {
        $now = $now ?? time();
        $notEndedSql = '(d.id IS NULL OR (d.activity_end_time > 0 AND d.activity_end_time > ' . $now . ') OR (d.activity_end_time = 0 AND (d.activity_start_time = 0 OR (d.activity_start_time + 86400) > ' . $now . ')))';
        $endedSql = '(d.id IS NOT NULL AND ((d.activity_end_time > 0 AND d.activity_end_time <= ' . $now . ') OR (d.activity_end_time = 0 AND d.activity_start_time > 0 AND (d.activity_start_time + 86400) <= ' . $now . ')))';

        switch ($statusGroup) {
            case 'pending_pay':
                $query->where('ar.registration_status', ActivityRegistration::STATUS_PENDING_PAY);
                break;
            case 'upcoming':
                $query->where('ar.registration_status', ActivityRegistration::STATUS_REGISTERED)
                    ->whereRaw($notEndedSql);
                break;
            case 'history':
                $query->where(function ($q) use ($endedSql) {
                    $q->whereIn('ar.registration_status', [
                        ActivityRegistration::STATUS_CANCEL_APPLY,
                        ActivityRegistration::STATUS_CANCELLED,
                        ActivityRegistration::STATUS_REFUNDING,
                        ActivityRegistration::STATUS_REFUND_FAILED,
                    ])->whereOrRaw('(ar.registration_status = ' . ActivityRegistration::STATUS_REGISTERED . ' AND ' . $endedSql . ')');
                });
                break;
            case 'registered':
                $query->where('ar.registration_status', ActivityRegistration::STATUS_REGISTERED);
                break;
            case 'cancel_refund':
                $query->where(function ($q) {
                    $q->whereIn('ar.registration_status', [
                        ActivityRegistration::STATUS_CANCEL_APPLY,
                        ActivityRegistration::STATUS_CANCELLED,
                        ActivityRegistration::STATUS_REFUNDING,
                        ActivityRegistration::STATUS_REFUND_FAILED,
                    ])->whereOr('ar.cancel_status', '>', ActivityRegistration::CANCEL_STATUS_NONE);
                });
                break;
            default:
                break;
        }
    }

    /**
     * @notes 我即将开始的活动报名数量（与 getMyRegistrationCounts 的 upcoming 分组同口径）
     */
    public static function countMyUpcoming(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $query = ActivityRegistration::alias('ar')
            ->leftJoin('dynamic d', 'd.id = ar.dynamic_id')
            ->where('ar.user_id', $userId);
        self::applyMyRegistrationStatusGroupFilter($query, 'upcoming', time());

        return (int)$query->count();
    }

    protected static function getMyRegistrationCounts(int $userId, int $now): array
    {
        $groups = ['all', 'upcoming', 'pending_pay', 'history'];
        $counts = [];
        foreach ($groups as $group) {
            $q = ActivityRegistration::alias('ar')
                ->leftJoin('dynamic d', 'd.id = ar.dynamic_id')
                ->where('ar.user_id', $userId);
            if ($group !== 'all') {
                self::applyMyRegistrationStatusGroupFilter($q, $group, $now);
            }
            $counts[$group] = (int)$q->count();
        }
        return $counts;
    }

    protected static function getMyNextUpcomingRegistration(int $userId, int $now): ?array
    {
        $q = ActivityRegistration::alias('ar')
            ->leftJoin('dynamic d', 'd.id = ar.dynamic_id')
            ->field('ar.*')
            ->with(['dynamic', 'ticket'])
            ->where('ar.user_id', $userId);
        self::applyMyRegistrationStatusGroupFilter($q, 'upcoming', $now);
        $record = $q->orderRaw('ar.checkin_status ASC, CASE WHEN d.activity_start_time > 0 THEN 0 ELSE 1 END ASC, d.activity_start_time ASC, ar.id DESC')
            ->find();
        if (!$record) {
            return null;
        }
        $formatted = self::formatRegistrationList([$record->toArray()]);
        return $formatted[0] ?? null;
    }

    public static function registrationDetail(int $registrationId, int $userId): ?array
    {
        $registration = ActivityRegistration::with(['dynamic', 'ticket'])
            ->where('id', $registrationId)
            ->where('user_id', $userId)
            ->find();
        if ($registration && (int)$registration->registration_status === ActivityRegistration::STATUS_PENDING_PAY) {
            self::syncPendingRegistrationExpired($registrationId);
            $registration = ActivityRegistration::with(['dynamic', 'ticket'])
                ->where('id', $registrationId)
                ->where('user_id', $userId)
                ->find();
        }
        return $registration ? self::formatRegistrationArray($registration->toArray()) : null;
    }

    /**
     * @notes 核销预览（管理员/服务人员通用）
     */
    public static function previewCheckin(string $code = '', int $registrationId = 0): array
    {
        $normalizedCode = self::normalizeCheckinCode($code);
        if ($normalizedCode === '' && $registrationId <= 0) {
            return [false, '请输入核销码或选择报名记录', []];
        }

        $query = ActivityRegistration::with(['dynamic', 'ticket']);
        if ($registrationId > 0) {
            $query->where('id', $registrationId);
        } else {
            $query->where('checkin_code', $normalizedCode);
        }
        $record = $query->find();
        if (!$record) {
            return [false, '未找到匹配的报名凭证', []];
        }
        if ((int)$record->registration_status === ActivityRegistration::STATUS_PENDING_PAY) {
            self::syncPendingRegistrationExpired((int)$record->id);
            $record = ActivityRegistration::with(['dynamic', 'ticket'])->find((int)$record->id);
        }
        if (!$record) {
            return [false, '未找到匹配的报名凭证', []];
        }

        $formatted = self::formatRegistrationArray($record->toArray());
        $canCheckin = false;
        $reason = '';
        if ((int)$record->registration_status !== ActivityRegistration::STATUS_REGISTERED) {
            $reason = '当前状态不可核销：' . ActivityRegistration::getStatusText((int)$record->registration_status);
        } elseif ((int)($record->checkin_status ?? 0) === ActivityRegistration::CHECKIN_STATUS_DONE) {
            $timeText = (int)($record->checkin_time ?? 0) > 0 ? date('Y-m-d H:i', (int)$record->checkin_time) : '';
            $reason = $timeText !== '' ? '该凭证已于 ' . $timeText . ' 完成核销' : '该凭证已完成核销';
        } else {
            $canCheckin = true;
        }

        return [true, '', [
            'registration' => $formatted,
            'can_checkin' => $canCheckin,
            'reason' => $reason,
        ]];
    }

    /**
     * @notes 执行现场签到核销（管理员/服务人员通用）
     */
    public static function performCheckin(string $code, int $registrationId, int $operatorType, int $operatorId): array
    {
        $normalizedCode = self::normalizeCheckinCode($code);
        if ($normalizedCode === '' && $registrationId <= 0) {
            return [false, '请提供核销码或报名记录ID', []];
        }

        Db::startTrans();
        try {
            $query = ActivityRegistration::lock(true);
            if ($registrationId > 0) {
                $query->where('id', $registrationId);
            } else {
                $query->where('checkin_code', $normalizedCode);
            }
            /** @var ActivityRegistration|null $record */
            $record = $query->find();
            if (!$record) {
                Db::rollback();
                return [false, '未找到匹配的报名凭证', []];
            }

            if ((int)$record->registration_status === ActivityRegistration::STATUS_PENDING_PAY && self::isPendingRegistrationExpired($record)) {
                ActivityPayment::where('registration_id', (int)$record->id)
                    ->where('pay_status', ActivityPayment::STATUS_PENDING)
                    ->update(['pay_status' => ActivityPayment::STATUS_FAILED, 'update_time' => time()]);
                $record->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
                self::releaseRegistrationQuota($record, false);
                Db::commit();
                return [false, '该待支付报名已过期释放', []];
            }

            if ((int)$record->registration_status !== ActivityRegistration::STATUS_REGISTERED) {
                Db::rollback();
                return [false, '当前状态不可核销：' . ActivityRegistration::getStatusText((int)$record->registration_status), []];
            }

            if ((int)($record->checkin_status ?? 0) === ActivityRegistration::CHECKIN_STATUS_DONE) {
                $fresh = ActivityRegistration::with(['dynamic', 'ticket'])->find((int)$record->id);
                Db::rollback();
                $timeText = (int)($record->checkin_time ?? 0) > 0 ? date('Y-m-d H:i', (int)$record->checkin_time) : '';
                return [false, $timeText !== '' ? '该凭证已于 ' . $timeText . ' 完成核销，请勿重复核销' : '该凭证已完成核销，请勿重复核销', [
                    'registration' => $fresh ? self::formatRegistrationArray($fresh->toArray()) : null,
                ]];
            }

            $now = time();
            if (trim((string)$record->checkin_code) === '') {
                $record->checkin_code = self::generateUniqueCheckinCode();
            }
            $record->checkin_status = ActivityRegistration::CHECKIN_STATUS_DONE;
            $record->checkin_time = $now;
            $record->checkin_operator_type = $operatorType;
            $record->checkin_operator_id = $operatorId;
            $record->update_time = $now;
            $record->save();
            Db::commit();

            $fresh = ActivityRegistration::with(['dynamic', 'ticket'])->find((int)$record->id);
            return [true, '签到核销成功', [
                'registration' => $fresh ? self::formatRegistrationArray($fresh->toArray()) : null,
            ]];
        } catch (\Throwable $e) {
            Db::rollback();
            return [false, '核销失败：' . $e->getMessage(), []];
        }
    }

    public static function processRefunds(): void
    {
        $refunds = ActivityRefund::whereIn('refund_status', [ActivityRefund::STATUS_APPROVED,
            ActivityRefund::STATUS_PROCESSING, ActivityRefund::STATUS_FAILED])
            ->where('query_time', '<=', time() - 60)->order('query_time')->limit(100)->select();
        foreach ($refunds as $row) {
            if (!ActivityRefund::where('id', $row->id)->where('query_time', '<=', time() - 60)
                ->update(['query_time' => time()])) continue;
            try {
                Db::transaction(static function () use ($row) {
                    $refund = ActivityRefund::where('id', $row->id)->lock(true)->find();
                    if (!$refund || !in_array((int)$refund->refund_status, [1, 2, 5], true)) return;
                    $payment = ActivityPayment::where('id', $refund->payment_id)->lock(true)->find();
                    if (!$payment) throw new \RuntimeException('活动退款缺少原付款流水');
                    if ((int)$refund->refund_status === ActivityRefund::STATUS_APPROVED) {
                        self::executeRefund($refund, $payment);
                        return;
                    }
                    try {
                        $result = (new WeChatPayService(UserTerminalEnum::WECHAT_MMP))->queryRefund($refund->refund_sn);
                    } catch (\Throwable $e) {
                        if (!str_contains($e->getMessage(), 'RESOURCE_NOT_EXISTS')) throw $e;
                        self::executeRefund($refund, $payment);
                        return;
                    }
                    $error = WeChatPayService::validateRefundResult($result, $payment->payment_sn,
                        $payment->transaction_id, $payment->pay_amount, $refund->refund_amount);
                    if ($error !== '') throw new \RuntimeException($error);
                    if (($result['status'] ?? '') === 'CLOSED') {
                        $refund->refund_sn = ActivityRefund::generateRefundSn();
                        $refund->refund_status = ActivityRefund::STATUS_APPROVED;
                        $refund->save();
                        self::executeRefund($refund, $payment);
                    } else {
                        $result['refund_status'] = $result['status'] ?? '';
                        self::handleWechatRefundCallback($result);
                    }
                });
            } catch (\Throwable $e) {
                Log::error('活动退款结果待确认：' . $e->getMessage());
            }
        }
    }

    protected static function executeRefund(ActivityRefund $refund, ActivityPayment $payment): array
    {
        try {
            if ((int)$payment->pay_way === ActivityPayment::WAY_WECHAT) {
                if (trim((string)$payment->transaction_id) === '') {
                    return self::markRefundFailed($refund, '缺少微信交易号，无法自动退款');
                }
                $refundTerminal = (int)($payment->pay_terminal ?? 0) > 0
                    ? (int)$payment->pay_terminal
                    : UserTerminalEnum::WECHAT_MMP;
                $result = (array)(new WeChatPayService($refundTerminal))->refund([
                    'transaction_id' => (string)$payment->transaction_id,
                    'refund_sn' => (string)$refund->refund_sn,
                    'refund_amount' => (float)$refund->refund_amount,
                    'total_amount' => (float)$payment->pay_amount,
                ]);
                $error = WeChatPayService::validateRefundResult($result, (string)$payment->payment_sn,
                    (string)$payment->transaction_id, $payment->pay_amount, $refund->refund_amount);
                if ($error !== '') {
                    throw new \RuntimeException($error);
                }
                $status = strtoupper((string)($result['status'] ?? ''));
                if ($status === 'SUCCESS') {
                    return self::completeRefund($refund, $payment, (string)($result['refund_id'] ?? $refund->refund_sn), json_encode($result, JSON_UNESCAPED_UNICODE));
                }
                $refund->refund_status = ActivityRefund::STATUS_PROCESSING;
                $refund->refund_msg = $status !== '' ? '微信退款处理中：' . $status : '微信退款处理中';
                $refund->update_time = time();
                $refund->save();
                return [true, '退款处理中'];
            }

            return self::markRefundFailed($refund, '不支持的活动退款渠道');
        } catch (\Throwable $e) {
            // 网络异常无法证明退款失败，保留原退款单号等待查单恢复。
            $refund->refund_status = ActivityRefund::STATUS_PROCESSING;
            $refund->refund_msg = mb_substr('退款结果待查询：' . $e->getMessage(), 0, 1000);
            $refund->save();
            return [true, '退款结果待查询'];
        }
    }

    protected static function completeRefund(ActivityRefund $refund, ActivityPayment $payment, string $thirdRefundNo = '', string $message = ''): array
    {
        if ((int)$refund->refund_status === ActivityRefund::STATUS_COMPLETED) {
            return [true, '退款已完成'];
        }
        if (!in_array((int)$refund->refund_status, [
            ActivityRefund::STATUS_APPROVED,
            ActivityRefund::STATUS_PROCESSING,
            ActivityRefund::STATUS_FAILED,
        ], true)) {
            return [false, '当前退款状态不可完成'];
        }

        $registration = ActivityRegistration::where('id', (int)$refund->registration_id)->lock(true)->find();
        if (!$registration) {
            return [false, '报名记录不存在'];
        }

        $refund->refund_status = ActivityRefund::STATUS_COMPLETED;
        $refund->actual_refund_amount = round((float)$refund->refund_amount, 2);
        $refund->third_refund_no = $thirdRefundNo;
        $refund->refund_msg = mb_substr($message, 0, 1000);
        $refund->refund_time = time();
        $refund->update_time = time();
        $refund->save();

        $payment->refund_amount = round((float)$refund->refund_amount, 2);
        $payment->refund_time = time();
        $payment->pay_status = ActivityPayment::STATUS_REFUNDED;
        $payment->update_time = time();
        $payment->save();

        if (!(int)$refund->is_compensation) {
            $registration->pay_status = ActivityRegistration::PAY_STATUS_REFUNDED;
            self::releaseRegistrationQuota($registration);
        }
        self::recordRefundFlow($refund, $payment, $thirdRefundNo);
        self::notifyRegistration($registration, (int)$refund->is_compensation ? '异常付款已原路退回' : '活动报名退款完成', 'activity_refunded_' . $refund->id);

        return [true, '退款完成'];
    }

    protected static function markRefundFailed(ActivityRefund $refund, string $message): array
    {
        $refund->refund_status = ActivityRefund::STATUS_FAILED;
        $refund->refund_msg = mb_substr($message, 0, 1000);
        $refund->update_time = time();
        $refund->save();

        if (!(int)$refund->is_compensation) {
            ActivityRegistration::where('id', (int)$refund->registration_id)->where('quota_released', 0)->update([
                'registration_status' => ActivityRegistration::STATUS_REFUND_FAILED,
                'update_time' => time(),
            ]);
        }
        $registration = ActivityRegistration::find((int)$refund->registration_id);
        if ($registration) self::notifyRegistration($registration, '活动退款待处理', 'activity_refund_pending');
        return [false, $message];
    }

    /**
     * @notes 微信退款回调处理
     */
    public static function handleWechatRefundCallback(array $message): bool
    {
        $refundStatus = strtoupper((string)($message['refund_status'] ?? ''));
        $outRefundNo = trim((string)($message['out_refund_no'] ?? ''));
        if ($outRefundNo === '') {
            return false;
        }

        Db::startTrans();
        try {
            /** @var ActivityRefund|null $refund */
            $refund = ActivityRefund::where('refund_sn', $outRefundNo)->lock(true)->find();
            if (!$refund) {
                Db::rollback();
                return false;
            }
            $payment = ActivityPayment::where('id', (int)$refund->payment_id)->lock(true)->find();
            if (!$payment || WeChatPayService::validateRefundResult($message, (string)$payment->payment_sn,
                (string)$payment->transaction_id, $payment->pay_amount, $refund->refund_amount) !== '') {
                Db::rollback();
                return false;
            }

            if ((int)$refund->refund_status === ActivityRefund::STATUS_COMPLETED) {
                Db::commit();
                return true;
            }
            $messageJson = json_encode($message, JSON_UNESCAPED_UNICODE) ?: '';
            if ($refundStatus === 'SUCCESS') {
                [$success, ] = self::completeRefund(
                    $refund,
                    $payment,
                    (string)($message['refund_id'] ?? $outRefundNo),
                    $messageJson
                );
                $success ? Db::commit() : Db::rollback();
                return $success;
            }

            if (in_array($refundStatus, ['ABNORMAL', 'CLOSED'], true)) {
                self::markRefundFailed($refund, '微信退款失败：' . $refundStatus . ($messageJson ? '；' . $messageJson : ''));
                Db::commit();
                return true;
            }

            Db::rollback();
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::write('活动报名微信退款回调失败：' . $e->getMessage());
            return false;
        }
    }

    protected static function releaseRegistrationQuota(ActivityRegistration $registration, bool $markCancelApproved = true): void
    {
        $released = ActivityRegistration::where('id', (int)$registration->id)->where('quota_released', 0)
            ->update(['quota_released' => 1, 'update_time' => time()]);
        if (!$released) {
            $registration->save();
            return;
        }
        $registration->quota_released = 1;

        ActivityTicket::where('id', (int)$registration->ticket_id)
            ->where('sold_count', '>', 0)
            ->dec('sold_count')
            ->update(['update_time' => time()]);

        Dynamic::where('id', (int)$registration->dynamic_id)
            ->where('activity_registered_count', '>', 0)
            ->dec('activity_registered_count')
            ->update(['update_time' => time()]);

        $registration->registration_status = ActivityRegistration::STATUS_CANCELLED;
        if ($markCancelApproved) {
            $registration->cancel_status = ActivityRegistration::CANCEL_STATUS_APPROVED;
            $registration->cancel_audit_time = time();
        }
        $registration->update_time = time();
        $registration->save();
    }

    protected static function notifyRegistration(ActivityRegistration $registration, string $title, string $event): void
    {
        StationNotificationService::sendUnique((int)$registration->user_id,
                \app\common\model\notification\Notification::TYPE_ACTIVITY,
                $title,
                sprintf('%s，票种：%s。', $title, (string)$registration->ticket_name),
                StationNotificationService::TARGET_ACTIVITY_REGISTRATION,
                (int)$registration->id,
                0,
                ['event' => $event, 'instance' => (string)$registration->id]);
    }

    protected static function getUserRegistration(int $dynamicId, int $userId, bool $lock = false): ?ActivityRegistration
    {
        $query = ActivityRegistration::where('dynamic_id', $dynamicId)
            ->where('user_id', $userId)
            ->whereIn('registration_status', ActivityRegistration::getActiveStatuses());
        if ($lock) {
            $query->lock(true);
        }
        return $query->find();
    }

    protected static function findUserRegistration(int $registrationId, int $userId): ?ActivityRegistration
    {
        return ActivityRegistration::where('id', $registrationId)->where('user_id', $userId)->find();
    }

    protected static function syncPendingRegistrationExpired(int $registrationId): bool
    {
        Db::startTrans();
        try {
            /** @var ActivityRegistration|null $registration */
            $registration = ActivityRegistration::where('id', $registrationId)->lock(true)->find();
            if (!$registration || !self::isPendingRegistrationExpired($registration)) {
                Db::commit();
                return false;
            }

            ActivityPayment::where('registration_id', $registrationId)
                ->where('pay_status', ActivityPayment::STATUS_PENDING)
                ->update([
                    'pay_status' => ActivityPayment::STATUS_FAILED,
                    'update_time' => time(),
                ]);
            $registration->pay_status = ActivityRegistration::PAY_STATUS_FAILED;
            self::releaseRegistrationQuota($registration, false);

            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::write('活动报名待支付过期释放失败：' . $e->getMessage());
            return false;
        }
    }

    protected static function isPendingRegistrationExpired(ActivityRegistration $registration): bool
    {
        if ((int)$registration->registration_status !== ActivityRegistration::STATUS_PENDING_PAY) {
            return false;
        }

        $deadline = self::getPendingPayDeadline($registration);
        return $deadline > 0 && $deadline <= time();
    }

    protected static function getPendingPayDeadline(ActivityRegistration $registration): int
    {
        $deadline = (int)ActivityPayment::where('registration_id', (int)$registration->id)
            ->where('pay_status', ActivityPayment::STATUS_PENDING)
            ->order('id', 'desc')
            ->value('expire_time');
        if ($deadline <= 0) {
            $deadline = self::getModelTimestamp($registration, 'create_time') + self::DEFAULT_PAY_EXPIRE_MINUTES * 60;
        }
        return max($deadline, 0);
    }

    protected static function getModelTimestamp($model, string $field): int
    {
        $value = $model->getData($field);
        return self::parseTimestampValue($value);
    }

    protected static function parseTimestampValue($value): int
    {
        if (is_numeric($value)) {
            return (int)$value;
        }
        $timestamp = strtotime((string)$value);
        return $timestamp === false ? 0 : $timestamp;
    }

    protected static function checkActivityAvailable(array $dynamic, array $tickets): array
    {
        if ((int)($dynamic['status'] ?? Dynamic::STATUS_OFFLINE) !== Dynamic::STATUS_PUBLISHED) {
            return [false, '活动未发布'];
        }
        if ((int)($dynamic['activity_signup_enabled'] ?? 0) !== 1) {
            return [false, '报名未开启'];
        }
        $now = time();
        $deadline = (int)($dynamic['activity_signup_deadline'] ?? 0);
        if ($deadline > 0 && $deadline <= $now) {
            return [false, '报名已截止'];
        }
        $startTime = (int)($dynamic['activity_start_time'] ?? 0);
        if ($startTime > 0 && $startTime <= $now) {
            return [false, '活动已开始'];
        }
        if (empty($tickets)) {
            return [false, '暂无可报名票种'];
        }
        // 总名额 = 全部票种库存之和；活动 id 缺失时退化为当前票种之和
        $dynamicId = (int)($dynamic['id'] ?? 0);
        $totalQuota = $dynamicId > 0
            ? self::getTotalQuotaByDynamicId($dynamicId)
            : array_sum(array_map(static fn(array $ticket): int => max((int)($ticket['stock'] ?? 0), 0), $tickets));
        if ($totalQuota > 0 && (int)($dynamic['activity_registered_count'] ?? 0) >= $totalQuota) {
            return [false, '活动名额已满'];
        }
        $hasTicketStock = false;
        foreach ($tickets as $ticket) {
            if ((int)($ticket['can_buy'] ?? 0) === 1 && (int)($ticket['remaining_count'] ?? 0) > 0) {
                $hasTicketStock = true;
                break;
            }
        }
        if ($hasTicketStock) {
            return [true, ''];
        }
        foreach ($tickets as $ticket) {
            if ((int)($ticket['remaining_count'] ?? 0) > 0) {
                return [false, (string)($ticket['buy_disabled_reason'] ?? '暂无当前可购买票种')];
            }
        }
        return [false, '票种已售罄'];
    }

    protected static function checkTicketBuyable(array $ticket): array
    {
        if ((int)($ticket['status'] ?? ActivityTicket::STATUS_DISABLED) !== ActivityTicket::STATUS_ENABLED) {
            return [false, '票种已停用'];
        }
        // 常规校验：库存必须大于等于 1，已售数量达到库存即售罄
        $stock = (int)($ticket['stock'] ?? 0);
        if ($stock < 1 || (int)($ticket['sold_count'] ?? 0) >= $stock) {
            return [false, '该票种已售罄'];
        }
        $now = time();
        $saleStartTime = (int)($ticket['sale_start_time'] ?? 0);
        if ($saleStartTime > 0 && $saleStartTime > $now) {
            return [false, '该票种未开售'];
        }
        $saleEndTime = (int)($ticket['sale_end_time'] ?? 0);
        if ($saleEndTime > 0 && $saleEndTime <= $now) {
            return [false, '该票种已停售'];
        }
        return [true, ''];
    }

    protected static function buildTicketSaleTimeText(array $ticket): string
    {
        $saleStartTime = (int)($ticket['sale_start_time'] ?? 0);
        $saleEndTime = (int)($ticket['sale_end_time'] ?? 0);
        if ($saleStartTime <= 0 && $saleEndTime <= 0) {
            return '跟随活动报名时间';
        }

        $startText = $saleStartTime > 0 ? date('Y-m-d H:i', $saleStartTime) : '不限开始';
        $endText = $saleEndTime > 0 ? date('Y-m-d H:i', $saleEndTime) : '不限结束';
        return $startText . ' 至 ' . $endText;
    }

    protected static function buildPriceLabel(bool $hasFree, ?float $minPrice): string
    {
        if ($minPrice === null) {
            return '';
        }
        if ($hasFree || $minPrice <= 0) {
            return '免费';
        }
        return '¥' . number_format($minPrice, 2, '.', '') . '起';
    }

    protected static function validatePaidCallback(ActivityPayment $payment, array $callbackData, string $transactionId): string
    {
        if (trim($transactionId) === '') {
            return '支付回调缺少第三方交易号';
        }
        if ((int)$payment->pay_way !== ActivityPayment::WAY_WECHAT) {
            return '不支持的活动支付渠道';
        }
        if (in_array((int)$payment->pay_status, [ActivityPayment::STATUS_PAID, ActivityPayment::STATUS_EXCEPTION, ActivityPayment::STATUS_REFUNDED], true)
            && (string)$payment->transaction_id !== $transactionId) {
            return '重复支付回调交易号不一致';
        }
        return WeChatPayService::validatePaymentResult($callbackData, (string)$payment->payment_sn,
            $payment->pay_amount, (int)$payment->user_id, self::PAY_FROM);
    }

    protected static function validateUniqueTransactionId(ActivityPayment $payment, string $transactionId): string
    {
        $transactionId = trim($transactionId);
        if ($transactionId === '') {
            return '';
        }

        $existing = ActivityPayment::where('transaction_id', $transactionId)
            ->where('id', '<>', (int)$payment->id)
            ->whereNotNull('transaction_id')
            ->find();

        return $existing ? '第三方交易号已被其他活动支付记录使用' : '';
    }

    protected static function recordPaymentFlow(ActivityPayment $payment): void
    {
        FinancialFlow::createUniqueFlow([
            'flow_type' => FinancialFlow::FLOW_TYPE_INCOME,
            'biz_type' => FinancialFlow::BIZ_TYPE_OTHER,
            'biz_id' => (int)$payment->id,
            'biz_sn' => (string)$payment->payment_sn,
            'order_id' => 0,
            'user_id' => (int)$payment->user_id,
            'amount' => round((float)$payment->pay_amount, 2),
            'direction' => FinancialFlow::DIRECTION_IN,
            'pay_way' => self::mapPaymentPayWayToFlowPayWay((int)$payment->pay_way),
            'transaction_id' => (string)($payment->transaction_id ?? ''),
            'remark' => '活动报名支付入账',
            'operator_type' => 0,
            'operator_id' => 0,
            'create_time' => (int)$payment->pay_time ?: time(),
        ]);
    }

    protected static function recordRefundFlow(ActivityRefund $refund, ActivityPayment $payment, string $thirdRefundNo = ''): void
    {
        FinancialFlow::createUniqueFlow([
            'flow_type' => FinancialFlow::FLOW_TYPE_REFUND,
            'biz_type' => FinancialFlow::BIZ_TYPE_OTHER,
            'biz_id' => (int)$refund->id,
            'biz_sn' => (string)$refund->refund_sn,
            'order_id' => 0,
            'user_id' => (int)$refund->user_id,
            'amount' => round((float)$refund->actual_refund_amount, 2),
            'direction' => FinancialFlow::DIRECTION_OUT,
            'pay_way' => self::mapPaymentPayWayToFlowPayWay((int)$payment->pay_way),
            'transaction_id' => $thirdRefundNo,
            'remark' => '活动报名退款出账',
            'operator_type' => 0,
            'operator_id' => 0,
            'create_time' => (int)$refund->refund_time ?: time(),
        ]);
    }

    protected static function formatPayment(ActivityPayment $payment): array
    {
        return [
            'id' => (int)$payment->id,
            'payment_sn' => (string)$payment->payment_sn,
            'pay_amount' => round((float)$payment->pay_amount, 2),
            'pay_way' => (int)$payment->pay_way,
            'pay_way_desc' => ActivityPayment::getPayWayText((int)$payment->pay_way),
            'pay_status' => (int)$payment->pay_status,
            'pay_status_desc' => ActivityPayment::getStatusText((int)$payment->pay_status),
            'pay_time' => (int)($payment->pay_time ?? 0),
        ];
    }

    protected static function formatRegistration(ActivityRegistration $registration): array
    {
        return self::formatRegistrationArray($registration->toArray());
    }

    protected static function formatRegistrationList(array $items): array
    {
        if (empty($items)) {
            return [];
        }

        $registrationIds = array_values(array_unique(array_filter(array_map(static function ($item) {
            return (int)($item['id'] ?? 0);
        }, $items))));

        $latestRefunds = self::getLatestRefundsByRegistrationIds($registrationIds);
        $pendingPayIds = array_values(array_unique(array_filter(array_map(static function ($item) {
            return (int)($item['registration_status'] ?? -1) === ActivityRegistration::STATUS_PENDING_PAY
                ? (int)($item['id'] ?? 0)
                : 0;
        }, $items))));
        $pendingDeadlines = self::getPendingPayDeadlinesByRegistrationIds($pendingPayIds);

        return array_map(static function ($item) use ($latestRefunds, $pendingDeadlines) {
            $registrationId = (int)($item['id'] ?? 0);
            return self::formatRegistrationArray(
                $item,
                $latestRefunds[$registrationId] ?? null,
                true,
                $pendingDeadlines[$registrationId] ?? null,
                true
            );
        }, $items);
    }

    protected static function getLatestRefundsByRegistrationIds(array $registrationIds): array
    {
        if (empty($registrationIds)) {
            return [];
        }

        $refunds = ActivityRefund::whereIn('registration_id', $registrationIds)
            ->order('id', 'desc')
            ->select();

        $latestRefunds = [];
        foreach ($refunds as $refund) {
            $registrationId = (int)$refund->registration_id;
            if ($registrationId > 0 && !isset($latestRefunds[$registrationId])) {
                $latestRefunds[$registrationId] = $refund;
            }
        }

        return $latestRefunds;
    }

    protected static function getPendingPayDeadlinesByRegistrationIds(array $registrationIds): array
    {
        if (empty($registrationIds)) {
            return [];
        }

        $payments = ActivityPayment::whereIn('registration_id', $registrationIds)
            ->where('pay_status', ActivityPayment::STATUS_PENDING)
            ->order('id', 'desc')
            ->select();

        $deadlines = [];
        foreach ($payments as $payment) {
            $regId = (int)$payment->registration_id;
            if ($regId > 0 && !isset($deadlines[$regId])) {
                $expireTime = (int)($payment->expire_time ?? 0);
                if ($expireTime > 0) {
                    $deadlines[$regId] = $expireTime;
                }
            }
        }
        return $deadlines;
    }

    protected static function formatLatestRefund(?ActivityRefund $refund): ?array
    {
        if (!$refund) {
            return null;
        }

        return [
            'id' => (int)$refund->id,
            'refund_sn' => (string)$refund->refund_sn,
            'refund_amount' => round((float)$refund->refund_amount, 2),
            'actual_refund_amount' => round((float)$refund->actual_refund_amount, 2),
            'refund_status' => (int)$refund->refund_status,
            'refund_status_desc' => ActivityRefund::getStatusText((int)$refund->refund_status),
            'refund_reason' => (string)$refund->refund_reason,
            'audit_remark' => (string)$refund->audit_remark,
            'refund_msg' => (string)$refund->refund_msg,
            'refund_time' => self::getModelTimestamp($refund, 'refund_time'),
            'create_time' => self::getModelTimestamp($refund, 'create_time'),
        ];
    }

    protected static function formatRegistrationArray(
        array $item,
        ?ActivityRefund $latestRefund = null,
        bool $latestRefundLoaded = false,
        ?int $pendingDeadline = null,
        bool $pendingDeadlineLoaded = false
    ): array
    {
        foreach (['create_time', 'update_time', 'pay_time', 'cancel_apply_time', 'cancel_audit_time', 'checkin_time'] as $timeField) {
            $item[$timeField] = self::parseTimestampValue($item[$timeField] ?? 0);
        }
        $regId = (int)($item['id'] ?? 0);
        $regStatus = (int)($item['registration_status'] ?? 0);
        $checkinStatus = (int)($item['checkin_status'] ?? 0);
        $now = time();

        $item['registration_status_desc'] = ActivityRegistration::getStatusText($regStatus);
        $item['pay_status_desc'] = ActivityRegistration::getPayStatusText((int)($item['pay_status'] ?? 0));
        $item['cancel_status_desc'] = ActivityRegistration::getCancelStatusText((int)($item['cancel_status'] ?? 0));
        $item['checkin_status'] = $checkinStatus;
        $item['checkin_status_desc'] = ActivityRegistration::getCheckinStatusText($checkinStatus);
        $item['ticket_price_label'] = round((float)($item['ticket_price'] ?? 0), 2) <= 0
            ? '免费'
            : '¥' . number_format((float)$item['ticket_price'], 2, '.', '');

        // 有效已报名或已签到记录懒加载兜底生成核销码，确保历史存量记录立即可亮码
        $rawCode = trim((string)($item['checkin_code'] ?? ''));
        if ($regId > 0 && $regStatus === ActivityRegistration::STATUS_REGISTERED && $rawCode === '') {
            $rawCode = self::generateUniqueCheckinCode();
            ActivityRegistration::where('id', $regId)->where('checkin_code', '')->update([
                'checkin_code' => $rawCode,
                'update_time' => $now,
            ]);
        }
        $item['checkin_code'] = ($regStatus === ActivityRegistration::STATUS_REGISTERED || $checkinStatus === ActivityRegistration::CHECKIN_STATUS_DONE)
            ? $rawCode
            : '';

        // 活动时间、地点、封面统一归一字段
        $dynamic = is_array($item['dynamic'] ?? null) ? $item['dynamic'] : [];
        $startTime = self::parseTimestampValue($dynamic['activity_start_time'] ?? 0);
        $endTime = self::resolveActivityEndTime($dynamic);
        $images = is_array($dynamic['images'] ?? null) ? $dynamic['images'] : [];
        $item['activity_start_time'] = $startTime;
        $item['activity_end_time'] = $endTime;
        $item['activity_location'] = (string)($dynamic['location'] ?? '');
        $item['activity_cover'] = (string)($images[0] ?? '');
        $item['is_activity_ended'] = self::isActivityEnded($dynamic, $now) ? 1 : 0;

        // 待支付倒计时
        $payDeadlineTime = 0;
        if ($regStatus === ActivityRegistration::STATUS_PENDING_PAY) {
            if ($pendingDeadlineLoaded && $pendingDeadline !== null && $pendingDeadline > 0) {
                $payDeadlineTime = $pendingDeadline;
            } elseif (!$pendingDeadlineLoaded && $regId > 0) {
                $expireTime = (int)ActivityPayment::where('registration_id', $regId)
                    ->where('pay_status', ActivityPayment::STATUS_PENDING)
                    ->order('id', 'desc')
                    ->value('expire_time');
                $payDeadlineTime = $expireTime;
            }
            if ($payDeadlineTime <= 0) {
                $payDeadlineTime = ((int)$item['create_time'] > 0 ? (int)$item['create_time'] : $now)
                    + self::DEFAULT_PAY_EXPIRE_MINUTES * 60;
            }
        }
        $item['pay_deadline_time'] = $payDeadlineTime;
        $item['pay_remain_seconds'] = $payDeadlineTime > 0 ? max($payDeadlineTime - $now, 0) : 0;

        // 取消能力与取消模式判定
        $canCancel = 0;
        $cancelMode = 'none';
        $cancelDisabledReason = '';
        if ($regStatus === ActivityRegistration::STATUS_PENDING_PAY) {
            $canCancel = 1;
            $cancelMode = 'direct';
        } elseif ($regStatus === ActivityRegistration::STATUS_REGISTERED) {
            if ($checkinStatus === ActivityRegistration::CHECKIN_STATUS_DONE) {
                $cancelDisabledReason = '已签到核销，不可取消报名';
            } elseif ($startTime > 0 && $now >= $startTime) {
                $cancelDisabledReason = '活动已开始，不可取消报名';
            } else {
                $canCancel = 1;
                $cancelMode = round((float)($item['pay_amount'] ?? 0), 2) <= 0 ? 'direct' : 'audit';
            }
        } elseif ($regStatus === ActivityRegistration::STATUS_REFUND_FAILED) {
            $canCancel = 1;
            $cancelMode = 'audit';
        }
        $item['can_cancel'] = $canCancel;
        $item['cancel_mode'] = $cancelMode;
        $item['cancel_disabled_reason'] = $cancelDisabledReason;

        $refund = $latestRefundLoaded
            ? $latestRefund
            : ActivityRefund::where('registration_id', $regId)
                ->order('id', 'desc')
                ->find();
        $item['latest_refund'] = self::formatLatestRefund($refund);
        return $item;
    }

    public static function resolveActivityEndTime(array $dynamic): int
    {
        $endTime = self::parseTimestampValue($dynamic['activity_end_time'] ?? 0);
        if ($endTime > 0) {
            return $endTime;
        }
        $startTime = self::parseTimestampValue($dynamic['activity_start_time'] ?? 0);
        if ($startTime > 0) {
            return $startTime + 86400;
        }
        return 0;
    }

    public static function isActivityEnded(array $dynamic, ?int $now = null): bool
    {
        $endTime = self::resolveActivityEndTime($dynamic);
        return $endTime > 0 && $endTime <= ($now ?? time());
    }

    protected static function normalizeCheckinCode(string $raw): string
    {
        $code = strtoupper(trim($raw));
        if (str_starts_with($code, 'ACT_CHECKIN:')) {
            $code = trim(substr($code, strlen('ACT_CHECKIN:')));
        }
        return preg_replace('/[^0-9A-Z]/', '', $code) ?? '';
    }

    protected static function generateUniqueCheckinCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $maxIndex = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, $maxIndex)];
            }
            $exists = ActivityRegistration::where('checkin_code', $code)->value('id');
            if (!$exists) {
                return $code;
            }
        }
        return strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    }

    protected static function mapPaymentPayWayToFlowPayWay(int $payWay): int
    {
        return [
            ActivityPayment::WAY_WECHAT => FinancialFlow::PAY_WAY_WECHAT,
            ActivityPayment::WAY_OFFLINE => FinancialFlow::PAY_WAY_OFFLINE,
        ][$payWay] ?? FinancialFlow::PAY_WAY_SYSTEM;
    }

    protected static function applyRegistrationFilters($query, array $params): void
    {
        if (!empty($params['dynamic_id'])) {
            $query->where('dynamic_id', (int)$params['dynamic_id']);
        }
        if (!empty($params['ticket_id'])) {
            $query->where('ticket_id', (int)$params['ticket_id']);
        }
        if (isset($params['registration_status']) && $params['registration_status'] !== '') {
            $query->where('registration_status', (int)$params['registration_status']);
        }
        if (isset($params['pay_status']) && $params['pay_status'] !== '') {
            $query->where('pay_status', (int)$params['pay_status']);
        }
        if (isset($params['cancel_status']) && $params['cancel_status'] !== '') {
            $query->where('cancel_status', (int)$params['cancel_status']);
        }
        if (isset($params['checkin_status']) && $params['checkin_status'] !== '') {
            $query->where('checkin_status', (int)$params['checkin_status']);
        }
        if (!empty($params['keyword'])) {
            $keyword = trim((string)$params['keyword']);
            $upperKeyword = strtoupper($keyword);
            $query->where(function ($q) use ($keyword, $upperKeyword) {
                $q->whereLike('contact_name', '%' . $keyword . '%')
                    ->whereOr('contact_mobile', 'like', '%' . $keyword . '%')
                    ->whereOr('checkin_code', 'like', '%' . $upperKeyword . '%');
            });
        }
    }
}
