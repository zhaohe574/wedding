<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单退款服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\user\UserTerminalEnum;
use app\common\model\financial\FinancialFlow;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use app\common\model\package\PackageBooking;
use app\common\model\schedule\Schedule;
use app\common\service\pay\WeChatPayService;
use think\Collection;
use think\facade\Db;

/**
 * 订单退款服务
 * Class OrderRefundService
 * @package app\common\service
 */
class OrderRefundService
{
    /**
     * @notes 获取订单剩余可退金额
     * @param int $orderId
     * @return float
     */
    public static function getRefundableAmount(int $orderId): float
    {
        return round(array_sum(array_column(self::getRefundablePayments($orderId), 'left_amount')), 2);
    }

    /**
     * @notes 批量获取订单剩余可退金额
     *
     * 列表页逐行调用 getRefundableAmount 会产生 2+N 次查询，这里按当前页订单一次性取回，
     * 计算口径与单笔方法完全一致：可退 = 实付 - 已退 - 未完成退款单占用。
     *
     * @param array $orderIds
     * @return array<int,float> order_id => 可退金额
     */
    public static function getRefundableAmountMap(array $orderIds): array
    {
        $orderIds = self::normalizeOrderIds($orderIds);
        if (empty($orderIds)) {
            return [];
        }

        $map = array_fill_keys($orderIds, 0.0);

        // 异常实收补偿退款对应的支付流水不参与可退额度
        $compensation = [];
        $compensationRows = Refund::whereIn('order_id', $orderIds)
            ->where('is_compensation', 1)
            ->field('order_id,payment_id')
            ->select()
            ->toArray();
        foreach ($compensationRows as $row) {
            $compensation[(int)$row['order_id']][] = (int)$row['payment_id'];
        }

        $payments = Payment::whereIn('order_id', $orderIds)
            ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
            ->order(['pay_time' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();

        $byOrder = [];
        $paymentIds = [];
        foreach ($payments as $payment) {
            $orderId = (int)$payment['order_id'];
            $paymentId = (int)$payment['id'];
            if (!empty($compensation[$orderId]) && in_array($paymentId, $compensation[$orderId], true)) {
                continue;
            }
            $byOrder[$orderId][] = $payment;
            $paymentIds[] = $paymentId;
        }

        $reservedMap = [];
        if (!empty($paymentIds)) {
            $reservedRows = RefundItem::whereIn('payment_id', $paymentIds)
                ->where('refund_status', '<>', RefundItem::STATUS_COMPLETED)
                ->field('payment_id, SUM(refund_amount) AS reserved_amount')
                ->group('payment_id')
                ->select()
                ->toArray();
            foreach ($reservedRows as $row) {
                $reservedMap[(int)$row['payment_id']] = $row['reserved_amount'];
            }
        }

        foreach ($byOrder as $orderId => $orderPayments) {
            $total = 0.0;
            foreach ($orderPayments as $payment) {
                $leftAmount = (MoneyService::yuanToFen($payment['pay_amount'])
                    - MoneyService::yuanToFen($payment['refund_amount'])
                    - MoneyService::yuanToFen($reservedMap[(int)$payment['id']] ?? 0)) / 100;
                if ($leftAmount > 0) {
                    $total += $leftAmount;
                }
            }
            $map[$orderId] = round($total, 2);
        }

        return $map;
    }

    /**
     * @notes 是否存在进行中的退款
     * @param int $orderId
     * @return bool
     */
    public static function hasPendingRefund(int $orderId): bool
    {
        return Refund::where('order_id', $orderId)
            ->whereIn('refund_status', Refund::getPendingStatuses())
            ->find() !== null;
    }

    /**
     * @notes 批量判断订单是否存在进行中的退款
     * @param array $orderIds
     * @return array<int,bool> 存在进行中退款的 order_id => true
     */
    public static function getPendingRefundOrderIdMap(array $orderIds): array
    {
        $orderIds = self::normalizeOrderIds($orderIds);
        if (empty($orderIds)) {
            return [];
        }

        $matched = Refund::whereIn('order_id', $orderIds)
            ->whereIn('refund_status', Refund::getPendingStatuses())
            ->column('order_id');

        $map = [];
        foreach ($matched as $orderId) {
            $map[(int)$orderId] = true;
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

    /**
     * @notes 订单状态是否已结束
     * @param int $status
     * @return bool
     */
    public static function isOrderFinishedStatus(int $status): bool
    {
        return in_array($status, [
            Order::STATUS_COMPLETED,
            Order::STATUS_REVIEWED,
            Order::STATUS_CANCELLED,
            Order::STATUS_REFUNDED,
            Order::STATUS_USER_DELETED,
        ], true);
    }

    /**
     * @notes 用户端是否允许申请退款
     * @param Order $order
     * @return bool
     */
    public static function canUserApplyRefund(Order $order): bool
    {
        if (!in_array((int)$order->order_status, [Order::STATUS_PAID, Order::STATUS_IN_SERVICE], true)) {
            return false;
        }

        if (self::hasPendingRefund((int)$order->id)) {
            return false;
        }

        return self::getRefundableAmount((int)$order->id) > 0;
    }

    /**
     * @notes 管理员是否允许发起退款
     * @param Order $order
     * @return bool
     */
    public static function canAdminApplyRefund(Order $order): bool
    {
        if (self::hasPendingRefund((int)$order->id)) {
            return false;
        }

        // 与退款提交、结算打款共用同一套阻断口径（含已补交平台抽成与补交流水）
        [$allowed] = StaffSettlementService::checkRefundBlockedForOrder((int)$order->id);
        if (!$allowed) {
            return false;
        }

        return self::getRefundableAmount((int)$order->id) > 0;
    }

    /**
     * @notes 是否允许后台人工确认线下退款完成
     * @param Refund $refund
     * @return int
     */
    public static function canConfirmOfflineRefund(Refund $refund): int
    {
        if ((int)($refund->id ?? 0) <= 0) {
            return 0;
        }

        return RefundItem::where('refund_id', (int)$refund->id)
            ->where('pay_way', Payment::WAY_OFFLINE)
            ->whereIn('refund_status', [RefundItem::STATUS_PENDING, RefundItem::STATUS_PROCESSING])
            ->count() > 0 ? 1 : 0;
    }

    /**
     * @notes 将订单切换到退款中
     * @param Order $order
     * @return void
     */
    public static function moveOrderToRefunding(Order $order): void
    {
        $order->order_status = Order::STATUS_REFUNDING;
        $order->update_time = time();
        $order->save();
    }

    /**
     * @notes 微信退款结果分类（纯静态、无库）
     * @param array $result
     * @param string $validationError
     * @return array{outcome:string,third_refund_no:string,message:string,error:string}
     */
    public static function classifyWechatRefundResponse(array $result, string $validationError): array
    {
        if ($validationError !== '') {
            return ['outcome' => 'invalid', 'third_refund_no' => '', 'message' => $validationError, 'error' => $validationError];
        }
        $status = strtoupper((string)($result['status'] ?? ''));
        if (in_array($status, ['ABNORMAL', 'CLOSED'], true)) {
            return ['outcome' => 'failed', 'third_refund_no' => '', 'message' => '微信退款失败：' . $status, 'error' => '微信退款失败：' . $status];
        }
        if ($status === 'SUCCESS') {
            return ['outcome' => 'completed', 'third_refund_no' => (string)($result['refund_id'] ?? ''), 'message' => json_encode($result, JSON_UNESCAPED_UNICODE) ?: '微信退款完成', 'error' => ''];
        }
        return ['outcome' => 'processing', 'third_refund_no' => '', 'message' => $status !== '' ? '微信退款处理中：' . $status : '微信退款处理中', 'error' => ''];
    }

    /**
     * @notes 退款重试查单决策分类（纯静态、无库）
     * @param array|null $result
     * @param string $validationError
     * @param string|null $exceptionMessage
     * @return array{action:string,third_refund_no:string,message:string,error:string}
     */
    public static function classifyRetryQueryDecision(?array $result, string $validationError, ?string $exceptionMessage = null): array
    {
        if ($exceptionMessage !== null) {
            return ['action' => 'abort', 'third_refund_no' => '', 'message' => '重试查询未确认：' . mb_substr($exceptionMessage, 0, 300), 'error' => '退款查询结果未知，请稍后核对，未重新发送'];
        }
        if ($validationError !== '') {
            return ['action' => 'abort', 'third_refund_no' => '', 'message' => '退款查询校验失败', 'error' => '退款查询校验失败'];
        }
        $status = strtoupper((string)($result['status'] ?? ''));
        if ($status === 'SUCCESS') {
            return ['action' => 'complete', 'third_refund_no' => (string)($result['refund_id'] ?? ''), 'message' => '主动查询退款成功', 'error' => ''];
        }
        if ($status === 'ABNORMAL') {
            return ['action' => 'abort', 'third_refund_no' => '', 'message' => '退款异常，请先在微信商户平台处理', 'error' => '退款异常，请先在微信商户平台处理'];
        }
        if ($status === 'CLOSED') {
            return ['action' => 'reissue_pending', 'third_refund_no' => '', 'message' => '原退款单已关闭，重新生成退款单号', 'error' => ''];
        }
        return ['action' => 'keep_processing', 'third_refund_no' => '', 'message' => '', 'error' => ''];
    }

    /**
     * @notes 生成重发退款单号（仅微信明确 CLOSED 后使用）
     * @param string $refundSn
     * @param int $itemId
     * @param string|null $randomHex
     * @return string
     */
    public static function buildReissuedOutRefundNo(string $refundSn, int $itemId, ?string $randomHex = null): string
    {
        return RefundItem::buildOutRefundNo($refundSn, $itemId) . '-' . ($randomHex ?: bin2hex(random_bytes(3)));
    }

    /**
     * @notes 三段式短事务编排（纯逻辑、零库）：短事务认领 -> 事务外派发 -> 短事务回写
     * @param callable $claimInShortTx
     * @param callable $dispatchExternal
     * @param callable $applyInShortTx
     * @return array
     */
    public static function runThreePhaseExecution(callable $claimInShortTx, callable $dispatchExternal, callable $applyInShortTx): array
    {
        $claim = $claimInShortTx();
        if (is_array($claim) && !empty($claim['done'])) {
            return $claim['result'] ?? $claim;
        }
        $claim = is_array($claim) ? $claim : [];
        $outcomes = [];
        foreach ((array)($claim['tasks'] ?? []) as $task) {
            $outcome = $dispatchExternal($task);
            if (is_array($outcome)) {
                $outcomes[] = $outcome;
            }
        }
        $claim['outcomes'] = $outcomes;

        return $applyInShortTx($claim);
    }

    /**
     * @notes 审核通过后执行退款（三段式短事务：锁外认领 -> 事务外微信退款 -> 短事务回写）
     * @param Refund $refund
     * @return array [bool, string, bool, bool]
     */
    public static function executeApprovedRefund(Refund $refund): array
    {
        return self::runThreePhaseExecution(
            static function () use ($refund): array {
                return self::claimRefundItemsForExecution($refund);
            },
            static function (array $task): ?array {
                if (!self::beginWechatDispatch($task)) {
                    return null;
                }
                return self::dispatchWechatRefundTask($task) + ['out_refund_no' => $task['out_refund_no']];
            },
            static function (array $claim): array {
                return self::applyWechatRefundOutcomesAndRefresh($claim);
            }
        );
    }

    /**
     * @notes 阶段 1：短事务认领退款子项并提取微信退款任务，提交后立即释放行锁
     * @param Refund $refund
     * @return array
     */
    protected static function claimRefundItemsForExecution(Refund $refund): array
    {
        return Db::transaction(static function () use ($refund): array {
            Order::where('id', (int)$refund->order_id)->lock(true)->find();
            $refund = Refund::where('id', (int)$refund->id)->lock(true)->find();
            if (!$refund) {
                return ['done' => true, 'result' => [false, '退款记录不存在']];
            }

            if ((int)$refund->refund_status === Refund::STATUS_COMPLETED) {
                return ['done' => true, 'result' => [true, '退款已完成']];
            }
            if ((int)($refund->objection_paused ?? 0) === 1) {
                return ['done' => true, 'result' => [false, '该退款存在未核实异议，已暂停执行，请等待客服核实']];
            }
            if (!in_array((int)$refund->refund_status, [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)) {
                return ['done' => true, 'result' => [false, '当前退款状态不允许执行']];
            }
            if ((int)$refund->is_compensation !== 1) {
                [$allowed, $message] = StaffSettlementService::guardRefundForOrder((int)$refund->order_id);
                if (!$allowed) {
                    return ['done' => true, 'result' => [false, $message]];
                }
            }

            $items = RefundItem::where('refund_id', (int)$refund->id)->lock(true)->select();
            if ($items->isEmpty()) {
                [$success, $message] = self::createRefundItems($refund);
                if (!$success) {
                    self::failRefund($refund, 0.0, $message);
                    return ['done' => true, 'result' => [false, $message]];
                }
                $items = RefundItem::where('refund_id', (int)$refund->id)->lock(true)->select();
            }

            $wechatTasks = [];
            $claimErrors = [];
            foreach ($items as $item) {
                if ((int)$item->refund_status !== RefundItem::STATUS_PENDING) {
                    continue;
                }

                $payWay = (int)$item->pay_way;
                if ($payWay === Payment::WAY_OFFLINE) {
                    self::markOfflineRefundProcessing($item);
                    continue;
                }
                if ($payWay === Payment::WAY_WECHAT) {
                    $payment = Payment::where('id', (int)$item->payment_id)->find();
                    $order = Order::where('id', (int)$refund->order_id)->find();
                    if (!$payment || !$order) {
                        self::syncRefundItemFailed($item, '支付流水不存在');
                        $claimErrors[] = '支付流水不存在';
                        continue;
                    }
                    if (trim((string)$payment->transaction_id) === '') {
                        self::syncRefundItemFailed($item, '缺少微信交易号，无法自动退款');
                        $claimErrors[] = '缺少微信交易号，无法自动退款';
                        continue;
                    }

                    // 此时只是构建任务。进程中断后仍为待执行，由调度重新拾取。
                    $wechatTasks[] = [
                        'item_id' => (int)$item->id,
                        'refund_id' => (int)$refund->id,
                        'order_id' => (int)$refund->order_id,
                        'payment_id' => (int)$item->payment_id,
                        'out_refund_no' => (string)$item->out_refund_no,
                        'transaction_id' => (string)$payment->transaction_id,
                        'payment_sn' => (string)$payment->payment_sn,
                        'pay_amount' => (float)$payment->pay_amount,
                        'refund_amount' => (float)$item->refund_amount,
                        'refund_reason' => (string)$refund->refund_reason,
                        'terminals' => self::resolveWechatTerminals($order, (int)($item->pay_terminal ?? 0)),
                    ];
                    continue;
                }

                self::syncRefundItemFailed($item, '暂不支持的退款方式');
                $claimErrors[] = '暂不支持的退款方式';
            }

            return [
                'done' => false,
                'refund_id' => (int)$refund->id,
                'order_id' => (int)$refund->order_id,
                'tasks' => $wechatTasks,
                'claim_errors' => $claimErrors,
            ];
        });
    }

    /** 仅在即将发送某一笔时认领该笔。同一子项只能有一个发送者。 */
    protected static function beginWechatDispatch(array $task): bool
    {
        return Db::transaction(static function () use ($task): bool {
            $refund = Refund::where('id', $task['refund_id'])->lock(true)->find();
            if (!$refund || (int)($refund->objection_paused ?? 0) === 1 || !in_array((int)$refund->refund_status, [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)) {
                return false;
            }
            $claimed = RefundItem::where([
                'id' => $task['item_id'],
                'refund_id' => $task['refund_id'],
                'payment_id' => $task['payment_id'],
                'out_refund_no' => $task['out_refund_no'],
                'refund_amount' => $task['refund_amount'],
                'pay_way' => Payment::WAY_WECHAT,
                'refund_status' => RefundItem::STATUS_PENDING,
            ])->update([
                'refund_status' => RefundItem::STATUS_PROCESSING,
                'refund_msg' => '微信退款请求中',
                'update_time' => time(),
            ]);
            if (!$claimed) {
                return false;
            }
            if ((int)$refund->refund_status === Refund::STATUS_APPROVED) {
                $refund->refund_status = Refund::STATUS_PROCESSING;
                $refund->update_time = time();
                $refund->save();
            }
            return true;
        });
    }

    /** 认领后长时间未能查证的单据只标记待核对，继续保留原单号查单。 */
    public static function flagUnverifiedDispatch(int $itemId, string $number): void
    {
        RefundItem::where([
            'id' => $itemId,
            'out_refund_no' => $number,
            'pay_way' => Payment::WAY_WECHAT,
            'refund_status' => RefundItem::STATUS_PROCESSING,
            'refund_msg' => '微信退款请求中',
        ])->where('update_time', '<=', time() - 300)->update([
            'refund_msg' => '发送结果未确认，请按原退款单号核对商户记录，勿重复退款',
            'update_time' => time(),
        ]);
    }

    /** 已在处理中的多笔退款，仍可能有未开始发送的子项。 */
    public static function pendingWechatRefundIds(): array
    {
        return RefundItem::alias('ri')
            ->join('refund r', 'r.id = ri.refund_id')
            ->where('r.refund_status', Refund::STATUS_PROCESSING)
            ->where('r.objection_paused', 0)
            ->where('ri.refund_status', RefundItem::STATUS_PENDING)
            ->where('ri.pay_way', Payment::WAY_WECHAT)
            ->distinct(true)->limit(100)->column('ri.refund_id');
    }

    /**
     * @notes 阶段 2：事务外逐笔调用微信 refund API（零数据库锁）
     * @param array $task
     * @return array
     */
    protected static function dispatchWechatRefundTask(array $task): array
    {
        $lastError = '微信退款配置不可用';
        foreach ($task['terminals'] as $terminal) {
            try {
                $result = (array)(new WeChatPayService($terminal))->refund([
                    'transaction_id' => (string)$task['transaction_id'],
                    'refund_sn' => (string)$task['out_refund_no'],
                    'refund_amount' => (float)$task['refund_amount'],
                    'total_amount' => (float)$task['pay_amount'],
                ]);

                $validation = WeChatPayService::validateRefundResult($result, (string)$task['payment_sn'],
                    (string)$task['transaction_id'], $task['pay_amount'], $task['refund_amount']);
                $classification = self::classifyWechatRefundResponse($result, $validation);
                if ($classification['outcome'] === 'invalid') {
                    throw new \RuntimeException((string)$classification['error']);
                }

                return array_merge($classification, [
                    'item_id' => (int)$task['item_id'],
                    'terminal' => (int)$terminal,
                ]);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        // 全部终端异常（网络结果未知）：绝不标失败、绝不丢原 out_refund_no
        return [
            'outcome' => 'processing',
            'terminal' => 0,
            'third_refund_no' => '',
            'message' => '退款结果待确认：' . $lastError,
            'error' => '',
            'item_id' => (int)$task['item_id'],
        ];
    }

    /**
     * @notes 阶段 3：短事务幂等回写微信结果并刷新父单
     * @param array $claim
     * @return array [bool, string, bool, bool]
     */
    protected static function applyWechatRefundOutcomesAndRefresh(array $claim): array
    {
        return Db::transaction(static function () use ($claim): array {
            Order::where('id', (int)$claim['order_id'])->lock(true)->find();
            $refund = Refund::where('id', (int)$claim['refund_id'])->lock(true)->find();
            if (!$refund) {
                return [false, '退款记录不存在'];
            }

            $errors = (array)($claim['claim_errors'] ?? []);
            foreach ((array)($claim['outcomes'] ?? []) as $outcome) {
                $item = RefundItem::where('id', (int)($outcome['item_id'] ?? 0))->lock(true)->find();
                if (!$item) {
                    continue;
                }
                if ((int)$item->refund_status !== RefundItem::STATUS_PROCESSING
                    || (string)$item->out_refund_no !== (string)($outcome['out_refund_no'] ?? '')) {
                    // 只回写本次认领的原单，不能覆盖回调终态或其他批次。
                    continue;
                }
                if ((int)($outcome['terminal'] ?? 0) > 0) {
                    $item->pay_terminal = (int)$outcome['terminal'];
                }

                $outcomeType = (string)($outcome['outcome'] ?? 'processing');
                if ($outcomeType === 'completed') {
                    $thirdRefundNo = trim((string)($outcome['third_refund_no'] ?? ''));
                    self::syncRefundItemCompleted(
                        $item,
                        $thirdRefundNo !== '' ? $thirdRefundNo : (string)$item->out_refund_no,
                        (string)($outcome['message'] ?? '微信退款完成'),
                        (string)$refund->refund_reason,
                        $refund
                    );
                } elseif ($outcomeType === 'failed') {
                    $message = (string)($outcome['error'] ?? ($outcome['message'] ?? '微信退款失败'));
                    self::syncRefundItemFailed($item, $message);
                    $errors[] = $message;
                } else {
                    $item->refund_status = RefundItem::STATUS_PROCESSING;
                    $item->refund_msg = (string)($outcome['message'] ?? '微信退款处理中');
                    $item->update_time = time();
                    $item->save();
                }
            }

            return self::refreshParentRefund($refund, implode('；', array_filter($errors)));
        });
    }

    /**
     * @notes 重试退款（三段式短事务：锁外校验快照 -> 事务外微信查单 -> 短事务应用决策）
     * @param int $refundId
     * @return array
     */
    public static function retryRefund(int $refundId): array
    {
        $record = Refund::find($refundId);
        if (!$record) {
            return [false, '退款记录不存在'];
        }

        $claim = Db::transaction(static function () use ($refundId, $record): array {
            $order = Order::where('id', (int)$record->order_id)->lock(true)->find();
            $refund = Refund::where('id', $refundId)->lock(true)->find();
            if (!$refund) {
                return ['done' => true, 'result' => [false, '退款记录不存在']];
            }
            if ((int)($refund->objection_paused ?? 0) === 1) {
                return ['done' => true, 'result' => [false, '该退款存在未核实异议，已暂停执行，请等待客服核实']];
            }
            if (!in_array((int)$refund->refund_status, [Refund::STATUS_FAILED, Refund::STATUS_PROCESSING], true)) {
                return ['done' => true, 'result' => [false, '当前状态无需重试']];
            }

            $items = RefundItem::where('refund_id', $refundId)->lock(true)->select();
            $wechatTasks = [];
            $offlineItemIds = [];
            foreach ($items as $item) {
                if ((int)$item->refund_status === RefundItem::STATUS_COMPLETED) {
                    continue;
                }
                if ((int)$item->pay_way === Payment::WAY_WECHAT) {
                    $payment = Payment::find((int)$item->payment_id);
                    $wechatTasks[] = [
                        'item_id' => (int)$item->id,
                        'payment_id' => (int)$item->payment_id,
                        'out_refund_no' => (string)$item->out_refund_no,
                        'payment_sn' => (string)($payment->payment_sn ?? ''),
                        'transaction_id' => (string)($payment->transaction_id ?? ''),
                        'pay_amount' => (float)($payment->pay_amount ?? 0),
                        'refund_amount' => (float)$item->refund_amount,
                        'terminals' => self::resolveWechatTerminals($order ?: new Order(), (int)$item->pay_terminal),
                    ];
                } else {
                    $offlineItemIds[] = (int)$item->id;
                }
            }

            return [
                'done' => false,
                'refund_id' => $refundId,
                'order_id' => (int)$record->order_id,
                'tasks' => $wechatTasks,
                'offline_item_ids' => $offlineItemIds,
            ];
        });
        if (is_array($claim) && !empty($claim['done'])) {
            return $claim['result'] ?? $claim;
        }

        // 事务外阶段：逐笔调用微信 queryRefund，零数据库锁
        $queryDecisions = [];
        foreach ((array)($claim['tasks'] ?? []) as $task) {
            $queryDecisions[] = self::queryWechatRefundDecision($task) + ['out_refund_no' => $task['out_refund_no']];
        }

        $applyResult = Db::transaction(static function () use ($refundId, $record, $queryDecisions, $claim): array {
            Order::where('id', (int)$record->order_id)->lock(true)->find();
            $refund = Refund::where('id', $refundId)->lock(true)->find();
            if (!$refund) {
                return [false, '退款记录不存在'];
            }
            if ((int)$refund->refund_status === Refund::STATUS_COMPLETED) {
                return [true, '退款已完成'];
            }
            if (!in_array((int)$refund->refund_status, [Refund::STATUS_FAILED, Refund::STATUS_PROCESSING], true)) {
                return [false, '当前状态无需重试'];
            }

            $hasPending = false;
            foreach ($queryDecisions as $decision) {
                $item = RefundItem::where('id', (int)($decision['item_id'] ?? 0))->lock(true)->find();
                if (!$item) {
                    continue;
                }
                if ((int)$item->refund_status === RefundItem::STATUS_COMPLETED) {
                    continue;
                }

                if ((string)$item->out_refund_no !== (string)$decision['out_refund_no']) {
                    return [false, '退款单号已变化，请重新核对'];
                }
                $action = (string)($decision['action'] ?? 'abort');
                if ($action === 'abort') {
                    return [false, (string)($decision['error'] ?? '退款查询校验失败')];
                }
                if ($action === 'complete') {
                    $thirdRefundNo = trim((string)($decision['third_refund_no'] ?? ''));
                    self::syncRefundItemCompleted(
                        $item,
                        $thirdRefundNo !== '' ? $thirdRefundNo : (string)$item->out_refund_no,
                        (string)($decision['message'] ?? '主动查询退款成功'),
                        (string)$refund->refund_reason,
                        $refund
                    );
                    continue;
                }
                if ($action === 'keep_processing') {
                    $item->refund_status = RefundItem::STATUS_PROCESSING;
                    $decisionMsg = trim((string)($decision['message'] ?? ''));
                    if ($decisionMsg !== '') {
                        $item->refund_msg = $decisionMsg;
                    }
                    $item->update_time = time();
                    $item->save();
                    continue;
                }
                if ($action === 'reissue_pending') {
                    // 仅微信明确 CLOSED 才换新单号
                    $item->out_refund_no = self::buildReissuedOutRefundNo((string)$refund->refund_sn, (int)$item->id);
                    $item->refund_status = RefundItem::STATUS_PENDING;
                    $item->refund_msg = (string)($decision['message'] ?? '原退款单已关闭，重新生成退款单号');
                    $item->update_time = time();
                    $item->save();
                    $hasPending = true;
                    continue;
                }

                return [false, '无法确认退款状态，未重新发送'];
            }

            foreach ((array)($claim['offline_item_ids'] ?? []) as $itemId) {
                $item = RefundItem::where('id', (int)$itemId)->lock(true)->find();
                if (!$item || (int)$item->refund_status === RefundItem::STATUS_COMPLETED) {
                    continue;
                }
                $item->refund_status = RefundItem::STATUS_PENDING;
                $item->update_time = time();
                $item->save();
                $hasPending = true;
            }

            if ($hasPending) {
                $refund->refund_status = Refund::STATUS_APPROVED;
                $refund->update_time = time();
                $refund->save();
                return ['re_dispatch' => true];
            }

            return self::refreshParentRefund($refund);
        });

        if (is_array($applyResult) && ($applyResult['re_dispatch'] ?? false) === true) {
            $refund = Refund::find($refundId);
            if (!$refund) {
                return [false, '退款记录不存在'];
            }
            return self::executeApprovedRefund($refund);
        }

        return $applyResult;
    }

    /**
     * @notes 事务外微信退款查单并分类决策（零数据库锁）
     * @param array $task
     * @return array
     */
    protected static function queryWechatRefundDecision(array $task): array
    {
        $lastError = '微信退款配置不可用';
        $terminals = !empty($task['terminals']) ? (array)$task['terminals'] : [UserTerminalEnum::WECHAT_MMP];
        foreach ($terminals as $terminal) {
            try {
                $result = (new WeChatPayService($terminal))->queryRefund((string)$task['out_refund_no']);
                $validation = WeChatPayService::validateRefundResult($result, (string)$task['payment_sn'],
                    (string)$task['transaction_id'], $task['pay_amount'], $task['refund_amount']);

                return array_merge(self::classifyRetryQueryDecision($result, $validation), [
                    'item_id' => (int)$task['item_id'],
                ]);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return array_merge(self::classifyRetryQueryDecision(null, '', $lastError), [
            'item_id' => (int)$task['item_id'],
        ]);
    }

    public static function confirmOfflineRefund(Refund $refund, string $transactionId = '', string $voucher = ''): array
    {
        // 与 executeApprovedRefund、Payment::paySuccess 统一锁顺序：先锁订单再锁退款，防死锁
        Order::where('id', (int)$refund->order_id)->lock(true)->find();
        $refund = Refund::where('id', (int)$refund->id)->lock(true)->find();
        if (!$refund) {
            return [false, '退款记录不存在'];
        }

        if ((int)$refund->is_compensation !== 1) {
            [$allowed, $message] = StaffSettlementService::guardRefundForOrder((int)$refund->order_id);
            if (!$allowed) {
                return [false, $message];
            }
        }

        $items = RefundItem::where('refund_id', (int)$refund->id)->select();
        if ($items->isEmpty()) {
            [$success, $message] = self::createRefundItems($refund);
            if (!$success) {
                self::failRefund($refund, 0.0, $message);
                return [false, $message];
            }
            $items = RefundItem::where('refund_id', (int)$refund->id)->select();
        }

        if (trim($transactionId) === '' || trim($voucher) === '') {
            return [false, '请填写实际退款流水号并上传付款凭证'];
        }
        foreach ($items as $item) {
            if ((int)$item->pay_way !== Payment::WAY_OFFLINE) {
                continue;
            }
            if ((int)$item->refund_status === RefundItem::STATUS_COMPLETED) {
                continue;
            }

            if ((int)$item->refund_status === RefundItem::STATUS_FAILED) {
                return [false, '退款子项已失败，请先点击重试退款后再确认线下打款'];
            }

            $item->refund_voucher = FileService::setFileUrl($voucher);
            $item->save();
            self::syncRefundItemCompleted(
                $item,
                $transactionId !== '' ? $transactionId : (string)$refund->refund_sn,
                '线下退款已确认',
                (string)$refund->refund_reason,
                $refund
            );
        }

        return self::refreshParentRefund($refund);
    }

    /**
     * @notes 微信退款回调处理
     * @param array $message
     * @return bool
     */
    public static function handleWechatRefundCallback(array $message): bool
    {
        $refundStatus = strtoupper((string)($message['refund_status'] ?? ''));
        $outRefundNo = trim((string)($message['out_refund_no'] ?? ''));
        if ($outRefundNo === '') {
            return false;
        }

        $item = RefundItem::where('out_refund_no', $outRefundNo)->find();
        $payment = $item ? Payment::find((int)$item->payment_id) : null;
        if (!$item || !$payment || (int)$item->pay_way !== Payment::WAY_WECHAT
            || WeChatPayService::validateRefundResult($message, (string)$payment->payment_sn,
                (string)$payment->transaction_id, $payment->pay_amount, $item->refund_amount) !== '') {
            return false;
        }
        $messageJson = json_encode($message, JSON_UNESCAPED_UNICODE) ?: '';
        if ($refundStatus === 'SUCCESS') {
            $result = self::completeRefundItemByOutRefundNo(
                $outRefundNo,
                (string)($message['refund_id'] ?? $outRefundNo),
                $messageJson
            );

            return (bool)($result['success'] ?? false);
        }

        if (in_array($refundStatus, ['ABNORMAL', 'CLOSED'], true)) {
            $refundItem = RefundItem::where('out_refund_no', $outRefundNo)->find();
            if (!$refundItem) {
                return false;
            }

            $result = self::failRefundItem(
                (int)$refundItem->id,
                '微信退款失败：' . $refundStatus . ($messageJson ? '；' . $messageJson : '')
            );

            return (bool)($result['success'] ?? false);
        }

        return false;
    }

    /**
     * @notes 通过子项退款单号完成退款
     * @param string $outRefundNo
     * @param string $thirdRefundNo
     * @param string $message
     * @return array
     */
    public static function completeRefundItemByOutRefundNo(string $outRefundNo, string $thirdRefundNo = '', string $message = ''): array
    {
        $notifyCompleted = false;
        $notifyFailed = false;
        $refundId = 0;

        $lookup = RefundItem::where('out_refund_no', $outRefundNo)->field('id, refund_id, order_id')->find();
        if (!$lookup) {
            return ['success' => false, 'message' => '退款子项不存在'];
        }

        Db::startTrans();
        try {
            if ((int)$lookup->order_id > 0) {
                Order::where('id', (int)$lookup->order_id)->lock(true)->find();
            }
            $refund = Refund::where('id', (int)$lookup->refund_id)->lock(true)->find();
            if (!$refund) {
                Db::rollback();
                return ['success' => false, 'message' => '退款单不存在'];
            }
            $refundItem = RefundItem::where('id', (int)$lookup->id)->lock(true)->find();
            if (!$refundItem) {
                Db::rollback();
                return ['success' => false, 'message' => '退款子项不存在'];
            }

            if ((int)$refundItem->refund_status === RefundItem::STATUS_COMPLETED) {
                Db::commit();
                return ['success' => true, 'message' => '已处理'];
            }

            self::syncRefundItemCompleted($refundItem, $thirdRefundNo, $message, (string)$refund->refund_reason, $refund);
            [$success, $resultMessage, $notifyCompleted, $notifyFailed] = self::refreshParentRefund($refund);
            $refundId = (int)$refund->id;

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }

        try {
            self::dispatchRefundNotifications($refundId, $notifyCompleted, $notifyFailed);
        } catch (\Throwable $e) {
            \think\facade\Log::error('退款完成通知发送失败 refund_id=' . $refundId . ' error=' . $e->getMessage());
        }

        return ['success' => $success, 'message' => $resultMessage];
    }

    /**
     * @notes 将退款子项标记为失败
     * @param int $refundItemId
     * @param string $message
     * @return array
     */
    public static function failRefundItem(int $refundItemId, string $message): array
    {
        $notifyCompleted = false;
        $notifyFailed = false;
        $refundId = 0;

        $lookup = RefundItem::where('id', $refundItemId)->field('id, refund_id, order_id')->find();
        if (!$lookup) {
            return ['success' => false, 'message' => '退款子项不存在'];
        }

        Db::startTrans();
        try {
            if ((int)$lookup->order_id > 0) {
                Order::where('id', (int)$lookup->order_id)->lock(true)->find();
            }
            $refund = Refund::where('id', (int)$lookup->refund_id)->lock(true)->find();
            if (!$refund) {
                Db::rollback();
                return ['success' => false, 'message' => '退款单不存在'];
            }
            $refundItem = RefundItem::where('id', (int)$lookup->id)->lock(true)->find();
            if (!$refundItem) {
                Db::rollback();
                return ['success' => false, 'message' => '退款子项不存在'];
            }

            if ((int)$refundItem->refund_status === RefundItem::STATUS_COMPLETED) {
                Db::commit();
                return ['success' => true, 'message' => '已处理'];
            }

            self::syncRefundItemFailed($refundItem, $message);
            [$success, $resultMessage, $notifyCompleted, $notifyFailed] = self::refreshParentRefund($refund, $message);
            $refundId = (int)$refund->id;

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }

        try {
            self::dispatchRefundNotifications($refundId, $notifyCompleted, $notifyFailed);
        } catch (\Throwable $e) {
            \think\facade\Log::error('退款失败通知发送失败 refund_id=' . $refundId . ' error=' . $e->getMessage());
        }

        return ['success' => $success, 'message' => $resultMessage];
    }

    /**
     * @notes 创建退款子项
     * @param Refund $refund
     * @return array [bool, string]
     */
    protected static function createRefundItems(Refund $refund, ?int $payWay = null): array
    {
        $plans = self::getRefundablePayments((int)$refund->order_id,
            (int)$refund->is_compensation === 1 ? (int)$refund->payment_id : 0);
        if ($payWay !== null) {
            $plans = array_values(array_filter($plans, static function (array $plan) use ($payWay): bool {
                /** @var Payment $payment */
                $payment = $plan['payment'];
                return (int)$payment->pay_way === $payWay;
            }));
        }

        if (empty($plans)) {
            return [false, $payWay === Payment::WAY_OFFLINE ? '订单缺少可退线下支付流水' : '订单缺少可退支付流水'];
        }

        $totalRefundable = round(array_sum(array_column($plans, 'left_amount')), 2);
        $needRefundAmount = round((float)$refund->refund_amount, 2);
        if ($needRefundAmount <= 0) {
            return [false, '退款金额必须大于0'];
        }

        if ($needRefundAmount > $totalRefundable) {
            return [false, '退款金额超过当前可退金额'];
        }

        $remaining = $needRefundAmount;
        $index = 1;
        $firstPaymentId = 0;

        foreach ($plans as $plan) {
            if ($remaining <= 0) {
                break;
            }

            /** @var Payment $payment */
            $payment = $plan['payment'];
            $refundAmount = round(min($remaining, (float)$plan['left_amount']), 2);
            if ($refundAmount <= 0) {
                continue;
            }

            $refundItem = RefundItem::create([
                'refund_id' => (int)$refund->id,
                'order_id' => (int)$refund->order_id,
                'payment_id' => (int)$payment->id,
                'payer_user_id' => (int)($payment->payer_user_id ?: $payment->user_id),
                'payer_name' => (string)($payment->payer_name ?? ''),
                'pay_way' => (int)$payment->pay_way,
                'pay_terminal' => UserTerminalEnum::WECHAT_MMP,
                'refund_amount' => $refundAmount,
                'refund_status' => RefundItem::STATUS_PENDING,
                'out_refund_no' => RefundItem::buildOutRefundNo((string)$refund->refund_sn, $index),
                'third_refund_no' => '',
                'refund_msg' => '',
                'create_time' => time(),
                'update_time' => time(),
            ]);

            if ($firstPaymentId <= 0) {
                $firstPaymentId = (int)$refundItem->payment_id;
            }

            $remaining = round($remaining - $refundAmount, 2);
            $index++;
        }

        if ($remaining > 0) {
            return [false, '退款金额拆分失败'];
        }

        if ($firstPaymentId > 0 && (int)($refund->payment_id ?? 0) <= 0) {
            $refund->payment_id = $firstPaymentId;
            $refund->update_time = time();
            $refund->save();
        }

        return [true, 'ok'];
    }


    /**
     * @notes 线下退款进入处理中
     * @param RefundItem $refundItem
     * @return array
     */
    protected static function markOfflineRefundProcessing(RefundItem $refundItem): array
    {
        $refundItem->refund_status = RefundItem::STATUS_PROCESSING;
        $refundItem->refund_msg = '待线下确认退款';
        $refundItem->update_time = time();
        $refundItem->save();

        return [true, '待线下确认退款'];
    }

    /**
     * @notes 将子项标记为退款成功
     * @param RefundItem $refundItem
     * @param string $thirdRefundNo
     * @param string $message
     * @param string $refundReason
     * @param Refund|null $refund
     * @return void
     */
    protected static function syncRefundItemCompleted(
        RefundItem $refundItem,
        string $thirdRefundNo = '',
        string $message = '',
        string $refundReason = '',
        ?Refund $refund = null
    ): void
    {
        if ((int)$refundItem->refund_status === RefundItem::STATUS_COMPLETED) {
            return;
        }
        $refundItem->refund_status = RefundItem::STATUS_COMPLETED;
        $refundItem->third_refund_no = $thirdRefundNo;
        $refundItem->refund_msg = $message;
        $refundItem->refund_time = time();
        $refundItem->update_time = time();
        $refundItem->save();

        $payment = Payment::where('id', (int)$refundItem->payment_id)->lock(true)->find();
        if ($payment) {
            self::applyPaymentRefund($payment, (float)$refundItem->refund_amount, $refundReason);
            self::recordRefundFinancialFlow($refundItem, $payment, $refund, $thirdRefundNo, $refundReason);
        }
    }

    /**
     * @notes 将子项标记为退款失败
     * @param RefundItem $refundItem
     * @param string $message
     * @return void
     */
    protected static function syncRefundItemFailed(RefundItem $refundItem, string $message): void
    {
        $refundItem->refund_status = RefundItem::STATUS_FAILED;
        $refundItem->refund_msg = $message;
        $refundItem->update_time = time();
        $refundItem->save();
    }

    /**
     * @notes 刷新父退款单状态
     * @param Refund $refund
     * @param string $errorMessage
     * @return array [bool, string, bool, bool]
     */
    protected static function refreshParentRefund(Refund $refund, string $errorMessage = ''): array
    {
        /** @var Collection<int, RefundItem> $items */
        $items = RefundItem::where('refund_id', (int)$refund->id)->select();
        if ($items->isEmpty()) {
            self::failRefund($refund, 0.0, $errorMessage !== '' ? $errorMessage : '退款子项不存在');
            return [false, $errorMessage !== '' ? $errorMessage : '退款子项不存在', false, true];
        }

        if ((int)$refund->refund_status === Refund::STATUS_COMPLETED) {
            return [true, '退款已完成', false, false];
        }
        $actualRefundAmount = 0.0;
        $hasProcessing = false;
        $hasPending = false;
        $hasFailed = false;
        foreach ($items as $item) {
            $itemStatus = (int)$item->refund_status;
            if ($itemStatus === RefundItem::STATUS_COMPLETED) {
                $actualRefundAmount += (float)$item->refund_amount;
                continue;
            }

            if ($itemStatus === RefundItem::STATUS_PROCESSING) {
                $hasProcessing = true;
                continue;
            }

            if ($itemStatus === RefundItem::STATUS_PENDING) {
                $hasPending = true;
                continue;
            }

            if ($itemStatus === RefundItem::STATUS_FAILED) {
                $hasFailed = true;
            }
        }
        $actualRefundAmount = round($actualRefundAmount, 2);

        $refund->actual_refund_amount = $actualRefundAmount;
        $refund->update_time = time();

        if (!$hasProcessing && !$hasPending && !$hasFailed) {
            self::completeRefund($refund, $actualRefundAmount);
            return [true, '退款完成', true, false];
        }

        if ($hasProcessing || $hasPending) {
            $refund->refund_status = Refund::STATUS_PROCESSING;
            $refund->save();
            return [true, '退款处理中', false, false];
        }

        $message = $errorMessage !== '' ? $errorMessage : '退款执行失败';
        self::failRefund($refund, $actualRefundAmount, $message);
        return [false, $message, false, true];
    }

    /**
     * @notes 退款成功后的订单与退款单同步
     * @param Refund $refund
     * @param float $actualRefundAmount
     * @return void
     */
    protected static function completeRefund(Refund $refund, float $actualRefundAmount): void
    {
        $order = Order::where('id', (int)$refund->order_id)->lock(true)->find();
        if (!$order || (int)$refund->is_compensation === 1) {
            $refund->refund_status = Refund::STATUS_COMPLETED;
            $refund->actual_refund_amount = $actualRefundAmount;
            $refund->refund_time = time();
            $refund->update_time = time();
            $refund->save();
            return;
        }

        $compensationPaymentIds = Refund::where('order_id', (int)$order->id)
            ->where('is_compensation', 1)
            ->where('payment_id', '>', 0)
            ->column('payment_id');
        $compensationPaymentIds = array_values(array_unique(array_filter(array_map('intval', $compensationPaymentIds ?: []))));

        $paymentQuery = Payment::where('order_id', (int)$order->id)
            ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED]);
        if (!empty($compensationPaymentIds)) {
            $paymentQuery->whereNotIn('id', $compensationPaymentIds);
        }
        $totalRefunded = round((float)(clone $paymentQuery)->sum('refund_amount'), 2);
        $totalPaidAmount = round((float)(clone $paymentQuery)->sum('pay_amount'), 2);
        $isFullyRefunded = $totalPaidAmount > 0 && $totalRefunded >= $totalPaidAmount;
        $sourceStatus = self::normalizeSourceOrderStatus((int)($refund->source_order_status ?? Order::STATUS_PAID));
        $shouldReleaseResources = $isFullyRefunded && !self::isOrderFinishedStatus($sourceStatus);

        $refund->refund_status = Refund::STATUS_COMPLETED;
        $refund->actual_refund_amount = $actualRefundAmount;
        $refund->refund_time = time();
        if (trim((string)$refund->refund_transaction_id) === '') {
            $thirdRefundNo = (string)RefundItem::where('refund_id', (int)$refund->id)
                ->where('third_refund_no', '<>', '')
                ->value('third_refund_no');
            if ($thirdRefundNo !== '') {
                $refund->refund_transaction_id = $thirdRefundNo;
            }
        }
        $refund->update_time = time();
        $refund->save();

        if ($shouldReleaseResources) {
            self::releaseOrderResources($order);
        }

        $order->order_status = self::resolveCompletedOrderStatus($refund, $isFullyRefunded);
        $order->pay_status = $isFullyRefunded ? Order::PAY_STATUS_FULL_REFUND : Order::PAY_STATUS_PARTIAL_REFUND;
        $order->update_time = time();
        $order->save();

        StaffScheduleConfirmLetterService::markOutdatedByOrderId((int) $order->id);
    }

    /**
     * @notes 退款失败后的订单与退款单同步
     * @param Refund $refund
     * @param float $actualRefundAmount
     * @param string $message
     * @return void
     */
    protected static function failRefund(Refund $refund, float $actualRefundAmount, string $message = ''): void
    {
        $refund->refund_status = Refund::STATUS_FAILED;
        $refund->actual_refund_amount = $actualRefundAmount;
        if ($actualRefundAmount > 0) {
            $refund->refund_time = max((int)($refund->refund_time ?? 0), time());
        }
        $refund->update_time = time();
        $refund->save();

        $order = Order::where('id', (int)$refund->order_id)->lock(true)->find();
        if (!$order || (int)$refund->is_compensation === 1) {
            return;
        }

        $order->order_status = self::normalizeSourceOrderStatus((int)($refund->source_order_status ?? Order::STATUS_PAID));
        $order->pay_status = $actualRefundAmount > 0
            ? Order::PAY_STATUS_PARTIAL_REFUND
            : self::normalizeSourcePayStatus((int)($refund->source_pay_status ?? Order::PAY_STATUS_PAID));
        $order->update_time = time();
        $order->save();
    }

    /**
     * @notes 更新支付流水退款信息
     * @param Payment $payment
     * @param float $refundAmount
     * @param string $refundReason
     * @return void
     */
    protected static function applyPaymentRefund(Payment $payment, float $refundAmount, string $refundReason = ''): void
    {
        $total = MoneyService::yuanToFen($payment->refund_amount) + MoneyService::yuanToFen($refundAmount);
        if ($total > MoneyService::yuanToFen($payment->pay_amount)) {
            throw new \RuntimeException('累计退款超过原支付流水金额');
        }
        $payment->refund_amount = $total / 100;
        $payment->refund_time = time();
        $payment->refund_reason = $refundReason;
        $payment->pay_status = $payment->refund_amount >= round((float)$payment->pay_amount, 2)
            ? Payment::STATUS_REFUNDED
            : Payment::STATUS_PAID;
        $payment->update_time = time();
        $payment->save();
    }

    /**
     * @notes 记录退款资金流水
     * @param RefundItem $refundItem
     * @param Payment $payment
     * @param Refund|null $refund
     * @param string $thirdRefundNo
     * @param string $refundReason
     * @return void
     */
    protected static function recordRefundFinancialFlow(
        RefundItem $refundItem,
        Payment $payment,
        ?Refund $refund = null,
        string $thirdRefundNo = '',
        string $refundReason = ''
    ): void {
        if (!$payment->isPlatformCollection()) {
            return;
        }
        $refund = $refund ?: Refund::find((int)$refundItem->refund_id);

        FinancialFlow::createUniqueFlow([
            'flow_type' => FinancialFlow::FLOW_TYPE_REFUND,
            'biz_type' => FinancialFlow::BIZ_TYPE_ORDER_REFUND,
            'biz_id' => (int)$refundItem->id,
            'biz_sn' => (string)($refund->refund_sn ?? $refundItem->out_refund_no),
            'order_id' => (int)$refundItem->order_id,
            'user_id' => (int)($refund->user_id ?? $payment->user_id ?? 0),
            'amount' => round((float)$refundItem->refund_amount, 2),
            'direction' => FinancialFlow::DIRECTION_OUT,
            'pay_way' => (int)$refundItem->pay_way,
            'transaction_id' => trim($thirdRefundNo) !== '' ? $thirdRefundNo : (string)($refundItem->third_refund_no ?? ''),
            'remark' => self::buildRefundFlowRemark($refundReason),
            'operator_type' => 0,
            'operator_id' => 0,
            'create_time' => max((int)($refundItem->refund_time ?? 0), time()),
        ]);
    }

    /**
     * @notes 构建退款流水备注
     * @param string $refundReason
     * @return string
     */
    protected static function buildRefundFlowRemark(string $refundReason = ''): string
    {
        $remark = trim($refundReason);
        if ($remark === '') {
            return '订单退款出账';
        }

        $maxLength = 240;
        $reason = mb_strlen($remark, 'UTF-8') > $maxLength
            ? mb_substr($remark, 0, $maxLength, 'UTF-8')
            : $remark;

        return '订单退款出账：' . $reason;
    }

    /**
     * @notes 获取订单可退支付流水
     * @param int $orderId
     * @return array<int, array{payment: Payment, left_amount: float}>
     */
    protected static function getRefundablePayments(int $orderId, int $compensationPaymentId = 0): array
    {
        $query = Payment::where('order_id', $orderId);
        if ($compensationPaymentId > 0) {
            $query->where('id', $compensationPaymentId);
        } else {
            $compensationIds = Refund::where('order_id', $orderId)->where('is_compensation', 1)->column('payment_id');
            if ($compensationIds) {
                $query->whereNotIn('id', $compensationIds);
            }
        }
        $payments = $query->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
            ->order(['pay_time' => 'desc', 'id' => 'desc'])
            ->select();

        $lists = [];
        foreach ($payments as $payment) {
            $reserved = RefundItem::where('payment_id', (int)$payment->id)
                ->where('refund_status', '<>', RefundItem::STATUS_COMPLETED)->sum('refund_amount');
            $leftAmount = (MoneyService::yuanToFen($payment->pay_amount)
                - MoneyService::yuanToFen($payment->refund_amount) - MoneyService::yuanToFen($reserved)) / 100;
            if ($leftAmount <= 0) {
                continue;
            }

            $lists[] = [
                'payment' => $payment,
                'left_amount' => $leftAmount,
            ];
        }

        return $lists;
    }

    /**
     * @notes 获取微信退款优先终端
     * @param Order $order
     * @param int $savedTerminal
     * @return array<int>
     */
    protected static function resolveWechatTerminals(Order $order, int $savedTerminal = 0): array
    {
        $terminals = [];
        if ($savedTerminal > 0) {
            $terminals[] = $savedTerminal;
        }
        $terminals[] = UserTerminalEnum::WECHAT_MMP;

        return array_values(array_unique($terminals));
    }

    /**
     * @notes 规范化来源订单状态
     * @param int $status
     * @return int
     */
    protected static function normalizeSourceOrderStatus(int $status): int
    {
        $validStatus = [
            Order::STATUS_PENDING_CONFIRM,
            Order::STATUS_PENDING_PAY,
            Order::STATUS_PAID,
            Order::STATUS_IN_SERVICE,
            Order::STATUS_COMPLETED,
            Order::STATUS_REVIEWED,
            Order::STATUS_CANCELLED,
            Order::STATUS_PAUSED,
            Order::STATUS_REFUNDED,
            Order::STATUS_USER_DELETED,
        ];

        if (in_array($status, $validStatus, true) && $status !== Order::STATUS_REFUNDED) {
            return $status;
        }

        return Order::STATUS_PAID;
    }

    /**
     * @notes 解析退款完成后的订单状态
     * @param Refund $refund
     * @param bool $isFullyRefunded
     * @return int
     */
    protected static function resolveCompletedOrderStatus(Refund $refund, bool $isFullyRefunded): int
    {
        if ($isFullyRefunded) {
            return Order::STATUS_REFUNDED;
        }

        $sourceStatus = self::normalizeSourceOrderStatus(
            (int)($refund->source_order_status ?? Order::STATUS_PAID)
        );

        return $sourceStatus;
    }

    /**
     * @notes 全额退款成功后释放订单占用资源
     * @param Order $order
     * @return void
     */
    protected static function releaseOrderResources(Order $order): void
    {
        $items = OrderItem::where('order_id', (int)$order->id)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->select();

        foreach ($items as $item) {
            if ((int)$item->schedule_id > 0) {
                // 只释放仍归属于本订单的档期，避免误释放已被其他订单重新占用的日期
                Schedule::releaseBookingForOrder((int)$item->schedule_id, (int)$order->id);
            }
        }

        OrderItem::where('order_id', (int)$order->id)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->update([
                'item_status' => OrderItem::STATUS_CANCELLED,
                'confirm_status' => 1,
                'update_time' => time(),
            ]);

        PackageBooking::releaseByOrderId((int)$order->id);
        CoupleQuestionnaireService::cancelTasksByOrder((int)$order->id, '订单全额退款自动关闭');
    }

    /**
     * @notes 规范化来源支付状态
     * @param int $status
     * @return int
     */
    protected static function normalizeSourcePayStatus(int $status): int
    {
        return in_array($status, [
            Order::PAY_STATUS_UNPAID,
            Order::PAY_STATUS_PAID,
            Order::PAY_STATUS_PARTIAL_REFUND,
            Order::PAY_STATUS_FULL_REFUND,
        ], true) ? $status : Order::PAY_STATUS_PAID;
    }

    /**
     * @notes 分发退款通知
     * @param int $refundId
     * @param bool $notifyCompleted
     * @param bool $notifyFailed
     * @return void
     */
    public static function dispatchRefundNotifications(int $refundId, bool $notifyCompleted, bool $notifyFailed): void
    {
        if ($refundId <= 0) {
            return;
        }

        if ($notifyCompleted) {
            OrderNotificationService::notifyUserAndStaffOnRefundCompleted($refundId);
        }

        if ($notifyFailed) {
            OrderNotificationService::notifyUserOnRefundFailed($refundId);
        }
    }
}
