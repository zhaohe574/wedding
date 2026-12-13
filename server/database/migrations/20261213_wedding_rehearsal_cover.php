<?php
declare(strict_types=1);

/**
 * 听觉彩排封面图增量迁移（2026-12-13）。
 *
 * 结构升级（幂等，缺失才补）：
 *   - la_order_wedding_workspace 补列：rehearsal_cover_url
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261213_wedding_rehearsal_cover.php
 *   php server/database/migrations/20261213_wedding_rehearsal_cover.php --apply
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
$workspaceTable = $prefix . 'order_wedding_workspace';

$tableExists = static function (string $table) use ($db): bool {
    return !empty($db->query("SHOW TABLES LIKE '{$table}'"));
};

$ensureColumns = static function (string $table, array $definitions) use ($db, $apply): void {
    if (empty($db->query("SHOW TABLES LIKE '{$table}'"))) {
        echo "[跳过] 表 `{$table}` 不存在\n";
        return;
    }

    $missing = [];
    foreach ($definitions as $column => $definition) {
        $exists = $db->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if (empty($exists)) {
            echo "[补列] `{$table}`.{$column}\n";
            $missing[] = $definition;
        } else {
            echo "[已存在] `{$table}`.{$column}\n";
        }
    }

    if (empty($missing)) {
        return;
    }

    $sql = "ALTER TABLE `{$table}` " . implode(', ', $missing);
    echo $sql . ";\n";
    if ($apply) {
        $db->execute($sql);
        echo "[已执行] `{$table}` 结构升级完成\n";
    }
};

if (!$tableExists($workspaceTable)) {
    throw new RuntimeException("表 `{$workspaceTable}` 不存在，请先完成基础安装");
}

// ---------------------------------------------------------------------------
// 一、结构升级（缺失才补，幂等）
// ---------------------------------------------------------------------------
echo "== 结构升级 ==\n";
$ensureColumns($workspaceTable, [
    'rehearsal_cover_url' => "ADD COLUMN `rehearsal_cover_url` varchar(500) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '听觉彩排封面图URL' AFTER `bride_parents`",
]);

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
} else {
    echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
}
