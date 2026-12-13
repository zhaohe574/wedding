<?php
declare(strict_types=1);

/**
 * 定时任务「调度开关」与「运行健康」解耦增量迁移（2026-12-14）。
 *
 * 与 `server/public/install/db/like.sql` 保持同步。
 *
 * 结构升级（幂等，缺失才补）：
 *   - la_dev_crontab 补列：last_run_status / last_success_time /
 *     consecutive_fail_count / next_retry_time / backlog_count
 *
 * 存量安全恢复（仅 --apply 时执行）：将 status = 3 且未删除的历史错误任务
 * 恢复为 status = 1（调度开关重新启用），运行健康标记为「失败」，退避清零，
 * 交由调度器按退避策略自动重试，绝不因历史错误永久停跑。
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261214_crontab_health_fields.php
 *   php server/database/migrations/20261214_crontab_health_fields.php --apply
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
$crontabTable = $prefix . 'dev_crontab';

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

if (!$tableExists($crontabTable)) {
    throw new RuntimeException("表 `{$crontabTable}` 不存在，请先完成基础安装");
}

// ---------------------------------------------------------------------------
// 一、结构升级（缺失才补，幂等）
// ---------------------------------------------------------------------------
echo "== 结构升级 ==\n";
$ensureColumns($crontabTable, [
    'last_run_status' => "ADD COLUMN `last_run_status` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '最近执行结果:0=未运行,1=成功,2=部分失败,3=失败'",
    'last_success_time' => "ADD COLUMN `last_success_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '最近成功执行时间戳'",
    'consecutive_fail_count' => "ADD COLUMN `consecutive_fail_count` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '连续失败次数'",
    'next_retry_time' => "ADD COLUMN `next_retry_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '下次允许重试时间戳(0=按cron正常调度)'",
    'backlog_count' => "ADD COLUMN `backlog_count` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '最近一轮检测到的待处理/失败积压数'",
]);

// ---------------------------------------------------------------------------
// 二、存量安全恢复（仅 --apply 时执行）
// ---------------------------------------------------------------------------
echo "\n== 存量安全恢复 ==\n";
$errorTasks = $db->query("SELECT `id`, `name`, `command` FROM `{$crontabTable}` WHERE `status` = 3 AND `delete_time` IS NULL");
$errorCount = count($errorTasks);

if ($errorCount === 0) {
    echo "无历史错误任务需要恢复\n";
} else {
    $names = array_map(static fn ($row) => (string)($row['command'] ?? $row['name'] ?? ''), $errorTasks);
    if ($apply) {
        $db->execute("UPDATE `{$crontabTable}` SET `status` = 1, `last_run_status` = 3, `consecutive_fail_count` = GREATEST(`consecutive_fail_count`, 1), `next_retry_time` = 0 WHERE `status` = 3 AND `delete_time` IS NULL");
        echo "[已执行] 恢复 {$errorCount} 条历史错误任务：" . implode(', ', $names) . "\n";
    } else {
        echo "[PLAN] 待恢复 {$errorCount} 条历史错误任务：" . implode(', ', $names) . "\n";
    }
}

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
} else {
    echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
}
