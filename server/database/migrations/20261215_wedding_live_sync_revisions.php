<?php
declare(strict_types=1);

/**
 * 婚礼现场单调修订号增量迁移（2026-12-15，P1-08）。
 *
 * 结构升级（幂等，缺失才补）：
 *   - la_order_wedding_workspace 补列：
 *       program_rev：仪式执行方案单调修订号（推进 / 发布 / 定稿 / 换曲等）
 *       timeline_rev：全天时间轴单调修订号（增 / 改 / 删 / 顺延 / 归零 / 打卡）
 *       props_rev：物资道具单调修订号（增 / 改 / 删 / 交接）
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261215_wedding_live_sync_revisions.php
 *   php server/database/migrations/20261215_wedding_live_sync_revisions.php --apply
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

if (empty($db->query("SHOW TABLES LIKE '{$workspaceTable}'"))) {
    throw new RuntimeException("表 `{$workspaceTable}` 不存在，请先完成基础安装");
}

// ---------------------------------------------------------------------------
// 结构升级（缺失才补，幂等）
// ---------------------------------------------------------------------------
echo "== 结构升级 ==\n";
$ensureColumns($workspaceTable, [
    'program_rev' => "ADD COLUMN `program_rev` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '仪式执行方案单调修订号' AFTER `live_version`",
    'timeline_rev' => "ADD COLUMN `timeline_rev` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '全天时间轴单调修订号' AFTER `program_rev`",
    'props_rev' => "ADD COLUMN `props_rev` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '物资道具单调修订号' AFTER `timeline_rev`",
]);

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
    exit(0);
}

echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
