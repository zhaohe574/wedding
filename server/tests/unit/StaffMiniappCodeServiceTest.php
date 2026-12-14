<?php
declare(strict_types=1);

/**
 * 服务人员专属小程序码服务单元测试。
 *
 * 覆盖：scene 生成、环境版本白名单、本地缓存命中、强制刷新、异常降级。
 * 直接执行：
 *   php server/tests/unit/StaffMiniappCodeServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once dirname(__DIR__) . '/support/TestDbBootstrap.php';
$testDb = WeddingTestDbBootstrap::boot('staff_code');

use app\common\service\StaffMiniappCodeService;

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

// 合法 PNG 魔数 + 超过 256 字节的二进制流
$pngBytes = "\x89PNG\r\n\x1a\n" . str_repeat('png-payload-', 60);
$createdFiles = [];
$failure = null;

try {
    // ----------------------------------------------------------------
    // 1. buildScene：scene 结构与长度约束
    // ----------------------------------------------------------------
    $scene = StaffMiniappCodeService::buildScene(123);
    $assertSame('id=123&s=1', $scene, 'buildScene 输出 id=123&s=1');
    $assertTrue(strlen($scene) <= 32, 'scene 长度不超过 32');

    // ----------------------------------------------------------------
    // 2. resolveEnvVersion：默认值、白名单与归一化
    // ----------------------------------------------------------------
    $assertSame('trial', StaffMiniappCodeService::resolveEnvVersion('trial'), '显式 override=trial');
    $assertSame('develop', StaffMiniappCodeService::resolveEnvVersion(' DEVELOP '), 'override 大小写与空格归一化');
    $assertSame('release', StaffMiniappCodeService::resolveEnvVersion('bogus'), '非法 override 回落 release');
    $assertTrue(
        in_array(StaffMiniappCodeService::resolveEnvVersion(), ['release', 'trial', 'develop'], true),
        '默认环境版本在白名单内'
    );

    // ----------------------------------------------------------------
    // 3. 注入生成器：首次生成、本地缓存命中、强制刷新
    // ----------------------------------------------------------------
    $callCount = 0;
    StaffMiniappCodeService::setCodeGenerator(
        static function (string $sceneArg, string $pageArg, array $optionsArg) use (&$callCount, $pngBytes): string {
            $callCount++;
            if ($sceneArg !== 'id=321&s=1') {
                throw new RuntimeException('生成器 scene 参数不符：' . $sceneArg);
            }
            if ($pageArg !== StaffMiniappCodeService::STAFF_DETAIL_PAGE) {
                throw new RuntimeException('生成器 page 参数不符：' . $pageArg);
            }
            if (($optionsArg['env_version'] ?? '') !== 'release') {
                throw new RuntimeException('生成器 env_version 参数不符');
            }
            return $pngBytes;
        }
    );

    $first = StaffMiniappCodeService::getStaffDetailCode(321);
    $assertSame(StaffMiniappCodeService::SOURCE_STAFF_MNP, $first['source'], '首次生成 source=staff_mnp');
    $assertTrue(trim((string)$first['relative_path']) !== '', '首次生成 relative_path 非空');
    $assertTrue(trim((string)$first['url']) !== '', '首次生成 url 非空');
    $assertSame(1, $callCount, '首次调用生成器 1 次');
    $createdFiles[] = public_path() . ltrim((string)$first['relative_path'], '/');

    $second = StaffMiniappCodeService::getStaffDetailCode(321);
    $assertSame(StaffMiniappCodeService::SOURCE_STAFF_MNP, $second['source'], '缓存命中 source=staff_mnp');
    $assertSame(1, $callCount, '缓存命中不再调用生成器');
    $assertSame($first['relative_path'], $second['relative_path'], '缓存命中相对路径一致');

    $third = StaffMiniappCodeService::getStaffDetailCode(321, true);
    $assertSame(2, $callCount, '强制刷新重新调用生成器');
    $assertSame(StaffMiniappCodeService::SOURCE_STAFF_MNP, $third['source'], '强制刷新 source=staff_mnp');

    // ----------------------------------------------------------------
    // 4. 生成器抛异常：不向外抛错，优雅降级并返回 error
    // ----------------------------------------------------------------
    StaffMiniappCodeService::setCodeGenerator(static function (): string {
        throw new RuntimeException('mock 生成失败');
    });

    $fallback = StaffMiniappCodeService::getStaffDetailCode(322);
    $assertTrue(
        in_array(
            $fallback['source'],
            [StaffMiniappCodeService::SOURCE_GLOBAL_FALLBACK, StaffMiniappCodeService::SOURCE_NONE],
            true
        ),
        '异常降级 source 为 global_fallback 或 none'
    );
    $assertTrue(trim((string)$fallback['error']) !== '', '异常降级 error 非空');
    $assertSame('id=322&s=1', $fallback['scene'], '异常降级 scene 保持一致');
} catch (Throwable $e) {
    $failure = $e;
} finally {
    StaffMiniappCodeService::setCodeGenerator(null);
    foreach ($createdFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

if ($failure !== null) {
    fwrite(STDERR, $failure->getMessage() . PHP_EOL);
    exit(1);
}

echo 'StaffMiniappCodeServiceTest: ' . $assertions . ' assertions passed' . PHP_EOL;
exit(0);
