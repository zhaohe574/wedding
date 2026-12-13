<?php
declare(strict_types=1);

/**
 * 婚礼写库单测隔离守卫纯内存 + 子进程拒跑单测（Batch 12 / P1-11）。
 *
 * 严禁连接或写入任何数据库！仅加载 TestDbBootstrap 的纯静态安全守卫，
 * 验证：端口守卫、库名守卫、随机 ID 互异、以及 4 个婚礼写库脚本在
 * 未设端口 / 端口为 3306 时一律非 0 退出（零触库拒绝）。
 *
 * 直接执行：
 *   php server/tests/unit/TestDbIsolationGuardTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'TestDbBootstrap.php';

$serverRoot = dirname(__DIR__, 2);
$assertions = 0;

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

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

// ---------------------------------------------------------------------------
// 1. validateTestPort：拒绝非法 / 空 / 3306，放行合法非 3306 端口
// ---------------------------------------------------------------------------
foreach ([null, '', '0', '-1', '3306', 'abc', '70000'] as $badPort) {
    $rejected = false;
    $message = '';
    try {
        WeddingTestDbBootstrap::validateTestPort($badPort);
    } catch (\RuntimeException $error) {
        $rejected = true;
        $message = $error->getMessage();
    }
    $assertTrue($rejected, 'validateTestPort 拒绝 ' . var_export($badPort, true));
    $assertTrue(
        strpos($message, 'WEDDING_TEST_MYSQL_PORT') !== false,
        '拒绝提示包含 WEDDING_TEST_MYSQL_PORT（入参 ' . var_export($badPort, true) . '）'
    );
}

$assertSame(3307, WeddingTestDbBootstrap::validateTestPort('3307'), 'validateTestPort 放行 3307');
$assertSame(13306, WeddingTestDbBootstrap::validateTestPort('13306'), 'validateTestPort 放行 13306');

// ---------------------------------------------------------------------------
// 2. assertSafeDatabaseName：拒绝非隔离库名，放行临时库名
// ---------------------------------------------------------------------------
foreach (['wedding', 'mysql', 'likeadmin', 'wedding_prod', 'wedding_test_; DROP'] as $badName) {
    $rejected = false;
    try {
        WeddingTestDbBootstrap::assertSafeDatabaseName($badName);
    } catch (\RuntimeException $error) {
        $rejected = true;
    }
    $assertTrue($rejected, 'assertSafeDatabaseName 拒绝 ' . var_export($badName, true));
}

$ephemeral = WeddingTestDbBootstrap::buildEphemeralDbName('arsenal');
$safeEphemeral = true;
try {
    WeddingTestDbBootstrap::assertSafeDatabaseName($ephemeral);
} catch (\RuntimeException $error) {
    $safeEphemeral = false;
}
$assertTrue($safeEphemeral, 'assertSafeDatabaseName 放行 buildEphemeralDbName 生成的临时库名');
$assertTrue(
    (bool)preg_match('/^wedding_test_[a-z0-9_]{3,56}$/', $ephemeral),
    'buildEphemeralDbName 生成的库名符合隔离命名规范'
);

// ---------------------------------------------------------------------------
// 3. uniqueRandomIds：3 个互异且落在合法区间
// ---------------------------------------------------------------------------
$ids = WeddingTestDbBootstrap::uniqueRandomIds(3);
$assertSame(3, count($ids), 'uniqueRandomIds(3) 返回 3 个 ID');
$assertSame(3, count(array_unique($ids)), 'uniqueRandomIds(3) 返回互异 ID');
foreach ($ids as $id) {
    $assertTrue(is_int($id) && $id >= 900000 && $id <= 999999, '随机 ID 落在合法区间：' . $id);
}

// ---------------------------------------------------------------------------
// 4. 实机子进程逆向拒绝验证 + 源码检查
// ---------------------------------------------------------------------------
$weddingTests = [
    'WeddingArsenalServiceTest',
    'WeddingWorkspaceServiceTest',
    'WeddingTimelineServiceTest',
    'WeddingLiveExecutionServiceTest',
];

$runSubprocess = static function (string $test, array $envOverrides) use ($serverRoot): array {
    $env = array_merge(getenv(), $envOverrides);
    $command = [
        PHP_BINARY,
        $serverRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'unit' . DIRECTORY_SEPARATOR . $test . '.php',
    ];
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $serverRoot,
        $env
    );
    if (!is_resource($process)) {
        return [9999, '（无法启动子进程）'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [$exitCode, (string)$stdout . "\n" . (string)$stderr];
};

foreach ([['WEDDING_TEST_MYSQL_PORT' => ''], ['WEDDING_TEST_MYSQL_PORT' => '3306']] as $envCase) {
    $caseLabel = $envCase['WEDDING_TEST_MYSQL_PORT'] === '' ? '空端口' : '端口 3306';
    foreach ($weddingTests as $test) {
        [$exitCode, $output] = $runSubprocess($test, $envCase);
        $assertTrue($exitCode !== 0, $test . ' 在' . $caseLabel . '下非 0 退出（实际退出码 ' . $exitCode . '）');
        $assertTrue(
            strpos($output, 'WEDDING_TEST_MYSQL_PORT') !== false || strpos($output, '3306') !== false,
            $test . ' 在' . $caseLabel . '下输出拒绝提示'
        );
    }
}

$forbiddenById = [
    'WeddingArsenalServiceTest' => ['990001'],
    'WeddingWorkspaceServiceTest' => ['991101'],
    'WeddingTimelineServiceTest' => ['992201'],
    'WeddingLiveExecutionServiceTest' => ['992801'],
];
foreach ($forbiddenById as $test => $ids) {
    $path = $serverRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'unit' . DIRECTORY_SEPARATOR . $test . '.php';
    $source = (string)file_get_contents($path);
    $assertTrue(strpos($source, '$app->initialize()') === false, $test . ' 不再包含 $app->initialize()');
    foreach ($ids as $id) {
        $assertTrue(strpos($source, $id) === false, $test . ' 不再包含硬编码 ' . $id);
    }
}

echo "OK: {$assertions} assertions passed\n";
