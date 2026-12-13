<?php
declare(strict_types=1);

/**
 * 备婚多日时间轴与男 / 女方归属增量迁移（2026-12-10）。
 *
 * 一、结构升级（幂等，缺失才补）：
 *   - la_order_day_timeline 补列：day_offset / party_side
 *   - la_order_day_timeline 补索引：idx_workspace_schedule
 *   - la_order_material_prop 补列：owner_side / bring_stage / timeline_node_id
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261210_wedding_prep_multiday_sides.php
 *   php server/database/migrations/20261210_wedding_prep_multiday_sides.php --apply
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
$timelineTable = $prefix . 'order_day_timeline';
$materialTable = $prefix . 'order_material_prop';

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

$ensureIndex = static function (string $table, string $indexName, string $definition) use ($db, $apply): void {
    if (empty($db->query("SHOW TABLES LIKE '{$table}'"))) {
        echo "[跳过] 表 `{$table}` 不存在\n";
        return;
    }

    $exists = $db->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$indexName}'");
    if (!empty($exists)) {
        echo "[已存在] 索引 `{$table}`.{$indexName}\n";
        return;
    }

    $sql = "ALTER TABLE `{$table}` ADD KEY `{$indexName}` {$definition}";
    echo $sql . ";\n";
    if ($apply) {
        $db->execute($sql);
        echo "[已执行] 索引 `{$table}`.{$indexName} 创建完成\n";
    }
};

if (!$tableExists($timelineTable)) {
    throw new RuntimeException("表 `{$timelineTable}` 不存在，请先完成基础安装");
}

// ---------------------------------------------------------------------------
// 一、结构升级（缺失才补，幂等）
// ---------------------------------------------------------------------------
echo "== 结构升级 ==\n";
$ensureColumns($timelineTable, [
    'day_offset' => "ADD COLUMN `day_offset` smallint(6) NOT NULL DEFAULT '0' COMMENT '相对婚期天数偏移:0=婚礼当天,-1=婚前一天,1=婚后次日' AFTER `module_key`",
    'party_side' => "ADD COLUMN `party_side` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'both' COMMENT '归属方:both=双方共同,groom=男方,bride=女方' AFTER `day_offset`",
]);
$ensureIndex($timelineTable, 'idx_workspace_schedule', '(`workspace_id`, `day_offset`, `effective_time`, `sort`)');

if (!$tableExists($materialTable)) {
    throw new RuntimeException("表 `{$materialTable}` 不存在，请先完成基础安装");
}
$ensureColumns($materialTable, [
    'owner_side' => "ADD COLUMN `owner_side` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'both' COMMENT '筹备归属方:both=共同备,groom=男方备,bride=女方备' AFTER `source_party`",
    'bring_stage' => "ADD COLUMN `bring_stage` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'wedding_day' COMMENT '携带时机:pre_hotel=婚前送酒店,wedding_day=当天随身带' AFTER `owner_side`",
    'timeline_node_id' => "ADD COLUMN `timeline_node_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '关联时间轴节点ID(0=未关联)' AFTER `bring_stage`",
]);

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
} else {
    echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
}
