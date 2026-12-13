<?php
declare(strict_types=1);

/**
 * 定时任务调度开关与运行健康解耦 —— 纯内存无库单测。
 *
 * 不启动 ThinkPHP 应用、不连接/写入任何数据库，仅通过 vendor/autoload.php
 * 加载 CrontabEnum、Crontab 命令类与 Cron\CronExpression。
 *
 * 直接执行：
 *   php server/tests/unit/CrontabResilienceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\command\Crontab;
use app\common\enum\CrontabEnum;

$assertions = 0;

$assertSame = static function ($actual, $expected, string $label) use (&$assertions): void {
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

$assertFalse = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if ($condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

// ---- 1. 退避梯度 ----
$assertSame(0, Crontab::computeBackoffSeconds(0), 'computeBackoffSeconds(0) = 0');
$assertSame(60, Crontab::computeBackoffSeconds(1), 'computeBackoffSeconds(1) = 60');
$assertSame(120, Crontab::computeBackoffSeconds(2), 'computeBackoffSeconds(2) = 120');
$assertSame(300, Crontab::computeBackoffSeconds(3), 'computeBackoffSeconds(3) = 300');
$assertSame(600, Crontab::computeBackoffSeconds(4), 'computeBackoffSeconds(4) = 600');
$assertSame(900, Crontab::computeBackoffSeconds(5), 'computeBackoffSeconds(5) = 900');
$assertSame(900, Crontab::computeBackoffSeconds(6), 'computeBackoffSeconds(6) = 900');
$assertSame(900, Crontab::computeBackoffSeconds(7), 'computeBackoffSeconds(7) = 900');
$assertSame(0, Crontab::computeBackoffSeconds(-1), 'computeBackoffSeconds(-1) = 0');

// ---- 2. buildRunOutcomeUpdate：完全失败 / 部分失败 / 连续失败 3 次 ----
$now = 1700000000;

// 2.1 完全失败（连续失败 2 -> 3，退避 300）
$fullFail = Crontab::buildRunOutcomeUpdate(
    ['consecutive_fail_count' => 2],
    false,
    false,
    str_repeat('a', 300),
    7,
    $now,
    true
);
$assertFalse(array_key_exists('status', $fullFail), '完全失败绝不包含 status 键');
$assertSame(3, $fullFail['consecutive_fail_count'], '完全失败连续失败次数递增为 3');
$assertSame($now + 300, $fullFail['next_retry_time'], '完全失败退避按梯度推进（3 次 -> 300s）');
$assertSame(CrontabEnum::RUN_STATUS_FAILED, $fullFail['last_run_status'], '完全失败 last_run_status = 3');
$assertSame(7, $fullFail['backlog_count'], '完全失败准确记录积压数');
$assertTrue(strlen($fullFail['error']) <= 250, '超长错误文案截断至 <=250 字符');
$assertSame(250, strlen($fullFail['error']), '300 字符错误文案截断为 250 字符');

// 2.2 部分失败（连续失败 0 -> 1，退避 60，last_run_status = 2）
$partialFail = Crontab::buildRunOutcomeUpdate(
    ['consecutive_fail_count' => 0],
    false,
    true,
    '部分退款失败',
    3,
    $now,
    true
);
$assertFalse(array_key_exists('status', $partialFail), '部分失败绝不包含 status 键');
$assertSame(CrontabEnum::RUN_STATUS_PARTIAL_FAIL, $partialFail['last_run_status'], '部分失败 last_run_status = 2');
$assertSame(1, $partialFail['consecutive_fail_count'], '部分失败连续失败次数递增为 1');
$assertSame($now + 60, $partialFail['next_retry_time'], '部分失败退避 60s');
$assertSame(3, $partialFail['backlog_count'], '部分失败准确记录积压数');

// ---- 3. buildRunOutcomeUpdate：恢复成功 ----
$recovered = Crontab::buildRunOutcomeUpdate(
    ['consecutive_fail_count' => 5],
    true,
    false,
    '',
    0,
    $now,
    true
);
$assertFalse(array_key_exists('status', $recovered), '恢复成功绝不包含 status 键');
$assertSame(0, $recovered['consecutive_fail_count'], '恢复成功连续失败次数归零');
$assertSame(0, $recovered['next_retry_time'], '恢复成功退避时间归零');
$assertSame('', $recovered['error'], '恢复成功清空错误');
$assertSame($now, $recovered['last_success_time'], '恢复成功记录最近成功时间');
$assertSame(CrontabEnum::RUN_STATUS_SUCCESS, $recovered['last_run_status'], '恢复成功 last_run_status = 1');

// ---- 4. 无健康列旧表兼容 ----
$legacy = Crontab::buildRunOutcomeUpdate(
    ['consecutive_fail_count' => 1],
    false,
    false,
    '旧表错误',
    0,
    $now,
    false
);
$assertFalse(array_key_exists('status', $legacy), '无健康列旧表绝不包含 status 键');
$assertFalse(array_key_exists('last_run_status', $legacy), '无健康列旧表不返回 last_run_status');
$assertFalse(array_key_exists('next_retry_time', $legacy), '无健康列旧表不返回 next_retry_time');
$assertSame(['error'], array_keys($legacy), '无健康列旧表仅返回 error 键');
$assertSame('旧表错误', $legacy['error'], '无健康列旧表错误文案原样返回');

// ---- 5. shouldRunTask ----
// STOP 不跑
$r = Crontab::shouldRunTask(['status' => CrontabEnum::STOP], $now);
$assertFalse($r['run'], 'STOP 任务不运行');
$assertSame('disabled', $r['reason'], 'STOP 任务原因 = disabled');

// ERROR 不跑
$r = Crontab::shouldRunTask(['status' => CrontabEnum::ERROR], $now);
$assertFalse($r['run'], 'ERROR 任务不运行');
$assertSame('disabled', $r['reason'], 'ERROR 任务原因 = disabled');

// 退避冷却中
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'next_retry_time' => $now + 100], $now);
$assertFalse($r['run'], '退避冷却中不运行');
$assertSame('backoff', $r['reason'], '退避冷却原因 = backoff');

// 退避到期立即重试
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'next_retry_time' => $now - 100], $now);
$assertTrue($r['run'], '退避到期立即重试');
$assertSame('retry_due', $r['reason'], '退避到期原因 = retry_due');

// 首次空 last_time 初始化
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'last_time' => 0, 'expression' => '* * * * *'], $now);
$assertFalse($r['run'], '首次空 last_time 初始化不运行');
$assertSame('init_last_time', $r['reason'], '首次空 last_time 原因 = init_last_time');
$assertTrue(is_int($r['init_last_time']) && $r['init_last_time'] > 0, '首次空 last_time 返回有效初始化时间戳');

// cron 到期运行
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'last_time' => $now - 300, 'expression' => '* * * * *'], $now);
$assertTrue($r['run'], 'cron 到期运行');
$assertSame('cron_due', $r['reason'], 'cron 到期原因 = cron_due');

// cron 未到跳过
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'last_time' => $now + 600, 'expression' => '* * * * *'], $now);
$assertFalse($r['run'], 'cron 未到不运行');
$assertSame('not_due', $r['reason'], 'cron 未到原因 = not_due');

// 非法 cron 表达式单任务隔离，不抛出崩溃整个调度循环
$r = Crontab::shouldRunTask(['status' => CrontabEnum::START, 'last_time' => $now - 60, 'expression' => 'bad cron expr'], $now);
$assertFalse($r['run'], '非法 cron 表达式不运行且不抛异常');
$assertSame('invalid_expression', $r['reason'], '非法 cron 表达式原因 = invalid_expression');
$assertTrue(isset($r['error']) && $r['error'] !== '', '非法 cron 表达式携带错误说明');

// ---- 6. parseCommandMeta ----
$meta = Crontab::parseCommandMeta("开始处理\nCRONTAB_META:{\"backlog\":5,\"failed\":2}\n结束");
$assertSame(5, $meta['backlog'], 'parseCommandMeta 提取 backlog = 5');
$assertSame(2, $meta['failed'], 'parseCommandMeta 提取 failed = 2');
$assertSame("开始处理\n结束", $meta['clean_output'], 'parseCommandMeta 剥离元信息行');

$meta = Crontab::parseCommandMeta("CRONTAB_META:not-json\nok");
$assertSame(0, $meta['backlog'], '非法 JSON 时 backlog = 0');
$assertSame(0, $meta['failed'], '非法 JSON 时 failed = 0');
$assertSame('ok', $meta['clean_output'], '非法 JSON 元信息行被剥离');

$meta = Crontab::parseCommandMeta('');
$assertSame(0, $meta['backlog'], '空输出 backlog = 0');
$assertSame('', $meta['clean_output'], '空输出 clean_output 为空');

echo "OK: {$assertions} assertions passed\n";
