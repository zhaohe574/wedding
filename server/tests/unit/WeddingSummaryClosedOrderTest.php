<?php
declare(strict_types=1);

/**
 * 个人中心备婚卡片已关闭订单过滤与生命周期联动单元测试（零数据库）。
 *
 * 直接执行：
 *   php server/tests/unit/WeddingSummaryClosedOrderTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once $serverRoot . '/vendor/topthink/framework/src/helper.php';
$app = new \think\App($serverRoot);

use app\api\logic\V2Logic;
use app\common\model\order\Order;
use app\common\service\OrderRefundService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingWorkspaceService;

$assertions = 0;

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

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

$activeBase = static function (array $overrides = []): array {
    return array_merge([
        'id' => 100,
        'order_type' => Order::TYPE_NORMAL,
        'order_status' => Order::STATUS_PENDING_SERVICE,
        'pay_status' => Order::PAY_STATUS_PAID,
        'deposit_paid' => 1,
        'balance_paid' => 0,
        'deposit_amount' => '3000.00',
        'balance_amount' => '7000.00',
        'paid_amount' => '3000.00',
        'pay_amount' => '10000.00',
        'total_amount' => '12000.00',
        'is_paused' => 0,
        'complete_time' => 0,
        'service_date' => '2099-12-20',
        'pay_voucher' => '',
        'pay_voucher_status' => 0,
        'delete_time' => null,
    ], $overrides);
};

try {
    // ----------------------------------------------------------------
    // 1. isClosedOrderState：关闭态全覆盖
    // ----------------------------------------------------------------
    $closedCases = [
        '已取消' => ['order_status' => Order::STATUS_CANCELLED],
        '已退款' => ['order_status' => Order::STATUS_REFUNDED],
        '用户已删除' => ['order_status' => Order::STATUS_USER_DELETED],
        '退款中+全额退款脏数据' => [
            'order_status' => Order::STATUS_REFUNDING,
            'pay_status' => Order::PAY_STATUS_FULL_REFUND,
        ],
        '软删 delete_time' => ['delete_time' => 1700000000],
        '商单' => ['order_type' => Order::TYPE_COMMERCIAL],
    ];
    foreach ($closedCases as $label => $overrides) {
        $assertTrue(
            WeddingAccessService::isClosedOrderState($activeBase($overrides)),
            'isClosedOrderState 关闭态：' . $label
        );
    }

    // ----------------------------------------------------------------
    // 2. isClosedOrderState：活跃态全覆盖
    // ----------------------------------------------------------------
    $activeCases = [
        '待确认' => ['order_status' => Order::STATUS_PENDING_CONFIRM, 'pay_status' => Order::PAY_STATUS_UNPAID, 'deposit_paid' => 0, 'paid_amount' => '0.00'],
        '待支付' => ['order_status' => Order::STATUS_PENDING_PAY, 'pay_status' => Order::PAY_STATUS_UNPAID, 'deposit_paid' => 0, 'paid_amount' => '0.00'],
        '待服务' => ['order_status' => Order::STATUS_PENDING_SERVICE],
        '服务中' => ['order_status' => Order::STATUS_IN_SERVICE],
        '已完成' => ['order_status' => Order::STATUS_COMPLETED],
        '已评价' => ['order_status' => Order::STATUS_REVIEWED],
        '已暂停' => ['order_status' => Order::STATUS_PAUSED],
        '退款中+已支付' => ['order_status' => Order::STATUS_REFUNDING, 'pay_status' => Order::PAY_STATUS_PAID],
    ];
    foreach ($activeCases as $label => $overrides) {
        $assertTrue(
            !WeddingAccessService::isClosedOrderState($activeBase($overrides)),
            'isClosedOrderState 活跃态：' . $label
        );
    }

    // ----------------------------------------------------------------
    // 3. deriveLifecycleForOrder
    // ----------------------------------------------------------------
    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrder($activeBase(['order_status' => Order::STATUS_CANCELLED])),
        'deriveLifecycleForOrder 取消订单 -> closed'
    );
    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrder($activeBase([
            'order_status' => Order::STATUS_REFUNDING,
            'pay_status' => Order::PAY_STATUS_FULL_REFUND,
        ])),
        'deriveLifecycleForOrder 全额退款脏数据 -> closed'
    );
    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrder($activeBase(['delete_time' => 1700000000])),
        'deriveLifecycleForOrder 软删订单 -> closed'
    );
    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrder($activeBase(['order_type' => Order::TYPE_COMMERCIAL])),
        'deriveLifecycleForOrder 商单 -> closed'
    );
    $assertSame(
        'preparing',
        WeddingAccessService::deriveLifecycleForOrder($activeBase()),
        'deriveLifecycleForOrder 已付待服务 -> preparing'
    );
    $assertSame(
        'booking',
        WeddingAccessService::deriveLifecycleForOrder($activeBase([
            'order_status' => Order::STATUS_PENDING_PAY,
            'pay_status' => Order::PAY_STATUS_UNPAID,
            'deposit_paid' => 0,
            'paid_amount' => '0.00',
        ])),
        'deriveLifecycleForOrder 待支付 -> booking'
    );

    // ----------------------------------------------------------------
    // 4. deriveLifecycleForOrders
    // ----------------------------------------------------------------
    $cancelled = $activeBase(['id' => 1, 'order_status' => Order::STATUS_CANCELLED]);
    $paidPending = $activeBase(['id' => 2]);
    $pendingPay = $activeBase([
        'id' => 3,
        'order_status' => Order::STATUS_PENDING_PAY,
        'pay_status' => Order::PAY_STATUS_UNPAID,
        'deposit_paid' => 0,
        'paid_amount' => '0.00',
    ]);
    $pastCompleted = $activeBase([
        'id' => 4,
        'order_status' => Order::STATUS_COMPLETED,
        'complete_time' => 1700000000,
        'service_date' => '2020-01-01',
        'pay_status' => Order::PAY_STATUS_PAID,
        'balance_paid' => 1,
    ]);
    $weddingDay = $activeBase([
        'id' => 5,
        'order_status' => Order::STATUS_IN_SERVICE,
        'service_date' => date('Y-m-d'),
    ]);

    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrders([$cancelled]),
        'deriveLifecycleForOrders 全关闭订单 -> closed'
    );
    $assertSame(
        'closed',
        WeddingAccessService::deriveLifecycleForOrders([$cancelled, $activeBase([
            'id' => 6,
            'order_status' => Order::STATUS_REFUNDED,
        ])]),
        'deriveLifecycleForOrders 全退款/取消订单 -> closed'
    );
    $assertSame(
        'preparing',
        WeddingAccessService::deriveLifecycleForOrders([$cancelled, $paidPending]),
        'deriveLifecycleForOrders 取消 + 已付待服务 -> preparing'
    );
    $assertSame(
        'booking',
        WeddingAccessService::deriveLifecycleForOrders([$cancelled, $pendingPay]),
        'deriveLifecycleForOrders 取消 + 待支付 -> booking'
    );
    $assertSame(
        'post_wedding',
        WeddingAccessService::deriveLifecycleForOrders([$cancelled, $pastCompleted]),
        'deriveLifecycleForOrders 取消 + 已完成过去婚期 -> post_wedding'
    );
    $assertSame(
        'wedding_day',
        WeddingAccessService::deriveLifecycleForOrders([$pastCompleted, $weddingDay]),
        'deriveLifecycleForOrders post_wedding + wedding_day -> wedding_day'
    );
    $assertSame(
        'preparing',
        WeddingAccessService::deriveLifecycleForOrders([], 'preparing'),
        'deriveLifecycleForOrders 空数组 -> fallback'
    );

    // ----------------------------------------------------------------
    // 5. resolvePreferredOrderId
    // ----------------------------------------------------------------
    $assertSame(
        2,
        WeddingAccessService::resolvePreferredOrderId([$cancelled, $paidPending]),
        'resolvePreferredOrderId 取消单在前 + 有效单在后 -> 选有效单'
    );
    $assertSame(
        2,
        WeddingAccessService::resolvePreferredOrderId([$pendingPay, $paidPending]),
        'resolvePreferredOrderId 待支付在前 + 已锁档在后 -> 选已锁档单'
    );
    $assertSame(
        3,
        WeddingAccessService::resolvePreferredOrderId([$paidPending, $pendingPay], 3),
        'resolvePreferredOrderId 显式 preferred 指向有效单 -> 优先返回该单'
    );
    $assertSame(
        2,
        WeddingAccessService::resolvePreferredOrderId([$cancelled, $paidPending], 1),
        'resolvePreferredOrderId 显式 preferred 指向已取消单 -> 忽略并返回活跃单'
    );
    $assertSame(
        0,
        WeddingAccessService::resolvePreferredOrderId([$cancelled], 0, false),
        'resolvePreferredOrderId 全关闭 fallbackClosed=false -> 0'
    );
    $assertSame(
        1,
        WeddingAccessService::resolvePreferredOrderId([$cancelled], 0, true),
        'resolvePreferredOrderId 全关闭 fallbackClosed=true -> 首条历史单'
    );
    $assertSame(
        1,
        WeddingAccessService::resolvePreferredOrderId([
            $cancelled,
            $activeBase(['id' => 7, 'order_status' => Order::STATUS_REFUNDED, 'pay_status' => Order::PAY_STATUS_FULL_REFUND]),
        ], 0, true),
        'resolvePreferredOrderId 全关闭时回退首条正整数 id'
    );
    $assertSame(
        0,
        WeddingAccessService::resolvePreferredOrderId([], 0, true),
        'resolvePreferredOrderId 空订单列表 -> 0'
    );
    $assertSame(
        2,
        WeddingAccessService::resolvePreferredOrderId([
            $activeBase(['id' => 8, 'order_status' => Order::STATUS_PENDING_CONFIRM]),
            $activeBase(['id' => 2, 'order_status' => Order::STATUS_PENDING_SERVICE, 'deposit_paid' => 1]),
        ], 0, false),
        'resolvePreferredOrderId 按优先级选择已付单而非待确认单'
    );
    $assertSame(
        10,
        WeddingAccessService::resolvePreferredOrderId([
            $activeBase(['id' => 9, 'order_status' => Order::STATUS_PENDING_PAY, 'pay_status' => Order::PAY_STATUS_UNPAID, 'deposit_paid' => 0, 'paid_amount' => '0.00']),
            $activeBase(['id' => 10, 'order_status' => Order::STATUS_PENDING_SERVICE, 'deposit_paid' => 1]),
        ], 0, false),
        'resolvePreferredOrderId 待支付领先但已付单优先级更高'
    );
    $assertSame(
        WeddingAccessService::resolvePreferredOrderId([
            $activeBase(['id' => 21, 'order_status' => Order::STATUS_COMPLETED, 'complete_time' => 1700000000, 'balance_paid' => 1, 'service_date' => '2020-01-01']),
            $activeBase(['id' => 20, 'order_status' => Order::STATUS_COMPLETED, 'complete_time' => 1700000000, 'balance_paid' => 1, 'service_date' => '2020-01-01']),
            $activeBase(['id' => 22, 'order_status' => Order::STATUS_REVIEWED, 'complete_time' => 1700000000, 'balance_paid' => 1, 'service_date' => '2020-01-01', 'deposit_paid' => 1]),
        ], 0, false),
        21,
        'resolvePreferredOrderId 同优先级保持输入顺序'
    );

    // ----------------------------------------------------------------
    // 6. 反射与源码契约检查
    // ----------------------------------------------------------------
    $refGetSummaries = new ReflectionMethod(WeddingAccessService::class, 'getWeddingSummariesForUser');
    $assertTrue($refGetSummaries->isPublic() && $refGetSummaries->isStatic(), 'getWeddingSummariesForUser 必须为 public static');
    $getSummariesParams = $refGetSummaries->getParameters();
    $assertSame(2, count($getSummariesParams), 'getWeddingSummariesForUser 接收 2 个参数（含默认 preferredOrderId）');
    $assertTrue($getSummariesParams[1]->isDefaultValueAvailable(), 'getWeddingSummariesForUser 第 2 参数必须有默认值');
    $assertSame(0, $getSummariesParams[1]->getDefaultValue(), 'getWeddingSummariesForUser 第 2 参数默认值为 0');
    $assertSame('int', (string)$getSummariesParams[1]->getType(), 'getWeddingSummariesForUser 第 2 参数类型为 int');

    $refBuildSummary = new ReflectionMethod(WeddingAccessService::class, 'buildWeddingSummary');
    $assertTrue($refBuildSummary->isPublic() && $refBuildSummary->isStatic(), 'buildWeddingSummary 必须为 public static');
    $buildSummaryParams = $refBuildSummary->getParameters();
    $assertSame(6, count($buildSummaryParams), 'buildWeddingSummary 接收 6 个参数');
    $assertSame('excludeClosedOrders', $buildSummaryParams[3]->getName(), 'buildWeddingSummary 第 4 参数为 excludeClosedOrders');
    $assertSame(false, $buildSummaryParams[3]->getDefaultValue(), 'buildWeddingSummary excludeClosedOrders 默认 false（后台全量历史单）');
    $assertSame('preloadedOrders', $buildSummaryParams[4]->getName(), 'buildWeddingSummary 第 5 参数为 preloadedOrders');
    $assertSame(null, $buildSummaryParams[4]->getDefaultValue(), 'buildWeddingSummary preloadedOrders 默认 null');
    $assertSame('preferredOrderId', $buildSummaryParams[5]->getName(), 'buildWeddingSummary 第 6 参数为 preferredOrderId');
    $assertSame(0, $buildSummaryParams[5]->getDefaultValue(), 'buildWeddingSummary preferredOrderId 默认 0');

    $refSync = new ReflectionMethod(WeddingAccessService::class, 'syncWeddingLifecycleByOrderId');
    $assertTrue($refSync->isPublic() && $refSync->isStatic(), 'syncWeddingLifecycleByOrderId 必须为 public static');
    $assertSame('void', (string)$refSync->getReturnType(), 'syncWeddingLifecycleByOrderId 返回 void');

    $refLoad = new ReflectionMethod(WeddingAccessService::class, 'loadLinkedOrdersByWeddingIds');
    $assertTrue($refLoad->isProtected() && $refLoad->isStatic(), 'loadLinkedOrdersByWeddingIds 必须为 protected static');

    $refDeriveOrders = new ReflectionMethod(WeddingAccessService::class, 'deriveLifecycleForOrders');
    $assertTrue($refDeriveOrders->isPublic() && $refDeriveOrders->isStatic(), 'deriveLifecycleForOrders 必须为 public static');
    $deriveParams = $refDeriveOrders->getParameters();
    $assertSame(2, count($deriveParams), 'deriveLifecycleForOrders 接收 2 个参数');
    $assertSame('closed', $deriveParams[1]->getDefaultValue(), 'deriveLifecycleForOrders fallback 默认 closed');

    $refResolve = new ReflectionMethod(WeddingAccessService::class, 'resolvePreferredOrderId');
    $assertTrue($refResolve->isPublic() && $refResolve->isStatic(), 'resolvePreferredOrderId 必须为 public static');
    $resolveParams = $refResolve->getParameters();
    $assertSame(3, count($resolveParams), 'resolvePreferredOrderId 接收 3 个参数');
    $assertSame(false, $resolveParams[2]->getDefaultValue(), 'resolvePreferredOrderId fallbackClosed 默认 false');

    $refOrderAfterUpdate = new ReflectionMethod(Order::class, 'onAfterUpdate');
    $assertTrue($refOrderAfterUpdate->isPublic() && $refOrderAfterUpdate->isStatic(), 'Order::onAfterUpdate 必须为 public static');

    $serverRoot = $app->getRootPath();
    $serviceSource = (string)file_get_contents($serverRoot . 'app/common/service/WeddingAccessService.php');
    $v2Source = (string)file_get_contents($serverRoot . 'app/api/logic/V2Logic.php');
    $orderSource = (string)file_get_contents($serverRoot . 'app/common/model/order/Order.php');
    $workspaceSource = (string)file_get_contents($serverRoot . 'app/common/service/WeddingWorkspaceService.php');
    $refundSource = (string)file_get_contents($serverRoot . 'app/common/service/OrderRefundService.php');
    $adminControllerSource = (string)file_get_contents($serverRoot . 'app/adminapi/controller/ops/WeddingController.php');

    $assertTrue(
        str_contains($serviceSource, 'public const CLOSED_ORDER_STATUSES'),
        'WeddingAccessService 必须定义 CLOSED_ORDER_STATUSES 常量'
    );
    $assertTrue(
        str_contains($serviceSource, 'private const SUMMARY_ORDER_FIELDS'),
        'WeddingAccessService 必须定义 SUMMARY_ORDER_FIELDS 常量'
    );
    $assertTrue(
        str_contains($serviceSource, "if (empty(\$activeOrders)) {\n                continue;\n            }")
            || (bool)preg_match('/getWeddingSummariesForUser.*?if \(empty\(\$activeOrders\)\)\s*\{\s*continue;\s*\}/s', $serviceSource),
        'getWeddingSummariesForUser 必须跳过无活跃订单的婚礼'
    );
    $assertTrue(
        str_contains($serviceSource, "\$ordersByWedding = self::loadLinkedOrdersByWeddingIds(\$weddingIds)"),
        'getWeddingSummariesForUser 必须批量加载关联订单'
    );
    $assertTrue(
        str_contains($serviceSource, 'array_unshift($summaries, $preferredSummary)'),
        'getWeddingSummariesForUser 必须按 preferredOrderId 置顶'
    );
    $assertTrue(
        str_contains($serviceSource, "\$primaryOrderId = self::resolvePreferredOrderId(\$visibleOrders, \$preferredOrderId, !\$excludeClosedOrders)"),
        'buildWeddingSummary 必须通过 resolvePreferredOrderId 计算主订单'
    );
    $assertTrue(
        str_contains($serviceSource, "'can_invite_partner' => !\$isClosed && !\$disputed"),
        'can_invite_partner 必须有 !$isClosed 守卫'
    );
    $assertTrue(
        str_contains($serviceSource, "'can_send_claim_card' => !\$isClosed && !\$disputed"),
        'can_send_claim_card 必须有 !$isClosed 守卫'
    );
    $assertTrue(
        str_contains($serviceSource, 'if (self::isClosedOrderState($data))') && str_contains($serviceSource, "return 'closed';"),
        'deriveLifecycleForOrder 必须通过 isClosedOrderState 判定关闭态'
    );
    $assertTrue(
        str_contains($serviceSource, 'try {') && str_contains($serviceSource, 'catch (\\Throwable $e)'),
        'syncWeddingLifecycleByOrderId 必须有异常兜底'
    );
    $assertTrue(
        str_contains($serviceSource, "->where('lifecycle_status', '<>', \$lifecycle)"),
        'syncWeddingLifecycleByOrderId 必须仅当前值不同才更新'
    );

    $assertTrue(
        str_contains($v2Source, 'WeddingAccessService::getWeddingSummariesForUser($userId, (int)($wedding[\'order_id\'] ?? 0))'),
        'V2Logic::me 必须把主婚期订单 ID 作为 preferredOrderId 传入'
    );
    $assertTrue(
        str_contains($v2Source, "isClosedOrderState(\$detail)"),
        'V2Logic::order 必须先判断订单是否已关闭'
    );
    $assertTrue(
        str_contains($v2Source, 'buildWeddingSummary((int)$access[\'wedding_id\'], $userId, null, true, null, $orderId)'),
        'V2Logic::order 必须以 excludeClosedOrders=true 且排除关闭单构建摘要'
    );
    $assertTrue(
        !preg_match('/\bDb::(table|name|query)\s*\(/', $v2Source),
        'V2Logic 不得直接拼 SQL'
    );

    $assertTrue(
        str_contains($orderSource, 'public static function onAfterUpdate(self $order): void'),
        'Order 必须新增 onAfterUpdate'
    );
    $assertTrue(
        str_contains($orderSource, "['order_status', 'pay_status', 'service_date', 'delete_time']"),
        'Order::onAfterUpdate 必须监听状态/支付/婚期/软删字段'
    );
    $assertTrue(
        str_contains($orderSource, 'WeddingAccessService::syncWeddingLifecycleByOrderId((int)$order->id)'),
        'Order::onAfterUpdate 必须同步 WeddingAccessService 生命周期'
    );

    $assertTrue(
        str_contains($workspaceSource, 'WeddingAccessService::buildWeddingSummary($weddingId, $userId, null, true, null, $wsOrderId)'),
        'getCoupleHubData 必须以当前工作台订单为主订单并排除关闭单'
    );

    $assertTrue(
        str_contains($refundSource, "CoupleQuestionnaireService::cancelTasksByOrder((int)\$order->id, '订单全额退款自动关闭')"),
        'releaseOrderResources 必须关闭未填问卷任务'
    );
    $assertTrue(
        substr_count($refundSource, "CoupleQuestionnaireService::cancelTasksByOrder(") === 1,
        'releaseOrderResources 仅新增一次问卷任务关闭调用'
    );

    $assertTrue(
        substr_count($adminControllerSource, 'WeddingAccessService::buildWeddingSummary(') === 2,
        '管理后台 WeddingController 仍保留两处摘要调用'
    );
    $assertTrue(
        !preg_match('/buildWeddingSummary(?:[^;]*?)true/', $adminControllerSource),
        '管理后台 WeddingController 必须保持默认全量历史单语义（不传 excludeClosedOrders=true）'
    );

    echo sprintf("WeddingSummaryClosedOrderTest 通过：%d 条断言\n", $assertions);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
