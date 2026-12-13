<?php
declare(strict_types=1);

/**
 * 增量迁移：订单婚礼增派协同人员索引表 order_wedding_collaborator（P2-15）。
 *
 * 与 like.sql、migrations_manifest.php 保持同步：
 *   - 表结构、列类型、主键、唯一索引、普通索引与 server/public/install/db/like.sql
 *     中的 la_order_wedding_collaborator 100% 对齐；
 *   - 本文件已登记于 server/database/migrations_manifest.php（第 58 条，in_baseline=true）。
 *
 * 作用：替代查询服务人员可访问订单时 `extra_collaborators_json LIKE '%"staff_id":N%'`
 * 的全表 JSON 扫描，改用 (staff_id, order_id) 索引快路径。
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261215_order_wedding_collaborator.php
 *   php server/database/migrations/20261215_order_wedding_collaborator.php --apply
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
$collaboratorTable = $prefix . 'order_wedding_collaborator';

$ddl = <<<SQL
CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_collaborator` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '婚礼协同主舱ID',
  `order_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '订单ID',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '增派协同人员ID',
  `role` varchar(20) NOT NULL DEFAULT 'mc' COMMENT '协同角色 mc|butler|director',
  `create_time` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ws_staff_role` (`workspace_id`, `staff_id`, `role`),
  KEY `idx_staff_order` (`staff_id`, `order_id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='订单婚礼增派协同人员索引表'
SQL;

$collaboratorTableExists = !empty($db->query("SHOW TABLES LIKE '{$collaboratorTable}'"));

// ---------------------------------------------------------------------------
// 存量数据幂等回填（从主舱 extra_collaborators_json 提取合法增派成员）
// ---------------------------------------------------------------------------
$backfillRows = [];
if (empty($db->query("SHOW TABLES LIKE '{$workspaceTable}'"))) {
    echo "[跳过] 表 `{$workspaceTable}` 不存在，无法回填\n";
} else {
    $workspaceRows = $db->query(
        "SELECT `id`, `order_id`, `extra_collaborators_json` FROM `{$workspaceTable}` WHERE `delete_time` IS NULL AND `extra_collaborators_json` <> ''"
    );
    $now = time();
    $seen = [];
    foreach ($workspaceRows as $row) {
        $workspaceId = (int)($row['id'] ?? 0);
        $orderId = (int)($row['order_id'] ?? 0);
        if ($workspaceId <= 0 || $orderId <= 0) {
            continue;
        }
        $decoded = json_decode((string)($row['extra_collaborators_json'] ?? ''), true);
        if (!is_array($decoded)) {
            continue;
        }
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $staffId = (int)($item['staff_id'] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $role = (string)($item['role'] ?? 'mc');
            if (!in_array($role, ['mc', 'butler', 'director'], true)) {
                $role = 'mc';
            }
            $key = $workspaceId . ':' . $staffId . ':' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $backfillRows[] = [$workspaceId, $orderId, $staffId, $role, $now, $now];
        }
    }
}

$backfillCount = count($backfillRows);

echo $collaboratorTableExists
    ? "[已存在] 表 `{$collaboratorTable}`\n"
    : "[建表] `{$collaboratorTable}`（" . ($apply ? '执行' : '待建') . "）\n";
echo "待回填协同人员索引行数：{$backfillCount}\n";

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
    exit(0);
}

if (!$collaboratorTableExists) {
    $db->execute($ddl);
    echo "[已执行] 建表 `{$collaboratorTable}` 完成\n";
}

if ($backfillCount > 0) {
    foreach ($backfillRows as $row) {
        $db->execute(
            "INSERT IGNORE INTO `{$collaboratorTable}` (`workspace_id`, `order_id`, `staff_id`, `role`, `create_time`, `update_time`) VALUES (?, ?, ?, ?, ?, ?)",
            $row
        );
    }
    echo "[已执行] 幂等回填 {$backfillCount} 条协同人员索引\n";
}

echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
