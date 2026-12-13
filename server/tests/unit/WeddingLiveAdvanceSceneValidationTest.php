<?php
declare(strict_types=1);

/**
 * 现场环节游标推进的目标合法性校验测试（纯内存，严禁连接或写入任何数据库）。
 *
 * 仅加载 WeddingLiveExecutionService 并调用纯静态方法 resolveValidSceneTarget，
 * 不启动 ThinkPHP 应用、不加载 vendor 自动加载、不触碰任何数据表。
 *
 * 直接执行：
 *   php server/tests/unit/WeddingLiveAdvanceSceneValidationTest.php
 */

require_once dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'common'
    . DIRECTORY_SEPARATOR . 'service'
    . DIRECTORY_SEPARATOR . 'WeddingLiveExecutionService.php';

use app\common\service\WeddingLiveExecutionService;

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

/** @var callable(callable, string): void */
$expectRuntime = static function (callable $handler, string $label) use (&$assertions): void {
    $assertions++;
    try {
        $handler();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('[FAIL] 期望抛出 RuntimeException：' . $label);
};

$scenes = [
    ['scene_no' => 1, 'title' => '新郎登场'],
    ['scene_no' => 2, 'title' => '新娘登场'],
    ['scene_no' => 3, 'title' => '交换信物'],
];

// ---- 1. 合法环节精确返回 current_scene 与 next_scene ----
$first = WeddingLiveExecutionService::resolveValidSceneTarget($scenes, 1);
$assertSame(1, (int)$first['current_live_scene_no'], '第 1 环游标回显 1');
$assertSame('新郎登场', (string)$first['current_scene']['title'], '第 1 环命中当前环节');
$assertSame('新娘登场', (string)$first['next_scene']['title'], '第 1 环命中下一环节');

$second = WeddingLiveExecutionService::resolveValidSceneTarget($scenes, 2);
$assertSame(2, (int)$second['current_live_scene_no'], '第 2 环游标回显 2');
$assertSame('新娘登场', (string)$second['current_scene']['title'], '第 2 环命中当前环节');
$assertSame('交换信物', (string)$second['next_scene']['title'], '第 2 环命中下一环节');

$last = WeddingLiveExecutionService::resolveValidSceneTarget($scenes, 3);
$assertSame(3, (int)$last['current_live_scene_no'], '末环节游标回显 3');
$assertSame('交换信物', (string)$last['current_scene']['title'], '末环节命中当前环节');
$assertSame(null, $last['next_scene'], '末环节无下一环节');

// ---- 2. sceneNo === 0 允许复位 ----
$reset = WeddingLiveExecutionService::resolveValidSceneTarget($scenes, 0);
$assertSame(0, (int)$reset['current_live_scene_no'], '复位游标为 0');
$assertSame(null, $reset['current_scene'], '复位时无当前环节');
$assertSame('新郎登场', (string)$reset['next_scene']['title'], '复位时下一环为第 1 环节');

// ---- 3. 非法目标环节抛 RuntimeException ----
$expectRuntime(static function () use ($scenes): void {
    WeddingLiveExecutionService::resolveValidSceneTarget($scenes, -1);
}, '负数环节编号被拒绝');

$expectRuntime(static function () use ($scenes): void {
    WeddingLiveExecutionService::resolveValidSceneTarget($scenes, 99);
}, '不存在的环节编号被拒绝');

// ---- 4. 乱序入参同样按 scene_no 精确命中最小下一环节 ----
$shuffled = [$scenes[2], $scenes[1], $scenes[0]]; // [3, 2, 1]
$mixed1 = WeddingLiveExecutionService::resolveValidSceneTarget($shuffled, 1);
$assertSame('新郎登场', (string)$mixed1['current_scene']['title'], '倒序入参仍命中第 1 环');
$assertSame(2, (int)$mixed1['next_scene']['scene_no'], '倒序入参第 1 环的下一环必为最小大于 1 的第 2 环而非第 3 环');
$mixed2 = WeddingLiveExecutionService::resolveValidSceneTarget($shuffled, 2);
$assertSame('新娘登场', (string)$mixed2['current_scene']['title'], '倒序入参仍命中第 2 环');
$assertSame('交换信物', (string)$mixed2['next_scene']['title'], '倒序入参仍命中第 3 环');
$assertTrue($mixed2['next_scene']['scene_no'] > $mixed2['current_scene']['scene_no'], '下一环节编号严格大于当前环节');

echo "OK: {$assertions} assertions passed\n";
