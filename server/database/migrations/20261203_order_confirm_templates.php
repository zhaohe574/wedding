<?php
declare(strict_types=1);

/**
 * 顾客接单通知模板配置迁移（2026-12-03）：
 * 1. 服务号：新增/启用顾客侧 order_confirm 场景，绑定已获批模板「接单成功通知」
 *    （zRgTnFCTLiXN54GNSYTqaU9b_aTywGmL34ROId_qN_4），解决接单复用「订单生成成功通知」无法区分状态的问题。
 * 2. 小程序订阅消息：为 order_update 场景绑定个人模板库已添加的「订单进度通知」
 *    （knsOu3y5Lja50IqPNZDnx4prZ1pPksVrQ_ZnOMuaBRI）及准确字段映射。
 *
 * 默认只读预览；确认无误后追加 --apply 落库：
 *   php server/database/migrations/20261203_order_confirm_templates.php
 *   php server/database/migrations/20261203_order_confirm_templates.php --apply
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

echo "=== 顾客接单通知模板配置迁移（2026-12-03） ===\n";
echo '运行模式: ' . ($apply ? '真实应用 (--apply)' : '只读预检 (Dry Run)') . "\n\n";

// 1. 服务号模板：order_confirm (user) -> 接单成功通知
$oaTable = $prefix . 'wechat_oa_notification_template';
$oaConfig = [
    'scene' => 'order_confirm',
    'audience' => 'user',
    'template_id' => 'zRgTnFCTLiXN54GNSYTqaU9b_aTywGmL34ROId_qN_4',
    'data_mapping' => json_encode([
        'character_string1' => 'order_sn',
        'time2' => 'confirm_time',
    ], JSON_UNESCAPED_UNICODE),
    'page_path' => 'packages/pkg-order/pages/detail/detail',
    'status' => 1,
    'sort' => 98,
    'remark' => '接单成功通知（服务人员接单确认后通知顾客去支付）',
];

$oaExisting = $db->table($oaTable)
    ->where('scene', $oaConfig['scene'])
    ->where('audience', $oaConfig['audience'])
    ->find();

if ($oaExisting) {
    echo "[OA UPDATE] scene=order_confirm(user) id={$oaExisting['id']} -> {$oaConfig['template_id']}\n";
    if ($apply) {
        $db->table($oaTable)->where('id', (int) $oaExisting['id'])->update($oaConfig + ['update_time' => $now]);
    }
} else {
    echo "[OA INSERT] scene=order_confirm(user) -> {$oaConfig['template_id']}\n";
    if ($apply) {
        $db->table($oaTable)->insert($oaConfig + ['create_time' => $now, 'update_time' => $now]);
    }
}

// 2. 小程序订阅消息模板：order_update -> 订单进度通知
$mnpTable = $prefix . 'wechat_mnp_notification_template';
$mnpConfig = [
    'scene' => 'order_update',
    'title' => '订单进度通知',
    'template_id' => 'knsOu3y5Lja50IqPNZDnx4prZ1pPksVrQ_ZnOMuaBRI',
    'data_mapping' => json_encode([
        'character_string1' => 'order_sn',
        'thing2' => 'status_text',
        'thing8' => 'package_name',
        'time5' => 'service_date',
        'thing4' => 'remark_text',
    ], JSON_UNESCAPED_UNICODE),
    'page_path' => 'packages/pkg-order/pages/detail/detail',
    'status' => 1,
    'sort' => 100,
    'remark' => '订单进度通知（服务人员接单确认/待支付等节点推送至微信服务通知）',
];

$mnpExisting = $db->table($mnpTable)->where('scene', $mnpConfig['scene'])->find();
if ($mnpExisting) {
    echo "[MNP UPDATE] scene=order_update id={$mnpExisting['id']} -> {$mnpConfig['template_id']}\n";
    if ($apply) {
        $db->table($mnpTable)->where('id', (int) $mnpExisting['id'])->update($mnpConfig + ['update_time' => $now]);
    }
} else {
    echo "[MNP INSERT] scene=order_update -> {$mnpConfig['template_id']}\n";
    if ($apply) {
        $db->table($mnpTable)->insert($mnpConfig + ['create_time' => $now, 'update_time' => $now]);
    }
}

if (!$apply) {
    echo "\n[DRY RUN] 未修改数据库；确认无误后追加 --apply 执行更新。\n";
} else {
    echo "\n=== 模板配置更新完成！ ===\n";
}
