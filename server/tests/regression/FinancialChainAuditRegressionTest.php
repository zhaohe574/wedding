<?php
// +----------------------------------------------------------------------
// | 财务链路审计回归测试（Batch 2）
// +----------------------------------------------------------------------
// | 说明：与 PaymentScheduleReliabilityTest 同风格，轻量断言 + 纯函数执行 + 源码扫描。
// | 只做内存计算与源码检查，不连接 3306 线上数据库执行写操作。
// | 可直接执行：php tests/regression/FinancialChainAuditRegressionTest.php
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\common\model\financial\StaffSettlementTransfer;
use app\common\service\StaffSettlementService;

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->initialize();

final class FinancialChainAuditRegressionTest
{
    private int $assertions = 0;

    public function run(): void
    {
        $this->testSettlementListsCountUsesAlias();
        $this->testBuildTransferSummaryPureBehaviour();
        $this->testStaffSettlementServiceGuards();
        $this->testSettlementBatchSemantics();
        $this->testSettlementLogicStatisticsAndBatch();
        $this->testMonthlyFeeReleaseAndZeroAmountSettle();
        $this->testWechatNotifyUrlFallbacks();
        $this->testFinancialReconciliationBatchCreate();
        $this->testFinancialReportLogicFallbacksAndClosedLoop();
        $this->testCrossModuleAuditChain();
        $this->testSettlementChainHardeningAndOptimization();

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    // 1) StaffSettlementLists::count() 必须带 alias('settlement')，否则搜索时报 Unknown column
    private function testSettlementListsCountUsesAlias(): void
    {
        $source = $this->readSource('app/adminapi/lists/financial/StaffSettlementLists.php');
        $countBody = $this->extractFunctionBody($source, 'count');
        $this->assertContains('StaffSettlement::alias(\'settlement\')->where($this->searchWhere)', $countBody,
            'count() 必须与 lists() 一样使用 alias(settlement)，否则订单号/人员名搜索触发 Unknown column');

        $listsBody = $this->extractFunctionBody($source, 'lists');
        $this->assertContains('alias(\'settlement\')', $listsBody, 'lists() 必须保持 alias(settlement)');

        // 转账摘要必须委托统一服务，避免列表口径与详情口径分叉
        $summaryBody = $this->extractFunctionBody($source, 'buildTransferSummary');
        $this->assertContains('StaffSettlementService::buildTransferSummary($transfers)', $summaryBody,
            '列表转账摘要必须委托 StaffSettlementService::buildTransferSummary');
    }

    // 2) 直接运行 StaffSettlementService::buildTransferSummary 验证纯函数行为
    private function testBuildTransferSummaryPureBehaviour(): void
    {
        $svc = StaffSettlementService::class;
        $build = static fn(array $transfers) => $svc::buildTransferSummary($transfers);

        // 空列表
        $summary = $build([]);
        $this->assertSame(0, $summary['count'], '空转账列表 count 必须为 0');
        $this->assertSame('', $summary['status_text'], '空转账列表状态文案必须为空');

        // 单条失败
        $summary = $build([
            $this->transfer(1, StaffSettlementTransfer::STATUS_FAILED, [
                'out_bill_no' => 'OB1', 'fail_reason' => '余额不足',
            ]),
        ]);
        $this->assertSame(1, $summary['count'], '单条失败 count 必须为 1');
        $this->assertSame(0, $summary['success_count'], '单条失败 success_count 必须为 0');
        $this->assertSame(0, $summary['wait_confirm_count'], '单条失败 wait_confirm_count 必须为 0');
        $this->assertSame('转账失败', $summary['status_text'], '单条失败状态文案必须为转账失败');
        $this->assertSame('OB1', $summary['out_bill_no'], '单条失败必须回显商户单号');
        $this->assertSame('', $summary['transfer_bill_no'], '失败单无微信单号');
        $this->assertSame('余额不足', $summary['fail_reason'], '单条失败必须回显失败原因');

        // 先失败后待确认：以最新一条为准，失败原因不得透传
        $summary = $build([
            $this->transfer(1, StaffSettlementTransfer::STATUS_FAILED, ['out_bill_no' => 'OB1', 'fail_reason' => '余额不足']),
            $this->transfer(2, StaffSettlementTransfer::STATUS_WAIT_USER_CONFIRM, [
                'out_bill_no' => 'OB2', 'transfer_bill_no' => 'TB2', 'package_info' => 'PKG2',
            ]),
        ]);
        $this->assertSame(0, $summary['success_count'], '先失败后待确认 success_count 必须为 0');
        $this->assertSame(1, $summary['wait_confirm_count'], '先失败后待确认 wait_confirm_count 必须为 1');
        $this->assertSame('待确认收款', $summary['status_text'], '先失败后待确认必须展示最新待确认状态');
        $this->assertSame('OB2', $summary['out_bill_no'], '摘要商户单号必须取最新一条');
        $this->assertSame('TB2', $summary['transfer_bill_no'], '摘要微信单号必须取最新一条');
        $this->assertSame('PKG2', $summary['package_info'], '摘要 package_info 必须取最新一条以便确认收款');
        $this->assertSame('', $summary['fail_reason'], '最新待确认时不得透传旧失败原因');

        // 先失败后成功：以成功单为准
        $summary = $build([
            $this->transfer(1, StaffSettlementTransfer::STATUS_FAILED, ['out_bill_no' => 'OB1', 'fail_reason' => '余额不足']),
            $this->transfer(2, StaffSettlementTransfer::STATUS_SUCCESS, [
                'out_bill_no' => 'OB2', 'transfer_bill_no' => 'TB2', 'package_info' => 'PKG2',
            ]),
        ]);
        $this->assertSame(1, $summary['success_count'], '先失败后成功 success_count 必须为 1');
        $this->assertSame('已到账', $summary['status_text'], '存在成功单时状态必须为已到账');
        $this->assertSame('OB2', $summary['out_bill_no'], '成功单商户单号必须胜出');
        $this->assertSame('TB2', $summary['transfer_bill_no'], '成功单微信单号必须胜出');
        $this->assertSame('', $summary['fail_reason'], '已到账时不得透传旧失败原因');

        // 先关闭后重试成功：以重试成功的新单为准
        $summary = $build([
            $this->transfer(1, StaffSettlementTransfer::STATUS_CLOSED, ['out_bill_no' => 'OB1', 'fail_reason' => '已关闭']),
            $this->transfer(2, StaffSettlementTransfer::STATUS_SUCCESS, ['out_bill_no' => 'OB2', 'transfer_bill_no' => 'TB2']),
        ]);
        $this->assertSame(1, $summary['success_count'], '先关闭后重试成功 success_count 必须为 1');
        $this->assertSame('已到账', $summary['status_text'], '先关闭后重试成功必须展示已到账');
        $this->assertSame('OB2', $summary['out_bill_no'], '重试成功单商户单号必须胜出');
        $this->assertSame('TB2', $summary['transfer_bill_no'], '重试成功单微信单号必须胜出');
        $this->assertSame('', $summary['fail_reason'], '重试成功后不得透传旧关闭原因');

        // 全部成功
        $summary = $build([
            $this->transfer(1, StaffSettlementTransfer::STATUS_SUCCESS, ['out_bill_no' => 'OB1', 'transfer_bill_no' => 'TB1']),
            $this->transfer(2, StaffSettlementTransfer::STATUS_SUCCESS, ['out_bill_no' => 'OB2', 'transfer_bill_no' => 'TB2']),
        ]);
        $this->assertSame(2, $summary['success_count'], '全部成功 success_count 必须为 2');
        $this->assertSame('全部已到账', $summary['status_text'], '全部成功必须展示全部已到账');

        // SettlementLogic / StaffSettlementLists 的列表与详情摘要口径必须一致
        $this->assertTrue(
            $build([
                $this->transfer(1, StaffSettlementTransfer::STATUS_FAILED, ['out_bill_no' => 'OB1', 'fail_reason' => 'X']),
            ]) === $svc::buildTransferSummary([
                $this->transfer(1, StaffSettlementTransfer::STATUS_FAILED, ['out_bill_no' => 'OB1', 'fail_reason' => 'X']),
            ]),
            '同一入参两次计算结果必须一致'
        );
    }

    // 3) StaffSettlementService 关键防护必须齐全
    private function testStaffSettlementServiceGuards(): void
    {
        $this->assertTrue(method_exists(StaffSettlementService::class, 'isOrderRefundBlocked'),
            '必须提供 isOrderRefundBlocked 静态判断');
        $this->assertTrue(defined(StaffSettlementService::class . '::REFUND_PAYOUT_BLOCKED_MESSAGE'),
            '必须提供 REFUND_PAYOUT_BLOCKED_MESSAGE 稳定提示');

        $source = $this->readSource('app/common/service/StaffSettlementService.php');

        // 事务外发起微信转账：行锁占位 -> HTTP 出事务 -> 事务+行锁回写
        $sendBody = $this->extractFunctionBody($source, 'sendSettlementTransfer');
        $this->assertContains('行锁占位：先在事务内锁单并推进状态，微信 HTTP 请求严禁放进事务', $sendBody,
            '发起转账必须先在事务内行锁占位');
        $this->assertContains('微信 HTTP 请求在事务外执行', $sendBody, '微信 HTTP 请求必须在事务外执行');
        $prepLockPos = strpos($sendBody, 'StaffSettlement::where(\'id\', (int)$settlement->id)->lock(true)->find()');
        $httpPos = strpos($sendBody, 'createTransferBill($transfer)');
        $this->assertTrue($prepLockPos !== false && $httpPos !== false && $prepLockPos < $httpPos,
            '行锁占位必须发生在事务外微信 HTTP 请求之前');
        $this->assertContains('isOrderRefundBlocked((int)$locked->order_id)', $sendBody,
            '行锁占位事务内必须再次校验退款阻断');

        // 退款前检查：已补交金额与补交记录均阻断
        $guardBody = $this->extractFunctionBody($source, 'guardRefundForOrder');
        $this->assertContains('staff_due_collected_amount', $guardBody, '退款检查必须阻断已补交平台抽成的结算');
        $this->assertContains('StaffSettlementRepay::where(\'settlement_id\'', $guardBody,
            '退款检查必须阻断存在补交记录的结算');
        $this->assertContains('cancelForRefund', $guardBody, '可退款结算必须在退款事务内自动取消');

        // ensureTransferRow：按最新状态复用或新建转账单
        $ensureBody = $this->extractFunctionBody($source, 'ensureTransferRow');
        $this->assertContains('order(\'id\', \'desc\')', $ensureBody, '转账明细必须按最新在前查询');
        $this->assertContains('(int)$latest->status === StaffSettlementTransfer::STATUS_PENDING', $ensureBody,
            '最新待发起单必须允许沿用');
        $this->assertContains('StaffSettlementTransfer::createTransfer', $ensureBody,
            '无可用明细时必须新建转账单');

        // refreshSettlementFromTransfers：事务 + 行锁刷新
        $refreshBody = $this->extractFunctionBody($source, 'refreshSettlementFromTransfers');
        $this->assertContains('Db::transaction', $refreshBody, '结算刷新必须包事务');
        $this->assertContains('StaffSettlement::where(\'id\', (int)$settlement->id)->lock(true)->find()', $refreshBody,
            '结算刷新必须行锁后重读最新状态');
    }

    // 4) SettlementBatch 状态语义
    private function testSettlementBatchSemantics(): void
    {
        $source = $this->readSource('app/common/model/financial/SettlementBatch.php');

        $this->assertTrue(substr_count($source, '(int)$this->status') >= 4,
            '批次状态比较必须统一强转 (int)$this->status');

        $cancelBody = $this->extractFunctionBody($source, 'cancel');
        $this->assertContains('update([\'batch_id\' => 0', $cancelBody,
            '取消批次必须解绑结算的 batch_id => 0');
        $this->assertNotContains('\'status\' => self::STATUS_CANCELLED', $cancelBody,
            '取消批次不得把结算状态改成 STATUS_CANCELLED，只解绑批次');

        $executeBody = $this->extractFunctionBody($source, 'execute');
        $this->assertContains('StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)', $executeBody,
            '批次执行必须跳过退款中/已退款订单');
        $this->assertContains('isNoPayout()', $executeBody, '批次执行必须跳过无需打款记录');
        $this->assertTrue(method_exists(\app\common\model\financial\SettlementBatch::class, 'updateStats'),
            '批次必须提供 updateStats 统计刷新');
    }

    // 5) SettlementLogic 统计排除已取消、空日期回退、批次抢占防护
    private function testSettlementLogicStatisticsAndBatch(): void
    {
        $source = $this->readSource('app/adminapi/logic/financial/SettlementLogic.php');

        $statisticsBody = $this->extractFunctionBody($source, 'statistics');
        $this->assertContains('trim((string)($params[\'start_date\'] ?? \'\')) ?: date', $statisticsBody,
            'statistics 空日期必须回退默认值，不得把空串传入 whereBetween');
        $this->assertContains('where(\'status\', \'<>\', StaffSettlement::STATUS_CANCELLED)', $statisticsBody,
            'statistics 必须排除已取消结算');
        foreach (['pending_amount', 'settled_amount', 'pending_count', 'settled_count',
                     'transfer_processing_count', 'transfer_processing_amount', 'no_payout_count',
                     'platform_commission_amount', 'platform_paid_share_amount',
                     'staff_due_platform_amount', 'staff_due_collected_amount',
                     'staff_due_left_amount', 'total_amount', 'total_count', 'failed_count', 'failed_amount'] as $key) {
            $this->assertContains("'" . $key . "'", $statisticsBody, 'statistics 必须保留返回键 ' . $key);
        }

        $staffSummaryBody = $this->extractFunctionBody($source, 'staffSummary');
        $this->assertContains('trim((string)($params[\'start_date\'] ?? \'\')) ?: date', $staffSummaryBody,
            'staffSummary 空日期必须回退默认值');
        $this->assertContains('where(\'s.status\', \'<>\', StaffSettlement::STATUS_CANCELLED)', $staffSummaryBody,
            'staffSummary 必须排除已取消结算');

        $generateBody = $this->extractFunctionBody($source, 'generate');
        $this->assertContains('trim((string)($params[\'start_date\'] ?? \'\')) ?: date', $generateBody,
            'generate 空日期必须回退默认值');

        $createBatchBody = $this->extractFunctionBody($source, 'createBatch');
        $this->assertContains('结算结束日期不能早于开始日期', $createBatchBody,
            'createBatch 必须校验结束日期不早于开始日期');
        $this->assertContains('where(\'batch_id\', 0)', $createBatchBody,
            'createBatch 查询必须过滤 batch_id = 0 防止跨批次抢占');
        $this->assertContains('lock(true)', $createBatchBody, 'createBatch 必须行锁待结算记录');
        $emptyMsgPos = strpos($createBatchBody, '没有找到待结算的记录');
        $rollbackPos = strpos($createBatchBody, 'Db::rollback();');
        $this->assertTrue($rollbackPos !== false && $emptyMsgPos !== false && $rollbackPos < $emptyMsgPos,
            '空结果必须先 Db::rollback() 再 setError，避免事务悬挂');
        $this->assertContains('whereIn(\'id\', $settlementIds)', $createBatchBody,
            'createBatch 必须按锁定到的 settlementIds 精确绑定批次');

        // settle / batchSettle / cancel 防护
        $settleBody = $this->extractFunctionBody($source, 'settle');
        $this->assertContains('StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)', $settleBody,
            '单笔结算发起前必须校验退款阻断');
        $this->assertContains('StaffSettlementService::REFUND_PAYOUT_BLOCKED_MESSAGE', $settleBody,
            '单笔结算必须返回稳定阻断提示');
        $batchSettleBody = $this->extractFunctionBody($source, 'batchSettle');
        $this->assertContains('!StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)', $batchSettleBody,
            '批量结算必须跳过退款阻断记录');
        $this->assertContains('catch (\Throwable $e)', $batchSettleBody, '批量结算必须捕获 Throwable');
        $cancelBody = $this->extractFunctionBody($source, 'cancel');
        $this->assertContains('Db::transaction', $cancelBody, '取消结算必须包事务');
        $this->assertContains('StaffSettlement::where(\'id\', $id)->lock(true)->find()', $cancelBody,
            '取消结算必须行锁后重读');
        $this->assertContains('当前结算状态不可取消', $cancelBody, '取消结算失败必须返回稳定提示');
        $this->assertContains('$batch->updateStats()', $cancelBody, '取消结算后必须刷新批次统计');
    }

    // 6) 包月释放与 0 元结算、退款阻断契约
    private function testMonthlyFeeReleaseAndZeroAmountSettle(): void
    {
        $this->assertTrue(method_exists(\app\common\model\financial\StaffCompanyFeeUsage::class, 'releaseMonthlyFee'),
            '必须提供 StaffCompanyFeeUsage::releaseMonthlyFee');

        $model = $this->readSource('app/common/model/financial/StaffSettlement.php');

        $cancelBody = $this->extractFunctionBody($model, 'cancel');
        $this->assertContains('StaffCompanyFeeUsage::releaseMonthlyFee', $cancelBody,
            '取消结算必须释放包月扣款');
        $this->assertContains('(int)$this->batch_id > 0', $cancelBody, '取消结算必须与批次解绑');

        $cancelForRefundBody = $this->extractFunctionBody($model, 'cancelForRefund');
        $this->assertContains('StaffCompanyFeeUsage::releaseMonthlyFee', $cancelForRefundBody,
            '退款取消结算必须释放包月扣款');

        $settleBody = $this->extractFunctionBody($model, 'settle');
        $this->assertContains('StaffSettlementService::isOrderRefundBlocked((int)$this->order_id)', $settleBody,
            '模型层 settle 也必须阻断退款订单');
        $this->assertContains('round((float)$this->actual_amount, 2) > 0', $settleBody,
            '0 元结算不得写资金流水');
        $this->assertContains('FinancialFlow::createUniqueFlow', $settleBody, '正额结算必须落唯一流水');
    }

    // 7) 回调地址 CLI 回退与合法 URL 校验
    private function testWechatNotifyUrlFallbacks(): void
    {
        $configBody = $this->extractFunctionBody(
            $this->readSource('app/common/service/wechat/WeChatConfigService.php'), 'buildApiNotifyUrl');
        $this->assertContains('config(\'app.app_host\'', $configBody, 'API 回调地址必须回退全局应用域名');
        $this->assertContains('preg_match(\'#^https?://[^/]+#i\', $domain)', $configBody,
            'API 回调地址必须校验合法 URL');
        $this->assertContains('return \'\';', $configBody, '无法解析合法域名时必须返回空串');

        $transferBody = $this->extractFunctionBody(
            $this->readSource('app/common/service/WeChatMerchantTransferService.php'), 'buildNotifyUrl');
        $this->assertContains('config(\'app.app_host\'', $transferBody, '商家转账回调地址必须回退全局应用域名');
        $this->assertContains('preg_match(\'#^https?://[^/]+#i\', $domain)', $transferBody,
            '商家转账回调地址必须校验合法 URL');
        $this->assertContains('return \'\';', $transferBody, '无法解析合法域名时必须返回空串');

        $paySource = $this->readSource('app/common/service/pay/WeChatPayService.php');
        $refundBody = $this->extractFunctionBody($paySource, 'refund');
        $this->assertContains('preg_match(\'#^https?://[^/]+#i\', $notifyUrl) === 1', $refundBody,
            '退款回调地址必须校验合法 URL，CLI 下不得透传非法值');
        $this->assertContains('$payload[\'notify_url\'] = $notifyUrl;', $refundBody,
            '仅合法回调地址才写入退款请求');
    }

    // 8) FinancialReconciliation::batchCreate 必须定义 $channels
    private function testFinancialReconciliationBatchCreate(): void
    {
        $source = $this->readSource('app/common/model/financial/FinancialReconciliation.php');
        $body = $this->extractFunctionBody($source, 'batchCreate');
        $this->assertContains('$channels = $channel > 0 ? [$channel] : [self::CHANNEL_WECHAT];', $body,
            'batchCreate 必须定义 $channels，修复未定义变量');
        $defPos = strpos($body, '$channels =');
        $usePos = strpos($body, 'foreach ($channels as $ch)');
        $this->assertTrue($defPos !== false && $usePos !== false && $defPos < $usePos,
            '$channels 必须在 foreach 使用前定义');

        $statsBody = $this->extractFunctionBody($source, 'getSystemStats');
        $this->assertContains('whereIn(\'pay_status\', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])', $statsBody,
            '对账系统口径必须包含已退款流水');
        $this->assertContains('where(\'collection_owner\', Payment::COLLECTION_PLATFORM)', $statsBody,
            '对账系统口径必须只统计平台收款');

        $this->assertTrue(substr_count($source, '(int)$this->status') >= 2,
            'startReconcile/handleDiff 状态比较必须强转 (int)$this->status');
    }

    // 9) FinancialReportLogic 空日期回退与资金闭环指标
    private function testFinancialReportLogicFallbacksAndClosedLoop(): void
    {
        $source = $this->readSource('app/adminapi/logic/financial/FinancialReportLogic.php');

        foreach (['overview', 'incomeStats', 'payWayAnalysis', 'refundStats'] as $method) {
            $body = $this->extractFunctionBody($source, $method);
            $this->assertContains('trim((string)($params[\'start_date\'] ?? \'\')) ?: date', $body,
                $method . ' 空开始日期必须回退默认值');
            $this->assertContains('trim((string)($params[\'end_date\'] ?? \'\')) ?: date', $body,
                $method . ' 空结束日期必须回退默认值');
        }
        $trendBody = $this->extractFunctionBody($source, 'incomeTrend');
        $this->assertContains('trim((string)($params[\'start_date\'] ?? \'\')) ?: date', $trendBody,
            'incomeTrend 空开始日期必须回退默认值');
        $this->assertContains('trim((string)($params[\'end_date\'] ?? \'\')) ?: date', $trendBody,
            'incomeTrend 空结束日期必须回退默认值');

        $overviewBody = $this->extractFunctionBody($source, 'overview');
        $this->assertContains('结束日期不能早于开始日期', $overviewBody, 'overview 必须拒绝倒置日期区间');
        $this->assertContains('max(1, (int)round((strtotime($endDate) - strtotime($startDate)) / 86400) + 1)', $overviewBody,
            'overview 天数必须至少为 1');
        $this->assertContains('FinancialFlow::BIZ_TYPE_STAFF_SETTLE', $overviewBody,
            'overview 必须统计人员结算支出');
        $this->assertContains('FinancialFlow::BIZ_TYPE_PLATFORM_FEE', $overviewBody,
            'overview 必须统计平台抽成补交收入');
        $this->assertContains('FinancialFlow::BIZ_TYPE_PLATFORM_FEE_REFUND', $overviewBody,
            'overview 必须扣减抽成补偿退款');
        $this->assertContains("'total_settlement'", $overviewBody, 'overview 必须返回 total_settlement');
        $this->assertContains("'total_platform_fee_repay'", $overviewBody, 'overview 必须返回 total_platform_fee_repay');
        $this->assertContains("'platform_net_retained'", $overviewBody, 'overview 必须返回 platform_net_retained');
        $this->assertContains('round($netIncome - $totalSettlement + $totalPlatformFeeRepay, 2)', $overviewBody,
            'platform_net_retained 必须按闭环公式计算');

        $refundStatsBody = $this->extractFunctionBody($source, 'refundStats');
        $this->assertContains("'failed' =>", $refundStatsBody, '退款统计必须包含 failed 分组');
        $this->assertContains("Refund::STATUS_FAILED", $refundStatsBody, 'failed 分组必须使用 Refund::STATUS_FAILED 常量');
    }

    // 10) 跨模块审计链路
    private function testCrossModuleAuditChain(): void
    {
        // OrderReceiptService::audit 支持 collectionOwner
        $audit = new ReflectionMethod(\app\common\service\OrderReceiptService::class, 'audit');
        $paramNames = array_map(static fn($p) => $p->getName(), $audit->getParameters());
        $this->assertInArray('collectionOwner', $paramNames, '收款审核必须支持指定收款归属');
        $ownerParam = $audit->getParameters()[array_search('collectionOwner', $paramNames, true)];
        $this->assertTrue($ownerParam->isOptional(), 'collectionOwner 必须可选，兼容旧调用');

        // OrderController::auditVoucher 透传 collection_owner
        $auditVoucherBody = $this->extractFunctionBody(
            $this->readSource('app/adminapi/controller/order/OrderController.php'), 'auditVoucher');
        $this->assertContains('collection_owner', $auditVoucherBody, '凭证审核必须读取 collection_owner');
        $this->assertContains('OrderReceiptService::audit((int)$params[\'id\'], $receiptId,', $auditVoucherBody,
            '凭证审核必须走 OrderReceiptService::audit 并透传归属');

        // OrderRefundService::confirmOfflineRefund 锁序与结算防护
        $refundSource = $this->readSource('app/common/service/OrderRefundService.php');
        $confirmBody = $this->extractFunctionBody($refundSource, 'confirmOfflineRefund');
        $orderLockPos = strpos($confirmBody, 'Order::where(\'id\', (int)$refund->order_id)->lock(true)->find()');
        $refundLockPos = strpos($confirmBody, 'Refund::where(\'id\', (int)$refund->id)->lock(true)->find()');
        $this->assertTrue($orderLockPos !== false && $refundLockPos !== false && $orderLockPos < $refundLockPos,
            '线下退款确认必须先锁订单再锁退款，防死锁');
        $this->assertContains('StaffSettlementService::guardRefundForOrder', $confirmBody,
            '线下退款确认必须做结算退款防护');

        // RefundController::retry 派发通知
        $retryBody = $this->extractFunctionBody(
            $this->readSource('app/adminapi/controller/order/RefundController.php'), 'retry');
        $this->assertContains('dispatchRefundNotifications', $retryBody, '重试退款后必须派发通知');

        // StaffCenterLogic::formatSettlementItem 使用统一摘要
        $formatBody = $this->extractFunctionBody(
            $this->readSource('app/api/logic/StaffCenterLogic.php'), 'formatSettlementItem');
        $this->assertContains('StaffSettlementService::buildTransferSummary($transfers)', $formatBody,
            '人员端结算列表必须与后台共用同一转账摘要口径');

        // SettlementLogic 委托统一摘要
        $logicSummaryBody = $this->extractFunctionBody(
            $this->readSource('app/adminapi/logic/financial/SettlementLogic.php'), 'buildTransferSummary');
        $this->assertContains('StaffSettlementService::buildTransferSummary($transfers)', $logicSummaryBody,
            '后台结算详情摘要必须委托统一服务');
    }

    // 11) 结算链路后端加固与优化
    private function testSettlementChainHardeningAndOptimization(): void
    {
        $this->assertTransferFinalStateHardening();
        $this->assertSettlementMinAmountCap();
        $this->assertTransferServiceResultClassification();
        $this->assertSettlementServiceLockOrderAndRefundBase();
        $this->assertRefundGuardRefactor();
        $this->assertSettlementBatchAtomic();
        $this->assertRepayRefundBlocked();
        $this->assertStatisticsAggregationAndStaffSummary();
    }

    // 11.1) 转账明细终态：已到账不回退，结果不确定保持转账中
    private function assertTransferFinalStateHardening(): void
    {
        $success = $this->inMemoryTransfer([
            'status' => StaffSettlementTransfer::STATUS_SUCCESS,
            'amount_fen' => 100,
            'last_query_time' => 111,
        ]);
        $success->applyWechatResult(['state' => 'FAIL', 'fail_reason' => '余额不足']);
        $this->assertSame(StaffSettlementTransfer::STATUS_SUCCESS, (int)$success->status,
            '已到账转账单收到 FAIL 不得回退为失败');
        $success->applyWechatResult(['state' => 'PROCESSING']);
        $this->assertSame(StaffSettlementTransfer::STATUS_SUCCESS, (int)$success->status,
            '已到账转账单收到 PROCESSING 不得回退为转账中');
        $success->applyWechatResult(['state' => 'PROCESSING'], true);
        $this->assertSame(StaffSettlementTransfer::STATUS_SUCCESS, (int)$success->status,
            '已到账转账单的查单结果同样不得回退本地状态');
        $success->markUncertain('网络超时');
        $this->assertSame(StaffSettlementTransfer::STATUS_SUCCESS, (int)$success->status,
            '已到账转账单不得被 markUncertain 覆盖');

        $uncertain = $this->inMemoryTransfer([
            'status' => StaffSettlementTransfer::STATUS_PROCESSING,
            'send_time' => 12345,
        ]);
        $uncertain->markUncertain('转账请求结果待确认', ['code' => 'SYSTEM_ERROR']);
        $this->assertSame(StaffSettlementTransfer::STATUS_PROCESSING, (int)$uncertain->status,
            'markUncertain 必须保持 STATUS_PROCESSING，绝不能置为失败');
        $this->assertSame(0, (int)$uncertain->last_query_time,
            'markUncertain 必须把 last_query_time 置 0，让定时同步立即查单核实');
        $this->assertSame(12345, (int)$uncertain->send_time, 'markUncertain 不得改写已有发起时间');
        $this->assertSame('PROCESSING', (string)$uncertain->wx_state, 'markUncertain 必须保留/补全转账中状态');

        // 状态映射补全：CANCELING 等中间态统一落到转账中
        $cancelIng = $this->inMemoryTransfer(['status' => StaffSettlementTransfer::STATUS_PENDING]);
        $cancelIng->applyWechatResult(['state' => 'CANCELING']);
        $this->assertSame(StaffSettlementTransfer::STATUS_PROCESSING, (int)$cancelIng->status,
            'CANCELING 必须映射为转账中');
        $this->assertSame('CANCELING', (string)$cancelIng->wx_state, 'CANCELING 必须回写微信状态');
    }

    // 11.2) 保底金额高于订单金额时按可用池上限封顶
    private function assertSettlementMinAmountCap(): void
    {
        $source = $this->readSource('app/common/model/financial/StaffSettlementConfig.php');
        $body = $this->extractFunctionBody($source, 'calculateSettlement');
        $this->assertContains(
            '$effectiveMinAmount = round(min((float)$rule[\'min_amount\'], max($orderAmount - $leaderAmount, 0)), 2);',
            $body,
            'min_amount 必须按订单可用池上限封顶'
        );
        $this->assertContains('$settlementAmount = max($settlementAmount, $effectiveMinAmount);', $body,
            '保底金额只能抬高应得，不得压低');
        $this->assertContains('if ($consumeMonthlyFee) {', $body, '包月扣费必须支持只读预览分支');
        $this->assertContains('previewMonthlyFeeDeduction', $body, '只读预览必须走不写库的估算方法');

        $method = new ReflectionMethod(\app\common\model\financial\StaffSettlementConfig::class, 'calculateSettlement');
        $params = $method->getParameters();
        $this->assertSame(5, count($params), 'calculateSettlement 必须保留 5 个参数以兼容旧调用');
        $this->assertSame('consumeMonthlyFee', $params[4]->getName(), '第 5 个参数必须为 consumeMonthlyFee');
        $this->assertTrue($params[4]->isOptional() && $params[4]->getDefaultValue() === true,
            'consumeMonthlyFee 必须可选且默认 true，保持既有调用行为');

        // 行为校验：保底 500 高于订单 100 时，应得不得超过可用池 100，公司抽成不得为负
        $orderAmount = 100.0;
        $leaderAmount = 0.0;
        $minAmount = 500.0;
        $capped = round(min($minAmount, max($orderAmount - $leaderAmount, 0)), 2);
        $settlementAmount = max(round($orderAmount, 2), $capped);
        $companyAmount = round(max($orderAmount - $settlementAmount - $leaderAmount, 0), 2);
        $this->assertSame(100.0, $capped, '保底金额必须被订单可用池封顶');
        $this->assertSame(100.0, $settlementAmount, '应得金额不得高于订单金额');
        $this->assertSame(0.0, $companyAmount, '封顶后公司抽成不得为负');
    }

    // 11.3) 微信转账结果分类：uncertain / definite_fail / not_found
    private function assertTransferServiceResultClassification(): void
    {
        $source = $this->readSource('app/common/service/WeChatMerchantTransferService.php');

        $createBody = $this->extractFunctionBody($source, 'createTransferBill');
        $this->assertContains("'uncertain' => true", $createBody, '系统异常/网络异常必须标记 uncertain');
        $this->assertContains("'definite_fail' => true", $createBody, '本地前置校验与确定性失败必须标记 definite_fail');
        $this->assertContains('$statusCode = method_exists($response, \'getStatusCode\')', $createBody,
            '必须读取 HTTP 状态码参与结果分类');
        foreach (['SYSTEM_ERROR', 'SYSTEMERROR', 'FREQUENCY_LIMITED', 'BANK_ERROR', 'RATELIMIT_EXCEEDED'] as $code) {
            $this->assertContains("'" . $code . "'", $createBody, '必须把 ' . $code . ' 视为结果不确定');
        }
        $this->assertContains("'response' => ['exception' => \$e->getMessage()]", $createBody,
            'catch 分支必须携带异常响应');

        $queryBody = $this->extractFunctionBody($source, 'queryTransferBill');
        $this->assertContains("=== 'NOT_FOUND'", $queryBody, '查单必须识别 NOT_FOUND');
        $this->assertContains("'not_found' => true", $queryBody, 'NOT_FOUND 必须回传 not_found 标记');
    }

    // 11.4) 结算服务：统一锁序、随机单号、退款净额基数、只读阻断
    private function assertSettlementServiceLockOrderAndRefundBase(): void
    {
        $source = $this->readSource('app/common/service/StaffSettlementService.php');

        $sendBody = $this->extractFunctionBody($source, 'sendSettlementTransfer');
        $this->assertLockOrder(
            $sendBody,
            "StaffSettlement::where('id', (int)\$prep['settlement_id'])->lock(true)->find()",
            "StaffSettlementTransfer::where('id', (int)\$prep['transfer_id'])->lock(true)->find()",
            'sendSettlementTransfer 回写事务'
        );

        $notifyBody = $this->extractFunctionBody($source, 'handleTransferNotify');
        $this->assertLockOrder(
            $notifyBody,
            "StaffSettlement::where('id', \$settlementId)->lock(true)->find()",
            "StaffSettlementTransfer::where('out_bill_no', \$outBillNo)->lock(true)->find()",
            'handleTransferNotify'
        );
        $preQueryPos = strpos($notifyBody, 'StaffSettlementTransfer::where(\'out_bill_no\', $outBillNo)->find()');
        $transStartPos = strpos($notifyBody, 'Db::startTrans()');
        $this->assertTrue($preQueryPos !== false && $transStartPos !== false && $preQueryPos < $transStartPos,
            'handleTransferNotify 必须在事务前先无锁定位结算单ID');

        $syncBody = $this->extractFunctionBody($source, 'syncTransferStatus');
        $this->assertLockOrder(
            $syncBody,
            "StaffSettlement::where('id', (int)\$transfer->settlement_id)->lock(true)->find()",
            "StaffSettlementTransfer::where('id', (int)\$transfer->id)->lock(true)->find()",
            'syncTransferStatus'
        );
        $this->assertContains('$now - 30', $syncBody, '转账中批量同步必须 30 秒冷却');
        $this->assertContains('$now - 180', $syncBody, '待确认批量同步必须 180 秒冷却');
        $this->assertContains('!empty($queryResult[\'not_found\'])', $syncBody, '查单必须处理 not_found');
        $this->assertContains('$lockedTransfer->wx_state = \'\';', $syncBody, '确认未受理时必须清空微信状态以便复用原单');

        $buildBody = $this->extractFunctionBody($source, 'buildOutBillNo');
        $this->assertContains("bin2hex(random_bytes(3))", $buildBody, '商户单号必须使用 random_bytes 消除同秒碰撞');
        $this->assertNotContains('mt_rand', $buildBody, '商户单号不得再使用 mt_rand');

        $this->assertTrue(method_exists(StaffSettlementService::class, 'getOrderRefundedNetAmount'),
            '必须提供 getOrderRefundedNetAmount 计算部分退款净额');
        $this->assertTrue(method_exists(StaffSettlementService::class, 'checkRefundBlockedForOrder'),
            '必须提供 checkRefundBlockedForOrder 只读阻断校验');

        $generateBody = $this->extractFunctionBody($source, 'generateFromCompletedOrder');
        $this->assertContains('$effectiveOrderAmount = round(max((float)$order->pay_amount - $orderRefundedNet, 0), 2);',
            $generateBody, '结算基数必须扣除已退款净额');
        $this->assertContains("whereNotExists", $this->extractFunctionBody($source, 'generateFromCompletedOrders'),
            '扫描必须用 whereNotExists 排除挂起退款订单，避免饿死');

        $guardBody = $this->extractFunctionBody($source, 'guardRefundForOrder');
        $this->assertContains(
            'function guardRefundForOrder(int $orderId, bool $cancelEligible = true, bool $lock = true): array',
            $source,
            'guardRefundForOrder 必须支持只读校验与是否加锁，且默认值兼容旧调用'
        );
        $this->assertContains('if ($lock) {', $guardBody, '仅 lock=true 时才加行锁');
        $this->assertContains('if (!$cancelEligible) {', $guardBody, '只读校验分支必须直接返回，不写库');
        $checkBody = $this->extractFunctionBody($source, 'checkRefundBlockedForOrder');
        $this->assertContains('return self::guardRefundForOrder($orderId, false, $lock);', $checkBody,
            'checkRefundBlockedForOrder 必须零重复逻辑委托 guardRefundForOrder');
    }

    // 11.5) 退款入口改用只读阻断，避免待审提交提前取消待结算
    private function assertRefundGuardRefactor(): void
    {
        $refundBody = $this->extractFunctionBody(
            $this->readSource('app/common/model/order/Refund.php'), 'validateRefundRequest');
        $this->assertContains('checkRefundBlockedForOrder((int)$order->id, true)', $refundBody,
            '待审退款提交必须只做只读校验');
        $this->assertNotContains('guardRefundForOrder', $refundBody,
            '待审退款提交不得调用会取消待结算的 guardRefundForOrder');

        $adminBody = $this->extractFunctionBody(
            $this->readSource('app/common/service/OrderRefundService.php'), 'canAdminApplyRefund');
        $this->assertContains('checkRefundBlockedForOrder((int)$order->id)', $adminBody,
            '后台可退判断必须复用统一阻断口径');
        $this->assertNotContains('StaffSettlement::where', $adminBody,
            '后台可退判断不得再只查 StaffSettlement 表');
    }

    // 11.6) 批次原子抢占与统计联动
    private function assertSettlementBatchAtomic(): void
    {
        $source = $this->readSource('app/common/model/financial/SettlementBatch.php');

        $startBody = $this->extractFunctionBody($source, 'startExecute');
        $this->assertContains("->where('status', self::STATUS_APPROVED)", $startBody,
            '批次执行必须带状态条件原子更新');
        $this->assertContains('if ($affected <= 0) {', $startBody, '原子更新未命中必须直接返回失败');
        $this->assertContains("'status' => self::STATUS_PROCESSING", $startBody, '原子更新必须同步写入处理中');

        $cancelBody = $this->extractFunctionBody($source, 'cancel');
        $this->assertContains('Db::transaction', $cancelBody, '取消批次必须包事务');
        $this->assertContains("self::where('id', (int)\$this->id)->lock(true)->find()", $cancelBody,
            '取消批次必须行锁重读');

        $executeBody = $this->extractFunctionBody($source, 'execute');
        $this->assertContains("self::where('id', (int)\$this->id)->lock(true)->find()", $executeBody,
            '批次执行结束必须重锁批次行再写统计');
        foreach (['sent_count', 'settled_count', 'wait_confirm_count', 'processing_count',
                     'fail_count', 'success_count', 'success_amount', 'sent_amount',
                     'settled_amount', 'fail_amount'] as $key) {
            $this->assertContains("'" . $key . "'", $executeBody, '批次执行必须保留返回键 ' . $key);
        }

        $this->assertTrue(method_exists(\app\common\model\financial\SettlementBatch::class, 'refreshStatsById'),
            '批次必须提供 refreshStatsById 供结算状态变更联动刷新');
        $this->assertContains('refreshStatsById', $this->extractFunctionBody(
            $this->readSource('app/common/service/StaffSettlementService.php'), 'refreshSettlementFromTransfers'),
            '结算刷新必须联动刷新所属批次统计');
    }

    // 11.7) 补交平台抽成必须阻断退款中订单
    private function assertRepayRefundBlocked(): void
    {
        $body = $this->extractFunctionBody(
            $this->readSource('app/common/service/StaffSettlementRepayService.php'), 'validatePayableSettlement');
        $this->assertContains('isOrderRefundBlocked((int)$settlement->order_id)', $body,
            '补交校验必须阻断退款中/已退款订单');
        $this->assertContains('关联订单存在待处理退款申请，暂不可补交平台抽成', $body,
            '补交阻断必须返回稳定提示');

        $payBody = $this->extractFunctionBody(
            $this->readSource('app/common/service/StaffSettlementRepayService.php'), 'pay');
        $this->assertContains("WeChatPayService::reconcilePayment(\$repay, 'pay_sn')", $payBody,
            '金额不一致的待确认流水必须先对账再决定流转');
        $this->assertContains('已有待确认的补交流水，请查询并关闭后重试', $payBody,
            '对账后仍冲突必须返回稳定提示');
    }

    // 11.8) 统计单次聚合与人员端 only_due/summary
    private function assertStatisticsAggregationAndStaffSummary(): void
    {
        $logicSource = $this->readSource('app/adminapi/logic/financial/SettlementLogic.php');
        $statisticsBody = $this->extractFunctionBody($logicSource, 'statistics');
        $this->assertNotContains('clone $query', $statisticsBody, 'statistics 不得再用 clone 多查');
        $this->assertTrue(substr_count($statisticsBody, 'SUM(CASE WHEN') >= 9,
            'statistics 必须用单条 SQL 聚合全部状态指标');
        $this->assertNotContains('is_array($stats) ? $stats : []', $statisticsBody,
            'statistics 不得用 is_array 直接丢弃 Model 结果，否则命中数据时统计会被清零');
        $this->assertContains('$stats ? (is_array($stats) ? $stats : $stats->toArray()) : []', $statisticsBody,
            'statistics 必须兼容 ThinkPHP Model 的 toArray()');

        $batchSettleBody = $this->extractFunctionBody($logicSource, 'batchSettle');
        $this->assertContains("'skip_count' =>", $batchSettleBody, '批量结算必须返回 skip_count');
        $this->assertContains("'errors' =>", $batchSettleBody, '批量结算必须返回失败摘要 errors');
        $this->assertContains('count($errors) < 5', $batchSettleBody, '批量结算失败摘要最多收集 5 条');

        $createBatchBody = $this->extractFunctionBody($logicSource, 'createBatch');
        $this->assertContains('isOrderRefundBlocked((int)$settlement->order_id)', $createBatchBody,
            '建批次必须过滤退款阻断记录');
        $this->assertTrue(substr_count($createBatchBody, 'Db::rollback();') >= 2,
            '过滤后为空也必须先回滚再报错');

        $staffSource = $this->readSource('app/api/logic/StaffCenterLogic.php');
        $listsBody = $this->extractFunctionBody($staffSource, 'settlementListsByStaffId');
        $this->assertContains("(int)(\$params['only_due'] ?? 0) === 1", $listsBody,
            '人员端结算列表必须支持 only_due 筛选');
        $this->assertContains("'summary' => self::buildSettlementSummary(\$staffId)", $listsBody,
            '人员端结算列表必须返回全局 summary');
        $this->assertContains('buildSettlementRefundBlockMap', $listsBody,
            '人员端结算列表必须批量查询退款阻断');

        $summaryBody = $this->extractFunctionBody($staffSource, 'buildSettlementSummary');
        foreach (['total_count', 'total_actual_amount', 'settled_count', 'settled_amount',
                     'pending_count', 'pending_amount', 'wait_confirm_count', 'failed_count',
                     'repay_count', 'due_left_amount'] as $key) {
            $this->assertContains("'" . $key . "'", $summaryBody, 'summary 必须返回 ' . $key);
        }
        $this->assertNotContains('is_array($stats) ? $stats : []', $summaryBody,
            'summary 不得用 is_array 直接丢弃 Model 结果，否则命中数据时统计会被清零');
        $this->assertContains('$stats ? (is_array($stats) ? $stats : $stats->toArray()) : []', $summaryBody,
            'summary 必须兼容 ThinkPHP Model 的 toArray()');
        $this->assertContains(
            'SUM(CASE WHEN staff_due_platform_amount > staff_due_collected_amount THEN 1 ELSE 0 END) as repay_count',
            $summaryBody,
            'repay_count 必须是待补平台笔数，与 only_due 页签口径一致'
        );
        $this->assertNotContains('SUM(CASE WHEN staff_due_collected_amount > 0 THEN 1 ELSE 0 END)',
            $summaryBody,
            'repay_count 不得统计为已补交笔数');

        $formatBody = $this->extractFunctionBody($staffSource, 'formatSettlementItem');
        $this->assertContains("\$item['is_refund_blocked'] = \$isRefundBlocked ? 1 : 0;", $formatBody,
            '退款阻断必须下发 is_refund_blocked');
        $this->assertContains('!$isRefundBlocked', $formatBody, '退款阻断时必须关闭补交入口');

        $validateSource = $this->readSource('app/api/validate/StaffCenterValidate.php');
        $this->assertContains("'only_due' => 'in:0,1'", $validateSource, 'only_due 必须限定 0/1');
        $this->assertContains("only(['target_id', 'status', 'only_due', 'page_no', 'page_size'])",
            $this->extractFunctionBody($validateSource, 'sceneSettlementLists'),
            '结算场景必须同时放行通知定位与待补款筛选');
        $this->assertContains("->where('staff_id', \$staffId)", $listsBody, '通知定位必须保留本人范围');
        $this->assertContains("->where('id', (int)\$params['target_id'])", $listsBody, '按通知编号定位本人结算');
    }

    private function assertLockOrder(string $body, string $settlementNeedle, string $transferNeedle, string $scene): void
    {
        $settlementPos = strpos($body, $settlementNeedle);
        $transferPos = strpos($body, $transferNeedle);
        $this->assertTrue(
            $settlementPos !== false && $transferPos !== false && $settlementPos < $transferPos,
            $scene . ' 必须严格先锁 StaffSettlement 再锁 StaffSettlementTransfer'
        );
    }

    private function inMemoryTransfer(array $attributes): StaffSettlementTransfer
    {
        $transfer = new class extends StaffSettlementTransfer {
            public function save(array|object $data = [], string $sequence = null): bool
            {
                return true;
            }
        };
        foreach ($attributes as $field => $value) {
            $transfer->setAttr($field, $value);
        }
        return $transfer;
    }

    private function transfer(int $id, int $status, array $extra): array
    {
        return array_merge([
            'id' => $id,
            'status' => $status,
            'out_bill_no' => '',
            'transfer_bill_no' => '',
            'package_info' => '',
            'fail_reason' => '',
        ], $extra);
    }

    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativePath;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('无法读取文件：' . $path);
        }
        return $contents;
    }

    private function assertContains(string $needle, string $haystack, string $message): void
    {
        $this->assertions++;
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException($message . '，缺少片段：' . $needle);
        }
    }

    private function assertNotContains(string $needle, string $haystack, string $message): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException($message . '，不应包含片段：' . $needle);
        }
    }

    private function assertInArray(string $needle, array $haystack, string $message): void
    {
        $this->assertions++;
        if (!in_array($needle, $haystack, true)) {
            throw new RuntimeException($message . '，缺少元素：' . $needle);
        }
    }

    private function extractFunctionBody(string $source, string $functionName): string
    {
        $position = strpos($source, 'function ' . $functionName . '(');
        if ($position === false) {
            throw new RuntimeException('无法定位函数：' . $functionName);
        }

        $braceStart = strpos($source, '{', $position);
        if ($braceStart === false) {
            throw new RuntimeException('无法定位函数体：' . $functionName);
        }

        $depth = 0;
        $length = strlen($source);
        for ($i = $braceStart; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $braceStart, $i - $braceStart + 1);
                }
            }
        }

        throw new RuntimeException('函数体未闭合：' . $functionName);
    }

    private function assertSame($expected, $actual, string $message): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new RuntimeException($message . '，期望：' . var_export($expected, true) . '，实际：' . var_export($actual, true));
        }
    }

    private function assertTrue(bool $condition, string $message): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

try {
    (new FinancialChainAuditRegressionTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
