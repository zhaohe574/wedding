<?php
// +----------------------------------------------------------------------
// | 全链路统一建单、档期预占与收款凭证收口回归测试
// +----------------------------------------------------------------------
// | 说明：项目未安装 phpunit，沿用轻量断言 + 内存静态方法调用 + 源码扫描风格。
// | 执行：php tests/regression/UnifiedOrderFlowTest.php
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\common\model\order\Order;
use app\common\model\schedule\Schedule;
use app\common\service\OrderCreationService;
use app\common\service\ScheduleOccupancyService;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../vendor/topthink/framework/src/helper.php';

$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

final class UnifiedOrderFlowTest
{
    private int $assertions = 0;

    public function run(): void
    {
        $this->testOrderCreationEngineContract();
        $this->testUnifiedCreationCoreAndAddonSnapshots();
        $this->testAdminUnpaidPriceEditRecomputesAddons();
        $this->testManualOrderReservationAndStaleHealing();
        $this->testCEndSkipConfirmFlow();
        $this->testStaffDualEndPermissionBoundaries();
        $this->testOfflineVoucherSingleTrack();
        $this->testUnifyMigrationSyntaxAndIdempotency();

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    private function testOrderCreationEngineContract(): void
    {
        foreach (['resolvePaymentEntryMode', 'getPaymentEntryModeDesc', 'buildSelection', 'buildQuote', 'createNormalOrder'] as $method) {
            $this->assertTrue(
                method_exists(OrderCreationService::class, $method),
                '统一建单引擎缺少方法：' . $method
            );
        }

        $this->assertTrue(
            defined(OrderCreationService::class . '::PAYMENT_ENTRY_MODE_UNIFIED'),
            '统一建单引擎必须定义 PAYMENT_ENTRY_MODE_UNIFIED 常量'
        );
        $unifiedMode = OrderCreationService::PAYMENT_ENTRY_MODE_UNIFIED;
        $this->assertTrue($unifiedMode === 'pending_pay', '统一待付款模式值必须为 pending_pay');

        foreach ([1001, 0] as $userId) {
            foreach (['', 'pending_pay', 'online_pending', 'offline_voucher'] as $mode) {
                $params = $mode === '' ? [] : ['payment_entry_mode' => $mode];
                $this->assertTrue(
                    OrderCreationService::resolvePaymentEntryMode($params, $userId, Order::SOURCE_ADMIN, true) === $unifiedMode,
                    '人工单统一归一化为 pending_pay：user=' . $userId . ' mode=' . ($mode === '' ? '空' : $mode)
                );
            }
            foreach (['offline_paid', 'invalid_mode'] as $mode) {
                $this->assertThrows(
                    static fn () => OrderCreationService::resolvePaymentEntryMode(['payment_entry_mode' => $mode], $userId, Order::SOURCE_ADMIN, true),
                    '人工单拒绝非法模式：user=' . $userId . ' mode=' . $mode
                );
            }
        }
        $this->assertTrue(
            OrderCreationService::resolvePaymentEntryMode(
                ['payment_entry_mode' => 'offline_paid'],
                Order::SOURCE_MINIAPP,
                Order::SOURCE_MINIAPP,
                true
            ) === OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
            'C 端建单固定解析为线上待支付'
        );

        $this->assertContains('待付款', OrderCreationService::getPaymentEntryModeDesc($unifiedMode), '统一待付款文案必须明确未收款');
        $this->assertContains('待线上支付', OrderCreationService::getPaymentEntryModeDesc(OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING), '线上待支付文案必须统一');
        $this->assertContains('线下收款', OrderCreationService::getPaymentEntryModeDesc(OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER), '线下凭证文案必须统一');
        $this->assertContains('待支付', OrderCreationService::getPaymentEntryModeDesc('unknown_mode'), '未知模式需回落待支付文案');

        $engineSource = $this->readSource('/app/common/service/OrderCreationService.php');
        $createBody = $this->extractFunctionBody($engineSource, 'createWithSubmissionLock');
        $this->assertContains('不支持随单提交收款凭证', $createBody, '统一建单必须拒绝随单凭证');
        $this->assertNotContains('OrderReceiptService::submitLocked', $createBody, '统一建单不再调用 OrderReceiptService::submitLocked');
        $this->assertNotContains('$receiptInput', $createBody, '统一建单不得保留已移除的随单凭证变量');

        $quoteSource = $this->readSource('/app/common/service/OrderCreationService.php');
        $quoteBody = $this->extractFunctionBody($quoteSource, 'buildQuote');
        $this->assertContains(
            '$isManualSource ? self::PAYMENT_ENTRY_MODE_UNIFIED : $entryMode',
            $quoteBody,
            '人工单核价与 quote_hash 恒定使用 PAYMENT_ENTRY_MODE_UNIFIED（与 user_id 无关）'
        );
        $computeBody = $this->extractFunctionBody($quoteSource, 'computeQuoteHash');
        $this->assertNotContains('user_id', $computeBody, 'quote_hash 计算不得混入 user_id');
    }

    private function testUnifiedCreationCoreAndAddonSnapshots(): void
    {
        $cEnd = $this->readSource('/app/api/logic/OrderLogic.php');
        $this->assertContains('OrderCreationService::createNormalOrder', $cEnd, 'C 端下单必须委托统一建单引擎');

        $manual = $this->readSource('/app/common/service/ManualOrderService.php');
        $this->assertContains('OrderCreationService::createNormalOrder', $manual, '管理员人工建单必须委托统一建单引擎');

        $staff = $this->readSource('/app/common/service/StaffManualOrderService.php');
        $this->assertContains('OrderCreationService::createNormalOrder', $staff, '服务人员录单必须委托统一建单引擎');

        $engine = $this->readSource('/app/common/service/OrderCreationService.php');
        $this->assertContains('self::createWithSubmissionLock(', $this->extractFunctionBody($engine, 'createNormalOrder'),
            '统一建单入口必须委托提交锁内的建单流程');
        $createBody = $this->extractFunctionBody($engine, 'createWithSubmissionLock');
        $this->assertContains('OrderItemAddon::createSnapshots', $createBody, '附加项必须统一落 order_item_addon 快照');
        $this->assertNotContains('TYPE_CUSTOM_OPTION', $createBody, '统一建单不得再写 TYPE_CUSTOM_OPTION 附加项');

        $selectionBody = $this->extractFunctionBody($engine, 'buildSelection');
        $this->assertContains('OrderItem::TYPE_SERVICE', $selectionBody, '主服务必须落 TYPE_SERVICE');
        $this->assertContains('OrderItem::TYPE_RELATED_STAFF', $selectionBody, '协作服务必须落 TYPE_RELATED_STAFF');
        $this->assertNotContains('OrderItem::TYPE_CUSTOM_OPTION', $selectionBody, '选品不得生成 TYPE_CUSTOM_OPTION 订单项');
    }

    private function testAdminUnpaidPriceEditRecomputesAddons(): void
    {
        $source = $this->readSource('/app/adminapi/logic/order/OrderLogic.php');
        $body = $this->extractFunctionBody($source, 'edit');

        $this->assertContains('OrderItem::TYPE_RELATED_STAFF', $body, '未付改价必须单独统计协作服务金额');
        $this->assertContains('OrderItem::TYPE_CUSTOM_OPTION', $body, '未付改价必须兼容历史附加项金额');
        $this->assertContains('OrderItemAddon::where', $body, '未付改价必须统计附加项快照金额');
        $this->assertContains('$locked->addon_amount = $addonTotal', $body, '未付改价必须校准订单附加项合计');
        $this->assertContains('Order::calculatePaymentSplit', $body, '未付改价必须重算定金拆分');
        $this->assertContains('isCommercialOrder', $body, '商单与正常订单的定金拆分必须分开处理');
    }

    private function testManualOrderReservationAndStaleHealing(): void
    {
        $this->assertTrue(
            ScheduleOccupancyService::isOrderHoldingReservation([
                'order_type' => Order::TYPE_NORMAL,
                'order_status' => Order::STATUS_PENDING_PAY,
                'delete_time' => 0,
            ]),
            '待支付人工建单仍应持有档期预占'
        );
        foreach ([Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_USER_DELETED] as $status) {
            $this->assertFalse(
                ScheduleOccupancyService::isOrderHoldingReservation([
                    'order_type' => Order::TYPE_NORMAL,
                    'order_status' => $status,
                    'delete_time' => 0,
                ]),
                '失效订单不得继续持有档期预占：' . $status
            );
        }

        $source = $this->readSource('/app/common/model/schedule/Schedule.php');
        $reserveBody = $this->extractFunctionBody($source, 'reserveForManualOrder');
        $this->assertContains('STATUS_RESERVED', $reserveBody, '人工建单必须预占为 STATUS_RESERVED');
        $this->assertContains('admin_manual_order:', $reserveBody, '管理员预占必须写入独立 lock_reason');
        $this->assertContains('staff_manual_order:', $reserveBody, '服务人员预占必须写入独立 lock_reason');
        $this->assertContains('releaseStaleBookingRecord', $reserveBody, '预占前必须自愈历史脏记录');

        $releaseBody = $this->extractFunctionBody($source, 'releaseStaleBookingRecord');
        $this->assertContains('STATUS_RESERVED', $releaseBody, '脏预占自愈必须覆盖 STATUS_RESERVED');
        $this->assertContains('$orderId <= 0', $releaseBody, '脏预占自愈不得误删手工预留');
        $this->assertContains('isOrderHoldingReservationById', $releaseBody, '脏预占自愈必须核对订单最新状态');

        $engine = $this->readSource('/app/common/service/OrderCreationService.php');
        $createBody = $this->extractFunctionBody($engine, 'createWithSubmissionLock');
        $this->assertContains('$source !== Order::SOURCE_MINIAPP', $createBody, '人工建单入口必须与 C 端分流');
        $this->assertContains('Schedule::reserveForManualOrder', $createBody, '人工建单必须建单即预占档期');
    }

    private function testCEndSkipConfirmFlow(): void
    {
        $orderSource = $this->readSource('/app/common/model/order/Order.php');
        $skipBody = $this->extractFunctionBody($orderSource, 'isCEndSkipConfirmEnabled');
        $this->assertContains('c_end_skip_confirm', $skipBody, 'C 端免确认开关必须读取 transaction 配置');

        $settings = $this->readSource('/app/adminapi/logic/setting/TransactionSettingsLogic.php');
        $this->assertContains('c_end_skip_confirm', $settings, '交易设置必须读写 C 端免确认开关');
        $validate = $this->readSource('/app/adminapi/validate/setting/TransactionSettingsValidate.php');
        $this->assertContains("'c_end_skip_confirm' => 'in:0,1'", $validate, '免确认开关必须限定 0/1');

        $controller = $this->readSource('/app/api/controller/OrderController.php');
        $createBody = $this->extractFunctionBody($controller, 'create');
        $this->assertContains('order_status', $createBody, 'C 端建单必须返回订单状态');
        $this->assertContains('need_confirm', $createBody, 'C 端建单必须返回是否需要确认');
        $this->assertContains('quote_changed', $createBody, 'C 端建单必须返回报价变化标记');

        $v2 = $this->readSource('/app/api/logic/V2Logic.php');
        $previewBody = $this->extractFunctionBody($v2, 'bookingPreview');
        $this->assertContains("'quote_hash'", $previewBody, '下单预检必须下发统一 quote_hash');
        $this->assertContains("payload['quote_hash']", $previewBody, '下单预检必须消费统一引擎生成的 quote_hash');
    }

    private function testStaffDualEndPermissionBoundaries(): void
    {
        $controller = $this->readSource('/app/adminapi/controller/order/OrderController.php');

        $addOfflineBody = $this->extractFunctionBody($controller, 'addOffline');
        $this->assertContains('多人员协作单', $addOfflineBody, '服务人员后台建单必须禁止协作人员');

        $addCommercialBody = $this->extractFunctionBody($controller, 'addCommercial');
        $this->assertContains('StaffService::isStaffRole', $addCommercialBody, '商单入口必须识别服务人员角色');
        $this->assertContains("'staff_id'] = \$staffScopeId", $addCommercialBody, '商单入口必须放开服务人员本人录单');

        $bindBody = $this->extractFunctionBody($controller, 'bindUser');
        $this->assertContains('checkWholeOrderManageScope', $bindBody, '绑定用户必须校验整单管理范围');
        $this->assertContains('function myOrderCancel', $controller, '服务人员取消未付本人单入口必须存在');

        $middleware = $this->readSource('/app/adminapi/http/middleware/AuthMiddleware.php');
        $selfServiceBody = $this->extractFunctionBody($middleware, 'isStaffSelfServicePermission');
        foreach ([
            'ops.order/addCommercial',
            'ops.order/uploadOfflineVoucher',
            'ops.order/bindUser',
            'ops.order/myOrderCancel',
        ] as $uri) {
            $this->assertContains($uri, $selfServiceBody, '服务人员自助白名单缺少：' . $uri);
        }
    }

    private function testOfflineVoucherSingleTrack(): void
    {
        $cEnd = $this->readSource('/app/api/logic/OrderLogic.php');
        $uploadBody = $this->extractFunctionBody($cEnd, 'uploadPayVoucher');
        $this->assertContains('OrderReceiptService::submitByUser', $uploadBody, 'C 端凭证必须委托统一收款申请');

        $admin = $this->readSource('/app/adminapi/logic/order/OrderLogic.php');
        $adminUploadBody = $this->extractFunctionBody($admin, 'uploadOfflineVoucher');
        $this->assertContains('OrderReceiptService::submitByAdmin', $adminUploadBody, '后台上传凭证必须委托统一收款申请');

        $controller = $this->readSource('/app/adminapi/controller/order/OrderController.php');
        $auditBody = $this->extractFunctionBody($controller, 'auditVoucher');
        $this->assertContains('order_receipt_request', $auditBody, '后台审核凭证必须查找待审收款申请');
        $this->assertContains('OrderReceiptService::audit', $auditBody, '后台审核凭证必须委托统一审核服务');
    }

    private function testUnifyMigrationSyntaxAndIdempotency(): void
    {
        $path = dirname(__DIR__, 2) . '/database/migrations/20261209_unify_order_receipt_and_addons.php';
        $this->assertTrue(is_file($path), '统一建单迁移脚本必须存在');

        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
        $this->assertTrue($code === 0, '统一建单迁移脚本必须语法合法：' . implode(' ', $output));

        $source = (string)file_get_contents($path);
        $this->assertContains('submit_role', $source, '迁移必须补充 submit_role');
        $this->assertContains('submit_admin_id', $source, '迁移必须补充 submit_admin_id');
        $this->assertContains('legacy_pending_voucher:', $source, '迁移必须使用在途凭证幂等键');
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
    (new UnifiedOrderFlowTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
