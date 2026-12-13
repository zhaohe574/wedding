<?php

declare(strict_types=1);

/**
 * 完单后置统一管线 —— 纯内存无库单测（P1-07）。
 *
 * 不启动 ThinkPHP 应用、不连接/写入任何数据库，仅通过 vendor/autoload.php
 * 加载 OrderCompletionService 与 Order 模型（仅读取状态常量），覆盖：
 *   1. STEPS 严格包含 5 项标准步骤且顺序正确；
 *   2. COMPLETED / REVIEWED 均执行全部 5 步；
 *   3. 非完成状态与非法 orderId 被守卫拦截，0 步骤被调用；
 *   4. 故障隔离：失败步骤不阻断后续步骤；
 *   5. 排除步骤：exclude_steps 仅跳过指定步骤；
 *   6. shouldDispatchCompletion 正向/逆向判定；
 *   7. 跨入口统一收敛契约（源码接线断言）。
 *
 * 直接执行：
 *   php server/tests/unit/OrderCompletionPipelineTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\model\order\Order;
use app\common\service\OrderCompletionService;

$assertions = 0;

$assertSame = static function ($actual, $expected, string $label) use (&$assertions): void {
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

$assertFalse = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if ($condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

/** 构造记录调用顺序、可对指定步骤抛异常的注入处理器 */
$makeHandlers = static function (array &$calls, array $throwing = []): array {
    $handlers = [];
    foreach (OrderCompletionService::STEPS as $step) {
        $handlers[$step] = static function (int $orderId) use (&$calls, $step, $throwing): void {
            $calls[] = $step;
            if (in_array($step, $throwing, true)) {
                throw new RuntimeException('boom:' . $step);
            }
        };
    }
    return $handlers;
};

// ---------------------------------------------------------------------------
// 1. STEPS 严格包含 5 项标准步骤且顺序正确
// ---------------------------------------------------------------------------
$assertSame([
    OrderCompletionService::STEP_STAFF_STATS,
    OrderCompletionService::STEP_STAFF_SETTLEMENT,
    OrderCompletionService::STEP_SERVICE_CALLBACK,
    OrderCompletionService::STEP_COMPLETED_NOTICE,
    OrderCompletionService::STEP_WEDDING_MEMORIAL,
], OrderCompletionService::STEPS, 'STEPS 严格包含 5 项标准步骤且顺序正确');

// ---------------------------------------------------------------------------
// 2. COMPLETED / REVIEWED 均执行全部 5 步并返回 executed=true
// ---------------------------------------------------------------------------
foreach ([Order::STATUS_COMPLETED => 'COMPLETED', Order::STATUS_REVIEWED => 'REVIEWED'] as $status => $statusLabel) {
    $calls = [];
    $result = OrderCompletionService::handlePostCommit(1, [
        'order_status' => $status,
        'handlers' => $makeHandlers($calls),
        'suppress_log' => true,
    ]);
    $assertSame(true, $result['executed'], $statusLabel . ' 状态 executed=true');
    $assertSame('ok', $result['reason'], $statusLabel . ' 状态 reason=ok');
    $assertSame(1, $result['order_id'], $statusLabel . ' 状态回传 order_id');
    $assertSame(OrderCompletionService::STEPS, array_keys($result['steps']), $statusLabel . ' 状态步骤键顺序与 STEPS 一致');
    foreach ($result['steps'] as $step => $meta) {
        $assertSame(true, $meta['ok'], $statusLabel . ' 状态步骤 ' . $step . ' ok=true');
        $assertSame(false, $meta['skipped'], $statusLabel . ' 状态步骤 ' . $step . ' 未跳过');
        $assertSame('', $meta['error'], $statusLabel . ' 状态步骤 ' . $step . ' error 为空');
    }
    $assertSame(OrderCompletionService::STEPS, $calls, $statusLabel . ' 状态全部 5 步按序调用');
}

// ---------------------------------------------------------------------------
// 3. 非完成状态与非法 orderId 被守卫拦截，0 步骤被调用
// ---------------------------------------------------------------------------
foreach ([
    Order::STATUS_PENDING_PAY => 'STATUS_PENDING_PAY',
    Order::STATUS_IN_SERVICE => 'STATUS_IN_SERVICE',
    Order::STATUS_CANCELLED => 'STATUS_CANCELLED',
    Order::STATUS_REFUNDED => 'STATUS_REFUNDED',
] as $badStatus => $badLabel) {
    $calls = [];
    $result = OrderCompletionService::handlePostCommit(5, [
        'order_status' => $badStatus,
        'handlers' => $makeHandlers($calls),
        'suppress_log' => true,
    ]);
    $assertSame(false, $result['executed'], $badLabel . ' 状态被拦截');
    $assertSame('status_not_completed', $result['reason'], $badLabel . ' 状态原因 status_not_completed');
    $assertSame($badStatus, $result['order_status'], $badLabel . ' 状态回传 order_status');
    $assertSame([], $result['steps'], $badLabel . ' 状态 0 步骤');
    $assertSame([], $calls, $badLabel . ' 状态 0 处理器调用');
}

foreach ([0, -1] as $badOrderId) {
    $calls = [];
    $result = OrderCompletionService::handlePostCommit($badOrderId, [
        'order_status' => Order::STATUS_COMPLETED,
        'handlers' => $makeHandlers($calls),
        'suppress_log' => true,
    ]);
    $assertSame(false, $result['executed'], 'orderId=' . $badOrderId . ' 被拦截');
    $assertSame('invalid_order_id', $result['reason'], 'orderId=' . $badOrderId . ' 原因 invalid_order_id');
    $assertSame([], $result['steps'], 'orderId=' . $badOrderId . ' 0 步骤');
    $assertSame([], $calls, 'orderId=' . $badOrderId . ' 0 处理器调用');
}

// ---------------------------------------------------------------------------
// 4. 故障隔离：staff_settlement 与 service_callback 抛异常，后续步骤依然执行
// ---------------------------------------------------------------------------
$calls = [];
$result = OrderCompletionService::handlePostCommit(2, [
    'order_status' => Order::STATUS_COMPLETED,
    'handlers' => $makeHandlers($calls, [
        OrderCompletionService::STEP_STAFF_SETTLEMENT,
        OrderCompletionService::STEP_SERVICE_CALLBACK,
    ]),
    'suppress_log' => true,
]);
$assertSame(true, $result['executed'], '故障隔离整体仍 executed=true');
$assertSame(OrderCompletionService::STEPS, $calls, '故障隔离仍按序尝试全部 5 步');
$assertSame(true, $result['steps'][OrderCompletionService::STEP_STAFF_STATS]['ok'], 'staff_stats 成功');
$assertSame(false, $result['steps'][OrderCompletionService::STEP_STAFF_SETTLEMENT]['ok'], 'staff_settlement 精准标记 ok=false');
$assertTrue(
    str_contains($result['steps'][OrderCompletionService::STEP_STAFF_SETTLEMENT]['error'], 'boom:staff_settlement'),
    'staff_settlement 记录错误文本'
);
$assertSame(false, $result['steps'][OrderCompletionService::STEP_SERVICE_CALLBACK]['ok'], 'service_callback 精准标记 ok=false');
$assertTrue(
    str_contains($result['steps'][OrderCompletionService::STEP_SERVICE_CALLBACK]['error'], 'boom:service_callback'),
    'service_callback 记录错误文本'
);
$assertSame(true, $result['steps'][OrderCompletionService::STEP_COMPLETED_NOTICE]['ok'], 'order_completed_notice 依然 100% 成功');
$assertSame(true, $result['steps'][OrderCompletionService::STEP_WEDDING_MEMORIAL]['ok'], 'wedding_memorial_draft 依然 100% 成功');

// ---------------------------------------------------------------------------
// 5. 排除步骤：exclude_steps 仅跳过指定步骤，其余 4 步正常执行
// ---------------------------------------------------------------------------
$calls = [];
$result = OrderCompletionService::handlePostCommit(3, [
    'order_status' => Order::STATUS_COMPLETED,
    'handlers' => $makeHandlers($calls),
    'exclude_steps' => [OrderCompletionService::STEP_COMPLETED_NOTICE],
    'suppress_log' => true,
]);
$assertSame(true, $result['executed'], '排除步骤整体仍 executed=true');
$assertSame(true, $result['steps'][OrderCompletionService::STEP_COMPLETED_NOTICE]['ok'], '排除步骤 ok=true');
$assertSame(true, $result['steps'][OrderCompletionService::STEP_COMPLETED_NOTICE]['skipped'], '排除步骤 skipped=true');
$assertSame('', $result['steps'][OrderCompletionService::STEP_COMPLETED_NOTICE]['error'], '排除步骤 error 为空');
$assertSame([
    OrderCompletionService::STEP_STAFF_STATS,
    OrderCompletionService::STEP_STAFF_SETTLEMENT,
    OrderCompletionService::STEP_SERVICE_CALLBACK,
    OrderCompletionService::STEP_WEDDING_MEMORIAL,
], $calls, '仅跳过通知，其余 4 步按序执行');

// ---------------------------------------------------------------------------
// 6. shouldDispatchCompletion 重放与异常回调逆向判定
// ---------------------------------------------------------------------------
$assertTrue(
    OrderCompletionService::shouldDispatchCompletion([
        'order_id' => 10, 'should_notify' => true, 'should_notify_completed' => true,
    ]),
    '尾款首次成功返回 true'
);
$assertFalse(
    OrderCompletionService::shouldDispatchCompletion([
        'order_id' => 10, 'should_notify' => false, 'should_notify_completed' => false,
    ]),
    '重复支付回调返回 false'
);
$assertFalse(
    OrderCompletionService::shouldDispatchCompletion([
        'order_id' => 10, 'should_notify' => true, 'should_notify_completed' => false,
    ]),
    '定金/全款未完单返回 false'
);
$assertFalse(
    OrderCompletionService::shouldDispatchCompletion([
        'order_id' => 10, 'should_notify' => false, 'late_callback_exception' => true,
    ]),
    '迟到异常回调返回 false'
);
$assertFalse(
    OrderCompletionService::shouldDispatchCompletion([
        'should_notify' => true, 'should_notify_completed' => true,
    ]),
    '缺少 order_id 返回 false'
);
$assertFalse(
    OrderCompletionService::shouldDispatchCompletion([
        'order_id' => 0, 'should_notify' => true, 'should_notify_completed' => true,
    ]),
    'order_id=0 返回 false'
);

// ---------------------------------------------------------------------------
// 7. 跨入口统一收敛契约（源码接线断言）
// ---------------------------------------------------------------------------
$appDir = $serverRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'common';

$paymentSrc = (string) file_get_contents($appDir . DIRECTORY_SEPARATOR . 'model' . DIRECTORY_SEPARATOR . 'order' . DIRECTORY_SEPARATOR . 'Payment.php');
$payNotifySrc = (string) file_get_contents($appDir . DIRECTORY_SEPARATOR . 'logic' . DIRECTORY_SEPARATOR . 'PayNotifyLogic.php');
$orderSrc = (string) file_get_contents($appDir . DIRECTORY_SEPARATOR . 'model' . DIRECTORY_SEPARATOR . 'order' . DIRECTORY_SEPARATOR . 'Order.php');
$weddingSrc = (string) file_get_contents($appDir . DIRECTORY_SEPARATOR . 'service' . DIRECTORY_SEPARATOR . 'WeddingLiveExecutionService.php');
$callbackSrc = (string) file_get_contents($appDir . DIRECTORY_SEPARATOR . 'model' . DIRECTORY_SEPARATOR . 'aftersale' . DIRECTORY_SEPARATOR . 'ServiceCallback.php');

$assertFalse(str_contains($paymentSrc, 'refreshServiceStatsByOrder'), 'Payment.php 事务内已无 refreshServiceStatsByOrder');
$assertFalse(str_contains($paymentSrc, 'tryGenerateStaffSettlement'), 'Payment.php 已无 tryGenerateStaffSettlement');
$assertFalse(str_contains($paymentSrc, 'notifyOnOrderCompleted'), 'Payment.php 已无 notifyOnOrderCompleted');

$assertTrue(str_contains($payNotifySrc, 'OrderCompletionService::shouldDispatchCompletion'), 'PayNotifyLogic 通过 shouldDispatchCompletion 统一派发');
$assertTrue(str_contains($payNotifySrc, 'Order::handleCompletedPostCommit'), 'PayNotifyLogic 调用 Order::handleCompletedPostCommit');
$assertFalse(str_contains($payNotifySrc, 'ServiceCallback::autoCreateAfterServiceCallback'), 'PayNotifyLogic 已无散落的 ServiceCallback 调用');

$assertTrue(str_contains($orderSrc, 'OrderCompletionService::handlePostCommit'), 'Order.php 委托 OrderCompletionService::handlePostCommit');

$assertTrue(
    str_contains($weddingSrc, "where('memorial_status', OrderWeddingWorkspace::MEMORIAL_NONE)"),
    'WeddingLiveExecutionService::onOrderCompleted 含 MEMORIAL_NONE 条件更新'
);

$assertTrue(str_contains($callbackSrc, 'Db::transaction'), 'ServiceCallback 含 Db::transaction');
$assertTrue(str_contains($callbackSrc, 'lock(true)'), 'ServiceCallback 含 lock(true)');

echo "OK: {$assertions} assertions passed\n";
