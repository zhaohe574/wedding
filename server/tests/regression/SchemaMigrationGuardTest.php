<?php
declare(strict_types=1);

use app\common\command\SchemaMigrate;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/../support/TestDbBootstrap.php';
$test = WeddingTestDbBootstrap::boot('migration');
$run = static function (array $args, int $expected) {
    $out = new Output('buffer');
    $code = (new SchemaMigrate())->run(new Input($args), $out);
    if ($code !== $expected) {
        throw new RuntimeException(implode(' ', $args) . ' 结果异常 ' . $out->fetch());
    }
};
try {
    $run(['--verify'], 0);
    Db::execute('ALTER TABLE qa_schema_migrations DROP INDEX idx_batch');
    $run(['--verify'], 1);
    Db::execute('DROP TABLE qa_schema_migrations');
    Db::name('config')->where(['type' => 'agreement', 'name' => 'privacy_content'])->delete();
    $run(['--status'], 0);
    $run([], 1);
    $run(['--mark-baseline'], 1);
    $run(['--status', '--apply'], 1);
    Db::name('config')->insert(['type' => 'agreement', 'name' => 'privacy_content', 'value' => '测试']);
    $run([], 0);
    if (Db::query("SHOW TABLES LIKE 'qa_schema_migrations'")) {
        throw new RuntimeException('预检误建台账');
    }
    echo "OK: 迁移基线、缺索引、预检零写入、禁止批量补登\n";
} finally {
    $test->teardown();
}
