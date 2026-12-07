<?php
declare(strict_types=1);

/**
 * 批次1：人员独立置顶字段 + 推荐排序后台权限点。
 *
 * 增量内容：
 *   1. la_staff 增加 is_top（是否置顶）与 top_sort（置顶排序权重）。
 *   2. 增加 idx_staff_top_sort（is_top, top_sort）联合索引。
 *   3. 幂等登记 system_menu 中人员菜单下的 A 型操作权限点。
 *
 * 默认 dry-run，只输出 SQL 计划；加 --apply 才实际执行 DDL/DML。
 *
 * 用法：
 *   php server/database/migrations/20261207_staff_top_and_rank_permissions.php
 *   php server/database/migrations/20261207_staff_top_and_rank_permissions.php --apply
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
$app->initialize();

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, '迁移失败：' . $e->getMessage() . "\n");
    exit(1);
});

$db = think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库前缀不合法');
}

$apply = in_array('--apply', $argv, true);
$staffTable = $prefix . 'staff';
$menuTable = $prefix . 'system_menu';

echo $apply ? "[APPLY] 开始执行迁移\n" : "[DRY-RUN] 仅预检，不修改数据库\n";
echo "----------------------------------------\n";

// ---- 1. la_staff 置顶字段 ----
$staffColumns = array_column($db->query("SHOW COLUMNS FROM `{$staffTable}`"), 'Field');

$columnSqlList = [];
if (!in_array('is_top', $staffColumns, true)) {
    $columnSqlList['is_top'] = "ALTER TABLE `{$staffTable}` ADD COLUMN `is_top` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '是否置顶：0=否，1=是' AFTER `is_recommend`";
}
if (!in_array('top_sort', $staffColumns, true)) {
    $columnSqlList['top_sort'] = "ALTER TABLE `{$staffTable}` ADD COLUMN `top_sort` int(10) unsigned NOT NULL DEFAULT 0 COMMENT '置顶排序权重（越大越靠前）' AFTER `is_top`";
}

if (empty($columnSqlList)) {
    echo "[SKIP] {$staffTable} 已包含 is_top / top_sort 列\n";
}
foreach ($columnSqlList as $columnName => $sql) {
    echo ($apply ? '[APPLY] ' : '[DRY-RUN] 待执行：') . "ALTER TABLE `{$staffTable}` ADD COLUMN `{$columnName}`\n";
    if ($apply) {
        $db->execute($sql);
    } else {
        echo $sql . ";\n";
    }
}

// ---- 2. idx_staff_top_sort 索引 ----
$indexRows = $db->query("SHOW INDEX FROM `{$staffTable}` WHERE Key_name = 'idx_staff_top_sort'");
if (!empty($indexRows)) {
    echo "[SKIP] {$staffTable} 已有索引 idx_staff_top_sort\n";
} else {
    $sql = "ALTER TABLE `{$staffTable}` ADD INDEX `idx_staff_top_sort` (`is_top`, `top_sort`)";
    echo ($apply ? '[APPLY] ' : '[DRY-RUN] 待执行：') . "ALTER TABLE `{$staffTable}` ADD INDEX idx_staff_top_sort\n";
    if ($apply) {
        $db->execute($sql);
    } else {
        echo $sql . ";\n";
    }
}

// ---- 3. 幂等登记 A 型操作权限点 ----
echo "----------------------------------------\n";

$hasPerm = static function (string $perms) use ($db, $menuTable): bool {
    return (int)$db->table($menuTable)->where('perms', $perms)->count() > 0;
};

$insertPermission = static function (int $pid, string $name, string $perms) use ($apply, $db, $menuTable, $hasPerm): void {
    if ($pid <= 0) {
        echo "  [跳过] {$perms}：上级菜单尚未同步（先执行 admin_menu:sync 后重跑本脚本）\n";
        return;
    }
    if ($hasPerm($perms)) {
        echo "  [已存在] {$perms}\n";
        return;
    }
    if (!$apply) {
        echo "  [DRY-RUN] 待插入权限：{$name}（{$perms}，pid={$pid}）\n";
        return;
    }
    $now = time();
    $db->table($menuTable)->insert([
        'pid' => $pid,
        'type' => 'A',
        'name' => $name,
        'perms' => $perms,
        'create_time' => $now,
        'update_time' => $now,
    ]);
    echo "  [新增] {$name}（{$perms}）\n";
};

$staffMenuId = (int)($db->table($menuTable)->where('perms', 'ops.staff/lists')->where('type', 'C')->min('id') ?? 0);

echo "A 型权限点登记：\n";
$insertPermission($staffMenuId, '置顶人员', 'ops.staff/changeTop');
$insertPermission($staffMenuId, '推荐人员', 'ops.staff/changeRecommend');
$insertPermission($staffMenuId, '查看推荐排序配置', 'ops.staff/rankConfig');
$insertPermission($staffMenuId, '保存推荐排序配置', 'ops.staff/saveRankConfig');
$insertPermission($staffMenuId, '预览推荐排序榜单', 'ops.staff/rankPreview');

echo "----------------------------------------\n";
echo $apply ? "执行完成。\n" : "预检完成（未修改数据库，传入 --apply 执行）。\n";
