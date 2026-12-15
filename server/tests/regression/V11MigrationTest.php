<?php
declare(strict_types=1);

use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';
$db = WeddingTestDbBootstrap::boot('v11_upgrade');
$database = Db::query('SELECT DATABASE() AS db')[0]['db'];
WeddingTestDbBootstrap::assertSafeDatabaseName($database);
$run = static function (bool $apply) use ($database): string {
    $command = [PHP_BINARY, __DIR__ . '/../../database/migrations/20261217_v11_fulfillment.php', '--test-database=' . $database];
    if ($apply) $command[] = '--apply';
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($output . $error);
    return $output;
};
$count = 0;
$check = static function (bool $ok, string $message) use (&$count) {
    if (!$ok) throw new RuntimeException($message);
    ++$count;
};
// 在随机空库还原增量升级前的结构，加入同人多张工单、未结尾款、分渠道实收与无订单预留。
Db::execute('DROP TABLE qa_order_completion_step');
Db::execute('ALTER TABLE qa_after_sale_ticket DROP INDEX uk_user_submit, DROP COLUMN submit_key');
Db::execute('ALTER TABLE qa_waitlist DROP COLUMN order_id, DROP COLUMN intent_time');
Db::execute('ALTER TABLE qa_order_item DROP COLUMN arrival_time');
Db::execute("INSERT INTO qa_after_sale_ticket(user_id,ticket_sn,title) VALUES(7,'A','工单甲'),(7,'B','工单乙')");
Db::execute("INSERT INTO qa_order(order_sn,user_id,order_status,paid_amount,deposit_paid,balance_amount) VALUES('OLD',7,1,30.01,1,69.99)");
Db::execute("INSERT INTO qa_financial_flow(flow_sn,pay_way,amount) VALUES('IN_A',1,20.01),('IN_B',4,10.00)");
Db::execute("INSERT INTO qa_schedule(staff_id,schedule_date,status) VALUES(8,'2030-01-01',4)");
Db::execute("INSERT INTO qa_waitlist(user_id,staff_id,schedule_date,notify_status) VALUES(7,8,'2030-01-01',2)");
$snapshot = static fn () => [
    Db::query('SELECT * FROM qa_order ORDER BY id'),
    Db::query('SELECT * FROM qa_financial_flow ORDER BY id'),
    Db::query('SELECT * FROM qa_schedule ORDER BY id'),
    Db::query('SELECT id,user_id,ticket_sn,title FROM qa_after_sale_ticket ORDER BY id'),
    Db::query('SELECT id,user_id,staff_id,schedule_date,notify_status FROM qa_waitlist ORDER BY id'),
];
$before = $snapshot();
$check(str_contains($run(false), 'ADD COLUMN') && !Db::query("SHOW COLUMNS FROM qa_waitlist LIKE 'intent_time'"),
    '预检必须只读');
$run(true);
$check($before === $snapshot(), '升级改变了原数据');
$check(!Db::query('SELECT id FROM qa_waitlist WHERE order_id <> 0 OR intent_time <> 0'), '伪造历史意向或订单');
$check(count(Db::query('SELECT id FROM qa_after_sale_ticket WHERE submit_key IS NULL')) === 2, '同人原工单丢失');
$check(count(Db::query("SHOW INDEX FROM qa_after_sale_ticket WHERE Key_name='uk_user_submit' AND Non_unique=0")) === 2,
    '工单去重索引缺失');
$check((bool)Db::query("SHOW COLUMNS FROM qa_order_item LIKE 'arrival_time'"), '缺少到场时间');
$check(!Db::query('SELECT * FROM qa_order_completion_step'), '历史业务被重放');
$check(!preg_match('/ALTER TABLE|CREATE TABLE/', $run(true)) && $before === $snapshot(), '重复升级改变结构或数据');
echo '第一期存量迁移演练通过，' . $count . ' 项' . PHP_EOL;
