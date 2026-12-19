<?php
// +----------------------------------------------------------------------
// | 存量待付款线下录单 V13 迁移脚本回归测试
// +----------------------------------------------------------------------
// | 说明：项目未安装 phpunit，沿用轻量断言 + 纯决策方法单测 + 源码扫描风格。
// | 执行：php tests/regression/LegacyManualOrderMigrationTest.php
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\common\model\order\Order;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../vendor/topthink/framework/src/helper.php';

$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

require_once __DIR__ . '/../../database/migrations/20261218_migrate_legacy_manual_orders.php';

final class LegacyManualOrderMigrationTest
{
    private int $assertions = 0;

    public function run(): void
    {
        $this->testDualTrackUnlockPositiveAndNegative();
        $this->testDualTrackUnlockEnablesV13OrderCapabilities();
        $this->testClearPayDeadlinePositiveAndNegative();
        $this->testOrphanPendingVoucherDetectionAndSubmitKey();
        $this->testClassifyScheduleSlotPositiveAndNegative();
        $this->testMigrationSourceSafetyGuards();

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    private function testDualTrackUnlockPositiveAndNegative(): void
    {
        $base = [
            'id' => 101,
            'delete_time' => null,
            'source' => Order::SOURCE_ADMIN,
            'order_type' => Order::TYPE_NORMAL,
            'order_status' => Order::STATUS_PENDING_PAY,
            'pay_status' => Order::PAY_STATUS_UNPAID,
            'paid_amount' => 0.0,
            'deposit_paid' => 0,
            'user_id' => 10,
            'payment_channel' => Order::PAYMENT_CHANNEL_OFFLINE,
            'pay_voucher' => '',
            'pay_voucher_status' => null,
        ];

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isManualSource(Order::SOURCE_ADMIN),
            '后台录单属于人工来源'
        );
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isManualSource(Order::SOURCE_STAFF),
            '服务人员录单属于人工来源'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isManualSource(Order::SOURCE_MINIAPP),
            'C 端来源不属于人工来源'
        );

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock($base),
            '正常待付已绑用户后台单允许双轨解锁'
        );
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(
                ['source' => Order::SOURCE_STAFF] + $base
            ),
            '正常待付已绑用户服务人员单允许双轨解锁'
        );
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(
                [
                    'source' => Order::SOURCE_STAFF,
                    'pay_voucher' => 'uploads/a.jpg',
                    'pay_voucher_status' => Order::VOUCHER_STATUS_REJECTED,
                ] + $base
            ),
            '含历史已驳回凭证的人工单满足全部条件时允许解锁并保留审计记录'
        );

        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['source' => Order::SOURCE_MINIAPP] + $base),
            'C 端订单禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['user_id' => 0] + $base),
            '临时客户禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['order_type' => Order::TYPE_COMMERCIAL] + $base),
            '商单禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['payment_channel' => Order::PAYMENT_CHANNEL_ONLINE] + $base),
            '已是线上通道的订单无需解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(
                [
                    'pay_voucher' => 'uploads/a.jpg',
                    'pay_voucher_status' => Order::VOUCHER_STATUS_PENDING,
                ] + $base
            ),
            '存在待审旧凭证的订单禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock($base, ['has_pending_receipt' => true]),
            '存在待审收款申请时禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock($base, ['has_paid_payment' => true]),
            '存在已付流水时禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock($base, ['has_unclosed_offline_pending_payment' => true]),
            '存在未关闭线下待付流水时禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['paid_amount' => 1.0] + $base),
            'paid_amount > 0 禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['deposit_paid' => 1] + $base),
            'deposit_paid = 1 禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['pay_status' => Order::PAY_STATUS_PAID] + $base),
            'pay_status = 1 禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['order_status' => Order::STATUS_PENDING_SERVICE] + $base),
            'order_status = 2 禁止双轨解锁'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock(['delete_time' => 1760000000] + $base),
            '已删除订单禁止双轨解锁'
        );
    }

    private function testDualTrackUnlockEnablesV13OrderCapabilities(): void
    {
        $unlockedState = [
            'id' => 0,
            'delete_time' => null,
            'source' => Order::SOURCE_STAFF,
            'order_type' => Order::TYPE_NORMAL,
            'order_status' => Order::STATUS_PENDING_PAY,
            'pay_status' => Order::PAY_STATUS_UNPAID,
            'paid_amount' => 0.0,
            'deposit_paid' => 0,
            'deposit_amount' => 0.0,
            'balance_amount' => 0.0,
            'balance_paid' => 0,
            'pay_amount' => 1000.0,
            'user_id' => 10,
            'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
            'pay_type' => 0,
            'pay_deadline_time' => 0,
            'pay_voucher' => 'uploads/a.jpg',
            'pay_voucher_status' => Order::VOUCHER_STATUS_REJECTED,
        ];

        $this->assertTrue(
            Order::canAcceptOnlinePayForState($unlockedState),
            '解锁后保留已驳回旧凭证仍允许线上微信支付'
        );
        $this->assertTrue(
            Order::canAcceptOfflineReceiptForState($unlockedState),
            '解锁后人工单仍允许补传线下收款凭证'
        );
        $this->assertTrue(
            Order::resolvePaymentChannelByOfflineCollectionPolicy($unlockedState) === Order::PAYMENT_CHANNEL_ONLINE,
            '解锁后渠道策略解析为线上支付'
        );
        $timeoutSummary = Order::buildPayTimeoutSummaryFromState(
            Order::STATUS_PENDING_PAY,
            (int)$unlockedState['pay_deadline_time'],
            $unlockedState
        );
        $this->assertTrue(
            (int)$timeoutSummary['pay_deadline_time'] === 0,
            '解锁且清零超时后支付超时摘要的 pay_deadline_time 必须为 0'
        );
    }

    private function testClearPayDeadlinePositiveAndNegative(): void
    {
        $base = [
            'id' => 201,
            'delete_time' => null,
            'source' => Order::SOURCE_ADMIN,
            'order_status' => Order::STATUS_PENDING_PAY,
            'pay_deadline_time' => 1760000000,
        ];

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline($base),
            '后台待付款人工单残留超时截止时间需要清零'
        );
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline(['source' => Order::SOURCE_STAFF] + $base),
            '服务人员待付款人工单残留超时截止时间需要清零'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline(['source' => Order::SOURCE_MINIAPP] + $base),
            'C 端订单不清零超时截止时间'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline(['order_status' => Order::STATUS_PENDING_SERVICE] + $base),
            '非待付款状态不清零超时截止时间'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline(['pay_deadline_time' => 0] + $base),
            '已无超时截止时间无需清零'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::shouldClearPayDeadline(['delete_time' => 1760000000] + $base),
            '已删除订单不清零超时截止时间'
        );
    }

    private function testOrphanPendingVoucherDetectionAndSubmitKey(): void
    {
        $base = [
            'id' => 301,
            'delete_time' => null,
            'source' => Order::SOURCE_ADMIN,
            'order_status' => Order::STATUS_PENDING_PAY,
            'pay_voucher' => 'uploads/legacy.jpg',
            'pay_voucher_status' => Order::VOUCHER_STATUS_PENDING,
        ];

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::isOrphanPendingVoucher($base, false),
            '待审旧凭证且缺少待审申请行属于孤儿待审凭证'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isOrphanPendingVoucher($base, true),
            '已存在待审申请行时不再视为孤儿待审凭证'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isOrphanPendingVoucher(
                ['pay_voucher_status' => Order::VOUCHER_STATUS_REJECTED] + $base,
                false
            ),
            '已驳回凭证不属于待审旧凭证'
        );
        $this->assertFalse(
            LegacyManualOrderMigrationHelper::isOrphanPendingVoucher(['source' => Order::SOURCE_MINIAPP] + $base, false),
            'C 端来源凭证不纳入孤儿待审凭证收口'
        );

        $decision = LegacyManualOrderMigrationHelper::resolveOrphanReceiptSubmitKey(301, 'uploads/legacy.jpg', null);
        $this->assertTrue(
            $decision['action'] === 'insert' && $decision['submit_key'] === hash('sha256', 'legacy_pending_voucher:301'),
            '首次补录使用 legacy_pending_voucher:{id} 主幂等键'
        );

        $decision = LegacyManualOrderMigrationHelper::resolveOrphanReceiptSubmitKey(
            301,
            'uploads/legacy.jpg',
            ['status' => 0]
        );
        $this->assertTrue(
            $decision['action'] === 'skip_pending' && $decision['submit_key'] === hash('sha256', 'legacy_pending_voucher:301'),
            '主幂等键已存在待审申请时跳过'
        );

        $decision = LegacyManualOrderMigrationHelper::resolveOrphanReceiptSubmitKey(
            301,
            'uploads/legacy.jpg',
            ['status' => 2]
        );
        $this->assertTrue(
            $decision['action'] === 'insert_fallback'
                && $decision['submit_key'] === hash('sha256', 'v13_legacy_pending_voucher:301:uploads/legacy.jpg'),
            '主幂等键已完结时使用 v13 fallback 幂等键'
        );
    }

    private function testClassifyScheduleSlotPositiveAndNegative(): void
    {
        $order = ['id' => 401, 'order_sn' => 'SN401', 'order_type' => Order::TYPE_NORMAL];
        $context = [
            'today' => '2026-12-18',
            'now' => 1766073600,
            'has_active_conflict' => false,
            'conflict_order_sn' => '',
            'owner_order_active' => false,
        ];

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-01', 'schedule_id' => 0],
                $order,
                null,
                $context
            )['action'] === 'past_date_skipped',
            '服务日期早于今天返回 past_date_skipped'
        );

        $ownSchedule = [
            'id' => 501,
            'staff_id' => 7,
            'schedule_date' => '2026-12-20',
            'time_slot' => 0,
            'status' => 4,
            'order_id' => 401,
            'manual_schedule_id' => 0,
            'lock_expire_time' => 0,
        ];
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 501],
                $order,
                $ownSchedule,
                $context
            )['action'] === 'already_reserved',
            '档期已归属本单且 item.schedule_id 一致返回 already_reserved'
        );
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $ownSchedule,
                $context
            )['action'] === 'relink_item',
            '档期已归属本单但 item.schedule_id=0 返回 relink_item'
        );

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                null,
                $context
            )['action'] === 'reserve_needed',
            '无档期记录返回 reserve_needed'
        );

        $availableSchedule = $ownSchedule;
        $availableSchedule['status'] = 1;
        $availableSchedule['order_id'] = 0;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $availableSchedule,
                $context
            )['action'] === 'reserve_needed',
            '空闲档期 status=1 返回 reserve_needed'
        );

        $expiredLock = $ownSchedule;
        $expiredLock['status'] = 3;
        $expiredLock['order_id'] = 0;
        $expiredLock['lock_expire_time'] = 100;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $expiredLock,
                $context
            )['action'] === 'reserve_needed',
            '已过期临时锁返回 reserve_needed'
        );

        $staleOwner = $ownSchedule;
        $staleOwner['status'] = 4;
        $staleOwner['order_id'] = 999;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $staleOwner,
                array_merge($context, ['owner_order_active' => false])
            )['action'] === 'reserve_needed',
            '归属失效订单遗留脏占档返回 reserve_needed'
        );

        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $availableSchedule,
                array_merge($context, ['has_active_conflict' => true, 'conflict_order_sn' => 'SN999'])
            )['action'] === 'conflict',
            '存在有效订单冲突时返回 conflict'
        );

        $unavailable = $ownSchedule;
        $unavailable['status'] = 0;
        $unavailable['order_id'] = 0;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $unavailable,
                $context
            )['action'] === 'conflict',
            'status=0 不可用档期返回 conflict'
        );

        $activeLock = $ownSchedule;
        $activeLock['status'] = 3;
        $activeLock['order_id'] = 0;
        $activeLock['lock_expire_time'] = (int)$context['now'] + 3600;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $activeLock,
                $context
            )['action'] === 'conflict',
            '未过期临时锁返回 conflict'
        );

        $manualOwned = $availableSchedule;
        $manualOwned['manual_schedule_id'] = 88;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $manualOwned,
                $context
            )['action'] === 'conflict',
            'manual_schedule_id > 0 的手工档期返回 conflict'
        );

        $manualReserved = $ownSchedule;
        $manualReserved['status'] = 4;
        $manualReserved['order_id'] = 0;
        $manualReserved['manual_schedule_id'] = 0;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $manualReserved,
                $context
            )['action'] === 'conflict',
            '手工内部预留（status=4, order_id=0）返回 conflict'
        );

        $otherActive = $ownSchedule;
        $otherActive['status'] = 4;
        $otherActive['order_id'] = 999;
        $this->assertTrue(
            LegacyManualOrderMigrationHelper::classifyScheduleSlot(
                ['service_date' => '2026-12-20', 'schedule_id' => 0],
                $order,
                $otherActive,
                array_merge($context, ['owner_order_active' => true])
            )['action'] === 'conflict',
            '归属其他有效订单的档期返回 conflict'
        );
    }

    private function testMigrationSourceSafetyGuards(): void
    {
        $path = dirname(__DIR__, 2) . '/database/migrations/20261218_migrate_legacy_manual_orders.php';
        $this->assertTrue(is_file($path), 'V13 存量迁移脚本必须存在');

        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
        $this->assertTrue($code === 0, 'V13 存量迁移脚本必须语法合法：' . implode(' ', $output));

        $source = (string)file_get_contents($path);
        $this->assertNotContains('array_is_list', $source, '迁移脚本不得使用 PHP 8.1+ 函数 array_is_list');
        $this->assertNotContains('readonly ', $source, '迁移脚本不得使用 PHP 8.1+ readonly 语法');
        $this->assertContains("if (PHP_SAPI === 'cli'", $source, 'CLI 主入口必须限定 PHP_SAPI 为 cli');
        $this->assertContains("class_exists('LegacyManualOrderMigrationHelper'", $source, 'Helper 必须使用 class_exists 保护块');
        $this->assertContains('$db->transaction', $source, '落库必须包在单事务内');
        $this->assertContains('--manifest-out', $source, '必须支持 --manifest-out 回滚快照参数');
        $this->assertContains('--test-database', $source, '必须保留独立测试库保护参数');
        $this->assertContains('v13_data_migrate', $source, '必须写入 v13_data_migrate 订单日志');
        $this->assertContains('source IN (3,4)', $source, '所有扫描必须严格限定人工来源');
        $this->assertNotContains('source = 1', $source, '不得扫描或修改 C 端来源订单');
        $this->assertContains('AND o.source IN (3,4)', $source, 'Step 1/2 扫描必须严格限定人工来源');
        $this->assertContains('payload[\'submit_role\']', $source, '补录申请必须按源来源写入 submit_role');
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
}

try {
    (new LegacyManualOrderMigrationTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
