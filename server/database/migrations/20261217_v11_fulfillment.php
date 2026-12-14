<?php
declare(strict_types=1);

// 只增结构。存量候补由读取时核对原建单日志，禁止凭同日同人推定关联。
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new \think\App($root . DIRECTORY_SEPARATOR);
$app->initialize();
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
$run("CREATE TABLE IF NOT EXISTS `{$prefix}order_completion_step` (
  `order_id` int unsigned NOT NULL,
  `step` varchar(50) NOT NULL,
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`order_id`,`step`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='履约和交易后置动作完成记录'");
