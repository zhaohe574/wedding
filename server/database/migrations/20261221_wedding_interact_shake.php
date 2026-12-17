<?php
declare(strict_types=1);

// 婚礼现场互动「摇一摇 + 多屏投屏」Phase 1 数据库迁移（MySQL 5.7 兼容，严格幂等只增不删）
if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!defined('WEDDING_MIGRATION_USE_EXISTING_DB')) {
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
}

$db = \think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('表前缀不合法');
}
$apply = defined('WEDDING_MIGRATION_FORCE_APPLY') ? true : in_array('--apply', $argv, true);
$run = static function (string $sql) use ($db, $apply): void {
    echo $sql . PHP_EOL;
    if ($apply) {
        $db->execute($sql);
    }
};

$tableExists = static fn (string $suffix): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
    [$prefix . $suffix]
);

// 1. 婚礼互动房间配置与双模式（live / rehearsal）权威指针表
if (!$tableExists('order_wedding_interact_config')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `wedding_id` int unsigned NOT NULL DEFAULT '0' COMMENT 'V11婚礼主体ID',
  `active_wedding_id` int unsigned DEFAULT NULL COMMENT '非空唯一归属婚礼ID(支持多单合并同房)',
  `workspace_id` int unsigned NOT NULL COMMENT '关联婚礼主舱ID',
  `order_id` int unsigned NOT NULL DEFAULT '0' COMMENT '创建时主订单ID',
  `game_type` varchar(24) NOT NULL DEFAULT 'shake' COMMENT '互动类型(预留扩展):shake',
  `enabled` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1=开启互动,0=关闭',
  `skin_theme` varchar(32) NOT NULL DEFAULT 'red_gold' COMMENT '大屏皮肤:red_gold/champagne_gold',
  `led_safe_margin_pct` tinyint unsigned NOT NULL DEFAULT '3' COMMENT 'LED安全边距百分比:0/3/5',
  `join_mode` varchar(24) NOT NULL DEFAULT 'profile_first' COMMENT '入场模式:profile_first/quick_join',
  `max_players` int unsigned NOT NULL DEFAULT '500' COMMENT '单场允许最大参与人数',
  `screen_secret` varchar(64) NOT NULL DEFAULT '' COMMENT '只读副屏签名密钥',
  `current_mode` varchar(16) NOT NULL DEFAULT 'live' COMMENT '当前模式:live/rehearsal',
  `live_active_round_id` int unsigned NOT NULL DEFAULT '0' COMMENT '正式场当前活动轮次ID',
  `live_active_run_instance_id` varchar(64) NOT NULL DEFAULT '' COMMENT '正式场当前开赛实例ID',
  `live_last_finished_round_id` int unsigned NOT NULL DEFAULT '0' COMMENT '正式场最近已完赛轮次ID',
  `live_screen_scene` varchar(32) NOT NULL DEFAULT 'welcome' COMMENT '正式场大屏画面:welcome/waiting/race/result',
  `live_status` varchar(24) NOT NULL DEFAULT 'waiting' COMMENT '正式场房间状态',
  `live_state_rev` int unsigned NOT NULL DEFAULT '1' COMMENT '正式场房间权威版本号',
  `rehearsal_active_round_id` int unsigned NOT NULL DEFAULT '0' COMMENT '彩排场当前活动轮次ID',
  `rehearsal_active_run_instance_id` varchar(64) NOT NULL DEFAULT '' COMMENT '彩排场当前开赛实例ID',
  `rehearsal_last_finished_round_id` int unsigned NOT NULL DEFAULT '0' COMMENT '彩排场最近已完赛轮次ID',
  `rehearsal_screen_scene` varchar(32) NOT NULL DEFAULT 'welcome' COMMENT '彩排场大屏画面',
  `rehearsal_status` varchar(24) NOT NULL DEFAULT 'waiting' COMMENT '彩排场房间状态',
  `rehearsal_state_rev` int unsigned NOT NULL DEFAULT '1' COMMENT '彩排场房间权威版本号',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_workspace_id` (`workspace_id`),
  UNIQUE KEY `uk_active_wedding_id` (`active_wedding_id`),
  KEY `idx_wedding_id` (`wedding_id`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动房间配置与双模式权威指针表'");
}

// 2. 婚礼互动轮次表
if (!$tableExists('order_wedding_interact_round')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_round` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int unsigned NOT NULL COMMENT '互动房间配置ID',
  `is_rehearsal` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=正式场,1=彩排场',
  `round_no` int unsigned NOT NULL DEFAULT '1' COMMENT '轮次序号',
  `title` varchar(80) NOT NULL DEFAULT '' COMMENT '轮次名称',
  `duration_sec` int unsigned NOT NULL DEFAULT '30' COMMENT '比赛时长(秒,5~180)',
  `winner_limit` int unsigned NOT NULL DEFAULT '6' COMMENT '中奖人数(1~20)',
  `allow_repeat_winner` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '是否允许重复中奖:0否/1是',
  `prize_name` varchar(120) NOT NULL DEFAULT '' COMMENT '本轮奖品名称',
  `status` varchar(24) NOT NULL DEFAULT 'waiting' COMMENT 'waiting/initializing/preparing/countdown/running/draining/settling/finished/anomaly/cancelled',
  `run_instance_id` varchar(64) NOT NULL DEFAULT '' COMMENT '当前开赛实例ID',
  `run_instance_key` varchar(64) DEFAULT NULL COMMENT '非空全局唯一实例约束键(防跨轮复用)',
  `prepare_start_ms` bigint unsigned NOT NULL DEFAULT '0' COMMENT '准备开始毫秒时间戳',
  `countdown_start_ms` bigint unsigned NOT NULL DEFAULT '0' COMMENT '倒计时开始毫秒时间戳',
  `round_start_ms` bigint unsigned NOT NULL DEFAULT '0' COMMENT '正式开摇毫秒时间戳',
  `round_end_ms` bigint unsigned NOT NULL DEFAULT '0' COMMENT '停摇截止毫秒时间戳',
  `settle_at_ms` bigint unsigned NOT NULL DEFAULT '0' COMMENT '冻结结算毫秒时间戳',
  `joined_count` int unsigned NOT NULL DEFAULT '0' COMMENT '有效报名人数',
  `active_shaker_count` int unsigned NOT NULL DEFAULT '0' COMMENT '实际有摇动成绩人数(score>0)',
  `final_ack_count` int unsigned NOT NULL DEFAULT '0' COMMENT '终值已确认人数',
  `eligible_count` int unsigned NOT NULL DEFAULT '0' COMMENT '具中奖资格人数',
  `winner_count` int unsigned NOT NULL DEFAULT '0' COMMENT '实际中奖人数',
  `anomaly_reason` varchar(128) NOT NULL DEFAULT '' COMMENT '异常熔断原因',
  `cancel_reason` varchar(128) NOT NULL DEFAULT '' COMMENT '作废原因',
  `tie_break_json` text COMMENT '压线同分抽签记录JSON',
  `top_snapshot_json` longtext COMMENT '冻结最终榜单与中奖快照JSON',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_run_instance_key` (`run_instance_key`),
  KEY `idx_config_reh_sort` (`config_id`, `is_rehearsal`, `round_no`, `id`),
  KEY `idx_run_instance` (`run_instance_id`),
  KEY `idx_status_settle` (`status`, `settle_at_ms`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动轮次与归档快照表'");
}

// 3. 婚礼互动宾客资料与审核隔离表
if (!$tableExists('order_wedding_interact_guest')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_guest` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int unsigned NOT NULL COMMENT '互动房间配置ID',
  `is_rehearsal` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=正式场,1=彩排场',
  `seq_no` int unsigned NOT NULL DEFAULT '1' COMMENT '房内入场序号(用于幸运宾客编号)',
  `user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '已注册平台用户ID(可选)',
  `openid` varchar(64) NOT NULL COMMENT '微信小程序OpenID',
  `nickname` varchar(64) NOT NULL DEFAULT '' COMMENT '宾客原始昵称',
  `nickname_audit_status` varchar(16) NOT NULL DEFAULT 'approved' COMMENT 'approved/degraded/rejected',
  `display_nickname` varchar(64) NOT NULL DEFAULT '' COMMENT '安全展示昵称',
  `avatar` varchar(255) NOT NULL DEFAULT '' COMMENT '原始上传头像相对路径',
  `avatar_audit_status` varchar(16) NOT NULL DEFAULT 'approved' COMMENT 'pending/approved/rejected/timeout',
  `avatar_trace_id` varchar(128) NOT NULL DEFAULT '' COMMENT '最近一次微信异步图审trace_id',
  `display_avatar` varchar(255) NOT NULL DEFAULT '' COMMENT '审核通过后对外展示头像',
  `avatar_expire_at` int unsigned NOT NULL DEFAULT '0' COMMENT '30天原始头像清理时间戳',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_reh_openid` (`config_id`, `is_rehearsal`, `openid`),
  KEY `idx_avatar_trace` (`avatar_trace_id`),
  KEY `idx_avatar_expire` (`avatar_expire_at`),
  KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动宾客资料与内容安全审核表'");
}

// 4. 婚礼互动全员冻结成绩与领奖核销表
if (!$tableExists('order_wedding_interact_record')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_record` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int unsigned NOT NULL COMMENT '互动房间配置ID',
  `is_rehearsal` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=正式场,1=彩排场',
  `round_id` int unsigned NOT NULL COMMENT '轮次ID',
  `run_instance_id` varchar(64) NOT NULL DEFAULT '' COMMENT '开赛实例ID',
  `openid` varchar(64) NOT NULL COMMENT '宾客OpenID',
  `score` int unsigned NOT NULL DEFAULT '0' COMMENT '冻结最终摇动次数',
  `raw_rank_no` int unsigned NOT NULL DEFAULT '0' COMMENT '本轮原始名次',
  `winner_rank_no` int unsigned NOT NULL DEFAULT '0' COMMENT '中奖名次(0=未中奖)',
  `is_winner` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=中奖,0=未中奖',
  `is_tie_break_won` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=压线同分抽签胜出',
  `final_acked` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=终值已确认',
  `claim_code` varchar(16) NOT NULL DEFAULT '' COMMENT '4位整场唯一领奖编号',
  `active_claim_key` varchar(64) DEFAULT NULL COMMENT '非空整场唯一领奖约束键',
  `prize_status` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=待领奖,1=已核销',
  `prize_verified_by_type` varchar(16) NOT NULL DEFAULT '' COMMENT 'staff/admin/console',
  `prize_verified_by_id` int unsigned NOT NULL DEFAULT '0' COMMENT '核销人ID',
  `prize_verified_at` int unsigned NOT NULL DEFAULT '0' COMMENT '核销时间戳',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_round_openid` (`round_id`, `openid`),
  UNIQUE KEY `uk_config_reh_claim` (`config_id`, `is_rehearsal`, `active_claim_key`),
  KEY `idx_config_reh_winner` (`config_id`, `is_rehearsal`, `is_winner`),
  KEY `idx_run_instance` (`run_instance_id`),
  KEY `idx_openid` (`openid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动全员成绩与原子领奖核销表'");
}

// 5. 婚礼互动宾客获客漏斗归因表（仅正式场写入，30天 Last-Touch 归因）
if (!$tableExists('order_wedding_interact_funnel')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_funnel` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int unsigned NOT NULL COMMENT '互动房间配置ID',
  `wedding_id` int unsigned NOT NULL DEFAULT '0' COMMENT '婚礼ID',
  `openid` varchar(64) NOT NULL COMMENT '宾客OpenID',
  `user_id` int unsigned NOT NULL DEFAULT '0' COMMENT '后续注册回绑的平台用户ID',
  `scan_at` int unsigned NOT NULL DEFAULT '0' COMMENT '扫码进入时间',
  `joined_at` int unsigned NOT NULL DEFAULT '0' COMMENT '报名入场时间',
  `played_at` int unsigned NOT NULL DEFAULT '0' COMMENT '参与摇一摇时间',
  `card_click_at` int unsigned NOT NULL DEFAULT '0' COMMENT '点击团队名片时间',
  `staff_view_at` int unsigned NOT NULL DEFAULT '0' COMMENT '浏览服务人员主页时间',
  `schedule_query_at` int unsigned NOT NULL DEFAULT '0' COMMENT '查档期时间',
  `registered_at` int unsigned NOT NULL DEFAULT '0' COMMENT '注册账号时间',
  `booked_order_id` int unsigned NOT NULL DEFAULT '0' COMMENT '30天内归因成单ID',
  `last_touch_at` int unsigned NOT NULL DEFAULT '0' COMMENT '末次互动时间戳(用于30天Last-Touch归因)',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_openid` (`config_id`, `openid`),
  KEY `idx_openid_touch` (`openid`, `last_touch_at`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_booked_order` (`booked_order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动宾客转化漏斗与30天末次归因表'");
}

// 6. 定时任务登记（la_dev_crontab，幂等仅不存在时插入）
if ($tableExists('dev_crontab')) {
    $now = time();
    $crons = [
        [
            'name' => '婚礼现场互动滞留轮次自动补结',
            'command' => 'settle_wedding_interact_rounds',
            'expression' => '* * * * *',
            'remark' => '每分钟扫描超过 settle_at_ms + 5000ms 尚未结算的活跃轮次并触发事务补偿结算',
        ],
        [
            'name' => '婚礼互动宾客头像30天过期清理',
            'command' => 'cleanup_wedding_interact_avatars',
            'expression' => '30 4 * * *',
            'remark' => '每日凌晨清理满30天的互动宾客原始头像文件',
        ],
    ];
    foreach ($crons as $cron) {
        $exists = (bool)$db->query(
            "SELECT 1 FROM `{$prefix}dev_crontab` WHERE `command` = ? AND `delete_time` IS NULL LIMIT 1",
            [$cron['command']]
        );
        if (!$exists) {
            $nameEsc = addslashes($cron['name']);
            $cmdEsc = addslashes($cron['command']);
            $expEsc = addslashes($cron['expression']);
            $remEsc = addslashes($cron['remark']);
            $run("INSERT INTO `{$prefix}dev_crontab` (`name`, `type`, `system`, `remark`, `command`, `params`, `status`, `expression`, `error`, `last_time`, `time`, `max_time`, `create_time`, `update_time`) VALUES ('{$nameEsc}', 1, 1, '{$remEsc}', '{$cmdEsc}', '', 1, '{$expEsc}', '', 0, '0', '0', {$now}, {$now})");
        }
    }
}

echo ($apply ? '[APPLIED] ' : '[DRY-RUN] ') . "20261221_wedding_interact_shake completed.\n";
