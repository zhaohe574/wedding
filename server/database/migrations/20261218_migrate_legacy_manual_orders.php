<?php
declare(strict_types=1);

/**
 * 存量待付款人工/线下录单数据对齐 V13 迁移（2026-12-18）。
 *
 * 目标：把线上存量「待付款人工/线下录单」对齐到 V13 业务口径，全部写入均在单事务内，
 * 可按业务条件与幂等键重复执行，并可通过 manifest 快照精确核查或定点回滚。
 *
 * 用法：
 *   php database/migrations/20261218_migrate_legacy_manual_orders.php
 *       # 默认只读审计预览，不写任何数据
 *   php database/migrations/20261218_migrate_legacy_manual_orders.php --apply
 *       # 单事务落库
 *   php database/migrations/20261218_migrate_legacy_manual_orders.php --apply --manifest-out=/path/rollback_manifest.json
 *       # 落库成功后写出变更前快照 JSON，供精确核查或定点回滚
 *   php database/migrations/20261218_migrate_legacy_manual_orders.php --test-database=wedding_binding_x_y
 *       # 本机独立测试库保护模式（拒绝 3306 端口）
 *
 * 幂等性：
 *   - Step 1 孤儿待审旧凭证按 legacy_pending_voucher:{order_id} / v13_legacy_pending_voucher:{order_id}:{voucher} 幂等键判重；
 *   - Step 2 双轨解锁仅处理 payment_channel = 2 且守卫全部通过的订单，重复执行不会命中已解锁订单；
 *   - Step 3 超时截止时间仅处理 pay_deadline_time > 0 的订单；
 *   - Step 4 档期预占先分类再补占，已正确预占 / 已回链 / 冲突 / 历史日期均自动跳过。
 */

use app\common\exception\ScheduleOccupancyException;
use app\common\logic\OrderPayLogic;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment;
use app\common\model\schedule\Schedule;
use app\common\service\ScheduleOccupancyService;

if (!class_exists('LegacyManualOrderMigrationHelper', false)) {
    final class LegacyManualOrderMigrationHelper
    {
        /**
         * 仅后台（3）与服务人员录入（4）属于人工来源。
         */
        public static function isManualSource(int $source): bool
        {
            return in_array($source, [3, 4], true);
        }

        /**
         * 判定某笔订单是否允许从线下锁定（payment_channel = 2）解锁为线上通道（payment_channel = 1）。
         */
        public static function isEligibleForDualTrackUnlock(array $order, array $guards = []): bool
        {
            if (!empty($order['delete_time'])) {
                return false;
            }
            if (!self::isManualSource((int)($order['source'] ?? 0))) {
                return false;
            }
            if ((int)($order['order_type'] ?? 1) === 4) {
                return false;
            }
            if ((int)($order['order_status'] ?? -1) !== 1) {
                return false;
            }
            if ((int)($order['pay_status'] ?? -1) !== 0) {
                return false;
            }
            if (round((float)($order['paid_amount'] ?? 0), 2) > 0.0) {
                return false;
            }
            if ((int)($order['deposit_paid'] ?? 0) !== 0) {
                return false;
            }
            if ((int)($order['user_id'] ?? 0) <= 0) {
                return false;
            }
            if ((int)($order['payment_channel'] ?? 0) !== 2) {
                return false;
            }
            if (
                trim((string)($order['pay_voucher'] ?? '')) !== ''
                && (int)($order['pay_voucher_status'] ?? -1) === 0
            ) {
                return false;
            }
            if (!empty($guards['has_pending_receipt'])) {
                return false;
            }
            if (!empty($guards['has_paid_payment'])) {
                return false;
            }
            if (!empty($guards['has_unclosed_offline_pending_payment'])) {
                return false;
            }

            return true;
        }

        /**
         * 待付款人工单是否仍有残留支付超时截止时间需要清零。
         */
        public static function shouldClearPayDeadline(array $order): bool
        {
            return empty($order['delete_time'])
                && self::isManualSource((int)($order['source'] ?? 0))
                && (int)($order['order_status'] ?? -1) === 1
                && (int)($order['pay_deadline_time'] ?? 0) > 0;
        }

        /**
         * 是否为缺少待审收款申请行的孤儿待审旧凭证。
         */
        public static function isOrphanPendingVoucher(array $order, bool $hasPendingReceipt): bool
        {
            if (!empty($order['delete_time'])) {
                return false;
            }
            if (!self::isManualSource((int)($order['source'] ?? 0))) {
                return false;
            }
            if ((int)($order['order_status'] ?? -1) !== 1) {
                return false;
            }
            if (trim((string)($order['pay_voucher'] ?? '')) === '') {
                return false;
            }
            if ((int)($order['pay_voucher_status'] ?? -1) !== 0) {
                return false;
            }
            if ($hasPendingReceipt) {
                return false;
            }

            return true;
        }

        /**
         * 解析孤儿待审旧凭证补录申请行的幂等键与动作。
         *
         * @param array|null $legacyKeyExisting 已存在的 legacy_pending_voucher:{order_id} 申请行
         */
        public static function resolveOrphanReceiptSubmitKey(int $orderId, string $rawVoucher, ?array $legacyKeyExisting): array
        {
            $primaryKey = hash('sha256', 'legacy_pending_voucher:' . $orderId);
            if ($legacyKeyExisting === null) {
                return ['action' => 'insert', 'submit_key' => $primaryKey];
            }
            if ((int)($legacyKeyExisting['status'] ?? -1) === 0) {
                return ['action' => 'skip_pending', 'submit_key' => $primaryKey];
            }

            return [
                'action' => 'insert_fallback',
                'submit_key' => hash('sha256', 'v13_legacy_pending_voucher:' . $orderId . ':' . trim($rawVoucher)),
            ];
        }

        /**
         * 对未来日期未付人工单的服务项档期槽位进行分类。
         */
        public static function classifyScheduleSlot(array $item, array $order, ?array $schedule, array $context): array
        {
            $today = (string)($context['today'] ?? date('Y-m-d'));
            $serviceDate = trim((string)($item['service_date'] ?? ''));
            if ($serviceDate < $today) {
                return ['action' => 'past_date_skipped', 'reason' => '服务日期早于今天，不补占历史档期'];
            }

            $orderId = (int)($order['id'] ?? 0);
            if (
                $schedule !== null
                && (int)($schedule['order_id'] ?? 0) === $orderId
                && in_array((int)($schedule['status'] ?? -1), [2, 4], true)
                && (int)($schedule['manual_schedule_id'] ?? 0) === 0
            ) {
                if ((int)($item['schedule_id'] ?? 0) !== (int)($schedule['id'] ?? 0)) {
                    return [
                        'action' => 'relink_item',
                        'schedule_id' => (int)($schedule['id'] ?? 0),
                        'reason' => '档期已归属本单，回链 order_item.schedule_id',
                    ];
                }

                return [
                    'action' => 'already_reserved',
                    'schedule_id' => (int)($schedule['id'] ?? 0),
                    'reason' => '已正确预占',
                ];
            }

            if (!empty($context['has_active_conflict'])) {
                return [
                    'action' => 'conflict',
                    'reason' => '当日已被其他有效订单占用：' . (string)($context['conflict_order_sn'] ?? ''),
                ];
            }

            if ($schedule === null) {
                return ['action' => 'reserve_needed', 'reason' => '无档期记录，需补建预占'];
            }

            $st = (int)($schedule['status'] ?? -1);
            $schOrderId = (int)($schedule['order_id'] ?? 0);
            $manualId = (int)($schedule['manual_schedule_id'] ?? 0);
            $lockExpire = (int)($schedule['lock_expire_time'] ?? 0);
            $now = (int)($context['now'] ?? time());

            if ($st === 1 && $schOrderId === 0 && $manualId === 0) {
                return ['action' => 'reserve_needed', 'reason' => '档期空闲，需补建预占'];
            }
            if ($st === 3 && $lockExpire > 0 && $lockExpire < $now) {
                return ['action' => 'reserve_needed', 'reason' => '临时锁已过期，需补建预占'];
            }
            if (
                in_array($st, [2, 4], true)
                && $schOrderId > 0
                && $schOrderId !== $orderId
                && $manualId === 0
                && empty($context['owner_order_active'])
            ) {
                return ['action' => 'reserve_needed', 'reason' => '归属订单已失效的遗留占档，需自愈补建预占'];
            }

            $reason = '档期状态异常，无法安全预占';
            if ($st === 0) {
                $reason = '档期被标记为不可用';
            } elseif ($manualId > 0) {
                $reason = '档期归属线下手工档期 #' . $manualId;
            } elseif ($st === 3) {
                $reason = '档期处于未过期临时锁';
            } elseif ($st === 4 && $schOrderId === 0 && $manualId === 0) {
                $reason = '档期属于管理员手工内部预留';
            } elseif (in_array($st, [2, 4], true) && $schOrderId > 0 && $schOrderId !== $orderId) {
                $reason = '档期归属其他有效订单 #' . $schOrderId;
            } elseif (in_array($st, [2, 4], true) && $schOrderId === 0) {
                $reason = '档期处于非空闲的占用状态';
            } elseif ($st === 1) {
                $reason = '档期虽为可预约但存在非空闲占用标记';
            }

            return ['action' => 'conflict', 'reason' => $reason];
        }
    }
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';

    $app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
    $app->initialize();

    foreach ($argv as $argument) {
        if (!str_starts_with($argument, '--test-database=')) {
            continue;
        }
        $name = substr($argument, strlen('--test-database='));
        $port = (int)getenv('WEDDING_TEST_MYSQL_PORT');
        if (!preg_match('/^wedding_binding_[0-9]+_[0-9]+$/', $name) || $port <= 0 || $port === 3306) {
            throw new RuntimeException('仅允许独立本机测试数据库');
        }
        $app->config->set(['default' => 'mysql', 'connections' => ['mysql' => [
            'type' => 'mysql', 'hostname' => '127.0.0.1', 'hostport' => $port, 'database' => $name,
            'username' => 'root', 'password' => (string)getenv('WEDDING_TEST_MYSQL_PASSWORD'), 'charset' => 'utf8mb4', 'prefix' => 'qa_', 'debug' => false,
        ]]], 'database');
    }

    set_exception_handler(static function (Throwable $e): void {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    });

    date_default_timezone_set('Asia/Shanghai');
    $now = time();
    $today = date('Y-m-d', $now);

    $db = think\facade\Db::connect();
    $prefix = (string)config('database.connections.mysql.prefix', 'la_');
    if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
        throw new RuntimeException('数据库前缀不合法');
    }

    $apply = in_array('--apply', $argv, true);
    $manifestOut = '';
    foreach ($argv as $argument) {
        if (str_starts_with($argument, '--manifest-out=')) {
            $manifestOut = trim(substr($argument, strlen('--manifest-out=')));
        }
    }

    $manifest = [
        'script' => '20261218_migrate_legacy_manual_orders.php',
        'generated_at' => date('Y-m-d H:i:s', $now),
        'timezone' => 'Asia/Shanghai',
        'today' => $today,
        'apply' => $apply,
        'created_receipt_requests' => [],
        'updated_orders' => [],
        'updated_order_items' => [],
        'schedule_changes' => [],
    ];

    /**
     * Step 0：只读现状盘点。
     */
    $step0 = static function ($db, string $prefix, string $today): void {
        echo "===== Step 0：待付款人工/线下录单现状盘点（北京时间 {$today}）=====\n";
        $rows = $db->query(
            "SELECT source, order_type, payment_channel, (user_id > 0) AS has_user,"
            . " (paid_amount > 0) AS has_paid, pay_voucher_status, COUNT(*) AS total"
            . " FROM `{$prefix}order`"
            . " WHERE delete_time IS NULL AND order_status = 1"
            . " GROUP BY source, order_type, payment_channel, (user_id > 0), (paid_amount > 0), pay_voucher_status"
            . " ORDER BY source ASC, order_type ASC, payment_channel ASC, has_user ASC, has_paid ASC, pay_voucher_status ASC"
        );
        echo "待支付订单分布（source, order_type, payment_channel, user_id>0, paid_amount>0, pay_voucher_status）：\n";
        if (!$rows) {
            echo "  （无待支付订单）\n";
        }
        foreach ($rows as $row) {
            $voucherStatus = $row['pay_voucher_status'] === null ? 'NULL' : (string)(int)$row['pay_voucher_status'];
            echo sprintf(
                "  source=%d order_type=%d payment_channel=%d user_bound=%d paid=%d voucher_status=%s count=%d\n",
                (int)$row['source'],
                (int)$row['order_type'],
                (int)$row['payment_channel'],
                (int)$row['has_user'],
                (int)$row['has_paid'],
                $voucherStatus,
                (int)$row['total']
            );
        }

        $paidRows = $db->query(
            "SELECT source, COUNT(*) AS total FROM `{$prefix}order`"
            . " WHERE delete_time IS NULL AND source IN (3,4) AND pay_status = 1"
            . " GROUP BY source ORDER BY source ASC"
        );
        $paidTotal = 0;
        foreach ($paidRows as $paidRow) {
            $paidTotal += (int)$paidRow['total'];
        }
        echo "历史已付人工单总数（source IN (3,4) 且 pay_status=1，仅观察绝不修改）：{$paidTotal} 笔\n";
        foreach ($paidRows as $paidRow) {
            echo sprintf("  source=%d paid_orders=%d\n", (int)$paidRow['source'], (int)$paidRow['total']);
        }
    };

    /**
     * Step 1：孤儿待审旧凭证收口，补建 la_order_receipt_request 待审申请行。
     */
    $step1 = static function ($db, string $prefix, bool $apply, int $now, array &$manifest): array {
        $rows = $db->query(
            "SELECT o.id, o.order_sn, o.user_id, o.source, o.order_type, o.order_status, o.pay_amount,"
            . " o.paid_amount, o.deposit_amount, o.deposit_paid, o.payment_channel, o.pay_voucher, o.pay_voucher_status"
            . " FROM `{$prefix}order` o"
            . " WHERE o.delete_time IS NULL AND o.source IN (3,4) AND o.order_status = 1"
            . " AND o.pay_voucher <> '' AND o.pay_voucher_status = 0"
            . " ORDER BY o.id ASC"
        );
        $receiptColumns = array_column($db->query("SHOW COLUMNS FROM `{$prefix}order_receipt_request`"), 'Field');

        $scanned = count($rows);
        $created = 0;
        $skippedExisting = 0;
        $skippedFallbackExisting = 0;
        $skippedNotOrphan = 0;
        $skippedMissingOrder = 0;

        echo "Step 1：孤儿待审旧凭证扫描 {$scanned} 笔\n";
        foreach ($rows as $row) {
            $orderId = (int)$row['id'];
            $rawVoucher = (string)$row['pay_voucher'];
            $hasPendingReceipt = $db->name('order_receipt_request')
                ->where('pending_order_id', $orderId)
                ->count() > 0;
            if (!LegacyManualOrderMigrationHelper::isOrphanPendingVoucher($row, $hasPendingReceipt)) {
                $skippedNotOrphan++;
                continue;
            }

            $primaryKey = hash('sha256', 'legacy_pending_voucher:' . $orderId);
            $legacyKeyExisting = $db->name('order_receipt_request')->where('submit_key', $primaryKey)->find();
            $decision = LegacyManualOrderMigrationHelper::resolveOrphanReceiptSubmitKey(
                $orderId,
                $rawVoucher,
                is_array($legacyKeyExisting) && $legacyKeyExisting ? $legacyKeyExisting : null
            );
            if ($decision['action'] === 'skip_pending') {
                $skippedExisting++;
                echo sprintf("  [跳过] order#%d 已存在待审补录申请（legacy_pending_voucher）\n", $orderId);
                continue;
            }
            if ($decision['action'] === 'insert_fallback') {
                $fallbackExisting = $db->name('order_receipt_request')
                    ->where('submit_key', $decision['submit_key'])
                    ->find();
                if (is_array($fallbackExisting) && $fallbackExisting) {
                    $skippedFallbackExisting++;
                    echo sprintf("  [跳过] order#%d 已存在 v13 fallback 补录申请\n", $orderId);
                    continue;
                }
            }

            $orderModel = Order::find($orderId);
            if (!$orderModel) {
                $skippedMissingOrder++;
                echo sprintf("  [跳过] order#%d 订单不存在\n", $orderId);
                continue;
            }

            $context = OrderPayLogic::getCurrentPayContext($orderModel);
            $payType = is_array($context)
                ? (int)$context['pay_type']
                : Payment::TYPE_FULL;
            $amount = is_array($context)
                ? round((float)$context['pay_amount'], 2)
                : round(max((float)$orderModel->pay_amount - (float)$orderModel->paid_amount, 0), 2);
            $submitRole = ((int)$row['source'] === 4 ? 2 : 3);
            $collectionOwner = ((int)$row['source'] === 4 ? Payment::COLLECTION_STAFF : Payment::COLLECTION_PLATFORM);
            $staffId = (int)$db->name('order_item')
                ->where('order_id', $orderId)
                ->where('item_type', OrderItem::TYPE_SERVICE)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->order('id', 'asc')
                ->value('staff_id');

            $payload = [
                'order_id' => $orderId,
                'staff_id' => $staffId,
                'submit_user_id' => 0,
                'submit_key' => $decision['submit_key'],
                'request_hash' => hash(
                    'sha256',
                    json_encode([$orderId, $payType, $amount, $decision['submit_key'], 'v13_legacy_pending_voucher'], JSON_THROW_ON_ERROR)
                ),
                'pay_type' => $payType,
                'amount' => $amount,
                'pay_voucher' => $rawVoucher,
                'collection_owner' => $collectionOwner,
                'status' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
            if (in_array('submit_role', $receiptColumns, true)) {
                $payload['submit_role'] = $submitRole;
            }
            if (in_array('submit_admin_id', $receiptColumns, true)) {
                $payload['submit_admin_id'] = 0;
            }
            if (in_array('payer_user_id', $receiptColumns, true)) {
                $payload['payer_user_id'] = (int)$orderModel->user_id;
            }
            if (in_array('payer_name', $receiptColumns, true)) {
                $payload['payer_name'] = '';
            }
            if (in_array('payer_verified', $receiptColumns, true)) {
                $payload['payer_verified'] = (int)$orderModel->user_id > 0 ? 1 : 0;
            }

            $created++;
            echo sprintf(
                "  [补录] order#%d %s source=%d role=%d pay_type=%d amount=%.2f key_action=%s\n",
                $orderId,
                (string)$row['order_sn'],
                (int)$row['source'],
                $submitRole,
                $payType,
                $amount,
                $decision['action']
            );

            if (!$apply) {
                continue;
            }

            $receiptId = (int)$db->name('order_receipt_request')->insertGetId($payload);
            if ((int)$row['payment_channel'] !== 2) {
                if (!isset($manifest['updated_orders'][$orderId])) {
                    $manifest['updated_orders'][$orderId] = [
                        'order_id' => $orderId,
                        'order_sn' => (string)$row['order_sn'],
                        'before' => [
                            'payment_channel' => (int)$row['payment_channel'],
                        ],
                        'reasons' => [],
                    ];
                }
                if (!in_array('orphan_voucher_channel_fix', $manifest['updated_orders'][$orderId]['reasons'], true)) {
                    $manifest['updated_orders'][$orderId]['reasons'][] = 'orphan_voucher_channel_fix';
                }
                $db->name('order')
                    ->where('id', $orderId)
                    ->whereIn('source', [3, 4])
                    ->update(['payment_channel' => 2, 'update_time' => $now]);
            }
            $db->name('order_log')->insert([
                'order_id' => $orderId,
                'operator_type' => 3,
                'operator_id' => 0,
                'action' => 'v13_data_migrate',
                'before_status' => (int)$row['order_status'],
                'after_status' => (int)$row['order_status'],
                'content' => 'V13 存量数据迁移：为孤儿待审旧凭证补建收款申请 #' . $receiptId,
                'ip' => '',
                'create_time' => $now,
            ]);
            $manifest['created_receipt_requests'][] = [
                'order_id' => $orderId,
                'order_sn' => (string)$row['order_sn'],
                'receipt_request_id' => $receiptId,
                'submit_key' => $decision['submit_key'],
                'action' => $decision['action'],
                'submit_role' => $submitRole,
                'pay_type' => $payType,
                'amount' => $amount,
            ];
        }

        return [
            'scanned' => $scanned,
            'created' => $created,
            'skipped_pending' => $skippedExisting,
            'skipped_fallback' => $skippedFallbackExisting,
            'skipped_not_orphan' => $skippedNotOrphan,
            'skipped_missing_order' => $skippedMissingOrder,
        ];
    };

    /**
     * Step 2：已绑用户未付线下单解锁 V13 双轨（payment_channel 2 -> 1）。
     */
    $step2 = static function (
        $db,
        string $prefix,
        bool $apply,
        int $now,
        array &$manifest,
        array &$dualTrackUnlockedIds,
        array &$loggedOrderIds
    ): array {
        $rows = $db->query(
            "SELECT id, order_sn, delete_time, source, order_type, order_status, pay_status, paid_amount,"
            . " deposit_paid, user_id, payment_channel, pay_deadline_time, pay_voucher, pay_voucher_status,"
            . " pay_voucher_audit_admin_id, pay_voucher_audit_time, pay_voucher_audit_remark"
            . " FROM `{$prefix}order`"
            . " WHERE delete_time IS NULL AND source IN (3,4) AND order_type <> 4 AND order_status = 1"
            . " AND pay_status = 0 AND paid_amount <= 0 AND deposit_paid = 0"
            . " AND user_id > 0 AND payment_channel = 2"
            . " ORDER BY id ASC"
        );

        $scanned = count($rows);
        $unlocked = 0;
        $blocked = 0;

        echo "Step 2：已绑用户未付线下单双轨解锁扫描 {$scanned} 笔\n";
        foreach ($rows as $row) {
            $orderId = (int)$row['id'];
            $guards = [
                'has_pending_receipt' => $db->name('order_receipt_request')
                    ->where('pending_order_id', $orderId)
                    ->count() > 0,
                'has_paid_payment' => $db->name('payment')
                    ->where('order_id', $orderId)
                    ->where('pay_status', Payment::STATUS_PAID)
                    ->count() > 0,
                'has_unclosed_offline_pending_payment' => $db->name('payment')
                    ->where('order_id', $orderId)
                    ->where('pay_way', Payment::WAY_OFFLINE)
                    ->where('pay_status', Payment::STATUS_PENDING)
                    ->where('closed_time', 0)
                    ->count() > 0,
            ];
            if (!LegacyManualOrderMigrationHelper::isEligibleForDualTrackUnlock($row, $guards)) {
                $blocked++;
                $blockers = [];
                foreach ($guards as $guardKey => $guardValue) {
                    if ($guardValue) {
                        $blockers[] = $guardKey;
                    }
                }
                echo sprintf(
                    "  [守卫拦截] order#%d %s %s\n",
                    $orderId,
                    (string)$row['order_sn'],
                    $blockers ? implode(',', $blockers) : '订单状态不满足解锁条件'
                );
                continue;
            }

            $unlocked++;
            $dualTrackUnlockedIds[$orderId] = true;
            echo sprintf(
                "  [解锁] order#%d %s source=%d user#%d channel 2 -> 1，pay_deadline_time %d -> 0\n",
                $orderId,
                (string)$row['order_sn'],
                (int)$row['source'],
                (int)$row['user_id'],
                (int)$row['pay_deadline_time']
            );

            if (!$apply) {
                continue;
            }

            if (!isset($manifest['updated_orders'][$orderId])) {
                $manifest['updated_orders'][$orderId] = [
                    'order_id' => $orderId,
                    'order_sn' => (string)$row['order_sn'],
                    'before' => [
                        'payment_channel' => (int)$row['payment_channel'],
                        'pay_deadline_time' => (int)$row['pay_deadline_time'],
                        'pay_voucher' => (string)$row['pay_voucher'],
                        'pay_voucher_status' => $row['pay_voucher_status'] === null ? null : (int)$row['pay_voucher_status'],
                        'pay_voucher_audit_admin_id' => (int)($row['pay_voucher_audit_admin_id'] ?? 0),
                        'pay_voucher_audit_time' => (int)($row['pay_voucher_audit_time'] ?? 0),
                        'pay_voucher_audit_remark' => (string)($row['pay_voucher_audit_remark'] ?? ''),
                        'source' => (int)$row['source'],
                        'order_type' => (int)$row['order_type'],
                        'order_status' => (int)$row['order_status'],
                        'pay_status' => (int)$row['pay_status'],
                        'paid_amount' => (float)$row['paid_amount'],
                        'deposit_paid' => (int)$row['deposit_paid'],
                        'user_id' => (int)$row['user_id'],
                    ],
                    'reasons' => [],
                ];
            }
            if (!in_array('dual_track_unlock', $manifest['updated_orders'][$orderId]['reasons'], true)) {
                $manifest['updated_orders'][$orderId]['reasons'][] = 'dual_track_unlock';
            }

            $db->name('order')
                ->where('id', $orderId)
                ->whereIn('source', [3, 4])
                ->update([
                    'payment_channel' => 1,
                    'pay_deadline_time' => 0,
                    'update_time' => $now,
                ]);
            if (!isset($loggedOrderIds[$orderId])) {
                $db->name('order_log')->insert([
                    'order_id' => $orderId,
                    'operator_type' => 3,
                    'operator_id' => 0,
                    'action' => 'v13_data_migrate',
                    'before_status' => (int)$row['order_status'],
                    'after_status' => (int)$row['order_status'],
                    'content' => 'V13 存量数据迁移：已绑用户未付人工单解锁线上微信支付双轨（payment_channel 2→1，支付截止时间清零），保留历史凭证审计记录',
                    'ip' => '',
                    'create_time' => $now,
                ]);
                $loggedOrderIds[$orderId] = true;
            }
        }

        return [
            'scanned' => $scanned,
            'unlocked' => $unlocked,
            'blocked' => $blocked,
        ];
    };

    /**
     * Step 3：待付款人工单清零残留支付超时截止时间（pay_deadline_time > 0 -> 0）。
     */
    $step3 = static function (
        $db,
        string $prefix,
        bool $apply,
        int $now,
        array &$manifest,
        array $dualTrackUnlockedIds,
        array &$loggedOrderIds
    ): array {
        $rows = $db->query(
            "SELECT id, order_sn, delete_time, source, order_status, payment_channel, pay_deadline_time"
            . " FROM `{$prefix}order`"
            . " WHERE delete_time IS NULL AND source IN (3,4) AND order_status = 1 AND pay_deadline_time > 0"
            . " ORDER BY id ASC"
        );

        $scanned = count($rows);
        $cleared = 0;
        $previewOverlapSkipped = 0;

        echo "Step 3：待付款人工单残留超时截止时间扫描 {$scanned} 笔\n";
        foreach ($rows as $row) {
            $orderId = (int)$row['id'];
            if (!$apply && isset($dualTrackUnlockedIds[$orderId])) {
                $previewOverlapSkipped++;
                echo sprintf("  [预演跳过] order#%d 已在 Step 2 解锁并清零支付截止时间\n", $orderId);
                continue;
            }
            if (!LegacyManualOrderMigrationHelper::shouldClearPayDeadline($row)) {
                continue;
            }

            $cleared++;
            echo sprintf(
                "  [清零] order#%d %s pay_deadline_time %d -> 0\n",
                $orderId,
                (string)$row['order_sn'],
                (int)$row['pay_deadline_time']
            );

            if (!$apply) {
                continue;
            }

            if (!isset($manifest['updated_orders'][$orderId])) {
                $manifest['updated_orders'][$orderId] = [
                    'order_id' => $orderId,
                    'order_sn' => (string)$row['order_sn'],
                    'before' => [
                        'payment_channel' => (int)$row['payment_channel'],
                        'pay_deadline_time' => (int)$row['pay_deadline_time'],
                    ],
                    'reasons' => [],
                ];
            } elseif (!isset($manifest['updated_orders'][$orderId]['before']['pay_deadline_time'])) {
                $manifest['updated_orders'][$orderId]['before']['pay_deadline_time'] = (int)$row['pay_deadline_time'];
            }
            if (!in_array('clear_pay_deadline', $manifest['updated_orders'][$orderId]['reasons'], true)) {
                $manifest['updated_orders'][$orderId]['reasons'][] = 'clear_pay_deadline';
            }

            $db->name('order')
                ->where('id', $orderId)
                ->whereIn('source', [3, 4])
                ->update([
                    'pay_deadline_time' => 0,
                    'update_time' => $now,
                ]);
            if (!isset($loggedOrderIds[$orderId])) {
                $db->name('order_log')->insert([
                    'order_id' => $orderId,
                    'operator_type' => 3,
                    'operator_id' => 0,
                    'action' => 'v13_data_migrate',
                    'before_status' => (int)$row['order_status'],
                    'after_status' => (int)$row['order_status'],
                    'content' => 'V13 存量数据迁移：待付款人工单清零残留支付超时截止时间',
                    'ip' => '',
                    'create_time' => $now,
                ]);
                $loggedOrderIds[$orderId] = true;
            }
        }

        return [
            'scanned' => $scanned,
            'cleared' => $cleared,
            'preview_overlap_skipped' => $previewOverlapSkipped,
        ];
    };

    /**
     * Step 4：未来日期未付人工单档期预占核查与补齐。
     */
    $step4 = static function (
        $db,
        string $prefix,
        bool $apply,
        int $now,
        string $today,
        array &$manifest,
        array &$conflicts,
        array &$pastDateSkipped
    ): array {
        $rows = $db->query(
            "SELECT i.id AS item_id, i.order_id AS item_order_id, i.staff_id, i.service_date AS item_service_date,"
            . " i.item_type, i.item_status, i.schedule_id AS item_schedule_id,"
            . " o.order_sn, o.order_type, o.source, o.order_status, o.pay_status, o.paid_amount, o.user_id"
            . " FROM `{$prefix}order_item` i"
            . " INNER JOIN `{$prefix}order` o ON o.id = i.order_id"
            . " WHERE o.delete_time IS NULL AND o.source IN (3,4) AND o.order_status = 1"
            . " AND o.pay_status = 0 AND o.paid_amount <= 0"
            . " AND i.item_type IN (1, 3) AND i.item_status <> 3"
            . " AND i.staff_id > 0 AND i.service_date <> ''"
            . " ORDER BY i.id ASC"
        );

        $scanned = count($rows);
        $alreadyReserved = 0;
        $relinked = 0;
        $reserveNeeded = 0;
        $previewReservedSlots = [];

        echo "Step 4：未付人工单服务项档期核查扫描 {$scanned} 条\n";
        foreach ($rows as $row) {
            $itemId = (int)$row['item_id'];
            $orderId = (int)$row['item_order_id'];
            $staffId = (int)$row['staff_id'];
            $serviceDate = trim((string)$row['item_service_date']);
            if ($serviceDate === '') {
                continue;
            }

            $item = [
                'id' => $itemId,
                'order_id' => $orderId,
                'staff_id' => $staffId,
                'service_date' => $serviceDate,
                'item_type' => (int)$row['item_type'],
                'schedule_id' => (int)$row['item_schedule_id'],
            ];
            $order = [
                'id' => $orderId,
                'order_sn' => (string)$row['order_sn'],
                'order_type' => (int)$row['order_type'],
                'source' => (int)$row['source'],
                'order_status' => (int)$row['order_status'],
                'pay_status' => (int)$row['pay_status'],
                'paid_amount' => (float)$row['paid_amount'],
                'user_id' => (int)$row['user_id'],
            ];

            $timeSlot = ((int)$order['order_type'] === 4 ? 9 : 0);
            $scheduleRow = $db->name('schedule')
                ->where('staff_id', $staffId)
                ->where('schedule_date', $serviceDate)
                ->where('time_slot', $timeSlot)
                ->find();
            $schedule = (is_array($scheduleRow) && $scheduleRow) ? $scheduleRow : null;

            $isCommercial = ((int)$order['order_type'] === 4);
            $conflict = $isCommercial
                ? ScheduleOccupancyService::findCommercialConflict($staffId, $serviceDate, $orderId)
                : ScheduleOccupancyService::findConflict($staffId, $serviceDate, $orderId);
            $hasActiveConflict = !empty($conflict);
            $conflictOrderSn = $hasActiveConflict ? (string)($conflict['order_sn'] ?? '') : '';

            $ownerOrderActive = false;
            if ($schedule !== null) {
                $schOrderId = (int)($schedule['order_id'] ?? 0);
                if ($schOrderId > 0 && $schOrderId !== $orderId) {
                    $ownerRows = $db->query(
                        "SELECT id, order_type, order_status, delete_time, paid_amount, deposit_paid, pay_status"
                        . " FROM `{$prefix}order` WHERE id = ? LIMIT 1",
                        [$schOrderId]
                    );
                    if ($ownerRows) {
                        $ownerState = $ownerRows[0];
                        $schStatus = (int)($schedule['status'] ?? -1);
                        if ($timeSlot === 9) {
                            $ownerOrderActive = ScheduleOccupancyService::isCommercialOrderOccupying($ownerState);
                        } elseif ($schStatus === 2) {
                            $ownerOrderActive = ScheduleOccupancyService::isOrderOccupying($ownerState);
                        } elseif ($schStatus === 4) {
                            $ownerOrderActive = ScheduleOccupancyService::isOrderHoldingReservation($ownerState);
                        }
                    }
                }
            }

            $context = [
                'today' => $today,
                'now' => $now,
                'has_active_conflict' => $hasActiveConflict,
                'conflict_order_sn' => $conflictOrderSn,
                'owner_order_active' => $ownerOrderActive,
            ];
            $decision = LegacyManualOrderMigrationHelper::classifyScheduleSlot($item, $order, $schedule, $context);
            $action = (string)$decision['action'];

            if ($action === 'already_reserved') {
                $alreadyReserved++;
                continue;
            }
            if ($action === 'past_date_skipped') {
                $pastDateSkipped[] = [
                    'order_id' => $orderId,
                    'order_sn' => (string)$order['order_sn'],
                    'item_id' => $itemId,
                    'staff_id' => $staffId,
                    'service_date' => $serviceDate,
                    'reason' => (string)($decision['reason'] ?? ''),
                ];
                echo sprintf(
                    "  [历史日期跳过] item#%d order#%d %s staff#%d %s\n",
                    $itemId,
                    $orderId,
                    (string)$order['order_sn'],
                    $staffId,
                    $serviceDate
                );
                continue;
            }
            if ($action === 'conflict') {
                $conflicts[] = [
                    'order_id' => $orderId,
                    'order_sn' => (string)$order['order_sn'],
                    'item_id' => $itemId,
                    'staff_id' => $staffId,
                    'service_date' => $serviceDate,
                    'time_slot' => $timeSlot,
                    'schedule_id' => $schedule !== null ? (int)($schedule['id'] ?? 0) : 0,
                    'reason' => (string)($decision['reason'] ?? ''),
                    'source' => 'classify_conflict',
                ];
                echo sprintf(
                    "  [冲突告警] item#%d order#%d %s staff#%d %s：%s\n",
                    $itemId,
                    $orderId,
                    (string)$order['order_sn'],
                    $staffId,
                    $serviceDate,
                    (string)($decision['reason'] ?? '')
                );
                continue;
            }
            if ($action === 'relink_item') {
                $relinked++;
                $newScheduleId = (int)($decision['schedule_id'] ?? 0);
                echo sprintf(
                    "  [回链] item#%d order#%d %s staff#%d %s schedule %d -> %d\n",
                    $itemId,
                    $orderId,
                    (string)$order['order_sn'],
                    $staffId,
                    $serviceDate,
                    (int)$item['schedule_id'],
                    $newScheduleId
                );
                if (!$apply) {
                    continue;
                }

                if (!isset($manifest['updated_order_items'][$itemId])) {
                    $manifest['updated_order_items'][$itemId] = [
                        'order_item_id' => $itemId,
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'before' => ['schedule_id' => (int)$item['schedule_id']],
                        'after' => [],
                        'reasons' => [],
                    ];
                }
                $manifest['updated_order_items'][$itemId]['after']['schedule_id'] = $newScheduleId;
                if (!in_array('relink_item', $manifest['updated_order_items'][$itemId]['reasons'], true)) {
                    $manifest['updated_order_items'][$itemId]['reasons'][] = 'relink_item';
                }
                $db->name('order_item')
                    ->where('id', $itemId)
                    ->where('order_id', $orderId)
                    ->update(['schedule_id' => $newScheduleId, 'update_time' => $now]);
                $db->name('order_log')->insert([
                    'order_id' => $orderId,
                    'operator_type' => 3,
                    'operator_id' => 0,
                    'action' => 'v13_data_migrate',
                    'before_status' => (int)$order['order_status'],
                    'after_status' => (int)$order['order_status'],
                    'content' => 'V13 存量数据迁移：档期已归属本单，回链服务项 #' . $itemId . ' schedule_id=' . $newScheduleId,
                    'ip' => '',
                    'create_time' => $now,
                ]);
                continue;
            }
            if ($action === 'reserve_needed') {
                $slotKey = $staffId . '|' . $serviceDate . '|' . $timeSlot;
                if (!$apply && isset($previewReservedSlots[$slotKey]) && $previewReservedSlots[$slotKey] !== $orderId) {
                    $conflictReason = '同批次已有更早待付订单 #' . $previewReservedSlots[$slotKey] . ' 将预占此档期';
                    $conflicts[] = [
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'item_id' => $itemId,
                        'staff_id' => $staffId,
                        'service_date' => $serviceDate,
                        'time_slot' => $timeSlot,
                        'schedule_id' => $schedule !== null ? (int)($schedule['id'] ?? 0) : 0,
                        'reason' => $conflictReason,
                        'source' => 'preview_batch_conflict',
                    ];
                    echo sprintf(
                        "  [冲突告警] item#%d order#%d %s staff#%d %s：%s\n",
                        $itemId,
                        $orderId,
                        (string)$order['order_sn'],
                        $staffId,
                        $serviceDate,
                        $conflictReason
                    );
                    continue;
                }
                if (!$apply) {
                    $reserveNeeded++;
                    $previewReservedSlots[$slotKey] = $orderId;
                    echo sprintf(
                        "  [补占] item#%d order#%d %s staff#%d %s time_slot=%d：%s\n",
                        $itemId,
                        $orderId,
                        (string)$order['order_sn'],
                        $staffId,
                        $serviceDate,
                        $timeSlot,
                        (string)($decision['reason'] ?? '')
                    );
                    continue;
                }

                $beforeSchedule = $schedule === null ? null : [
                    'id' => (int)($schedule['id'] ?? 0),
                    'staff_id' => (int)($schedule['staff_id'] ?? 0),
                    'schedule_date' => (string)($schedule['schedule_date'] ?? ''),
                    'time_slot' => (int)($schedule['time_slot'] ?? 0),
                    'status' => (int)($schedule['status'] ?? -1),
                    'order_id' => (int)($schedule['order_id'] ?? 0),
                    'manual_schedule_id' => (int)($schedule['manual_schedule_id'] ?? 0),
                    'lock_type' => (int)($schedule['lock_type'] ?? 0),
                    'lock_user_id' => (int)($schedule['lock_user_id'] ?? 0),
                    'lock_expire_time' => (int)($schedule['lock_expire_time'] ?? 0),
                    'lock_reason' => (string)($schedule['lock_reason'] ?? ''),
                    'version' => (int)($schedule['version'] ?? 0),
                ];
                try {
                    if ($timeSlot === 9) {
                        $reservedSchedule = Schedule::reserveCommercialSchedule($staffId, $serviceDate, $orderId);
                    } else {
                        $reservedSchedule = Schedule::reserveForManualOrder(
                            $staffId,
                            $serviceDate,
                            $orderId,
                            (int)$order['source']
                        );
                    }
                    $newScheduleId = $reservedSchedule ? (int)$reservedSchedule->id : 0;
                    if ($newScheduleId <= 0) {
                        throw new RuntimeException('预占档期返回结果无效');
                    }
                } catch (ScheduleOccupancyException $e) {
                    $conflicts[] = [
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'item_id' => $itemId,
                        'staff_id' => $staffId,
                        'service_date' => $serviceDate,
                        'time_slot' => $timeSlot,
                        'schedule_id' => $schedule !== null ? (int)($schedule['id'] ?? 0) : 0,
                        'reason' => $e->getMessage(),
                        'source' => 'reserve_exception',
                    ];
                    echo sprintf(
                        "  [补占冲突跳过] item#%d order#%d：%s\n",
                        $itemId,
                        $orderId,
                        $e->getMessage()
                    );
                    continue;
                } catch (RuntimeException $e) {
                    $conflicts[] = [
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'item_id' => $itemId,
                        'staff_id' => $staffId,
                        'service_date' => $serviceDate,
                        'time_slot' => $timeSlot,
                        'schedule_id' => $schedule !== null ? (int)($schedule['id'] ?? 0) : 0,
                        'reason' => $e->getMessage(),
                        'source' => 'reserve_exception',
                    ];
                    echo sprintf(
                        "  [补占失败跳过] item#%d order#%d：%s\n",
                        $itemId,
                        $orderId,
                        $e->getMessage()
                    );
                    continue;
                }

                $reserveNeeded++;
                echo sprintf(
                    "  [补占] item#%d order#%d %s staff#%d %s time_slot=%d -> schedule#%d：%s\n",
                    $itemId,
                    $orderId,
                    (string)$order['order_sn'],
                    $staffId,
                    $serviceDate,
                    $timeSlot,
                    $newScheduleId,
                    (string)($decision['reason'] ?? '')
                );

                $manifest['schedule_changes'][] = [
                    'order_id' => $orderId,
                    'order_sn' => (string)$order['order_sn'],
                    'order_item_id' => $itemId,
                    'staff_id' => $staffId,
                    'service_date' => $serviceDate,
                    'time_slot' => $timeSlot,
                    'action' => 'reserve_for_manual_order',
                    'before' => $beforeSchedule,
                    'after' => [
                        'schedule_id' => $newScheduleId,
                        'status' => 4,
                        'order_id' => $orderId,
                        'manual_schedule_id' => 0,
                    ],
                ];
                if (!isset($manifest['updated_order_items'][$itemId])) {
                    $manifest['updated_order_items'][$itemId] = [
                        'order_item_id' => $itemId,
                        'order_id' => $orderId,
                        'order_sn' => (string)$order['order_sn'],
                        'before' => ['schedule_id' => (int)$item['schedule_id']],
                        'after' => [],
                        'reasons' => [],
                    ];
                }
                $manifest['updated_order_items'][$itemId]['after']['schedule_id'] = $newScheduleId;
                if (!in_array('reserve_needed', $manifest['updated_order_items'][$itemId]['reasons'], true)) {
                    $manifest['updated_order_items'][$itemId]['reasons'][] = 'reserve_needed';
                }
                $db->name('order_item')
                    ->where('id', $itemId)
                    ->where('order_id', $orderId)
                    ->update(['schedule_id' => $newScheduleId, 'update_time' => $now]);
                $db->name('order_log')->insert([
                    'order_id' => $orderId,
                    'operator_type' => 3,
                    'operator_id' => 0,
                    'action' => 'v13_data_migrate',
                    'before_status' => (int)$order['order_status'],
                    'after_status' => (int)$order['order_status'],
                    'content' => 'V13 存量数据迁移：为未付人工单服务项 #' . $itemId . ' 补占档期 schedule_id=' . $newScheduleId,
                    'ip' => '',
                    'create_time' => $now,
                ]);
            }
        }

        return [
            'scanned' => $scanned,
            'already_reserved' => $alreadyReserved,
            'relinked' => $relinked,
            'reserve_needed' => $reserveNeeded,
            'past_date_skipped' => count($pastDateSkipped),
            'conflicts' => count($conflicts),
        ];
    };

    echo "\n";
    $step0($db, $prefix, $today);

    $results = [];
    $dualTrackUnlockedIds = [];
    $loggedOrderIds = [];
    $conflicts = [];
    $pastDateSkipped = [];

    if ($apply) {
        $db->transaction(static function () use (
            $db,
            $prefix,
            $now,
            $today,
            $step1,
            $step2,
            $step3,
            $step4,
            &$manifest,
            &$dualTrackUnlockedIds,
            &$loggedOrderIds,
            &$conflicts,
            &$pastDateSkipped,
            &$results
        ): void {
            $results['step1'] = $step1($db, $prefix, true, $now, $manifest);
            $results['step2'] = $step2($db, $prefix, true, $now, $manifest, $dualTrackUnlockedIds, $loggedOrderIds);
            $results['step3'] = $step3($db, $prefix, true, $now, $manifest, $dualTrackUnlockedIds, $loggedOrderIds);
            $results['step4'] = $step4($db, $prefix, true, $now, $today, $manifest, $conflicts, $pastDateSkipped);
        });
        echo "\n[ok] V13 存量待付款人工单数据对齐迁移已单事务提交\n";
    } else {
        $results['step1'] = $step1($db, $prefix, false, $now, $manifest);
        $results['step2'] = $step2($db, $prefix, false, $now, $manifest, $dualTrackUnlockedIds, $loggedOrderIds);
        $results['step3'] = $step3($db, $prefix, false, $now, $manifest, $dualTrackUnlockedIds, $loggedOrderIds);
        $results['step4'] = $step4($db, $prefix, false, $now, $today, $manifest, $conflicts, $pastDateSkipped);
    }

    $paidDepositOrders = $db->query(
        "SELECT id, order_sn, source, order_status, pay_status, deposit_amount, deposit_paid,"
        . " balance_amount, balance_paid, paid_amount, pay_amount, payment_channel, pay_deadline_time"
        . " FROM `{$prefix}order`"
        . " WHERE delete_time IS NULL AND source IN (3,4) AND deposit_paid = 1 AND balance_paid = 0 AND balance_amount > 0"
        . " ORDER BY id ASC"
    );

    /**
     * Step 5：汇总与风险提示输出。
     */
    $printSummary = static function (
        array $results,
        array $conflicts,
        array $pastDateSkipped,
        array $paidDepositOrders,
        bool $apply
    ): void {
        $s1 = $results['step1'];
        $s2 = $results['step2'];
        $s3 = $results['step3'];
        $s4 = $results['step4'];

        echo "\n===== Step 5：迁移汇总与风险提示（" . ($apply ? '已落库' : '只读预览') . "）=====\n";
        echo sprintf(
            "[Step 1] 孤儿待审旧凭证：扫描 %d 笔，补建/待补建申请 %d 条，已有待审键跳过 %d 条，fallback 已存在跳过 %d 条，非孤儿 %d 笔，缺订单 %d 笔\n",
            (int)$s1['scanned'],
            (int)$s1['created'],
            (int)$s1['skipped_pending'],
            (int)$s1['skipped_fallback'],
            (int)$s1['skipped_not_orphan'],
            (int)$s1['skipped_missing_order']
        );
        echo sprintf(
            "[Step 2] 双轨解锁：扫描 %d 笔，解锁/待解锁 %d 笔，守卫拦截 %d 笔\n",
            (int)$s2['scanned'],
            (int)$s2['unlocked'],
            (int)$s2['blocked']
        );
        echo sprintf(
            "[Step 3] 超时截止时间清零：扫描 %d 笔，清零/待清零 %d 笔，只读预览跳过 Step 2 重叠 %d 笔\n",
            (int)$s3['scanned'],
            (int)$s3['cleared'],
            (int)$s3['preview_overlap_skipped']
        );
        echo sprintf(
            "[Step 4] 档期核查：扫描服务项 %d 条，已正确预占 %d 条，回链 %d 条，需补占 %d 条，历史日期跳过 %d 条，冲突 %d 条\n",
            (int)$s4['scanned'],
            (int)$s4['already_reserved'],
            (int)$s4['relinked'],
            (int)$s4['reserve_needed'],
            (int)$s4['past_date_skipped'],
            (int)$s4['conflicts']
        );

        echo "[风险] 档期冲突告警（绝不覆写）：" . count($conflicts) . " 条\n";
        foreach ($conflicts as $conflict) {
            echo sprintf(
                "  - order#%d %s item#%d staff#%d %s time_slot=%d schedule#%d [%s] %s\n",
                (int)($conflict['order_id'] ?? 0),
                (string)($conflict['order_sn'] ?? ''),
                (int)($conflict['item_id'] ?? 0),
                (int)($conflict['staff_id'] ?? 0),
                (string)($conflict['service_date'] ?? ''),
                (int)($conflict['time_slot'] ?? 0),
                (int)($conflict['schedule_id'] ?? 0),
                (string)($conflict['source'] ?? ''),
                (string)($conflict['reason'] ?? '')
            );
        }

        echo "[风险] 历史日期未补占档期：" . count($pastDateSkipped) . " 条\n";
        foreach ($pastDateSkipped as $skipped) {
            echo sprintf(
                "  - order#%d %s item#%d staff#%d %s：%s\n",
                (int)($skipped['order_id'] ?? 0),
                (string)($skipped['order_sn'] ?? ''),
                (int)($skipped['item_id'] ?? 0),
                (int)($skipped['staff_id'] ?? 0),
                (string)($skipped['service_date'] ?? ''),
                (string)($skipped['reason'] ?? '')
            );
        }

        echo "[风险] 已付定金待尾款人工单清单：" . count($paidDepositOrders) . " 笔（仅提示，不修改）\n";
        foreach ($paidDepositOrders as $paidOrder) {
            echo sprintf(
                "  - order#%d %s source=%d order_status=%d pay_status=%d deposit=%.2f/%d balance=%.2f/%d paid=%.2f pay=%.2f channel=%d deadline=%d\n",
                (int)$paidOrder['id'],
                (string)$paidOrder['order_sn'],
                (int)$paidOrder['source'],
                (int)$paidOrder['order_status'],
                (int)$paidOrder['pay_status'],
                (float)$paidOrder['deposit_amount'],
                (int)$paidOrder['deposit_paid'],
                (float)$paidOrder['balance_amount'],
                (int)$paidOrder['balance_paid'],
                (float)$paidOrder['paid_amount'],
                (float)$paidOrder['pay_amount'],
                (int)$paidOrder['payment_channel'],
                (int)$paidOrder['pay_deadline_time']
            );
        }
    };

    $printSummary($results, $conflicts, $pastDateSkipped, $paidDepositOrders, $apply);

    if ($apply) {
        if ($manifestOut !== '') {
            $manifest['conflicts'] = $conflicts;
            $manifest['past_date_skipped'] = $pastDateSkipped;
            $dir = dirname($manifestOut);
            if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException('无法创建 manifest 目录：' . $dir);
                }
            }
            $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if ($json === false) {
                throw new RuntimeException('manifest JSON 编码失败');
            }
            if (file_put_contents($manifestOut, $json . "\n") === false) {
                throw new RuntimeException('manifest 写入失败：' . $manifestOut);
            }
            echo "[manifest] 已写出回滚快照：{$manifestOut}\n";
        }
    } else {
        echo "\n[只读报告] 确认无误后追加 --apply 执行。\n";
    }
}
