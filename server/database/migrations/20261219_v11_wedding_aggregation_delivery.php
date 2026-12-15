<?php
declare(strict_types=1);

// V11 第三期增量结构：结构化婚礼档案 SSOT、双人分体问卷与隐私授权、双人回执引擎（确认函+仪式终版）、三合一统一任务、多单合并冲突暂缓。
// 严格只增不删、可重复幂等执行；不修改历史问卷版本快照、历史确认函海报和已锁定仪式版本。
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
$app = new \think\App($root . DIRECTORY_SEPARATOR);

$test = getopt('', ['test-database:', 'apply']);
if (array_filter($argv, static fn ($arg) => str_starts_with($arg, '--test-database'))
    || getenv('WEDDING_TEST_MYSQL_PORT') !== false) {
    require_once $root . '/tests/support/TestDbBootstrap.php';
    $database = (string)($test['test-database'] ?? '');
    WeddingTestDbBootstrap::assertSafeDatabaseName($database);
    $port = WeddingTestDbBootstrap::validateTestPort((string)getenv('WEDDING_TEST_MYSQL_PORT'));
    $app->config->set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-cache-' . $database . '/',
    ]]], 'cache');
    $app->config->set(['default' => 'file', 'channels' => ['file' => [
        'type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-log-' . $database . '/',
    ]]], 'log');
    $app->config->set(['default' => 'mysql', 'connections' => ['mysql' => [
        'type' => 'mysql', 'hostname' => '127.0.0.1', 'hostport' => $port, 'database' => $database,
        'username' => 'root', 'password' => (string)getenv('WEDDING_TEST_MYSQL_PASSWORD'),
        'charset' => 'utf8mb4', 'prefix' => 'qa_', 'debug' => false,
    ]]], 'database');
} else {
    $app->initialize();
}

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, '迁移失败：' . $error->getMessage() . PHP_EOL);
    exit(1);
});

$db = \think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) throw new RuntimeException('表前缀不合法');
$apply = in_array('--apply', $argv, true);
$run = static function (string $sql) use ($db, $apply): void {
    echo $sql . PHP_EOL;
    if ($apply) $db->execute($sql);
};

$tableExists = static fn (string $suffix): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
    [$prefix . $suffix]
);
$columnExists = static fn (string $suffix, string $col): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',
    [$prefix . $suffix, $col]
);
$indexExists = static fn (string $suffix, string $idx): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?',
    [$prefix . $suffix, $idx]
);

if (!$tableExists('wedding_profile')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_profile` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL COMMENT '婚礼ID',
  `groom_name` varchar(64) NOT NULL DEFAULT '' COMMENT '新郎婚礼姓名',
  `groom_pinyin` varchar(128) NOT NULL DEFAULT '' COMMENT '新郎姓名注音',
  `bride_name` varchar(64) NOT NULL DEFAULT '' COMMENT '新娘婚礼姓名',
  `bride_pinyin` varchar(128) NOT NULL DEFAULT '' COMMENT '新娘姓名注音',
  `groom_parents` varchar(120) NOT NULL DEFAULT '' COMMENT '男方父母称呼',
  `bride_parents` varchar(120) NOT NULL DEFAULT '' COMMENT '女方父母称呼',
  `venue_name` varchar(150) NOT NULL DEFAULT '' COMMENT '婚宴场地',
  `venue_hall` varchar(100) NOT NULL DEFAULT '' COMMENT '宴会厅',
  `venue_address` varchar(255) NOT NULL DEFAULT '' COMMENT '场地地址',
  `taboo_alerts_json` text COMMENT '婚礼避讳JSON数组',
  `ceremony_notes` text COMMENT '公共礼仪补充',
  `profile_version` int unsigned NOT NULL DEFAULT '1' COMMENT '结构化档案乐观锁版本号',
  `last_updated_by_type` varchar(16) NOT NULL DEFAULT '' COMMENT 'user/staff/admin',
  `last_updated_by_id` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wedding_id` (`wedding_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼共同结构化档案SSOT表'");
}

if (!$tableExists('couple_questionnaire_entry')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}couple_questionnaire_entry` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `task_id` int unsigned NOT NULL COMMENT '问卷任务ID',
  `wedding_id` int unsigned NOT NULL DEFAULT '0' COMMENT '婚礼ID',
  `order_id` int unsigned NOT NULL DEFAULT '0' COMMENT '订单ID',
  `section_key` varchar(24) NOT NULL DEFAULT 'public' COMMENT 'public/groom_private/bride_private',
  `author_user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '填写账号ID',
  `seat_role` varchar(16) NOT NULL DEFAULT 'solo' COMMENT 'groom/bride/solo',
  `is_draft` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1=云草稿,0=已提交',
  `secret_from_partner` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=对伴侣保密(仅本人与获授权人员可见)',
  `authorized_staff_ids_json` text COMMENT '8.8内容本人显式授权可见的服务人员ID数组',
  `answers_json` longtext COMMENT '答案键值JSON',
  `field_versions_json` text COMMENT '公共字段版本号JSON(防并发覆盖)',
  `entry_version` int unsigned NOT NULL DEFAULT '1',
  `submitted_time` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_task_section_user` (`task_id`,`section_key`,`author_user_id`),
  KEY `idx_wedding_section` (`wedding_id`,`section_key`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='双人分体问卷云草稿与隐私回答表'");
}

if (!$tableExists('wedding_document_receipt')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_document_receipt` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL DEFAULT '0' COMMENT '婚礼ID',
  `order_id` int unsigned NOT NULL DEFAULT '0' COMMENT '订单ID',
  `doc_type` varchar(24) NOT NULL COMMENT 'confirm_letter/ceremony_program',
  `doc_id` int unsigned NOT NULL DEFAULT '0' COMMENT '确认函ID或主舱ID',
  `version_no` int unsigned NOT NULL DEFAULT '1' COMMENT '文档版本号',
  `snapshot_hash` varchar(64) NOT NULL DEFAULT '' COMMENT '版本内容快照哈希',
  `seat_role` varchar(16) NOT NULL DEFAULT 'solo' COMMENT 'groom/bride/solo',
  `user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '确认人账号ID',
  `signer_name` varchar(64) NOT NULL DEFAULT '' COMMENT '确认人展示名',
  `receipt_status` varchar(24) NOT NULL DEFAULT 'sent' COMMENT 'sent/external_sent/viewed/confirmed/verbal_confirmed/emergency_execute/superseded',
  `sign_mode` varchar(24) NOT NULL DEFAULT 'online' COMMENT 'online/verbal_staff_log/emergency_staff_log',
  `operator_staff_id` int unsigned NOT NULL DEFAULT '0' COMMENT '口头/应急登记工作人员ID',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '登记说明/变更摘要',
  `viewed_time` int unsigned NOT NULL DEFAULT '0',
  `confirmed_time` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_doc_ver` (`doc_type`,`doc_id`,`version_no`),
  KEY `idx_wedding_doc` (`wedding_id`,`doc_type`),
  KEY `idx_order_doc` (`order_id`,`doc_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='确认函与仪式终版双人分版本回执表'");
}

if (!$tableExists('wedding_task')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_task` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL DEFAULT '0',
  `order_id` int unsigned NOT NULL DEFAULT '0',
  `workspace_id` int unsigned NOT NULL DEFAULT '0',
  `task_group` varchar(24) NOT NULL DEFAULT 'prep' COMMENT 'prep/staff_check/material',
  `source_type` varchar(24) NOT NULL DEFAULT 'manual' COMMENT 'manual/material_item/timeline_node/questionnaire',
  `source_id` int unsigned NOT NULL DEFAULT '0' COMMENT '来源对象ID(如物资ID)',
  `title` varchar(160) NOT NULL DEFAULT '',
  `assignee_role` varchar(16) NOT NULL DEFAULT 'both' COMMENT 'both/groom/bride/staff',
  `assignee_user_id` int unsigned NOT NULL DEFAULT '0',
  `due_date` varchar(20) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'todo' COMMENT 'todo/done',
  `completed_by_type` varchar(16) NOT NULL DEFAULT '',
  `completed_by_id` int unsigned NOT NULL DEFAULT '0',
  `completed_time` int unsigned NOT NULL DEFAULT '0',
  `sort_order` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_wedding_group` (`wedding_id`,`task_group`,`status`),
  KEY `idx_source` (`source_type`,`source_id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼三合一统一任务表(筹备/自检/物资)'");
}

if (!$tableExists('wedding_merge_request')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_merge_request` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `target_wedding_id` int unsigned NOT NULL COMMENT '目标保留婚礼ID',
  `source_wedding_id` int unsigned NOT NULL DEFAULT '0' COMMENT '待并入原婚礼ID',
  `source_order_id` int unsigned NOT NULL DEFAULT '0' COMMENT '待并入订单ID',
  `initiator_user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '发起人账号ID',
  `status` varchar(24) NOT NULL DEFAULT 'pending_confirm' COMMENT 'pending_confirm/conflict_deferred/merged/cancelled',
  `conflict_type` varchar(32) NOT NULL DEFAULT 'none' COMMENT 'none/dual_locked_program/date_mismatch/profile_diff',
  `diff_json` longtext COMMENT '合并差异与双锁版比对JSON',
  `resolved_primary_workspace_id` int unsigned NOT NULL DEFAULT '0' COMMENT '选定的主执行工作台ID',
  `confirmed_by_users_json` text COMMENT '已确认合并的用户ID数组JSON',
  `resolved_by_type` varchar(16) NOT NULL DEFAULT '',
  `resolved_by_id` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_target_status` (`target_wedding_id`,`status`),
  KEY `idx_source_order` (`source_order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='多单合并与双锁版冲突暂缓表'");
}

// 增量列
$addCols = [
    ['wedding', 'primary_workspace_id', "int unsigned NOT NULL DEFAULT '0' COMMENT '婚礼当前唯一有效执行主舱ID'"],
    ['wedding', 'merge_conflict_status', "tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=无冲突,1=存在待处理空间合并冲突'"],
    ['order_wedding_workspace', 'wedding_id', "int unsigned NOT NULL DEFAULT '0' COMMENT '关联婚礼ID'"],
    ['order_wedding_workspace', 'sign_mode', "varchar(24) NOT NULL DEFAULT 'online' COMMENT 'online/verbal_staff_log/emergency_staff_log'"],
    ['order_wedding_workspace', 'emergency_execute', "tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=应急执行待补确认(8.4)'"],
    ['order_wedding_workspace', 'emergency_staff_id', "int unsigned NOT NULL DEFAULT '0' COMMENT '登记应急执行负责人staff_id'"],
    ['order_wedding_workspace', 'emergency_remark', "varchar(255) NOT NULL DEFAULT '' COMMENT '应急执行原因备注'"],
    ['couple_questionnaire_task', 'wedding_id', "int unsigned NOT NULL DEFAULT '0' COMMENT '关联婚礼ID'"],
    ['staff_schedule_confirm_letter', 'wedding_id', "int unsigned NOT NULL DEFAULT '0' COMMENT '关联婚礼ID'"],
];
foreach ($addCols as [$table, $col, $def]) {
    if ($tableExists($table) && !$columnExists($table, $col)) {
        $run("ALTER TABLE `{$prefix}{$table}` ADD COLUMN `{$col}` {$def}");
    }
}

$addIndexes = [
    ['order_wedding_workspace', 'idx_wedding_id', 'KEY `idx_wedding_id` (`wedding_id`)'],
    ['couple_questionnaire_task', 'idx_wedding_id', 'KEY `idx_wedding_id` (`wedding_id`)'],
    ['staff_schedule_confirm_letter', 'idx_wedding_id', 'KEY `idx_wedding_id` (`wedding_id`)'],
];
foreach ($addIndexes as [$table, $idx, $def]) {
    if ($tableExists($table) && !$indexExists($table, $idx)) {
        $run("ALTER TABLE `{$prefix}{$table}` ADD {$def}");
    }
}

// 登记第三期后台权限点
if ($tableExists('system_menu')) {
    $now = time();
    $perms = [
        ['ops.weddingWorkspace/orderLists', '双人回执查询', 'ops.weddingWorkspace/dualReceipts'],
        ['ops.weddingWorkspace/orderLists', '登记双人口头确认', 'ops.weddingWorkspace/recordVerbalConfirm'],
        ['ops.weddingWorkspace/orderLists', '登记应急执行待补确认', 'ops.weddingWorkspace/recordEmergencyExecute'],
        ['ops.weddingWorkspace/orderLists', '解决多工作台合并冲突', 'ops.weddingWorkspace/resolveMergeConflict'],
        ['ops.order/lists', '确认函回执查询', 'ops.order/confirmLetterReceipts'],
    ];
    foreach ($perms as [$parentPerms, $name, $perm]) {
        $run("INSERT INTO `{$prefix}system_menu` (`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
SELECT MIN(`id`),'A','{$name}','',0,'{$perm}','','','','',0,0,0,{$now},{$now}
FROM `{$prefix}system_menu` WHERE `perms`='{$parentPerms}'
HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `{$prefix}system_menu`) AS e WHERE e.`perms`='{$perm}')");
    }
}

echo ($apply ? '已执行' : '预检完成(dry-run)') . '：20261219_v11_wedding_aggregation_delivery.php' . PHP_EOL;
