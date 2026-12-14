<?php
declare(strict_types=1);

use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use app\common\service\OrderRefundService;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/../support/TestDbBootstrap.php';

// 只测试数据库内的准备、认领和恢复。外部发送仅用计数器模拟。
final class LocalRefundQueue extends OrderRefundService
{
    public static function prepare(Refund $refund): array
    {
        return self::claimRefundItemsForExecution($refund)['tasks'];
    }

    public static function take(array $task): bool
    {
        return self::beginWechatDispatch($task);
    }
}

$db = WeddingTestDbBootstrap::boot('refund_dispatch');
try {
    $order = Order::create([
        'order_sn' => 'RECOVER_ORDER', 'user_id' => 1, 'pay_amount' => 100, 'total_amount' => 100,
        'paid_amount' => 100, 'order_status' => Order::STATUS_PAID, 'pay_status' => Order::PAY_STATUS_PAID,
    ]);
    $refund = Refund::create([
        'refund_sn' => 'RECOVER_REFUND', 'user_id' => 1, 'order_id' => $order->id,
        'refund_amount' => 40, 'refund_type' => Refund::TYPE_ADMIN, 'refund_status' => Refund::STATUS_APPROVED,
    ]);
    foreach ([1, 2] as $index) {
        $paymentId = Db::name('payment')->insertGetId([
            'order_id' => $order->id, 'user_id' => 1, 'payment_sn' => 'RECOVER_PAY_' . $index,
            'transaction_id' => 'LOCAL_TX_' . $index, 'pay_amount' => 50, 'pay_status' => Payment::STATUS_PAID,
            'pay_way' => Payment::WAY_WECHAT,
        ]);
        Db::name('refund_item')->insert([
            'refund_id' => $refund->id, 'order_id' => $order->id, 'payment_id' => $paymentId,
            'pay_way' => Payment::WAY_WECHAT, 'refund_amount' => 20,
            'out_refund_no' => 'RECOVER_ITEM_' . $index, 'refund_status' => RefundItem::STATUS_PENDING,
        ]);
    }
    $first = LocalRefundQueue::prepare($refund);
    $retry = LocalRefundQueue::prepare($refund);
    if (count($retry) !== 2 || array_column($first, 'out_refund_no') !== array_column($retry, 'out_refund_no')) {
        throw new RuntimeException('准备后中断未能复用原单号');
    }
    if (!LocalRefundQueue::take($first[0]) || LocalRefundQueue::take($retry[0])) {
        throw new RuntimeException('同一笔退款重复认领');
    }
    $recoverable = array_map('intval', LocalRefundQueue::pendingWechatRefundIds());
    $remaining = LocalRefundQueue::prepare($refund);
    if ($recoverable !== [(int)$refund->id] || count($remaining) !== 1
        || $remaining[0]['out_refund_no'] !== $first[1]['out_refund_no']) {
        throw new RuntimeException('仅允许接续未发送的子项');
    }
    $sent = 0;
    foreach ([$remaining[0], $first[1], $retry[1]] as $task) {
        if (LocalRefundQueue::take($task)) {
            $sent++;
        }
    }
    if ($sent !== 1 || LocalRefundQueue::pendingWechatRefundIds() || LocalRefundQueue::prepare($refund)) {
        throw new RuntimeException('已认领或结果未知的退款不得自动再发');
    }
    $item = $first[0];
    Db::name('refund_item')->where('id', $item['item_id'])->update(['update_time' => time() - 301]);
    LocalRefundQueue::flagUnverifiedDispatch((int)$item['item_id'], $item['out_refund_no']);
    $row = Db::name('refund_item')->find($item['item_id']);
    if (!str_contains($row['refund_msg'], '核对') || (int)$row['refund_status'] !== RefundItem::STATUS_PROCESSING
        || $row['out_refund_no'] !== $item['out_refund_no'] || LocalRefundQueue::take($item)) {
        throw new RuntimeException('无法查证时必须保留原号、明确提示且禁止重发');
    }
    echo "OK: 准备中断、分笔中断、重复调度、未知结果均通过\n";
} finally {
    $db->teardown();
}
