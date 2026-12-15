<?php
declare(strict_types=1);

// V11 第二期增量结构：伴侣关系、婚礼主体、席位与代办、婚礼订单映射、邀请认领、付款人事实、退款异议班次、双人评价与审计。
// 严格只增不删、可重复幂等执行；不猜测或覆盖存量客户归属、线下付款人或评价主评。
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

if (!$tableExists('partner_relationship')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}partner_relationship` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `relation_no` varchar(32) NOT NULL COMMENT '伴侣关系编号',
  `status` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1=有效,2=争议冻结,3=已解除',
  `confirmed_at` int unsigned NOT NULL DEFAULT '0' COMMENT '双方确认时间',
  `ended_at` int unsigned NOT NULL DEFAULT '0' COMMENT '解除时间',
  `ended_by_user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '解除发起人',
  `end_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '解除原因',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_relation_no` (`relation_no`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='伴侣关系表'");
}

if (!$tableExists('partner_member')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}partner_member` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `relationship_id` int unsigned NOT NULL COMMENT '伴侣关系ID',
  `user_id` int unsigned NOT NULL COMMENT '账号ID',
  `active_user_id` int unsigned DEFAULT NULL COMMENT '有效关系唯一约束占位(退出后置NULL)',
  `status` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1=有效,2=争议冻结,3=已退出',
  `confirmed_at` int unsigned NOT NULL DEFAULT '0',
  `ended_at` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rel_user` (`relationship_id`,`user_id`),
  UNIQUE KEY `uk_active_user` (`active_user_id`),
  KEY `idx_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='伴侣关系成员表'");
}

if (!$tableExists('wedding')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_no` varchar(32) NOT NULL COMMENT '婚礼编号',
  `relationship_id` int unsigned NOT NULL DEFAULT '0' COMMENT '关联伴侣关系ID',
  `event_type` varchar(24) NOT NULL DEFAULT 'main' COMMENT '宴席类型:main/return/other',
  `title` varchar(80) NOT NULL DEFAULT '' COMMENT '婚礼名称',
  `event_date` date DEFAULT NULL COMMENT '婚期',
  `venue_name` varchar(150) NOT NULL DEFAULT '' COMMENT '主婚宴场地',
  `lead_advisor_id` int unsigned NOT NULL DEFAULT '0' COMMENT '主顾问ID',
  `lead_staff_id` int unsigned NOT NULL DEFAULT '0' COMMENT '总负责人服务人员ID',
  `lifecycle_status` varchar(24) NOT NULL DEFAULT 'booking' COMMENT 'booking/preparing/wedding_day/post_wedding/closed',
  `dispute_status` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=正常,1=争议冻结',
  `dispute_reason` varchar(255) NOT NULL DEFAULT '',
  `version` int unsigned NOT NULL DEFAULT '1',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wedding_no` (`wedding_no`),
  KEY `idx_relationship` (`relationship_id`),
  KEY `idx_event_date` (`event_date`),
  KEY `idx_lead_advisor` (`lead_advisor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼业务主体表'");
}

if (!$tableExists('wedding_member')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_member` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL COMMENT '婚礼ID',
  `seat_role` varchar(16) NOT NULL COMMENT 'groom/bride/proxy',
  `active_seat_key` varchar(40) DEFAULT NULL COMMENT '新郎新娘每场唯一有效席位键',
  `active_user_key` varchar(40) DEFAULT NULL COMMENT '同账号同场禁止兼占新郎新娘键',
  `user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '账号ID(0=占位未认领)',
  `member_status` varchar(20) NOT NULL DEFAULT 'placeholder' COMMENT 'placeholder/invited/joined/handover_done/disputed/exited',
  `display_name` varchar(64) NOT NULL DEFAULT '' COMMENT '婚礼称呼姓名',
  `contact_mobile` varchar(32) NOT NULL DEFAULT '' COMMENT '本场联系电话',
  `is_primary_contact` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '是否主联系人',
  `granted_scopes` varchar(255) NOT NULL DEFAULT '' COMMENT '代办接管后另授有限权限',
  `grant_expire_time` int unsigned NOT NULL DEFAULT '0' COMMENT '另授截止时间',
  `source` varchar(24) NOT NULL DEFAULT 'booking' COMMENT 'booking/invite/staff_claim/admin_invite/legacy_compat/admin_override',
  `joined_at` int unsigned NOT NULL DEFAULT '0',
  `exited_at` int unsigned NOT NULL DEFAULT '0',
  `exit_reason` varchar(255) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_active_seat` (`active_seat_key`),
  UNIQUE KEY `uk_active_wedding_user` (`active_user_key`),
  KEY `idx_wedding_role` (`wedding_id`,`seat_role`,`member_status`),
  KEY `idx_user_status` (`user_id`,`member_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼成员席位与代办表'");
}

if (!$tableExists('wedding_order')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_order` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL,
  `order_id` int unsigned NOT NULL,
  `active_order_id` int unsigned DEFAULT NULL COMMENT '每笔订单最多归属一场有效婚礼',
  `link_status` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1=有效,0=历史解除',
  `link_source` varchar(24) NOT NULL DEFAULT 'booking',
  `linked_by_user_id` int unsigned NOT NULL DEFAULT '0',
  `linked_by_admin_id` int unsigned NOT NULL DEFAULT '0',
  `linked_at` int unsigned NOT NULL DEFAULT '0',
  `unlinked_at` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_active_order` (`active_order_id`),
  KEY `idx_wedding_status` (`wedding_id`,`link_status`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼与订单关联表'");
}

if (!$tableExists('wedding_invitation')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_invitation` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `invite_code` varchar(24) NOT NULL COMMENT '邀请口令/码',
  `wedding_id` int unsigned NOT NULL,
  `order_id` int unsigned NOT NULL DEFAULT '0',
  `invite_kind` varchar(24) NOT NULL DEFAULT 'partner' COMMENT 'partner/dual_claim/admin_invite',
  `target_role` varchar(16) NOT NULL DEFAULT 'any' COMMENT 'groom/bride/any',
  `expected_mobile` varchar(32) NOT NULL DEFAULT '' COMMENT '定向核验手机号',
  `expected_name` varchar(64) NOT NULL DEFAULT '',
  `inviter_type` varchar(16) NOT NULL DEFAULT 'user' COMMENT 'user/proxy/staff/admin',
  `inviter_id` int unsigned NOT NULL DEFAULT '0',
  `status` varchar(20) NOT NULL DEFAULT 'sent' COMMENT 'sent/opened/accepted/rejected/revoked/expired/conflict',
  `groom_claimed_user_id` int unsigned NOT NULL DEFAULT '0',
  `bride_claimed_user_id` int unsigned NOT NULL DEFAULT '0',
  `claimed_user_id` int unsigned NOT NULL DEFAULT '0',
  `claimed_role` varchar(16) NOT NULL DEFAULT '',
  `conflict_reason` varchar(255) NOT NULL DEFAULT '',
  `expire_time` int unsigned NOT NULL DEFAULT '0',
  `opened_at` int unsigned NOT NULL DEFAULT '0',
  `handled_at` int unsigned NOT NULL DEFAULT '0',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_invite_code` (`invite_code`),
  KEY `idx_wedding_status` (`wedding_id`,`status`),
  KEY `idx_order_status` (`order_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼邀请与双人认领卡表'");
}

if (!$tableExists('refund_objection')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}refund_objection` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `objection_sn` varchar(32) NOT NULL,
  `refund_id` int unsigned NOT NULL,
  `order_id` int unsigned NOT NULL,
  `wedding_id` int unsigned NOT NULL DEFAULT '0',
  `user_id` int unsigned NOT NULL COMMENT '异议提交账号ID',
  `status` varchar(24) NOT NULL DEFAULT 'pending' COMMENT 'pending/verifying/escalated/resolved_resume/resolved_reject/cancelled',
  `reason` varchar(500) NOT NULL DEFAULT '',
  `evidence_images` text COMMENT '证据图片JSON',
  `shift_snapshot` text COMMENT '提交时客服班次快照JSON',
  `submitted_at` int unsigned NOT NULL DEFAULT '0',
  `first_response_deadline` int unsigned NOT NULL DEFAULT '0',
  `verify_deadline` int unsigned NOT NULL DEFAULT '0',
  `first_responded_at` int unsigned NOT NULL DEFAULT '0',
  `resolved_at` int unsigned NOT NULL DEFAULT '0',
  `escalated_at` int unsigned NOT NULL DEFAULT '0',
  `escalate_admin_id` int unsigned NOT NULL DEFAULT '0',
  `handler_admin_id` int unsigned NOT NULL DEFAULT '0',
  `resolution_note` varchar(500) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_objection_sn` (`objection_sn`),
  KEY `idx_refund_status` (`refund_id`,`status`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_deadlines` (`status`,`first_response_deadline`,`verify_deadline`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='退款一键异议与客服班次SLA表'");
}

if (!$tableExists('wedding_audit_log')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}wedding_audit_log` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL DEFAULT '0',
  `order_id` int unsigned NOT NULL DEFAULT '0',
  `target_type` varchar(32) NOT NULL,
  `target_id` int unsigned NOT NULL DEFAULT '0',
  `action` varchar(40) NOT NULL,
  `operator_type` varchar(16) NOT NULL,
  `operator_id` int unsigned NOT NULL DEFAULT '0',
  `before_snapshot` text,
  `after_snapshot` text,
  `reason` varchar(500) NOT NULL DEFAULT '',
  `evidence_json` text,
  `create_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_wedding_time` (`wedding_id`,`create_time`),
  KEY `idx_target` (`target_type`,`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='婚礼关系与交易保护审计日志表'");
}

$columns = [
    'order' => [
        'booking_role' => "varchar(16) NOT NULL DEFAULT '' COMMENT '下单人婚礼身份:groom/bride/proxy'",
        'proxy_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '原代办人账号ID'",
    ],
    'payment' => [
        'payer_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '实际付款账号ID'",
        'payer_name' => "varchar(64) NOT NULL DEFAULT '' COMMENT '核实后的实际付款人姓名'",
        'payer_verified' => "tinyint unsigned NOT NULL DEFAULT '1' COMMENT '实际付款人是否已核实:1=是,0=待核实'",
        'uploader_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '凭证上传或发起人账号ID'",
    ],
    'order_receipt_request' => [
        'payer_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '实际付款账号ID'",
        'payer_name' => "varchar(64) NOT NULL DEFAULT '' COMMENT '实际付款人姓名'",
        'payer_verified' => "tinyint unsigned NOT NULL DEFAULT '1' COMMENT '实际付款人是否已核实'",
    ],
    'refund' => [
        'applicant_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '实际发起退款申请人ID'",
        'objection_paused' => "tinyint unsigned NOT NULL DEFAULT '0' COMMENT '是否因异议暂停执行:0=否,1=是'",
        'active_objection_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '当前生效异议ID'",
    ],
    'refund_item' => [
        'payer_user_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '原支付实际付款账号ID'",
        'payer_name' => "varchar(64) NOT NULL DEFAULT '' COMMENT '原支付实际付款人姓名'",
    ],
    'review' => [
        'is_primary' => "tinyint unsigned NOT NULL DEFAULT '1' COMMENT '是否本单主评分:1=主评计分,0=补充印象'",
        'primary_item_key' => "varchar(40) DEFAULT NULL COMMENT '审核通过主评唯一键(order_id:order_item_id)'",
    ],
    'complaint' => [
        'is_private' => "tinyint unsigned NOT NULL DEFAULT '1' COMMENT '是否私密投诉:1=专岗与本人,0=普通'",
        'share_with_partner' => "tinyint unsigned NOT NULL DEFAULT '0' COMMENT '是否经发起人显式同步伴侣:0=否,1=是'",
    ],
    'after_sale_ticket' => [
        'wedding_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '关联婚礼ID'",
    ],
];

foreach ($columns as $name => $definitions) {
    $table = $prefix . $name;
    $existing = array_column($db->query("SHOW COLUMNS FROM `{$table}`"), 'Field');
    foreach ($definitions as $key => $definition) {
        if (!in_array($key, $existing, true)) {
            $run("ALTER TABLE `{$table}` ADD COLUMN `{$key}` {$definition}");
        }
    }
}

$indexes = [
    ['payment', 'idx_payer_user_id', 'KEY `idx_payer_user_id` (`payer_user_id`)'],
    ['refund', 'idx_objection_paused', 'KEY `idx_objection_paused` (`objection_paused`)'],
    ['review', 'uk_primary_item_key', 'UNIQUE KEY `uk_primary_item_key` (`primary_item_key`)'],
    ['after_sale_ticket', 'idx_wedding_id', 'KEY `idx_wedding_id` (`wedding_id`)'],
];
foreach ($indexes as [$tableName, $indexName, $ddl]) {
    if (!$db->query("SHOW INDEX FROM `{$prefix}{$tableName}` WHERE Key_name=?", [$indexName])) {
        $run("ALTER TABLE `{$prefix}{$tableName}` ADD {$ddl}");
    }
}

// 登记第二期新增后台接口权限点（幂等插入，不自动授予无关角色）
$now = time();
$permRows = [
    ['ops.refund/lists', 'ops.refund/objectionLists', '退款异议列表'],
    ['ops.refund/lists', 'ops.refund/objectionRespond', '退款异议首次响应'],
    ['ops.refund/lists', 'ops.refund/objectionResolve', '退款异议核实裁定'],
    ['ops.refund/lists', 'ops.refund/slaConfig', '查看客服班次SLA'],
    ['ops.refund/lists', 'ops.refund/saveSlaConfig', '保存客服班次SLA'],
    ['ops.order/lists', 'ops.wedding/lists', '婚礼列表查询'],
    ['ops.order/lists', 'ops.wedding/detail', '婚礼关系与资金详情'],
    ['ops.order/lists', 'ops.wedding/createInvite', '代发双人邀请'],
    ['ops.order/lists', 'ops.wedding/correctRelation', '婚礼关系审计纠偏'],
];
foreach ($permRows as [$parentPerm, $perm, $name]) {
    $exists = $db->query("SELECT 1 FROM `{$prefix}system_menu` WHERE `perms` = ? LIMIT 1", [$perm]);
    if (empty($exists)) {
        $run("INSERT INTO `{$prefix}system_menu` (`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`) "
            . "SELECT MIN(`id`),'A','{$name}','',0,'{$perm}','','','','',0,0,0,{$now},{$now} FROM `{$prefix}system_menu` WHERE `perms`='{$parentPerm}' HAVING MIN(`id`) IS NOT NULL");
    }
}
