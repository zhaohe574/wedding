<?php
declare(strict_types=1);

/**
 * 退款流程拆短事务消除外部微信 HTTP 长锁（P1-12）纯内存无库单测。
 *
 * 仅通过 vendor/autoload.php 加载服务类，调用纯静态状态裁决方法与三段式编排
 * runThreePhaseExecution，并用反射对源码接线做契约断言；不启动 ThinkPHP 应用、
 * 不连接或写入任何数据库。
 *
 * 覆盖：
 *   1. runThreePhaseExecution：外部调用期间无活跃事务、认领早退时外部调用次数为 0
 *   2. classifyWechatRefundResponse：SUCCESS/PROCESSING/空串/ABNORMAL/CLOSED/校验失败
 *   3. classifyRetryQueryDecision：网络异常/校验失败/SUCCESS/ABNORMAL/CLOSED/PROCESSING
 *      与 buildReissuedOutRefundNo 带后缀新单号
 *   4. 源码无长事务结构断言（反射读取方法体）
 *
 * 直接执行：
 *   php server/tests/unit/OrderRefundShortTransactionTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\adminapi\logic\order\RefundLogic;
use app\common\command\QueryRefund;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use app\common\service\OrderRefundService;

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

// ---------------------------------------------------------------------------
// 1. runThreePhaseExecution：外部调用期间 inTransaction === false，早退时零外部调用
// ---------------------------------------------------------------------------
$inTransaction = false;
$dispatchCount = 0;

$result = OrderRefundService::runThreePhaseExecution(
    static function () use (&$inTransaction): array {
        $inTransaction = true;   // 短事务 1 开启
        $inTransaction = false;  // 短事务 1 提交释放锁
        return ['done' => false, 'tasks' => ['task-a', 'task-b']];
    },
    static function ($task) use (&$inTransaction, &$dispatchCount, $assertTrue): array {
        $dispatchCount++;
        $assertTrue($inTransaction === false, '1. 外部调用期间数据库事务已提交释放锁');
        return ['task' => $task, 'outcome' => 'processing'];
    },
    static function (array $claim) use (&$inTransaction, $assertSame): array {
        $assertSame(2, count($claim['outcomes'] ?? []), '1. 回写阶段收到全部外部结果');
        $inTransaction = true;   // 短事务 2 开启
        $inTransaction = false;  // 短事务 2 提交
        return ['done' => false, 'applied' => true];
    }
);
$assertSame(2, $dispatchCount, '1. 正常流程外部调用次数为 2');
$assertSame(['done' => false, 'applied' => true], $result, '1. 编排返回回写阶段结果');

// 认领早退：done=true 时直接返回结果，外部调用次数为 0
$earlyDispatchCount = 0;
$earlyResult = OrderRefundService::runThreePhaseExecution(
    static function (): array {
        return ['done' => true, 'result' => [false, '当前退款状态不允许执行']];
    },
    static function ($task) use (&$earlyDispatchCount): array {
        $earlyDispatchCount++;
        return [];
    },
    static function (array $claim): array {
        throw new RuntimeException('1. 早退时不应进入回写阶段');
    }
);
$assertSame(0, $earlyDispatchCount, '1. 认领早退时外部调用次数为 0');
$assertSame([false, '当前退款状态不允许执行'], $earlyResult, '1. 早退直接返回认领结果');

// ---------------------------------------------------------------------------
// 2. classifyWechatRefundResponse
// ---------------------------------------------------------------------------
$r = OrderRefundService::classifyWechatRefundResponse(['status' => 'SUCCESS', 'refund_id' => '50300001'], '');
$assertSame('completed', $r['outcome'], '2. SUCCESS -> completed');
$assertSame('50300001', $r['third_refund_no'], '2. SUCCESS 回写第三方退款单号');
$assertSame('', $r['error'], '2. SUCCESS 无错误');

$r = OrderRefundService::classifyWechatRefundResponse(['status' => 'PROCESSING'], '');
$assertSame('processing', $r['outcome'], '2. PROCESSING -> processing');
$assertSame('微信退款处理中：PROCESSING', $r['message'], '2. PROCESSING 消息带状态');

$r = OrderRefundService::classifyWechatRefundResponse([], '');
$assertSame('processing', $r['outcome'], '2. 空状态 -> processing');
$assertSame('微信退款处理中', $r['message'], '2. 空状态消息不带状态');

$r = OrderRefundService::classifyWechatRefundResponse(['status' => 'ABNORMAL'], '');
$assertSame('failed', $r['outcome'], '2. ABNORMAL -> failed');
$assertSame('微信退款失败：ABNORMAL', $r['error'], '2. ABNORMAL 错误文案');

$r = OrderRefundService::classifyWechatRefundResponse(['status' => 'CLOSED'], '');
$assertSame('failed', $r['outcome'], '2. CLOSED -> failed');
$assertSame('微信退款失败：CLOSED', $r['error'], '2. CLOSED 错误文案');

$r = OrderRefundService::classifyWechatRefundResponse(['status' => 'SUCCESS'], '金额不匹配');
$assertSame('invalid', $r['outcome'], '2. 校验失败 -> invalid');
$assertSame('金额不匹配', $r['error'], '2. 校验失败透传错误');

// ---------------------------------------------------------------------------
// 3. classifyRetryQueryDecision + buildReissuedOutRefundNo
// ---------------------------------------------------------------------------
$d = OrderRefundService::classifyRetryQueryDecision(null, '', '网络超时');
$assertSame('retry_same_out_refund_no', $d['action'], '3. 网络异常 -> 复用原单号');
$assertSame('', $d['third_refund_no'], '3. 网络异常无第三方单号');
$assertTrue(str_starts_with($d['message'], '重试查询未确认：'), '3. 网络异常消息前缀');

$d = OrderRefundService::classifyRetryQueryDecision(['status' => 'SUCCESS', 'refund_id' => 'R1'], '');
$assertSame('complete', $d['action'], '3. SUCCESS -> complete');
$assertSame('R1', $d['third_refund_no'], '3. SUCCESS 回写第三方单号');

$d = OrderRefundService::classifyRetryQueryDecision(['status' => 'ABNORMAL'], '');
$assertSame('abort', $d['action'], '3. ABNORMAL -> abort');
$assertSame('退款异常，请先在微信商户平台处理', $d['error'], '3. ABNORMAL 错误文案');

$d = OrderRefundService::classifyRetryQueryDecision(['status' => 'CLOSED'], '');
$assertSame('reissue_pending', $d['action'], '3. CLOSED -> reissue_pending（仅此才换新单号）');

$d = OrderRefundService::classifyRetryQueryDecision(['status' => 'PROCESSING'], '');
$assertSame('keep_processing', $d['action'], '3. PROCESSING -> keep_processing');
$assertSame('', $d['message'], '3. PROCESSING 空消息');

$d = OrderRefundService::classifyRetryQueryDecision(['status' => 'SUCCESS'], '单号不匹配');
$assertSame('abort', $d['action'], '3. 校验失败 -> abort');
$assertSame('退款查询校验失败', $d['error'], '3. 校验失败错误文案');

$no = OrderRefundService::buildReissuedOutRefundNo('REF123456', 5, 'abc123');
$assertSame('REF123456-05-abc123', $no, '3. 重发单号带随机后缀');
$no2 = OrderRefundService::buildReissuedOutRefundNo('REF123456', 5);
$assertTrue(str_starts_with($no2, 'REF123456-05-'), '3. 重发单号默认随机后缀');
$assertSame(6, strlen(substr($no2, strlen('REF123456-05-'))), '3. 随机后缀为 3 字节 hex');

// ---------------------------------------------------------------------------
// 4. 源码无长事务结构断言（反射读取方法体，不触库）
// ---------------------------------------------------------------------------
$methodBody = static function (string $class, string $method): string {
    $rm = new ReflectionMethod($class, $method);
    $lines = file($rm->getFileName());
    return implode('', array_slice($lines, $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
};

// executeApprovedRefund 走三段式，不直接持有事务发起微信 HTTP
$execBody = $methodBody(OrderRefundService::class, 'executeApprovedRefund');
$assertTrue(str_contains($execBody, 'runThreePhaseExecution'), '4. executeApprovedRefund 走三段式编排');
$assertTrue(str_contains($execBody, 'claimRefundItemsForExecution'), '4. executeApprovedRefund 阶段1认领');
$assertTrue(str_contains($execBody, 'dispatchWechatRefundTask'), '4. executeApprovedRefund 阶段2事务外派发');
$assertTrue(str_contains($execBody, 'applyWechatRefundOutcomesAndRefresh'), '4. executeApprovedRefund 阶段3回写');
$assertTrue(!str_contains($execBody, 'new WeChatPayService'), '4. executeApprovedRefund 不直接实例化微信服务');
$assertTrue(!str_contains($execBody, 'Db::transaction'), '4. executeApprovedRefund 自身不包裹事务');

// retryRefund 不再整体包事务，不再硬编码 WECHAT_MMP，查单委托事务外辅助方法
$retryBody = $methodBody(OrderRefundService::class, 'retryRefund');
$assertTrue(str_contains($retryBody, 'resolveWechatTerminals'), '4. retryRefund 复用 resolveWechatTerminals');
$assertTrue(!str_contains($retryBody, 'new WeChatPayService(UserTerminalEnum::WECHAT_MMP)'), '4. retryRefund 不再硬编码 WECHAT_MMP 查单');
$assertTrue(!str_contains($retryBody, '->queryRefund('), '4. retryRefund 不在事务内直接调用 queryRefund');
$assertTrue(str_contains($retryBody, 'queryWechatRefundDecision'), '4. retryRefund 查单委托事务外辅助方法');
$assertTrue(str_contains($retryBody, 'Refund::find($refundId)'), '4. retryRefund 事务前轻量读取退款单');

// QueryRefund 阶段 1 不再包裹 Db::transaction
$queryBody = $methodBody(QueryRefund::class, 'execute');
$assertTrue(!str_contains($queryBody, 'Db::transaction'), '4. QueryRefund 阶段1不再包裹事务');
$assertTrue(str_contains($queryBody, 'OrderRefundService::executeApprovedRefund($refund)'), '4. QueryRefund 直接调用 executeApprovedRefund');

// RefundLogic::adminApply：Db::commit() 严格排在 executeApprovedRefund 之前
$applyBody = $methodBody(RefundLogic::class, 'adminApply');
$applyCommitPos = strpos($applyBody, 'Db::commit()');
$applyExecPos = strpos($applyBody, 'OrderRefundService::executeApprovedRefund($refund)');
$assertTrue($applyCommitPos !== false && $applyExecPos !== false && $applyCommitPos < $applyExecPos,
    '4. RefundLogic::adminApply 先 commit 后执行退款');

// Refund::auditRefund：Db::commit() 严格排在 executeApprovedRefund 之前，且先锁 Order 后锁 Refund
$auditBody = $methodBody(Refund::class, 'auditRefund');
$auditCommitPos = strpos($auditBody, 'Db::commit()');
$auditExecPos = strpos($auditBody, 'OrderRefundService::executeApprovedRefund($refund)');
$assertTrue($auditCommitPos !== false && $auditExecPos !== false && $auditCommitPos < $auditExecPos,
    '4. Refund::auditRefund 先 commit 后执行退款');
$orderLockPos = strpos($auditBody, "Order::where('id', (int)\$lookup->order_id)->lock(true)->find()");
$refundLockPos = strpos($auditBody, "self::where('id', \$refundId)->lock(true)->find()");
$assertTrue($orderLockPos !== false && $refundLockPos !== false && $orderLockPos < $refundLockPos,
    '4. Refund::auditRefund 先锁 Order 后锁 Refund');

// confirmOfflineRefund 保留先锁 Order 后锁 Refund 与结算防护
$confirmBody = $methodBody(OrderRefundService::class, 'confirmOfflineRefund');
$cOrderPos = strpos($confirmBody, "Order::where('id', (int)\$refund->order_id)->lock(true)->find()");
$cRefundPos = strpos($confirmBody, "Refund::where('id', (int)\$refund->id)->lock(true)->find()");
$assertTrue($cOrderPos !== false && $cRefundPos !== false && $cOrderPos < $cRefundPos,
    '4. confirmOfflineRefund 先锁 Order 后锁 Refund');
$assertTrue(str_contains($confirmBody, 'StaffSettlementService::guardRefundForOrder'),
    '4. confirmOfflineRefund 保留结算防护');

echo "OK: {$assertions} assertions passed\n";
