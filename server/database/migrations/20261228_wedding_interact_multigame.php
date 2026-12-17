<?php
declare(strict_types=1);

// 婚礼现场互动「多游戏扩展（轮次级 game_type + 成绩明细 + 祝福弹幕墙表）」增量迁移（MySQL 5.7 兼容，严格幂等只增不删）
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

$columnExists = static fn (string $suffix, string $column): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',
    [$prefix . $suffix, $column]
);

$indexExists = static fn (string $suffix, string $indexName): bool => (bool)$db->query(
    'SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?',
    [$prefix . $suffix, $indexName]
);

// 1. 轮次表增量扩展：轮次级游戏类型与专属配置 JSON
if ($tableExists('order_wedding_interact_round')) {
    if (!$columnExists('order_wedding_interact_round', 'game_type')) {
        $run("ALTER TABLE `{$prefix}order_wedding_interact_round` ADD COLUMN `game_type` varchar(32) NOT NULL DEFAULT 'shake' COMMENT '轮次游戏类型:shake/red_packet_rain/heartbeat_stop/lucky_draw/blessing_wall/rps_knockout' AFTER `round_no`");
    }
    if (!$columnExists('order_wedding_interact_round', 'game_config_json')) {
        $run("ALTER TABLE `{$prefix}order_wedding_interact_round` ADD COLUMN `game_config_json` text COMMENT '游戏专属参数JSON' AFTER `prize_name`");
    }
    if (!$indexExists('order_wedding_interact_round', 'idx_config_game_type')) {
        $run("ALTER TABLE `{$prefix}order_wedding_interact_round` ADD KEY `idx_config_game_type` (`config_id`, `game_type`)");
    }
}

// 2. 成绩核销表增量扩展：游戏专属明细 JSON
if ($tableExists('order_wedding_interact_record')) {
    if (!$columnExists('order_wedding_interact_record', 'detail_json')) {
        $run("ALTER TABLE `{$prefix}order_wedding_interact_record` ADD COLUMN `detail_json` text COMMENT '游戏专属成绩明细JSON(如卡点耗时/红包雨连击/猜拳存活局数/中奖祝福ID)' AFTER `score`");
    }
}

// 3. 新增表：浪漫祝福弹幕与照片上墙表
if (!$tableExists('order_wedding_interact_blessing')) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_wedding_interact_blessing` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `config_id` int unsigned NOT NULL COMMENT '互动房间配置ID',
  `is_rehearsal` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '0=正式场,1=彩排场',
  `round_id` int unsigned NOT NULL DEFAULT '0' COMMENT '所属祝福墙轮次ID',
  `openid` varchar(64) NOT NULL COMMENT '宾客OpenID',
  `guest_id` int unsigned NOT NULL DEFAULT '0' COMMENT '宾客表ID',
  `content` varchar(160) NOT NULL DEFAULT '' COMMENT '祝福语内容',
  `image_url` varchar(255) NOT NULL DEFAULT '' COMMENT '合影上墙相对路径',
  `style_type` varchar(16) NOT NULL DEFAULT 'normal' COMMENT '展示样式:normal/highlight/photo',
  `audit_status` varchar(16) NOT NULL DEFAULT 'approved' COMMENT '内容安全状态:pending/approved/rejected/hidden',
  `audit_trace_id` varchar(128) NOT NULL DEFAULT '' COMMENT '微信异步图审trace_id',
  `is_drawn_winner` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '1=已被弹幕抓锦鲤抽中',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_room_round_audit` (`config_id`, `is_rehearsal`, `round_id`, `audit_status`, `id`),
  KEY `idx_trace` (`audit_trace_id`),
  KEY `idx_openid` (`openid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼现场互动浪漫祝福弹幕与照片上墙表'");
}
