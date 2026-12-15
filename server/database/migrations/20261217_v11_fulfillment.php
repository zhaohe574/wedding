<?php
declare(strict_types=1);

// 只增结构。存量候补由读取时核对原建单日志，禁止凭同日同人推定关联。
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
$app = new \think\App($root . DIRECTORY_SEPARATOR);
// 隔离演练显式指定临时库，全程不加载业务环境。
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
$columns = [
    'order_item' => ['arrival_time' => "int unsigned NOT NULL DEFAULT '0' COMMENT '本人到场时间'"],
    'waitlist' => [
        'intent_time' => "int unsigned NOT NULL DEFAULT '0' COMMENT '确认意向时间'",
        'order_id' => "int unsigned NOT NULL DEFAULT '0' COMMENT '实际关联订单'",
    ],
    'after_sale_ticket' => ['submit_key' => "varchar(64) DEFAULT NULL COMMENT '用户提交标识'"],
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
if (!$db->query("SHOW INDEX FROM `{$prefix}after_sale_ticket` WHERE Key_name='uk_user_submit'")) {
    $run("ALTER TABLE `{$prefix}after_sale_ticket` ADD UNIQUE KEY uk_user_submit (user_id, submit_key)");
}
if (!$db->query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
    [$prefix . 'order_completion_step'])) {
    $run("CREATE TABLE IF NOT EXISTS `{$prefix}order_completion_step` (
  `order_id` int unsigned NOT NULL,
  `step` varchar(50) NOT NULL,
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`order_id`,`step`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='履约和交易后置动作完成记录'");
}
