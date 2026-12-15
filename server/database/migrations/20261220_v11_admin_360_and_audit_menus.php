<?php
declare(strict_types=1);

// V11 第四期增量迁移：注册婚礼 360° 隐藏详情路由、统一审核待办权限及术语名称收口。
// 严格幂等、可重复执行；不修改任何历史业务表数据，不删旧路由路径或权限键。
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

if ($tableExists('system_menu')) {
    $now = time();

    // 1. 将 ops.wedding/detail 升级/补建为订单目录下的隐藏详情页（type=C, is_show=0），支持 /order/wedding-detail 路由
    $run("UPDATE `{$prefix}system_menu`
SET `pid` = COALESCE((SELECT `id` FROM (SELECT MIN(`id`) AS `id` FROM `{$prefix}system_menu` WHERE `paths`='order' AND `type`='M') AS t), `pid`),
    `type` = 'C',
    `name` = '婚礼360°详情',
    `sort` = 95,
    `paths` = 'wedding-detail',
    `component` = 'wedding/detail/index',
    `selected` = '/order/lists',
    `is_show` = 0,
    `update_time` = {$now}
WHERE `perms` = 'ops.wedding/detail'");

    $run("INSERT INTO `{$prefix}system_menu` (`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
SELECT MIN(`id`),'C','婚礼360°详情','',95,'ops.wedding/detail','wedding-detail','wedding/detail/index','/order/lists','',0,0,0,{$now},{$now}
FROM `{$prefix}system_menu` WHERE `paths`='order' AND `type`='M'
HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `{$prefix}system_menu`) AS e WHERE e.`perms`='ops.wedding/detail')");

    // 2. 登记统一审核待办索引接口权限（挂在工作台首页下）
    $run("INSERT INTO `{$prefix}system_menu` (`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
SELECT MIN(`id`),'A','统一审核待办索引','',0,'ops.wedding/auditSummary','','','','',0,0,0,{$now},{$now}
FROM `{$prefix}system_menu` WHERE `perms`='workbench/index'
HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `{$prefix}system_menu`) AS e WHERE e.`perms`='ops.wedding/auditSummary')");

    // 3. V11 术语名称收口（只改展示名称，不改 path / component / perms）
    $run("UPDATE `{$prefix}system_menu` SET `name`='婚礼素材库', `update_time`={$now} WHERE `name`='婚礼军火库'");
    $run("UPDATE `{$prefix}system_menu` SET `name`='婚礼方案编辑', `update_time`={$now} WHERE `name`='婚礼方案装配台'");
}

echo ($apply ? '已执行' : '预检完成(dry-run)') . '：20261220_v11_admin_360_and_audit_menus.php' . PHP_EOL;
