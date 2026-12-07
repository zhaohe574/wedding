<?php
declare(strict_types=1);

/**
 * 批次1：服务人员官方头衔标签 + 服务团队标签。
 *
 * 增量内容：
 *   1. 新建 la_staff_badge（官方头衔标签，后台可配置）与 la_staff_badge_relation（人员-头衔关联）。
 *   2. la_staff_team 增加 short_name（对外简称/厂牌名）与 show_badge（前端是否展示团队标签）。
 *   3. 幂等登记 system_menu 中的 A 型操作权限点（C 型菜单由 admin_menu:sync 管理）。
 *
 * 默认 dry-run，只输出 SQL 计划；加 --apply 才实际执行 DDL/DML。
 *
 * 用法：
 *   php server/database/migrations/20261207_staff_admin_badges_and_team_badge.php
 *   php server/database/migrations/20261207_staff_admin_badges_and_team_badge.php --apply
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
$badgeTable = $prefix . 'staff_badge';
$relationTable = $prefix . 'staff_badge_relation';
$teamTable = $prefix . 'staff_team';
$menuTable = $prefix . 'system_menu';

$existingTables = array_map(
    static fn (array $row): string => (string)array_values($row)[0],
    $db->query('SHOW TABLES')
);

echo $apply ? "[APPLY] 开始执行迁移\n" : "[DRY-RUN] 仅预检，不修改数据库\n";
echo "----------------------------------------\n";

// ---- 1. la_staff_badge ----
$badgeTableSql = <<<SQL
CREATE TABLE `{$badgeTable}` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `name` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '头衔标签名称',
  `style_key` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'obsidian_gold' COMMENT '内置视觉风格编码',
  `icon_key` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '内置图标编码',
  `category_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '适用服务分类ID(0=全部分类通用)',
  `is_filterable` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '小程序列表快捷筛选露出:0=否,1=是',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '权重排序(越大越靠前)',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '状态:0=停用,1=启用',
  `remark` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '内部说明',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_status_sort` (`status`,`sort`),
  KEY `idx_category_status` (`category_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='服务人员官方头衔标签表'
SQL;

if (in_array($badgeTable, $existingTables, true)) {
    echo "[SKIP] {$badgeTable} 已存在\n";
} else {
    echo ($apply ? '[APPLY] ' : '[DRY-RUN] 待执行：') . "CREATE TABLE `{$badgeTable}`\n";
    if ($apply) {
        $db->execute($badgeTableSql);
    } else {
        echo $badgeTableSql . ";\n";
    }
}

// ---- 2. la_staff_badge_relation ----
$relationTableSql = <<<SQL
CREATE TABLE `{$relationTable}` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '服务人员ID',
  `badge_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '头衔标签ID',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_staff_badge` (`staff_id`,`badge_id`),
  KEY `idx_badge_id` (`badge_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='服务人员与官方头衔关联表'
SQL;

if (in_array($relationTable, $existingTables, true)) {
    echo "[SKIP] {$relationTable} 已存在\n";
} else {
    echo ($apply ? '[APPLY] ' : '[DRY-RUN] 待执行：') . "CREATE TABLE `{$relationTable}`\n";
    if ($apply) {
        $db->execute($relationTableSql);
    } else {
        echo $relationTableSql . ";\n";
    }
}

// ---- 3. la_staff_team 扩展列 ----
if (!in_array($teamTable, $existingTables, true)) {
    echo "[WARN] {$teamTable} 不存在，跳过 short_name / show_badge 列扩展\n";
} else {
    $teamColumns = [];
    foreach ($db->query("SHOW COLUMNS FROM `{$teamTable}`") as $column) {
        $teamColumns[] = (string)($column['Field'] ?? '');
    }

    $teamColumnSqlList = [];
    if (!in_array('short_name', $teamColumns, true)) {
        $teamColumnSqlList['short_name'] = "ALTER TABLE `{$teamTable}` ADD COLUMN `short_name` varchar(32) NOT NULL DEFAULT '' COMMENT '对外简称/厂牌名' AFTER `name`";
    }
    if (!in_array('show_badge', $teamColumns, true)) {
        $teamColumnSqlList['show_badge'] = "ALTER TABLE `{$teamTable}` ADD COLUMN `show_badge` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '前端展示团队标签:0=隐藏,1=显示' AFTER `status`";
    }

    if (empty($teamColumnSqlList)) {
        echo "[SKIP] {$teamTable} 已包含 short_name / show_badge 列\n";
    }
    foreach ($teamColumnSqlList as $columnName => $sql) {
        echo ($apply ? '[APPLY] ' : '[DRY-RUN] 待执行：') . "ALTER TABLE `{$teamTable}` ADD COLUMN `{$columnName}`\n";
        if ($apply) {
            $db->execute($sql);
        } else {
            echo $sql . ";\n";
        }
    }
}

// ---- 4. 预置官方头衔种子（仅表内无任何行时） ----
$badgeCount = 0;
if (in_array($badgeTable, $existingTables, true) || $apply) {
    $countRow = $db->query("SELECT COUNT(*) AS total FROM `{$badgeTable}`");
    $badgeCount = (int)($countRow[0]['total'] ?? 0);
}

if ($badgeCount > 0) {
    echo "[SKIP] {$badgeTable} 已有 {$badgeCount} 行，不重复预置\n";
} else {
    $seedRows = [
        ['name' => '主理人', 'style_key' => 'obsidian_gold', 'icon_key' => 'crown', 'category_id' => 0, 'is_filterable' => 1, 'sort' => 100, 'status' => 1, 'remark' => '品牌/工作室主理人核心背书'],
        ['name' => '首席', 'style_key' => 'champagne_filled', 'icon_key' => 'star', 'category_id' => 0, 'is_filterable' => 1, 'sort' => 90, 'status' => 1, 'remark' => '旗舰级首席服务人员'],
        ['name' => '资深', 'style_key' => 'champagne_outline', 'icon_key' => 'medal', 'category_id' => 0, 'is_filterable' => 0, 'sort' => 80, 'status' => 1, 'remark' => '资深经验认证'],
        ['name' => '官方严选', 'style_key' => 'jade_seal', 'icon_key' => 'shield', 'category_id' => 0, 'is_filterable' => 1, 'sort' => 70, 'status' => 1, 'remark' => '平台严选品质认证'],
        ['name' => '人气TOP', 'style_key' => 'cinnabar_warm', 'icon_key' => 'fire', 'category_id' => 0, 'is_filterable' => 0, 'sort' => 60, 'status' => 1, 'remark' => '高热度口碑推荐'],
        ['name' => '新锐', 'style_key' => 'ivory_minimal', 'icon_key' => '', 'category_id' => 0, 'is_filterable' => 0, 'sort' => 50, 'status' => 1, 'remark' => '潜力新锐婚礼人'],
    ];
    echo ($apply ? '[APPLY] ' : '[DRY-RUN] ') . 'INSERT ' . count($seedRows) . " 条官方头衔种子\n";
    if ($apply) {
        $now = time();
        foreach ($seedRows as &$seedRow) {
            $seedRow['create_time'] = $now;
            $seedRow['update_time'] = $now;
        }
        unset($seedRow);
        $db->table($badgeTable)->insertAll($seedRows);
    }
}

// ---- 5. 幂等登记 A 型操作权限点 ----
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
$badgeMenuId = (int)($db->table($menuTable)->where('perms', 'ops.staffBadge/lists')->where('type', 'C')->min('id') ?? 0);

echo "A 型权限点登记：\n";
$insertPermission($staffMenuId, '批量设置官方头衔', 'ops.staff/batchAssignBadges');

if ($badgeMenuId <= 0) {
    echo "  [跳过] ops.staffBadge/*：C 型菜单 ops.staffBadge/lists 尚未同步（admin_menu:sync 后重跑即可补齐）\n";
} else {
    $insertPermission($badgeMenuId, '官方头衔详情', 'ops.staffBadge/detail');
    $insertPermission($badgeMenuId, '新增官方头衔', 'ops.staffBadge/add');
    $insertPermission($badgeMenuId, '编辑官方头衔', 'ops.staffBadge/edit');
    $insertPermission($badgeMenuId, '删除官方头衔', 'ops.staffBadge/delete');
    $insertPermission($badgeMenuId, '启停官方头衔', 'ops.staffBadge/changeStatus');
    $insertPermission($badgeMenuId, '全部官方头衔选项', 'ops.staffBadge/all');
    $insertPermission($badgeMenuId, '官方头衔预设样式选项', 'ops.staffBadge/styleOptions');
}

echo "----------------------------------------\n";
echo $apply ? "执行完成。\n" : "预检完成（未修改数据库，传入 --apply 执行）。\n";
