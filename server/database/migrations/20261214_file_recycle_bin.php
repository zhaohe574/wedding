<?php
declare(strict_types=1);

/**
 * 素材统一引用保护与 30 天软删回收站（2026-12-14，P0-06）。
 *
 * 与 `server/public/install/db/like.sql` 保持同步。
 *
 * 结构升级（幂等，缺失才补）：
 *   - la_file 补列：recycle_expire_time / deleted_by_admin_id
 *   - la_file 补索引：idx_delete_recycle (delete_time, recycle_expire_time)
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261214_file_recycle_bin.php
 *   php server/database/migrations/20261214_file_recycle_bin.php --apply
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot . DIRECTORY_SEPARATOR);
$app->initialize();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, '迁移失败：' . $error->getMessage() . "\n");
    exit(1);
});

$db = \think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库表前缀不合法');
}

$apply = in_array('--apply', $argv, true);
$fileTable = $prefix . 'file';

if (empty($db->query("SHOW TABLES LIKE '{$fileTable}'"))) {
    throw new RuntimeException("表 `{$fileTable}` 不存在，请先完成基础安装");
}

echo "== 结构升级 ==\n";

// ---------------------------------------------------------------------------
// 一、补列（缺失才补，幂等）
// ---------------------------------------------------------------------------
$columns = [
    'recycle_expire_time' => "ADD COLUMN `recycle_expire_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '回收站保留截止时间戳(0=未进入回收站)' AFTER `delete_time`",
    'deleted_by_admin_id' => "ADD COLUMN `deleted_by_admin_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '软删操作管理员ID' AFTER `recycle_expire_time`",
];
$missing = [];
foreach ($columns as $column => $definition) {
    if (empty($db->query("SHOW COLUMNS FROM `{$fileTable}` LIKE '{$column}'"))) {
        echo "[补列] `{$fileTable}`.{$column}\n";
        $missing[] = $definition;
    } else {
        echo "[已存在] `{$fileTable}`.{$column}\n";
    }
}

if (!empty($missing)) {
    $sql = "ALTER TABLE `{$fileTable}` " . implode(', ', $missing);
    echo $sql . ";\n";
    if ($apply) {
        $db->execute($sql);
        echo "[已执行] `{$fileTable}` 补列完成\n";
    }
}

// ---------------------------------------------------------------------------
// 二、补索引（SHOW INDEX 缺失才补，幂等）
// ---------------------------------------------------------------------------
$indexExists = false;
foreach ($db->query("SHOW INDEX FROM `{$fileTable}`") as $index) {
    if (($index['Key_name'] ?? '') === 'idx_delete_recycle') {
        $indexExists = true;
        break;
    }
}

if ($indexExists) {
    echo "[已存在] `{$fileTable}`.idx_delete_recycle\n";
} else {
    $indexSql = "ALTER TABLE `{$fileTable}` ADD KEY `idx_delete_recycle` (`delete_time`, `recycle_expire_time`)";
    echo $indexSql . ";\n";
    if ($apply) {
        $db->execute($indexSql);
        echo "[已执行] `{$fileTable}` 索引补建完成\n";
    }
}

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
} else {
    echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
}
