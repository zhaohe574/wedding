<?php
declare(strict_types=1);

/**
 * 补齐 la_service_addon 的「是否推荐」标记。
 *
 * 背景：附加服务需要与服务套餐同口径声明是否推荐，供后台与小程序置顶展示。
 *
 * 用法：
 *   php database/migrations/20261207_service_addon_is_recommend.php           # 只预览
 *   php database/migrations/20261207_service_addon_is_recommend.php --apply   # 落库
 *
 * 幂等：字段已存在时直接跳过。回滚：
 *   ALTER TABLE la_service_addon DROP COLUMN is_recommend;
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
$table = $prefix . 'service_addon';

$existing = array_column($db->query("SHOW COLUMNS FROM `{$table}`"), 'Field');
if (in_array('is_recommend', $existing, true)) {
    echo "[skip] {$table} 的推荐标记字段已存在，无需变更\n";
    exit(0);
}

$sql = "ALTER TABLE `{$table}` ADD COLUMN `is_recommend` tinyint(1) unsigned "
    . "NOT NULL DEFAULT 0 COMMENT '是否推荐：0=否，1=是' "
    . "AFTER `is_show`";

echo "待执行：\n  {$sql}\n";

if (!$apply) {
    echo "\n（预览模式，未落库。确认无误后加 --apply 执行）\n";
    exit(0);
}

$db->execute($sql);

$after = array_column($db->query("SHOW COLUMNS FROM `{$table}`"), 'Field');
if (!in_array('is_recommend', $after, true)) {
    throw new RuntimeException('变更后仍缺少字段：is_recommend');
}

echo "\n[ok] {$table} 推荐标记字段已补齐\n";
