<?php
declare(strict_types=1);

use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';

$db = WeddingTestDbBootstrap::boot('v11_p2_upgrade');
$database = Db::query('SELECT DATABASE() AS db')[0]['db'];
WeddingTestDbBootstrap::assertSafeDatabaseName($database);

$run = static function (bool $apply) use ($database): string {
    $command = [PHP_BINARY, __DIR__ . '/../../database/migrations/20261218_v11_couple_and_shared_trade.php', '--test-database=' . $database];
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
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) throw new RuntimeException($message);
    ++$count;
};

// 还原到第二期升级前的旧库结构并写入存量交易数据
foreach (['qa_wedding_audit_log', 'qa_refund_objection', 'qa_wedding_invitation', 'qa_wedding_order', 'qa_wedding_member', 'qa_wedding', 'qa_partner_member', 'qa_partner_relationship'] as $t) {
    Db::execute("DROP TABLE IF EXISTS `{$t}`");
}
Db::execute('ALTER TABLE qa_order DROP COLUMN booking_role, DROP COLUMN proxy_user_id');
Db::execute('ALTER TABLE qa_payment DROP INDEX idx_payer_user_id, DROP COLUMN payer_user_id, DROP COLUMN payer_name, DROP COLUMN payer_verified, DROP COLUMN uploader_user_id');
Db::execute('ALTER TABLE qa_order_receipt_request DROP COLUMN payer_user_id, DROP COLUMN payer_name, DROP COLUMN payer_verified');
Db::execute('ALTER TABLE qa_refund DROP INDEX idx_objection_paused, DROP COLUMN applicant_user_id, DROP COLUMN objection_paused, DROP COLUMN active_objection_id');
Db::execute('ALTER TABLE qa_refund_item DROP COLUMN payer_user_id, DROP COLUMN payer_name');
Db::execute('ALTER TABLE qa_review DROP INDEX uk_primary_item_key, DROP COLUMN is_primary, DROP COLUMN primary_item_key');
Db::execute('ALTER TABLE qa_complaint DROP COLUMN is_private, DROP COLUMN share_with_partner');
Db::execute('ALTER TABLE qa_after_sale_ticket DROP INDEX idx_wedding_id, DROP COLUMN wedding_id');

Db::execute("INSERT INTO qa_order(order_sn,user_id,order_status,paid_amount) VALUES('LEGACY_P2',9,2,500.00)");
Db::execute("INSERT INTO qa_payment(payment_sn,order_id,order_sn,user_id,pay_amount,pay_status) VALUES('PAY_LEG',1,'LEGACY_P2',9,500.00,1)");
Db::execute("INSERT INTO qa_review(order_id,order_item_id,user_id,staff_id,score,status) VALUES(1,1,9,1,5.0,1)");

$snapshot = static fn () => [
    Db::query('SELECT id,order_sn,user_id,order_status,paid_amount FROM qa_order ORDER BY id'),
    Db::query('SELECT id,payment_sn,user_id,pay_amount,pay_status FROM qa_payment ORDER BY id'),
    Db::query('SELECT id,order_id,user_id,score,status FROM qa_review ORDER BY id'),
];
$before = $snapshot();

$dryOutput = $run(false);
$check(str_contains($dryOutput, 'CREATE TABLE') && !Db::query("SHOW TABLES LIKE 'qa_wedding'"), '预检必须严格只读');

$run(true);
$check($before === $snapshot(), '升级改变了既有存量数据');
$check((bool)Db::query("SHOW TABLES LIKE 'qa_wedding'") && (bool)Db::query("SHOW TABLES LIKE 'qa_refund_objection'"), '新表未创建');
$check((int)Db::query('SELECT is_primary FROM qa_review WHERE id=1')[0]['is_primary'] === 1, '存量已审评价默认主评丢失');
$check(!preg_match('/CREATE TABLE|ALTER TABLE/', $run(true)) && $before === $snapshot(), '重复升级不幂等');

echo '第二期存量迁移演练通过，' . $count . ' 项' . PHP_EOL;
