<?php
declare(strict_types=1);

/**
 * 统一线下收款凭证与附加项金额口径（2026-12-09）。
 *
 * 1. la_order_receipt_request 新增 submit_role / submit_admin_id，区分用户上传、
 *    服务人员提审与管理员上传，并支持后台防自审；
 * 2. 在途旧凭证补录：订单已上传线下凭证等待审核、但缺少收款申请行的，
 *    按 legacy_pending_voucher:{order_id} 幂等键补建 status = 0 的申请行；
 * 3. 修正历史订单 addon_amount 口径：仅按附加项快照与历史自定义附加项重算，
 *    不再混入协作服务金额；只更新 addon_amount，不动 total_amount / pay_amount。
 *
 * 用法：
 *   php database/migrations/20261209_unify_order_receipt_and_addons.php           # 只读预览
 *   php database/migrations/20261209_unify_order_receipt_and_addons.php --apply   # 落库
 *
 * 幂等：结构按列判重，凭证按 submit_key 判重，金额仅在偏差 >= 0.01 时更新。
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

foreach ($argv as $argument) {
    if (!str_starts_with($argument, '--test-database=')) continue;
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

$db = think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库前缀不合法');
}

$apply = in_array('--apply', $argv, true);

/**
 * 1. 收款申请表新增提交角色与后台提交管理员字段。
 */
$ensureReceiptColumns = static function ($db, string $prefix, bool $apply): void {
    $table = $prefix . 'order_receipt_request';
    $columns = array_column($db->query("SHOW COLUMNS FROM `$table`"), 'Field');
    $alterParts = [];
    if (!in_array('submit_role', $columns, true)) {
        $alterParts[] = "ADD COLUMN `submit_role` tinyint unsigned NOT NULL DEFAULT 2 COMMENT '1用户上传 2服务人员提审 3管理员上传' AFTER `submit_user_id`";
    }
    if (!in_array('submit_admin_id', $columns, true)) {
        $alterParts[] = "ADD COLUMN `submit_admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT '后台提交管理员ID' AFTER `submit_role`";
    }
    if (!$alterParts) {
        echo "收款申请表字段已齐全。\n";
        return;
    }

    $sql = "ALTER TABLE `$table` " . implode(', ', $alterParts) . ';';
    echo $sql, "\n";
    if ($apply) {
        $db->execute(rtrim($sql, ';'));
    }
};

/**
 * 2. 在途旧凭证补录待审核申请行。
 */
$migrateLegacyVouchers = static function ($db, string $prefix, bool $apply): int {
    $rows = $db->query(
        "SELECT o.id, o.order_sn, o.user_id, o.source, o.pay_amount, o.paid_amount, o.pay_voucher"
        . " FROM `{$prefix}order` o"
        . " WHERE o.delete_time IS NULL"
        . " AND o.order_status = 1"
        . " AND o.pay_voucher <> ''"
        . " AND o.pay_voucher_status = 0"
        . " AND NOT EXISTS ("
        . "   SELECT 1 FROM `{$prefix}order_receipt_request` r WHERE r.pending_order_id = o.id"
        . " )"
        . " ORDER BY o.id ASC"
    );

    echo '在途旧凭证待补录：' . count($rows) . " 笔\n";
    $created = 0;
    foreach ($rows as $row) {
        $orderId = (int)$row['id'];
        $submitKey = hash('sha256', 'legacy_pending_voucher:' . $orderId);
        $existing = $db->name('order_receipt_request')->where('submit_key', $submitKey)->find();
        if ($existing) {
            echo sprintf("  [跳过] order#%d 已存在补录申请 #%d\n", $orderId, (int)$existing['id']);
            continue;
        }

        $order = \app\common\model\order\Order::find($orderId);
        if (!$order) {
            echo sprintf("  [跳过] order#%d 订单不存在\n", $orderId);
            continue;
        }

        $context = \app\common\logic\OrderPayLogic::getCurrentPayContext($order);
        $payType = is_array($context)
            ? (int)$context['pay_type']
            : \app\common\model\order\Payment::TYPE_FULL;
        $amount = is_array($context)
            ? round((float)$context['pay_amount'], 2)
            : round(max((float)$order->pay_amount - (float)$order->paid_amount, 0), 2);
        $isUserUpload = (int)$order->user_id > 0
            && (int)$order->source === \app\common\model\order\Order::SOURCE_MINIAPP;
        $submitRole = $isUserUpload ? 1 : 3;
        $staffId = (int)$db->name('order_item')
            ->where('order_id', $orderId)
            ->where('item_type', \app\common\model\order\OrderItem::TYPE_SERVICE)
            ->where('item_status', '<>', \app\common\model\order\OrderItem::STATUS_CANCELLED)
            ->order('id', 'asc')
            ->value('staff_id');

        echo sprintf(
            "  order#%d %s 补录凭证：role=%d pay_type=%d amount=%.2f staff#%d\n",
            $orderId,
            (string)$row['order_sn'],
            $submitRole,
            $payType,
            $amount,
            $staffId
        );
        $created++;

        if (!$apply) {
            continue;
        }

        $now = time();
        $db->name('order_receipt_request')->insert([
            'order_id' => $orderId,
            'staff_id' => $staffId,
            'submit_user_id' => $isUserUpload ? (int)$order->user_id : 0,
            'submit_role' => $submitRole,
            'submit_admin_id' => 0,
            'submit_key' => $submitKey,
            'request_hash' => hash('sha256', json_encode([$orderId, $payType, $amount, 'legacy_pending_voucher'], JSON_THROW_ON_ERROR)),
            'pay_type' => $payType,
            'amount' => $amount,
            'pay_voucher' => (string)$order->pay_voucher,
            'collection_owner' => \app\common\model\order\Payment::COLLECTION_PLATFORM,
            'status' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    echo '旧凭证补录结果：新建申请 ' . $created . " 条\n";

    return $created;
};

/**
 * 3. 修正历史订单 addon_amount 口径。
 */
$repairAddonAmount = static function ($db, string $prefix, bool $apply): int {
    $rows = $db->query(
        "SELECT o.id, o.order_sn, o.addon_amount"
        . " FROM `{$prefix}order` o"
        . " WHERE o.delete_time IS NULL"
        . " AND o.order_status IN (0, 1, 2, 3, 7)"
        . " AND EXISTS ("
        . "   SELECT 1 FROM `{$prefix}order_item` i"
        . "   WHERE i.order_id = o.id AND i.item_type = 3 AND i.item_status <> 3"
        . " )"
        . " ORDER BY o.id ASC"
    );

    echo '历史订单附加项金额待核对：' . count($rows) . " 笔\n";
    $changed = 0;
    foreach ($rows as $row) {
        $orderId = (int)$row['id'];
        $snapshotAddon = round((float)$db->name('order_item_addon')
            ->where('order_id', $orderId)
            ->where('status', 1)
            ->sum('subtotal'), 2);
        $legacyOption = round((float)$db->name('order_item')
            ->where('order_id', $orderId)
            ->where('item_type', 2)
            ->where('item_status', '<>', 3)
            ->sum('subtotal'), 2);
        $expected = round($snapshotAddon + $legacyOption, 2);
        $current = round((float)$row['addon_amount'], 2);
        if (abs($expected - $current) < 0.01) {
            continue;
        }

        echo sprintf(
            "  order#%d %s addon_amount %.2f -> %.2f（附加项快照 %.2f + 历史附加项 %.2f）\n",
            $orderId,
            (string)$row['order_sn'],
            $current,
            $expected,
            $snapshotAddon,
            $legacyOption
        );
        $changed++;

        if ($apply) {
            $db->name('order')->where('id', $orderId)->update(['addon_amount' => $expected]);
        }
    }

    echo '附加项金额修正结果：' . $changed . " 笔偏差\n";

    return $changed;
};

if ($apply) {
    $ensureReceiptColumns($db, $prefix, true);
    $db->transaction(static function () use ($db, $prefix, $migrateLegacyVouchers, $repairAddonAmount): void {
        $migrateLegacyVouchers($db, $prefix, true);
        $repairAddonAmount($db, $prefix, true);
    });
    echo "\n[ok] 收款结构、旧凭证与附加项金额已全部落库\n";
} else {
    $ensureReceiptColumns($db, $prefix, false);
    $migrateLegacyVouchers($db, $prefix, false);
    $repairAddonAmount($db, $prefix, false);
    echo "\n[只读报告] 确认无误后追加 --apply 执行。\n";
}
