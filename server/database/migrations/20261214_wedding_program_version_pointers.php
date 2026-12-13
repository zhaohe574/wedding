<?php
declare(strict_types=1);

/**
 * 婚礼流程四版本语义分离增量迁移（2026-12-14，P0-05）。
 *
 * 结构升级（幂等，缺失才补）：
 *   - la_order_wedding_workspace 补列：
 *       published_version：最近已发布给新人的仪式版本号（0=未发布）
 *       live_version：婚礼现场指定执行版本号（0=未指定）
 *
 * 存量安全回填（仅 --apply 落库，Dry Run 仅打印 [PLAN] 条数）：
 *   1) confirmed_version > 0 的行：published_version = GREATEST(published_version, confirmed_version)、
 *      live_version = IF(live_version = 0, confirmed_version, live_version)；
 *   2) ceremony_status = 'published' 且 published_version = 0 的行：按该 workspace_id 在
 *      order_ceremony_program 中最大 version_no 回填 published_version。
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261214_wedding_program_version_pointers.php
 *   php server/database/migrations/20261214_wedding_program_version_pointers.php --apply
 *
 * 注意：Batch 6 统一全量同步婚礼 9 表入 like.sql 时一并包含本迁移字段。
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
$programTable = $prefix . 'order_ceremony_program';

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
    'published_version' => "ADD COLUMN `published_version` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '最近已发布给新人的仪式版本号(0=未发布)' AFTER `ceremony_status`",
    'live_version' => "ADD COLUMN `live_version` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '婚礼现场指定执行版本号(0=未指定)' AFTER `confirmed_version`",
]);

// ---------------------------------------------------------------------------
// 二、存量安全回填（仅 --apply 落库；Dry Run 仅打印 [PLAN] 条数）
// ---------------------------------------------------------------------------
echo "\n== 存量回填 ==\n";

$planConfirmed = (int)$db->table($workspaceTable)->where('confirmed_version', '>', 0)->count();
$planPublished = (int)$db->table($workspaceTable)
    ->where('ceremony_status', 'published')
    ->where('confirmed_version', 0)
    ->count();

echo "[PLAN] confirmed_version > 0 待回填：{$planConfirmed} 行\n";
echo "[PLAN] ceremony_status = published 且 published_version = 0 待回填：{$planPublished} 行\n";

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
    exit(0);
}

// 1) confirmed_version > 0 的行
$executedConfirmed = 0;
$confirmedRows = $db->table($workspaceTable)->where('confirmed_version', '>', 0)->select();
foreach ($confirmedRows as $row) {
    $id = (int)$row['id'];
    $cv = (int)($row['confirmed_version'] ?? 0);
    $pv = (int)($row['published_version'] ?? 0);
    $lv = (int)($row['live_version'] ?? 0);
    $newPv = max($pv, $cv);
    $newLv = $lv === 0 ? $cv : $lv;
    if ($newPv !== $pv || $newLv !== $lv) {
        $db->table($workspaceTable)->where('id', $id)->update([
            'published_version' => $newPv,
            'live_version' => $newLv,
        ]);
    }
    $executedConfirmed++;
}
echo "[已执行] confirmed_version > 0 回填 {$executedConfirmed} 行\n";

// 2) ceremony_status = 'published' 且 published_version = 0 的行
$executedPublished = 0;
if ($tableExists($programTable)) {
    $publishedRows = $db->table($workspaceTable)
        ->where('ceremony_status', 'published')
        ->where('published_version', 0)
        ->select();
    foreach ($publishedRows as $row) {
        $wsId = (int)$row['id'];
        $maxVer = (int)($db->table($programTable)->where('workspace_id', $wsId)->max('version_no') ?: 0);
        if ($maxVer > 0) {
            $db->table($workspaceTable)->where('id', $wsId)->update([
                'published_version' => $maxVer,
            ]);
            $executedPublished++;
        }
    }
}
echo "[已执行] ceremony_status = published 回填 published_version {$executedPublished} 行\n";

echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
