<?php
declare(strict_types=1);

/**
 * 补齐 la_service_package 的「包含婚礼管家 / 婚礼督导」标记。
 *
 * 背景：套餐需要声明自身是否包含婚礼管家、婚礼督导，供后台与小程序展示与筛选。
 *
 * 用法：
 *   php database/migrations/20261203_service_package_include_roles.php           # 只预览
 *   php database/migrations/20261203_service_package_include_roles.php --apply   # 落库
 *
 * 幂等：两列都存在时直接跳过；只缺其中一列时只补该列。回滚：
 *   ALTER TABLE la_service_package DROP COLUMN include_director, DROP COLUMN include_butler;
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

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
$table = $prefix . 'service_package';

$existing = array_column($db->query("SHOW COLUMNS FROM `{$table}`"), 'Field');
$missing = array_values(array_diff(['include_butler', 'include_director'], $existing));

if (!$missing) {
    echo "[skip] {$table} 的婚礼管家/婚礼督导包含标记字段已存在，无需变更\n";
    exit(0);
}

$sqls = [];
if (in_array('include_butler', $missing, true)) {
    $sqls[] = "ALTER TABLE `{$table}` ADD COLUMN `include_butler` tinyint(1) unsigned "
        . "NOT NULL DEFAULT 0 COMMENT '套餐是否包含婚礼管家(0否1是)' "
        . "AFTER `is_recommend`";
}
if (in_array('include_director', $missing, true)) {
    $sqls[] = "ALTER TABLE `{$table}` ADD COLUMN `include_director` tinyint(1) unsigned "
        . "NOT NULL DEFAULT 0 COMMENT '套餐是否包含婚礼督导(0否1是)' "
        . "AFTER `include_butler`";
}

foreach ($sqls as $sql) {
    echo "待执行：\n  {$sql}\n";
}

if (!$apply) {
    echo "\n（预览模式，未落库。确认无误后加 --apply 执行）\n";
    exit(0);
}

foreach ($sqls as $sql) {
    $db->execute($sql);
}

$after = array_column($db->query("SHOW COLUMNS FROM `{$table}`"), 'Field');
$still = array_values(array_diff(['include_butler', 'include_director'], $after));
if ($still) {
    throw new RuntimeException('变更后仍缺少字段：' . implode(', ', $still));
}

echo "\n[ok] {$table} 婚礼管家/婚礼督导包含标记字段已补齐\n";
