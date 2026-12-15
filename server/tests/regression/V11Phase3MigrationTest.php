<?php
declare(strict_types=1);

use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';

$db = WeddingTestDbBootstrap::boot('v11_p3_upgrade');
$database = Db::query('SELECT DATABASE() AS db')[0]['db'];
WeddingTestDbBootstrap::assertSafeDatabaseName($database);

$run = static function (bool $apply) use ($database): string {
    $command = [PHP_BINARY, __DIR__ . '/../../database/migrations/20261219_v11_wedding_aggregation_delivery.php', '--test-database=' . $database];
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

// 还原到第三期升级前的旧库结构并写入存量数据
foreach (['qa_wedding_merge_request', 'qa_wedding_task', 'qa_wedding_document_receipt', 'qa_couple_questionnaire_entry', 'qa_wedding_profile'] as $t) {
    Db::execute("DROP TABLE IF EXISTS `{$t}`");
}
Db::execute('ALTER TABLE qa_wedding DROP COLUMN primary_workspace_id, DROP COLUMN merge_conflict_status');
Db::execute('ALTER TABLE qa_order_wedding_workspace DROP INDEX idx_wedding_id, DROP COLUMN wedding_id, DROP COLUMN sign_mode, DROP COLUMN emergency_execute, DROP COLUMN emergency_staff_id, DROP COLUMN emergency_remark');
Db::execute('ALTER TABLE qa_couple_questionnaire_task DROP INDEX idx_wedding_id, DROP COLUMN wedding_id');
Db::execute('ALTER TABLE qa_staff_schedule_confirm_letter DROP INDEX idx_wedding_id, DROP COLUMN wedding_id');

Db::execute("INSERT INTO qa_order_wedding_workspace(order_id,lead_staff_id,groom_name,bride_name,couple_share_token,ceremony_status,confirmed_version) VALUES(99,1,'林晨','陈曦','tok_legacy_p3','confirmed',2)");

$snapshot = static fn () => Db::query('SELECT id,order_id,groom_name,bride_name,ceremony_status,confirmed_version FROM qa_order_wedding_workspace ORDER BY id');
$before = $snapshot();

$dryOutput = $run(false);
$check(str_contains($dryOutput, 'CREATE TABLE') && !Db::query("SHOW TABLES LIKE 'qa_wedding_profile'"), '预检必须严格只读');

$run(true);
$check($before === $snapshot(), '第三期升级不得修改存量工作台数据');
$check((bool)Db::query("SHOW TABLES LIKE 'qa_wedding_profile'") && (bool)Db::query("SHOW TABLES LIKE 'qa_wedding_document_receipt'") && (bool)Db::query("SHOW TABLES LIKE 'qa_wedding_task'"), '第三期新表未创建');
$check(!preg_match('/CREATE TABLE|ALTER TABLE/', $run(true)) && $before === $snapshot(), '重复执行第三期迁移不幂等');

echo '第三期存量迁移演练通过，' . $count . ' 项' . PHP_EOL;
