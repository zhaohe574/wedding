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
        foreach (['online_pending', 'offline_voucher'] as $mode) {
            $this->assertTrue(
                ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => $mode], $onlineUserId) === $mode,
                '线上用户允许付款录入模式：' . $mode
            );
        }
        $this->assertTrue(
            ManualOrderService::resolveStrictPaymentEntryMode([], $onlineUserId)
                === ManualOrderService::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
            '线上用户未指定模式时默认线上待支付'
        );
        foreach (['offline_paid', 'invalid_mode'] as $mode) {
            $this->assertThrows(
                static fn () => ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => $mode], $onlineUserId),
                '线上用户不得使用非法模式：' . $mode
            );
        }

        $this->assertTrue(
            ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => 'offline_voucher'], 0)
                === ManualOrderService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER,
            '临时客户允许线下凭证模式'
        );
        $this->assertTrue(
            ManualOrderService::resolveStrictPaymentEntryMode([], 0) === ManualOrderService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER,
            '临时客户未指定模式时默认线下凭证'
        );
        foreach (['online_pending', 'offline_paid'] as $mode) {
            $this->assertThrows(
                static fn () => ManualOrderService::resolveStrictPaymentEntryMode(['payment_entry_mode' => $mode], 0),
                '临时客户不得使用非线下凭证模式：' . $mode
            );
        }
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
        $switchPosition = strpos($body, '$switchToOnlinePay');
        $channelPosition = strpos($body, 'PAYMENT_CHANNEL_ONLINE');
        $this->assertTrue(
            $switchPosition !== false && $channelPosition !== false && $switchPosition < $channelPosition,
            '只有显式传入 $switchToOnlinePay = true 时才切换线上支付'
        );
        $this->assertContains('保留线下收款方式', $body, '默认绑定用户必须保留原线下收款方式');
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
            '(int)$order->payment_channel === Order::PAYMENT_CHANNEL_OFFLINE',
            $body,
            '默认绑定用户后保留线下收款渠道'
        );
    }

    private function testReceiptServiceChannelGuard(): void
    {
        $source = $this->readSource('/app/common/service/OrderReceiptService.php');
        $submitBody = $this->extractFunctionBody($source, 'submitLocked');
        $this->assertContains('当前订单为线上支付模式，不支持提交线下收款凭证', $submitBody, '提交凭证必须按支付渠道拦截线上订单');
        $this->assertContains('PAYMENT_CHANNEL_OFFLINE', $submitBody, '提交凭证守卫必须按支付渠道判断');
        $this->assertNotContains('->user_id > 0', $submitBody, '收款凭证守卫不得再按客户身份一刀切拦截线上用户');
        $this->assertContains("'submit_role'", $submitBody, '收款申请必须记录提交角色');
        $this->assertContains("'submit_admin_id'", $submitBody, '收款申请必须记录提交管理员');

        $auditBody = $this->extractFunctionBody($source, 'audit');
        $this->assertContains('当前订单为线上支付模式，不支持通过线下收款申请', $auditBody, '审核通过必须按支付渠道拦截线上订单');
        $this->assertContains('PAYMENT_CHANNEL_OFFLINE', $auditBody, '审核守卫必须按支付渠道判断');
        $this->assertContains('submit_role', $auditBody, '审核必须区分提交角色');
        $this->assertContains('SUBMIT_ROLE_STAFF', $auditBody, '审核必须识别服务人员提交');
        $this->assertContains('$isSelfSubmission', $auditBody, '审核必须校验提交人防自审');
        $this->assertContains('不能审核本人提交的收款申请', $auditBody, '审核必须拒绝自审');

        $historyBody = $this->extractFunctionBody($source, 'history');
        $this->assertContains('submit_role_desc', $historyBody, '收款历史必须下发提交角色文案');
    }

    private function testStaffManualOrderCommercialAndBind(): void
    {
        $source = $this->readSource('/app/common/service/StaffManualOrderService.php');

        $paramsBody = $this->extractFunctionBody($source, 'parameters');
        $this->assertContains('selection_token', $paramsBody, '参数归一化必须结合客户选择凭据');
        $this->assertContains(
            'OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING',
            $paramsBody,
            '线上用户须归一化为线上待支付'
        );
        $this->assertContains(
            'OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER',
            $paramsBody,
            '临时客户须归一化为线下凭证'
        );

        $createBody = $this->extractFunctionBody($source, 'createCommercial');
        $this->assertContains('ManualOrderService::createCommercial', $createBody, '小程序录商单必须复用统一建单');
        $this->assertContains('commercial_pay_mode', $createBody, '小程序录商单需校验收款模式');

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
        $this->assertContains('$rawPayMode', $createBody, '录单必须使用原始收款模式判定录入意图');
        $this->assertContains(
            'OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER',
            $createBody,
            '录单必须支持关联客户选择线下凭证模式'
        );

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

        $sceneBody = $this->extractFunctionBody($source, 'sceneAddCommercial');
        $this->assertContains("'voucher'", $sceneBody, '商单场景支持可选首笔收款凭证');
        $this->assertContains("'collection_owner'", $sceneBody, '商单场景支持可选收款归属');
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
