<?php
// +----------------------------------------------------------------------
// | 后台录单隔离、商单口径与数据修复回归测试
// +----------------------------------------------------------------------
// | 说明：项目未安装 phpunit，沿用轻量断言 + 源码扫描风格。
// | 执行：php tests/regression/OrderEntryCommercialFlowTest.php
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\schedule\Schedule;
use app\common\service\ManualOrderService;
use app\common\service\ScheduleOccupancyService;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../vendor/topthink/framework/src/helper.php';

$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

final class OrderEntryCommercialFlowTest
{
    private int $assertions = 0;

    public function run(): void
    {
        $this->testCommercialConstants();
        $this->testStrictPaymentEntryMode();
        $this->testManualOrderRejectsInlineReceiptAndNoTimeout();
        $this->testOfflineEstimateSupportsDepositSplit();
        $this->testOfflineReceiptValidation();
        $this->testCommercialOccupancyIsolation();
        $this->testReleaseBookingKeepsTimeSlot();
        $this->testConflictCancellationExcludesCommercial();
        $this->testConfirmOfflinePayGuards();
        $this->testBindUserSwitchesToOnlinePay();
        $this->testCommercialCreateForcesPending();
        $this->testBindTempOrderToUserShared();
        $this->testReceiptServiceChannelGuard();
        $this->testStaffManualOrderCommercialAndBind();
        $this->testStaffCenterCommercialApiExtensions();
        $this->testCommercialPayModeValidation();
        $this->testRepairMigrationExists();

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    private function testCommercialConstants(): void
    {
        $this->assertTrue(Order::TYPE_COMMERCIAL === 4, '订单商单类型必须为 4');
        $this->assertTrue(Schedule::TIME_SLOT_COMMERCIAL === 9, '商单档期时间段必须为 9');
        $this->assertTrue(Order::isCommercialOrderType(Order::TYPE_COMMERCIAL), '商单类型判定必须为真');
        $this->assertFalse(Order::isCommercialOrderType(Order::TYPE_NORMAL), '普通订单不得判定为商单');
        $this->assertTrue(Order::getOrderTypeText(Order::TYPE_COMMERCIAL) === '商单', '商单类型文案必须为「商单」');
    }

    private function testStrictPaymentEntryMode(): void
    {
        $onlineUserId = 1001;
        foreach (['', 'pending_pay', 'online_pending', 'offline_voucher'] as $mode) {
            $params = $mode === '' ? [] : ['payment_entry_mode' => $mode];
            $this->assertTrue(
                ManualOrderService::resolveStrictPaymentEntryMode($params, $onlineUserId)
                    === \app\common\service\OrderCreationService::PAYMENT_ENTRY_MODE_UNIFIED,
                '人工录单统一解析为待付款（未收款）：' . ($mode === '' ? '空' : $mode)
            );
        }
        foreach (['offline_paid', 'invalid_mode'] as $mode) {
            $this->assertThrows(
                static fn () => ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => $mode], $onlineUserId),
                '人工录单不得使用非法模式：' . $mode
            );
        }

        foreach (['', 'pending_pay', 'online_pending', 'offline_voucher'] as $mode) {
            $params = $mode === '' ? [] : ['payment_entry_mode' => $mode];
            $this->assertTrue(
                ManualOrderService::resolveStrictPaymentEntryMode($params, 0)
                    === \app\common\service\OrderCreationService::PAYMENT_ENTRY_MODE_UNIFIED,
                '临时客户同样统一解析为待付款（未收款）：' . ($mode === '' ? '空' : $mode)
            );
        }
        $this->assertThrows(
            static fn () => ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => 'offline_paid'], 0),
            '临时客户同样拒绝 offline_paid'
        );
    }

    private function testManualOrderRejectsInlineReceiptAndNoTimeout(): void
    {
        $manual = $this->readSource('/app/common/service/ManualOrderService.php');
        foreach (['create', 'createCommercial'] as $function) {
            $body = $this->extractFunctionBody($manual, $function);
            $this->assertContains('不支持随单提交收款凭证', $body, '人工建单必须拒绝随单收款凭证：' . $function);
            $this->assertNotContains('OrderReceiptService::submitLocked', $body, '人工建单不得在建单事务内提交收款凭证：' . $function);
        }

        $staffManual = $this->readSource('/app/common/service/StaffManualOrderService.php');
        foreach (['create', 'createCommercial'] as $function) {
            $body = $this->extractFunctionBody($staffManual, $function);
            $this->assertContains('不支持随单提交收款凭证', $body, '服务人员录单必须拒绝随单收款凭证：' . $function);
            $this->assertNotContains('OrderReceiptService::submitLocked', $body, '服务人员录单不得随单提交凭证：' . $function);
        }

        $engine = $this->readSource('/app/common/service/OrderCreationService.php');
        $createBody = $this->extractFunctionBody($engine, 'createWithSubmissionLock');
        $this->assertContains('不支持随单提交收款凭证', $createBody, '统一建单引擎必须拒绝随单收款凭证');
        $this->assertNotContains('OrderReceiptService::submitLocked', $createBody, '统一建单引擎不得在建单内提交收款凭证');

        foreach ([
            ['order_type' => Order::TYPE_NORMAL, 'source' => Order::SOURCE_ADMIN],
            ['order_type' => Order::TYPE_NORMAL, 'source' => Order::SOURCE_STAFF],
            ['order_type' => Order::TYPE_COMMERCIAL, 'source' => Order::SOURCE_ADMIN],
        ] as $state) {
            $this->assertFalse(
                Order::shouldApplyUnpaidAutoCancelForState($state),
                '人工录单与商单不得适用未支付自动取消：' . $state['source'] . '/' . $state['order_type']
            );
        }
        $this->assertTrue(
            Order::shouldApplyUnpaidAutoCancelForState(['order_type' => Order::TYPE_NORMAL, 'source' => Order::SOURCE_MINIAPP])
                === Order::isUnpaidAutoCancelEnabled(),
            'C 端订单遵循未支付自动取消配置'
        );

        $this->assertTrue(
            Order::canAcceptOfflineReceiptForState([
                'order_type' => Order::TYPE_NORMAL,
                'source' => Order::SOURCE_ADMIN,
                'order_status' => Order::STATUS_PENDING_PAY,
                'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
                'user_id' => 1001,
            ]),
            '已绑用户的人工录单仍允许补传线下凭证'
        );
        $this->assertFalse(
            Order::canAcceptOfflineReceiptForState([
                'order_type' => Order::TYPE_NORMAL,
                'source' => Order::SOURCE_MINIAPP,
                'order_status' => Order::STATUS_PENDING_PAY,
                'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
                'deposit_amount' => 300,
                'deposit_paid' => 0,
                'pay_amount' => 1000,
                'paid_amount' => 0,
                'pay_status' => Order::PAY_STATUS_UNPAID,
            ]),
            'C 端首笔线上定金单不得补传线下凭证'
        );

        $manualOnlineState = [
            'order_type' => Order::TYPE_NORMAL,
            'source' => Order::SOURCE_ADMIN,
            'order_status' => Order::STATUS_PENDING_PAY,
            'payment_channel' => Order::PAYMENT_CHANNEL_OFFLINE,
            'user_id' => 1001,
            'paid_amount' => 0,
        ];
        $this->assertTrue(
            Order::canAcceptOnlinePayForState($manualOnlineState),
            '未付人工录单已绑用户且无待审凭证时允许线上支付（即使渠道为线下）'
        );
        $this->assertFalse(
            Order::canAcceptOnlinePayForState($manualOnlineState + ['receipt_pending' => true]),
            '人工录单存在待审收款申请时禁止线上支付'
        );
        $this->assertFalse(
            Order::canAcceptOnlinePayForState([
                'pay_voucher' => 'uploads/v.png',
                'pay_voucher_status' => Order::VOUCHER_STATUS_PENDING,
            ] + $manualOnlineState),
            '人工录单存在待审线下凭证时禁止线上支付'
        );

        $cancelCmd = $this->readSource('/app/common/command/CancelUnpaidOrders.php');
        $this->assertContains("whereNotIn('source'", $cancelCmd, '自动取消命令必须排除人工录单来源');
    }

    private function testOfflineEstimateSupportsDepositSplit(): void
    {
        $summary = [
            'main_amount' => 1000,
            'related_amount' => 0,
            'addon_amount' => 0,
            'total_amount' => 1000,
        ];
        $discountAmount = 100.0;
        $payAmount = 900.0;
        $expectedSplit = \app\common\model\order\Order::calculatePaymentSplit($payAmount);

        $payloads = [];
        foreach ([
            ManualOrderService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER,
            ManualOrderService::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
        ] as $entryMode) {
            $payload = ManualOrderService::buildOfflineEstimatePayload($summary, $discountAmount, $entryMode);
            $payloads[$entryMode] = $payload;
            $depositAmount = (float)$payload['deposit_amount'];
            $balanceAmount = (float)$payload['balance_amount'];

            $this->assertTrue((float)$payload['pay_amount'] === $payAmount, '应付金额必须等于总额减优惠：' . $entryMode);
            $this->assertTrue(
                abs($depositAmount + $balanceAmount - $payAmount) < 0.005 || $depositAmount === 0.0,
                '定金与尾款必须覆盖应付金额（或全款不拆定金）：' . $entryMode
            );
            $this->assertTrue(
                $depositAmount === (float)$expectedSplit['deposit_amount']
                    && $balanceAmount === (float)$expectedSplit['balance_amount'],
                '两种录入方式必须一致遵循平台定金配置，不得硬抹零：' . $entryMode
            );
        }

        $this->assertTrue(
            (float)$payloads[ManualOrderService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER]['deposit_amount']
                === (float)$payloads[ManualOrderService::PAYMENT_ENTRY_MODE_ONLINE_PENDING]['deposit_amount'],
            '线下凭证与线上待支付的定金拆分口径必须一致'
        );
    }

    private function testOfflineReceiptValidation(): void
    {
        $this->assertThrows(
            static fn () => Payment::validateOfflineReceipt(['collection_owner' => 1, 'voucher' => ''], true),
            '需要凭证时空凭证必须拒绝'
        );

        $result = Payment::validateOfflineReceipt(['collection_owner' => 1, 'voucher' => ''], false);
        $this->assertTrue($result['collection_owner'] === 1 && $result['pay_voucher'] === '', '商单确认收款允许空凭证');

        $this->assertThrows(
            static fn () => Payment::validateOfflineReceipt(['voucher' => ''], false),
            '不要求凭证时收款归属仍必选'
        );
    }

    private function testCommercialOccupancyIsolation(): void
    {
        $this->assertFalse(
            ScheduleOccupancyService::isOrderOccupying([
                'order_type' => Order::TYPE_COMMERCIAL,
                'order_status' => Order::STATUS_PENDING_SERVICE,
                'paid_amount' => 1000,
                'deposit_paid' => 0,
                'pay_status' => Order::PAY_STATUS_PAID,
            ]),
            '商单不得占用正常档期口径'
        );

        $this->assertTrue(
            ScheduleOccupancyService::isCommercialOrderOccupying([
                'order_type' => Order::TYPE_COMMERCIAL,
                'order_status' => Order::STATUS_PENDING_PAY,
            ]),
            '待支付商单必须占用商单档期'
        );

        $this->assertFalse(
            ScheduleOccupancyService::isCommercialOrderOccupying([
                'order_type' => Order::TYPE_COMMERCIAL,
                'order_status' => Order::STATUS_CANCELLED,
            ]),
            '已取消商单不得占用商单档期'
        );
    }

    private function testReleaseBookingKeepsTimeSlot(): void
    {
        $source = $this->readSource('/app/common/model/schedule/Schedule.php');
        $body = $this->extractFunctionBody($source, 'releaseBookingForOrder');
        $this->assertNotContains('time_slot', $body, '释放订单档期不得覆写 time_slot');
    }

    private function testConflictCancellationExcludesCommercial(): void
    {
        $source = $this->readSource('/app/common/model/order/Order.php');
        $body = $this->extractFunctionBody($source, 'cancelUnpaidConflictingOrdersAfterScheduleBooked');
        $this->assertContains("order_type", $body, '自动取消冲突订单需带订单类型条件');
        $this->assertContains("TYPE_COMMERCIAL", $body, '自动取消冲突订单必须隔离商单');
    }

    private function testConfirmOfflinePayGuards(): void
    {
        $source = $this->readSource('/app/adminapi/logic/order/OrderLogic.php');
        $body = $this->extractFunctionBody($source, 'confirmOfflinePay');
        $this->assertContains('当前订单为线上支付模式', $body, '后台确认线下收款必须按支付渠道拦截线上订单');
        $this->assertContains('正常订单须先提交线下收款凭证', $body, '正常订单不得跳过收款凭证审核直接确认收款');
        $this->assertContains('isCommercialOrder', $body, '仅商单允许后台直接线下确认收款');
    }

    private function testBindUserSwitchesToOnlinePay(): void
    {
        $source = $this->readSource('/app/common/service/ManualOrderService.php');
        $this->assertContains('bool $switchToOnlinePay = false', $source, '绑定用户必须提供默认关闭的线上支付切换开关');
        $body = $this->extractFunctionBody($source, 'bindTempOrderToUser');
        $this->assertContains(
            '($order->isManualOrder() || $switchToOnlinePay)',
            $body,
            '人工录单绑定用户自动开启线上支付，非人工单需显式开关'
        );
        $this->assertContains('$order->pay_deadline_time = 0;', $body, '人工录单绑定用户不写支付截止时间');
        $this->assertContains('$switchedToOnlinePay = true;', $body, '绑定用户切换线上支付需返回标记');
        $this->assertContains("'payment'", $body, '绑定用户需同步支付记录归属表');
        $this->assertContains("'financial_flow'", $body, '绑定用户需同步资金流水归属表');

        $logicSource = $this->readSource('/app/adminapi/logic/order/OrderLogic.php');
        $logicBody = $this->extractFunctionBody($logicSource, 'bindUser');
        $this->assertContains('bindTempOrderToUser', $logicBody, '后台绑定用户必须复用统一事务');
        $this->assertContains('switch_to_online_pay', $logicBody, '后台绑定用户需透传线上支付切换开关');
    }

    private function testCommercialCreateForcesPending(): void
    {
        $source = $this->readSource('/app/common/service/ManualOrderService.php');
        $body = $this->extractFunctionBody($source, 'createCommercial');
        $this->assertContains('商单录入仅支持登记为待收款', $body, '商单建单必须拒绝已收款');
        $this->assertContains("'order_status' => Order::STATUS_PENDING_PAY", $body, '商单建单必须固定待收款');
        $this->assertContains("'pay_status' => Order::PAY_STATUS_UNPAID", $body, '商单建单必须固定未支付');
        $this->assertContains('reserveCommercialSchedule', $body, '商单建单必须预占商单档期');
        $this->assertNotContains('Payment::create', $body, '商单建单不得直接生成支付记录');
        $this->assertNotContains('$isPaid', $body, '商单建单不得保留已收款分支');
        $this->assertContains('$useRedisLock', $body, '商单建单的 Redis 锁必须可关闭');
        $this->assertContains('Order::SOURCE_STAFF', $body, '商单建单需区分服务人员来源');
    }

    private function testBindTempOrderToUserShared(): void
    {
        $source = $this->readSource('/app/common/service/ManualOrderService.php');
        $body = $this->extractFunctionBody($source, 'bindTempOrderToUser');
        $this->assertContains("'bind_user'", $body, '绑定用户必须写入订单日志');
        $this->assertContains('assertNoPending', $body, '绑定用户前必须检查待审核收款申请');
        $this->assertContains('switched_to_online_pay', $body, '绑定用户需返回支付方式切换结果');
        $this->assertContains(
            '已绑定线上用户，支持客户在线支付或单后补传线下凭证',
            $body,
            '人工录单绑定用户后保留线下凭证与线上支付双轨文案'
        );
    }

    private function testReceiptServiceChannelGuard(): void
    {
        $source = $this->readSource('/app/common/service/OrderReceiptService.php');
        $submitBody = $this->extractFunctionBody($source, 'submitLocked');
        $this->assertContains('当前订单为线上支付模式，不支持提交线下收款凭证', $submitBody, '提交凭证必须按支付渠道拦截线上订单');
        $this->assertContains('canAcceptOfflineReceipt()', $submitBody, '提交凭证守卫必须委托订单模型统一能力');
        $this->assertNotContains('->user_id > 0', $submitBody, '收款凭证守卫不得再按客户身份一刀切拦截线上用户');
        $this->assertContains("'submit_role'", $submitBody, '收款申请必须记录提交角色');
        $this->assertContains("'submit_admin_id'", $submitBody, '收款申请必须记录提交管理员');

        $auditBody = $this->extractFunctionBody($source, 'audit');
        $this->assertContains('当前订单为线上支付模式，不支持通过线下收款申请', $auditBody, '审核通过必须按支付渠道拦截线上订单');
        $this->assertContains('canAcceptOfflineReceipt()', $auditBody, '审核守卫必须委托订单模型统一能力');
        $this->assertContains('submit_role', $auditBody, '审核必须区分提交角色');
        $this->assertContains('SUBMIT_ROLE_STAFF', $auditBody, '审核必须识别服务人员提交');
        $this->assertContains('$isSelfSubmission', $auditBody, '审核必须校验提交人防自审');
        $this->assertContains('不能审核本人提交的收款申请', $auditBody, '审核必须拒绝自审');
        $this->assertContains(
            '$order->payment_channel = Order::PAYMENT_CHANNEL_ONLINE;',
            $auditBody,
            '驳回人工录单收款申请后恢复线上支付渠道'
        );
        $this->assertContains('$order->pay_deadline_time = 0;', $auditBody, '驳回后人工录单不写支付截止时间');

        $historyBody = $this->extractFunctionBody($source, 'history');
        $this->assertContains('submit_role_desc', $historyBody, '收款历史必须下发提交角色文案');
    }

    private function testStaffManualOrderCommercialAndBind(): void
    {
        $source = $this->readSource('/app/common/service/StaffManualOrderService.php');

        $paramsBody = $this->extractFunctionBody($source, 'parameters');
        $this->assertContains('selection_token', $paramsBody, '参数归一化必须结合客户选择凭据');
        $this->assertContains('$rawPayMode', $paramsBody, '参数归一化需保留原始付款录入方式给统一引擎校验');
        $this->assertContains(
            'unset($params[\'payment_entry_mode\'])',
            $paramsBody,
            '未传付款录入方式时不强制绑定默认模式'
        );
        $this->assertNotContains(
            'OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER',
            $paramsBody,
            '参数归一化不得再强制改写付款录入方式'
        );
        $this->assertNotContains(
            'OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING',
            $paramsBody,
            '参数归一化不得再按客户类型强绑定线上待支付'
        );

        $createBody = $this->extractFunctionBody($source, 'createCommercial');
        $this->assertContains('ManualOrderService::createCommercial', $createBody, '小程序录商单必须复用统一建单');
        $this->assertContains('commercial_pay_mode', $createBody, '小程序录商单需校验收款模式');
        $this->assertContains('不支持随单提交收款凭证', $createBody, '小程序录商单必须拒绝随单收款凭证');
        $this->assertNotContains('OrderReceiptService::submitLocked', $createBody, '小程序录商单不得随单提交凭证');

        $bindBody = $this->extractFunctionBody($source, 'bindUser');
        $this->assertContains('bindTempOrderToUser', $bindBody, '小程序绑定用户必须复用统一事务');
    }

    private function testStaffCenterCommercialApiExtensions(): void
    {
        $controllerSource = $this->readSource('/app/api/controller/StaffCenterController.php');
        $this->assertContains('function manualCommercialCreate', $controllerSource, '服务人员端必须提供商单录单入口');
        $this->assertContains('function orderBindUser', $controllerSource, '服务人员端必须提供绑定用户入口');

        $manualSource = $this->readSource('/app/common/service/StaffManualOrderService.php');
        $createBody = $this->extractFunctionBody($manualSource, 'create');
        $this->assertContains('详细地址最多255个字符', $createBody, '详细地址改为选填仅校验长度上限');
        $this->assertNotContains('请检查联系人、详细地址和备注长度', $createBody, '录单不得再强制要求详细地址非空');
        $this->assertContains('不支持随单提交收款凭证', $createBody, '录单必须拒绝随单收款凭证');
        $this->assertNotContains('临时客户订单仅支持线下凭证模式', $createBody, '录单不得再按客户类型强绑付款模式');

        $logicSource = $this->readSource('/app/api/logic/StaffCenterLogic.php');
        $this->assertContains('biz_scope', $this->extractFunctionBody($logicSource, 'orderLists'), '订单列表必须支持业务类型筛选');
        $this->assertContains('commercial_schedules', $this->extractFunctionBody($logicSource, 'scheduleMonth'), '档期月视图必须返回商单档期');
        $detailBody = $this->extractFunctionBody($logicSource, 'orderDetail');
        $this->assertContains('can_bind_user', $detailBody, '订单详情必须下发绑定用户能力');
        $this->assertContains('isOfflineVoucherPending', $detailBody, '订单详情必须下发线下凭证待审核标记');
        $this->assertContains('isOfflineVoucherPending', $this->extractFunctionBody($logicSource, 'resolveStaffCancelCapability'), '取消能力判定必须拦截线下凭证待审核订单');

        $coupleSource = $this->readSource('/app/common/service/StaffCoupleWorkbenchService.php');
        foreach (['coupleLists', 'countActiveCouples', 'assertTargetOwned'] as $functionName) {
            $this->assertContains('TYPE_COMMERCIAL', $this->extractFunctionBody($coupleSource, $functionName), '新人档案工作台必须排除商单：' . $functionName);
        }
    }

    private function testCommercialPayModeValidation(): void
    {
        $source = $this->readSource('/app/adminapi/validate/order/OrderValidate.php');
        $this->assertContains("'commercial_pay_mode' => 'in:pending'", $source, '商单收款模式仅允许待收款');
        $this->assertContains('商单录入仅支持登记为待收款', $source, '商单收款模式需提示仅支持待收款');
        $this->assertContains(
            "'payment_entry_mode' => 'require|in:pending_pay,online_pending,offline_voucher'",
            $source,
            '付款录入方式必须移除废弃的 offline_paid'
        );
        $this->assertNotContains('offline_paid', $source, '验证器不得再接受 offline_paid');

        $sceneBody = $this->extractFunctionBody($source, 'sceneAddCommercial');
        $this->assertContains("'voucher'", $sceneBody, '商单场景保留 voucher 透传给服务层明确拒绝');
        $this->assertContains("'receipt'", $sceneBody, '商单场景保留 receipt 透传给服务层明确拒绝');
        $this->assertNotContains("'collection_owner'", $sceneBody, '商单场景移除废弃的 collection_owner');

        $addOfflineBody = $this->extractFunctionBody($source, 'sceneAddOffline');
        $this->assertNotContains("'pay_type'", $addOfflineBody, '线下建单场景移除 pay_type');
        $this->assertNotContains("'collection_owner'", $addOfflineBody, '线下建单场景移除 collection_owner');
        $this->assertContains("'receipt'", $addOfflineBody, '线下建单场景保留 receipt 透传给服务层拒绝');
        $this->assertContains("'voucher'", $addOfflineBody, '线下建单场景保留 voucher 透传给服务层拒绝');
        $this->assertContains("remove('payment_entry_mode', 'require')", $addOfflineBody, '线下建单场景付款录入方式保持选填');

        $commercialLogic = $this->readSource('/app/adminapi/logic/order/OrderLogic.php');
        $this->assertContains('public static function addCommercial(array $params): array|false', $commercialLogic, '商单逻辑返回订单摘要数组或 false');
        $commercialBody = $this->extractFunctionBody($commercialLogic, 'addCommercial');
        $this->assertContains('return \\app\\common\\service\\ManualOrderService::createCommercial(', $commercialBody, '商单逻辑必须返回建单结果数组');

        $controller = $this->readSource('/app/adminapi/controller/order/OrderController.php');
        $addCommercialBody = $this->extractFunctionBody($controller, 'addCommercial');
        $this->assertContains("return \$this->success('创建成功', \$result, 1, 1);", $addCommercialBody, '商单创建成功需返回订单号与状态');
        $this->assertNotContains("'receipt' = [", $addCommercialBody, '商单入口不得再把 voucher 自动拼装成 receipt');
    }

    private function testRepairMigrationExists(): void
    {
        $path = dirname(__DIR__, 2) . '/database/migrations/20261208_repair_manual_orders_and_schedules.php';
        $this->assertTrue(is_file($path), '数据修复迁移脚本必须存在');

        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
        $this->assertTrue($code === 0, '数据修复迁移脚本必须语法合法：' . implode(' ', $output));

        $source = (string)file_get_contents($path);
        $this->assertContains('manual_schedule_migration:', $source, '迁移脚本必须使用手工档期幂等键');
        $this->assertContains('data_repair', $source, '迁移脚本必须写入 data_repair 日志');
    }

    private function readSource(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . $relativePath;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('无法读取文件：' . $path);
        }
        return $contents;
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

    private function assertTrue(bool $condition, string $message): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function assertFalse(bool $condition, string $message): void
    {
        $this->assertions++;
        if ($condition) {
            throw new RuntimeException($message);
        }
    }

    private function assertThrows(callable $action, string $message): void
    {
        $this->assertions++;
        try {
            $action();
        } catch (Throwable $e) {
            return;
        }
        throw new RuntimeException($message . '（未抛出异常）');
    }
}

try {
    (new OrderEntryCommercialFlowTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
