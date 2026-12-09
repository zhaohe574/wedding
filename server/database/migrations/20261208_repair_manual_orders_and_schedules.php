<?php
declare(strict_types=1);

/**
 * 正式机历史数据修复（2026-12-08）。
 *
 * 1. 修复历史已付后台录单：source 为后台/服务人员录入、已付清但 balance_paid=0
 *    或凭证状态为空的订单，补齐 balance_paid 与 pay_voucher_status；
 * 2. 清理过期临时锁：status=3 且锁已过期、未挂订单/手工档期的档期恢复为可预约；
 * 3. 迁移未取消的 la_manual_schedule（status=0）为正式 la_order 临时客户待支付线下凭证单，
 *    并把 la_schedule 改挂到新订单，避免月报与档期统计双计。
 *
 * 用法：
 *   php database/migrations/20261208_repair_manual_orders_and_schedules.php           # 只读预览
 *   php database/migrations/20261208_repair_manual_orders_and_schedules.php --apply   # 落库
 *
 * 幂等：三步均按业务条件与 staff_submit_key 判重，可重复执行。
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
 * 修复历史已付后台录单。
 */
$repairPaidOrders = static function ($db, bool $apply): int {
    $rows = $db->name('order')
        ->whereNull('delete_time')
        ->whereIn('source', [3, 4])
        ->where('pay_status', 1)
        ->whereRaw('paid_amount >= pay_amount')
        ->where('deposit_amount', 0)
        ->where('balance_amount', 0)
        ->where(static function ($query) {
            $query->where('balance_paid', 0)->whereOr('pay_voucher_status', null);
        })
        ->field('id, order_sn, order_status, balance_paid, pay_voucher_status, paid_amount, pay_amount')
        ->order('id', 'asc')
        ->select()
        ->toArray();

    echo '历史已付后台录单待修复：' . count($rows) . " 笔\n";
    foreach ($rows as $row) {
        echo sprintf(
            "  order#%d %s balance_paid=%s pay_voucher_status=%s paid=%s/%s\n",
            (int)$row['id'],
            (string)$row['order_sn'],
            (string)$row['balance_paid'],
            $row['pay_voucher_status'] === null ? 'NULL' : (string)$row['pay_voucher_status'],
            (string)$row['paid_amount'],
            (string)$row['pay_amount']
        );
        if (!$apply) {
            continue;
        }

        $update = ['balance_paid' => 1];
        if ($row['pay_voucher_status'] === null) {
            $update['pay_voucher_status'] = 1;
        }
        $db->name('order')->where('id', (int)$row['id'])->update($update);
        $db->name('order_log')->insert([
            'order_id' => (int)$row['id'],
            'operator_type' => 3,
            'operator_id' => 0,
            'action' => 'data_repair',
            'before_status' => (int)$row['order_status'],
            'after_status' => (int)$row['order_status'],
            'content' => '历史已付后台录单修复：补齐尾款支付标记' . ($row['pay_voucher_status'] === null ? '与线下凭证状态' : ''),
            'ip' => '',
            'create_time' => time(),
        ]);
    }

    return count($rows);
};

/**
 * 清理已过期但未释放的临时锁。
 */
$repairStaleLocks = static function ($db, bool $apply): int {
    $rows = $db->name('schedule')
        ->where('status', 3)
        ->where('lock_expire_time', '>', 0)
        ->whereRaw('lock_expire_time < UNIX_TIMESTAMP()')
        ->where('order_id', 0)
        ->where('manual_schedule_id', 0)
        ->field('id, staff_id, schedule_date, lock_type, lock_user_id, lock_expire_time')
        ->order('id', 'asc')
        ->select()
        ->toArray();

    echo '过期临时锁待清理：' . count($rows) . " 条\n";
    foreach ($rows as $row) {
        echo sprintf(
            "  schedule#%d staff#%d %s lock_type=%d lock_user_id=%d expire=%d\n",
            (int)$row['id'],
            (int)$row['staff_id'],
            (string)$row['schedule_date'],
            (int)$row['lock_type'],
            (int)$row['lock_user_id'],
            (int)$row['lock_expire_time']
        );
        if (!$apply) {
            continue;
        }

        $db->name('schedule')->where('id', (int)$row['id'])->where('status', 3)->update([
            'status' => 1,
            'lock_type' => 0,
            'lock_user_id' => 0,
            'lock_expire_time' => 0,
            'version' => think\facade\Db::raw('version + 1'),
            'update_time' => time(),
        ]);
    }

    return count($rows);
};

/**
 * 迁移未取消的历史手工档期到正式订单。
 */
$migrateManualSchedules = static function ($db, bool $apply) use ($prefix): array {
    $rows = $db->name('manual_schedule')
        ->where('status', 0)
        ->order('id', 'asc')
        ->select()
        ->toArray();

    echo '历史手工档期待迁移：' . count($rows) . " 条\n";
    $created = 0;
    $skipped = 0;

    foreach ($rows as $ms) {
        $manualId = (int)$ms['id'];
        $submitKey = hash('sha256', 'manual_schedule_migration:' . $manualId);
        $existing = $db->name('order')->where('staff_submit_key', $submitKey)->find();
        if ($existing) {
            echo sprintf("  [跳过] manual_schedule#%d 已归档为订单 %s\n", $manualId, (string)$existing['order_sn']);
            $skipped++;
            if ($apply) {
                $db->name('manual_schedule')->where('id', $manualId)->where('status', 0)->update([
                    'status' => 2,
                    'cancel_time' => time(),
                    'remark' => mb_substr('[已迁移至订单 ' . (string)$existing['order_sn'] . '] ' . (string)$ms['remark'], 0, 255),
                    'version' => think\facade\Db::raw('version + 1'),
                    'update_time' => time(),
                ]);
            }
            continue;
        }

        $staffId = (int)$ms['staff_id'];
        $staffName = (string)($db->name('staff')->where('id', $staffId)->value('name') ?? '');
        $package = $db->name('service_package')
            ->where('staff_id', $staffId)
            ->where('is_show', 1)
            ->whereNull('delete_time')
            ->order('price asc, id asc')
            ->find();
        $price = $package ? round((float)$package['price'], 2) : 0.00;
        $packageId = $package ? (int)$package['id'] : 0;
        $packageName = $package ? (string)$package['name'] : ((string)($ms['service_name'] ?: '历史手工服务'));
        $serviceDate = (string)$ms['schedule_date'];
        $orderSn = \app\common\model\order\Order::generateOrderSn();
        $contactName = trim((string)$ms['customer_name']) ?: trim((string)$ms['service_name']) ?: '待补录客户';
        $adminRemark = mb_substr(sprintf(
            '由历史手工档期 #%d 迁移：%s；%s',
            $manualId,
            (string)$ms['service_name'],
            (string)$ms['remark']
        ), 0, 500);

        echo sprintf(
            "  manual_schedule#%d staff#%d(%s) %s %s -> 新订单 %s ¥%.2f 套餐#%d %s\n",
            $manualId,
            $staffId,
            $staffName,
            $serviceDate,
            (string)$ms['service_name'],
            $orderSn,
            $price,
            $packageId,
            $packageName
        );
        $created++;

        if (!$apply) {
            continue;
        }

        $now = time();
        $orderId = (int)$db->name('order')->insertGetId([
            'order_sn' => $orderSn,
            'user_id' => 0,
            'order_type' => 1,
            'order_status' => 1,
            'pay_status' => 0,
            'total_amount' => $price,
            'pay_amount' => $price,
            'paid_amount' => 0,
            'discount_amount' => 0,
            'deposit_amount' => 0,
            'balance_amount' => 0,
            'deposit_mode_enabled' => 0,
            'pay_type' => 0,
            'payment_channel' => 2,
            'pay_deadline_time' => 0,
            'service_date' => $serviceDate,
            'service_time_slot' => 0,
            'service_address' => mb_substr(trim((string)$ms['region_name'] . ' ' . (string)$ms['service_address']), 0, 255),
            'contact_name' => mb_substr($contactName, 0, 50),
            'contact_mobile' => mb_substr(trim((string)$ms['customer_mobile']), 0, 20),
            'admin_remark' => $adminRemark,
            'source' => 4,
            'staff_submit_key' => $submitKey,
            'staff_submit_hash' => $submitKey,
            'create_time' => (int)($ms['create_time'] ?: $now),
            'update_time' => $now,
        ]);

        $db->name('order_item')->insert([
            'order_id' => $orderId,
            'staff_id' => $staffId,
            'package_id' => $packageId,
            'schedule_id' => (int)$ms['schedule_id'],
            'service_date' => $serviceDate,
            'time_slot' => 0,
            'staff_name' => $staffName,
            'package_name' => $packageName,
            'price' => $price,
            'quantity' => 1,
            'subtotal' => $price,
            'item_type' => 1,
            'confirm_status' => 1,
            'remark' => (string)$ms['service_name'],
            'create_time' => $now,
            'update_time' => $now,
        ]);

        $schedule = null;
        if ((int)$ms['schedule_id'] > 0) {
            $schedule = $db->name('schedule')->where('id', (int)$ms['schedule_id'])->find();
        }
        if (!$schedule) {
            $schedule = $db->name('schedule')
                ->where('staff_id', $staffId)
                ->where('schedule_date', $serviceDate)
                ->where('time_slot', 0)
                ->find();
        }
        if ($schedule && (int)$schedule['order_id'] === 0) {
            $db->name('schedule')->where('id', (int)$schedule['id'])->where('order_id', 0)->update([
                'order_id' => $orderId,
                'manual_schedule_id' => 0,
                'status' => 4,
                'lock_type' => 2,
                'lock_reason' => 'staff_manual_order:' . $orderId,
                'version' => think\facade\Db::raw('version + 1'),
                'update_time' => $now,
            ]);
        }

        $db->name('manual_schedule')->where('id', $manualId)->where('status', 0)->update([
            'status' => 2,
            'cancel_time' => $now,
            'remark' => mb_substr('[已迁移至订单 ' . $orderSn . '] ' . (string)$ms['remark'], 0, 255),
            'version' => think\facade\Db::raw('version + 1'),
            'update_time' => $now,
        ]);

        $db->name('order_log')->insert([
            'order_id' => $orderId,
            'operator_type' => 3,
            'operator_id' => 0,
            'action' => 'data_repair',
            'before_status' => 1,
            'after_status' => 1,
            'content' => '由历史手工档期 #' . $manualId . ' 迁移生成，待上传线下收款凭证',
            'ip' => '',
            'create_time' => $now,
        ]);
    }

    echo '历史手工档期迁移结果：新建订单 ' . $created . ' 笔，跳过 ' . $skipped . " 条\n";

    return ['created' => $created, 'skipped' => $skipped];
};

if ($apply) {
    $db->transaction(static function () use ($db, $repairPaidOrders, $repairStaleLocks, $migrateManualSchedules): void {
        $repairPaidOrders($db, true);
        $repairStaleLocks($db, true);
        $migrateManualSchedules($db, true);
    });
    echo "\n[ok] 三步数据修复已全部落库\n";
} else {
    $repairPaidOrders($db, false);
    $repairStaleLocks($db, false);
    $migrateManualSchedules($db, false);
    echo "\n[只读报告] 确认无误后追加 --apply 执行。\n";
}
