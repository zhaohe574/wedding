<?php
declare(strict_types=1);

/**
 * 全场景微信服务号模板 & 小程序订阅消息模板统一整理与绑定迁移（2026-12-03）。
 *
 * 1. 服务号模板（la_wechat_oa_notification_template）：
 *    - 纠偏拆分：order_pay(user) -> 收款成功通知、order_cancel(user) -> 订单取消通知、staff_cancel(staff) -> 订单取消通知；
 *    - 确认启用：order_confirm(user) -> 接单成功通知；
 *    - 恢复启用：staff_internal(staff) -> 复用「工单处理提醒」恢复顾问/后台人员服务号通知；
 *    - 保留其余全部场景与路径规范化（newuniapp 分包路径）。
 * 2. 小程序订阅消息（la_wechat_mnp_notification_template）：
 *    - 绑定全部 6 个精选婚庆原生订阅模板（订单进度 / 档期提醒 / 退款通知 / 售后状态 / 活动通知 / 备婚计划安排）。
 *
 * 默认只读预览；确认无误后追加 --apply 落库：
 *   php server/database/migrations/20261203_notification_scenes_reorg.php
 *   php server/database/migrations/20261203_notification_scenes_reorg.php --apply
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

foreach ($argv as $argument) {
    if (!str_starts_with($argument, '--test-database=')) {
        continue;
    }
    $name = substr($argument, strlen('--test-database='));
    $port = (int) getenv('WEDDING_TEST_MYSQL_PORT');
    if (!preg_match('/^wedding_binding_[0-9]+_[0-9]+$/', $name) || $port <= 0 || $port === 3306) {
        throw new RuntimeException('仅允许独立本机测试数据库');
    }
    $app->config->set([
        'default' => 'mysql',
        'connections' => [
            'mysql' => [
                'type' => 'mysql',
                'hostname' => '127.0.0.1',
                'hostport' => $port,
                'database' => $name,
                'username' => 'root',
                'password' => (string) getenv('WEDDING_TEST_MYSQL_PASSWORD'),
                'charset' => 'utf8mb4',
                'prefix' => 'qa_',
                'debug' => false,
            ],
        ],
    ], 'database');
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
});

$db = think\facade\Db::connect();
$prefix = (string) config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库前缀不合法');
}

$apply = in_array('--apply', $argv, true);
$now = time();

echo "=== 全场景服务号模板 & 小程序订阅消息统一整理迁移（2026-12-03） ===\n";
echo '运行模式: ' . ($apply ? '真实应用 (--apply)' : '只读预检 (Dry Run)') . "\n\n";

$oaTable = $prefix . 'wechat_oa_notification_template';
$oaConfigs = [
    [
        'scene' => 'order_update',
        'audience' => 'user',
        'template_id' => 'H5dTD9xT90-dOXf1GUXIGuOs_ROKUCaqDASOZmR2zt8',
        'data_mapping' => [
            'thing12' => 'staff_name',
            'thing2' => 'package_name',
            'time8' => 'service_date',
            'thing10' => 'hotel_name',
            'amount13' => 'total_amount',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'remark' => '订单生成成功通知（顾客下单/常规订单更新）',
        'status' => 1,
        'sort' => 100,
    ],
    [
        'scene' => 'order_confirm',
        'audience' => 'user',
        'template_id' => 'zRgTnFCTLiXN54GNSYTqaU9b_aTywGmL34ROId_qN_4',
        'data_mapping' => [
            'character_string1' => 'order_sn',
            'time2' => 'confirm_time',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'remark' => '接单成功通知（服务人员接单确认后通知顾客去支付）',
        'status' => 1,
        'sort' => 98,
    ],
    [
        'scene' => 'order_pay',
        'audience' => 'user',
        'template_id' => 'J9T67NXYPSph493Kj15GThADKf8z1IET-7vD8Hz6VhE',
        'data_mapping' => [
            'thing1' => 'title',
            'amount2' => 'pay_amount',
            'time3' => 'pay_time',
            'thing4' => 'store_name',
            'time10' => 'service_date',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'remark' => '收款成功通知（顾客定金/尾款/全款支付成功）',
        'status' => 1,
        'sort' => 96,
    ],
    [
        'scene' => 'order_cancel',
        'audience' => 'user',
        'template_id' => 'R0_nz9FV0E7IMnXeAe9A1bmTNLld6fjlCGVIi3kYZOU',
        'data_mapping' => [
            'character_string6' => 'order_sn',
            'thing1' => 'user_name',
            'time4' => 'service_date',
            'thing5' => 'hotel_name',
            'time3' => 'cancel_time',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'remark' => '订单取消通知（顾客订单取消/超时关闭）',
        'status' => 1,
        'sort' => 94,
    ],
    [
        'scene' => 'staff_order',
        'audience' => 'staff',
        'template_id' => 'zRgTnFCTLiXN54GNSYTqaU9b_aTywGmL34ROId_qN_4',
        'data_mapping' => [
            'character_string1' => 'order_sn',
            'time2' => 'order_time',
        ],
        'page_path' => 'packages/pkg-staff/pages/order-detail/order-detail',
        'remark' => '接单成功通知（服务人员新订单/支付/履约更新）',
        'status' => 1,
        'sort' => 90,
    ],
    [
        'scene' => 'staff_cancel',
        'audience' => 'staff',
        'template_id' => 'R0_nz9FV0E7IMnXeAe9A1bmTNLld6fjlCGVIi3kYZOU',
        'data_mapping' => [
            'character_string6' => 'order_sn',
            'thing1' => 'user_name',
            'time4' => 'service_date',
            'thing5' => 'hotel_name',
            'time3' => 'cancel_time',
        ],
        'page_path' => 'packages/pkg-staff/pages/order-detail/order-detail',
        'remark' => '订单取消通知（服务人员订单取消/协作取消提醒）',
        'status' => 1,
        'sort' => 88,
    ],
    [
        'scene' => 'staff_refund',
        'audience' => 'staff',
        'template_id' => 'ZvVDAtr4cJNdP-SFKotwCQVzX5HPtUns5vTFO6C05nI',
        'data_mapping' => [
            'time1' => 'service_date',
            'thing2' => 'hotel_name',
            'thing4' => 'staff_name',
        ],
        'page_path' => 'packages/pkg-staff/pages/order-detail/order-detail',
        'remark' => '拒单通知（服务人员退款/拒单提醒）',
        'status' => 1,
        'sort' => 85,
    ],
    [
        'scene' => 'staff_internal',
        'audience' => 'staff',
        'template_id' => '2LfkTjUakVHJhvVPvhMvFcTytY2K-6lN3XkjEI_6Fo4',
        'data_mapping' => [
            'character_string2' => 'ticket_sn',
            'thing3' => 'title',
            'time4' => 'service_date',
            'thing5' => 'content',
        ],
        'page_path' => 'pages/message/message',
        'remark' => '工单处理提醒（复用：顾问咨询/流失预警/后台开通等内部通知）',
        'status' => 1,
        'sort' => 30,
    ],
];

echo "--- 1. 微信服务号模板 ---\n";
foreach ($oaConfigs as $cfg) {
    $row = [
        'scene' => $cfg['scene'],
        'audience' => $cfg['audience'],
        'template_id' => $cfg['template_id'],
        'data_mapping' => json_encode($cfg['data_mapping'], JSON_UNESCAPED_UNICODE),
        'page_path' => $cfg['page_path'],
        'status' => $cfg['status'],
        'sort' => $cfg['sort'],
        'remark' => $cfg['remark'],
    ];
    $existing = $db->table($oaTable)
        ->where('scene', $cfg['scene'])
        ->where('audience', $cfg['audience'])
        ->find();
    if ($existing) {
        echo "[OA UPDATE] {$cfg['scene']}({$cfg['audience']}) id={$existing['id']} -> {$cfg['template_id']}\n";
        if ($apply) {
            $db->table($oaTable)->where('id', (int) $existing['id'])->update($row + ['update_time' => $now]);
        }
    } else {
        echo "[OA INSERT] {$cfg['scene']}({$cfg['audience']}) -> {$cfg['template_id']}\n";
        if ($apply) {
            $db->table($oaTable)->insert($row + ['create_time' => $now, 'update_time' => $now]);
        }
    }
}

$mnpTable = $prefix . 'wechat_mnp_notification_template';
$mnpConfigs = [
    [
        'scene' => 'order_update',
        'title' => '订单进度通知',
        'template_id' => 'knsOu3y5Lja50IqPNZDnx4prZ1pPksVrQ_ZnOMuaBRI',
        'data_mapping' => [
            'character_string1' => 'order_sn',
            'thing2' => 'status_text',
            'thing8' => 'package_name',
            'time5' => 'service_date',
            'thing4' => 'remark_text',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'status' => 1,
        'sort' => 100,
        'remark' => '订单进度通知（接单确认/改期变更/停单审核/取消/完成）',
    ],
    [
        'scene' => 'schedule_remind',
        'title' => '档期提醒通知',
        'template_id' => 'rvpP4T6J6iopqiNRXsrzJSdPqTJ4JrYzAW2IOhj80wE',
        'data_mapping' => [
            'thing1' => 'title',
            'thing4' => 'hotel_name',
            'time7' => 'service_date',
            'thing3' => 'remark_text',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'status' => 1,
        'sort' => 95,
        'remark' => '档期提醒通知（服务档期临近提醒 / 候补档期释放通知）',
    ],
    [
        'scene' => 'refund_update',
        'title' => '退款通知',
        'template_id' => 'vaHlbn3sZihn7zC7iefJ_hZWn1eDKdIScVz3mcee1QA',
        'data_mapping' => [
            'character_string1' => 'order_sn',
            'amount2' => 'refund_amount',
            'time3' => 'refund_time',
            'thing4' => 'refund_reason',
            'thing5' => 'user_name',
        ],
        'page_path' => 'packages/pkg-order/pages/detail/detail',
        'status' => 1,
        'sort' => 90,
        'remark' => '退款通知（退款审核通过/完成/驳回/失败进度提醒）',
    ],
    [
        'scene' => 'ticket_update',
        'title' => '售后状态通知',
        'template_id' => 'mT5xynv9g2lJQPLlqMG-qpXNzvq062ny6vXTiSODLgw',
        'data_mapping' => [
            'thing1' => 'ticket_type',
            'phrase2' => 'ticket_status',
            'character_string3' => 'ticket_sn',
            'thing4' => 'remark_text',
        ],
        'page_path' => 'packages/pkg-service/pages/aftersale/ticket-detail',
        'status' => 1,
        'sort' => 85,
        'remark' => '售后状态通知（售后工单受理/待确认/完成/关闭进度提醒）',
    ],
    [
        'scene' => 'activity_update',
        'title' => '活动通知',
        'template_id' => 'gBdAw42Hydy4iW8TkbLy2UiZuv2wOm7pqYreRLogmM0',
        'data_mapping' => [
            'thing3' => 'activity_title',
            'time1' => 'activity_time',
            'thing2' => 'activity_location',
            'thing5' => 'remark_text',
        ],
        'page_path' => 'packages/pkg-user/pages/activity/activity',
        'status' => 1,
        'sort' => 80,
        'remark' => '活动通知（活动报名确认/支付/取消审核状态提醒）',
    ],
    [
        'scene' => 'questionnaire_update',
        'title' => '备婚计划安排通知',
        'template_id' => 'RYSXld3SxTedxbacx4dBYLWkWNaDXY8JxoP7vW4W1hM',
        'data_mapping' => [
            'thing1' => 'remark_text',
            'time2' => 'service_date',
        ],
        'page_path' => 'packages/pkg-service/pages/questionnaire/detail',
        'status' => 1,
        'sort' => 75,
        'remark' => '备婚计划安排通知（新人备婚仪式问卷待填/更新提醒）',
    ],
];

echo "\n--- 2. 微信小程序订阅消息模板 ---\n";
foreach ($mnpConfigs as $cfg) {
    $row = [
        'scene' => $cfg['scene'],
        'title' => $cfg['title'],
        'template_id' => $cfg['template_id'],
        'data_mapping' => json_encode($cfg['data_mapping'], JSON_UNESCAPED_UNICODE),
        'page_path' => $cfg['page_path'],
        'status' => $cfg['status'],
        'sort' => $cfg['sort'],
        'remark' => $cfg['remark'],
    ];
    $existing = $db->table($mnpTable)->where('scene', $cfg['scene'])->find();
    if ($existing) {
        echo "[MNP UPDATE] {$cfg['scene']} id={$existing['id']} -> {$cfg['template_id']} ({$cfg['title']})\n";
        if ($apply) {
            $db->table($mnpTable)->where('id', (int) $existing['id'])->update($row + ['update_time' => $now]);
        }
    } else {
        echo "[MNP INSERT] {$cfg['scene']} -> {$cfg['template_id']} ({$cfg['title']})\n";
        if ($apply) {
            $db->table($mnpTable)->insert($row + ['create_time' => $now, 'update_time' => $now]);
        }
    }
}

if (!$apply) {
    echo "\n[DRY RUN] 未修改数据库；确认无误后追加 --apply 执行更新。\n";
} else {
    echo "\n=== 全场景模板整理迁移完成！ ===\n";
}
