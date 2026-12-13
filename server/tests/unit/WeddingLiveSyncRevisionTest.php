<?php
declare(strict_types=1);

/**
 * 婚礼现场单调修订号同步纯内存无库单测（P1-08，严禁连接或写入任何数据库）。
 *
 * 仅通过 vendor/autoload.php 加载服务类与模型类，调用纯静态方法
 * WeddingLiveExecutionService::resolveSyncDiffDecision，并用反射对源码接线做契约断言；
 * 不启动 ThinkPHP 应用、不触碰任何数据表。
 *
 * 覆盖 5 类审计缺陷 + 兼容降级 + 源码接线：
 *   1. 空列表首次新增（since_rev=0 -> cur_rev=1，即使 since_at=0 也要下发）
 *   2. 同秒连续二次修改（时间戳相等，修订号递增仍下发）
 *   3. 删除最后一条数据（MAX(update_time) 归零，修订号仍递增下发）
 *   4. 删除最新一条数据（MAX(update_time) 倒退，修订号仍递增下发）
 *   5. 无变更命中（since_rev === cur_rev，0===0 与 5===5 均不下发）
 *   6. 方案变更（since_program_rev !== cur_program_rev）
 *   7. 旧客户端向后兼容（since_*_rev 为 null 或 useRevisions=false 降级旧时间戳协议）
 *   8. 源码接线契约断言（模型 / 控制器 / 三服务关键写方法均接入 bumpRevision）
 *
 * 直接执行：
 *   php server/tests/unit/WeddingLiveSyncRevisionTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\api\controller\WeddingLiveController;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\service\WeddingLiveExecutionService;
use app\common\service\WeddingTimelineService;
use app\common\service\WeddingWorkspaceService;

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

/** @var callable(array,array,array,array,bool): array */
$decide = static function (
    array $currentRevs,
    array $sinceRevs,
    array $currentTimestamps = [],
    array $sinceTimestamps = [],
    bool $useRevisions = true
): array {
    return WeddingLiveExecutionService::resolveSyncDiffDecision(
        $currentRevs,
        $sinceRevs,
        $currentTimestamps,
        $sinceTimestamps,
        $useRevisions
    );
};

// ---------------------------------------------------------------------------
// 1. 空列表首次新增：since_rev=0 -> cur_rev=1，即使 since_at=0 也必须下发
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 0, 'timeline_rev' => 1, 'props_rev' => 1],
    ['timeline_rev' => 0, 'props_rev' => 0],
    [],
    [],
    true
);
$assertSame(true, $d['send_props'], '1. 空列表首次新增 props：0->1 下发');
$assertSame(true, $d['send_timeline'], '1. 空列表首次新增 timeline：0->1 下发');
$assertSame(false, $d['program_changed'], '1. 未传 since_program_rev 时方案不误判');

// ---------------------------------------------------------------------------
// 2. 同秒连续二次修改：时间戳相等，修订号 1->3 仍下发
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 0, 'timeline_rev' => 3, 'props_rev' => 3],
    ['timeline_rev' => 1, 'props_rev' => 1],
    ['timeline_updated_at' => 1734000000, 'props_updated_at' => 1734000000],
    ['timeline_updated_at' => 1734000000, 'props_updated_at' => 1734000000],
    true
);
$assertSame(true, $d['send_props'], '2. 同秒二次修改 props：1->3 下发');
$assertSame(true, $d['send_timeline'], '2. 同秒二次修改 timeline：1->3 下发');

// ---------------------------------------------------------------------------
// 3. 删除最后一条数据：cur_ts 归零，修订号 3->4 仍下发
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 0, 'timeline_rev' => 4, 'props_rev' => 4],
    ['timeline_rev' => 3, 'props_rev' => 3],
    ['timeline_updated_at' => 0, 'props_updated_at' => 0],
    ['timeline_updated_at' => 1734000050, 'props_updated_at' => 1734000050],
    true
);
$assertSame(true, $d['send_props'], '3. 删除最后一条 props：3->4 下发');
$assertSame(true, $d['send_timeline'], '3. 删除最后一条 timeline：3->4 下发');

// ---------------------------------------------------------------------------
// 4. 删除最新一条数据：cur_ts 倒退，修订号 4->5 仍下发
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 0, 'timeline_rev' => 5, 'props_rev' => 5],
    ['timeline_rev' => 4, 'props_rev' => 4],
    ['timeline_updated_at' => 1734000010, 'props_updated_at' => 1734000010],
    ['timeline_updated_at' => 1734000050, 'props_updated_at' => 1734000050],
    true
);
$assertSame(true, $d['send_timeline'], '4. 删除最新一条 timeline：4->5 下发');
$assertSame(true, $d['send_props'], '4. 删除最新一条 props：4->5 下发');

// ---------------------------------------------------------------------------
// 5. 无变更命中：since_rev === cur_rev（0===0 与 5===5）均不下发
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 0, 'timeline_rev' => 0, 'props_rev' => 0],
    ['program_rev' => 0, 'timeline_rev' => 0, 'props_rev' => 0],
    [],
    [],
    true
);
$assertSame(false, $d['send_timeline'], '5. 无变更 0===0 timeline 不下发');
$assertSame(false, $d['send_props'], '5. 无变更 0===0 props 不下发');
$assertSame(false, $d['program_changed'], '5. 无变更 0===0 方案不误判');

$d = $decide(
    ['program_rev' => 5, 'timeline_rev' => 5, 'props_rev' => 5],
    ['program_rev' => 5, 'timeline_rev' => 5, 'props_rev' => 5],
    ['timeline_updated_at' => 1734000000, 'props_updated_at' => 1734000000],
    ['timeline_updated_at' => 1734000000, 'props_updated_at' => 1734000000],
    true
);
$assertSame(false, $d['send_timeline'], '5. 无变更 5===5 timeline 不下发');
$assertSame(false, $d['send_props'], '5. 无变更 5===5 props 不下发');
$assertSame(false, $d['program_changed'], '5. 无变更 5===5 方案不误判');

// ---------------------------------------------------------------------------
// 6. 方案变更：since_program_rev=2 -> cur_program_rev=3
// ---------------------------------------------------------------------------
$d = $decide(
    ['program_rev' => 3, 'timeline_rev' => 0, 'props_rev' => 0],
    ['program_rev' => 2, 'timeline_rev' => 0, 'props_rev' => 0],
    [],
    [],
    true
);
$assertSame(true, $d['program_changed'], '6. 方案变更 2->3 program_changed=true');

// ---------------------------------------------------------------------------
// 7. 旧客户端向后兼容：since_*_rev 为 null 或 useRevisions=false 降级旧时间戳协议
// ---------------------------------------------------------------------------
$d = $decide(
    [],
    [],
    ['program_updated_at' => 200, 'timeline_updated_at' => 200, 'props_updated_at' => 200],
    ['program_updated_at' => 100, 'timeline_updated_at' => 100, 'props_updated_at' => 100],
    false
);
$assertSame(true, $d['send_timeline'], '7. 旧协议 useRevisions=false timeline 按时间戳下发');
$assertSame(true, $d['send_props'], '7. 旧协议 useRevisions=false props 按时间戳下发');
$assertSame(true, $d['program_changed'], '7. 旧协议 useRevisions=false program 按时间戳判定');

$d = $decide(
    ['program_rev' => 3, 'timeline_rev' => 3, 'props_rev' => 3],
    ['program_rev' => null, 'timeline_rev' => null, 'props_rev' => null],
    ['program_updated_at' => 200, 'timeline_updated_at' => 200, 'props_updated_at' => 200],
    ['program_updated_at' => 100, 'timeline_updated_at' => 100, 'props_updated_at' => 100],
    true
);
$assertSame(true, $d['send_timeline'], '7. 旧客户端 since_*_rev=null 降级 timeline 按时间戳下发');
$assertSame(true, $d['send_props'], '7. 旧客户端 since_*_rev=null 降级 props 按时间戳下发');
$assertSame(true, $d['program_changed'], '7. 旧客户端 since_program_rev=null 降级 program 按时间戳判定');

$d = $decide(
    [],
    [],
    ['timeline_updated_at' => 200, 'props_updated_at' => 200],
    ['timeline_updated_at' => 0, 'props_updated_at' => 0],
    false
);
$assertSame(false, $d['send_timeline'], '7. 旧协议 since_at=0 不误发 timeline');
$assertSame(false, $d['send_props'], '7. 旧协议 since_at=0 不误发 props');

// ---------------------------------------------------------------------------
// 8. 源码接线契约断言（反射读取方法体，不触库）
// ---------------------------------------------------------------------------
$methodBody = static function (string $class, string $method): string {
    $rm = new ReflectionMethod($class, $method);
    $lines = file($rm->getFileName());
    return implode('', array_slice($lines, $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
};

$assertSame(
    ['program_rev', 'timeline_rev', 'props_rev'],
    OrderWeddingWorkspace::REVISION_FIELDS,
    '8. OrderWeddingWorkspace 声明 REVISION_FIELDS 白名单'
);

$assertTrue(
    str_contains($methodBody(OrderWeddingWorkspace::class, 'hasRevisionColumns'), 'SHOW COLUMNS'),
    '8. hasRevisionColumns 通过 SHOW COLUMNS 探测列存在'
);
$assertTrue(
    str_contains($methodBody(OrderWeddingWorkspace::class, 'hasRevisionColumns'), 'program_rev'),
    '8. hasRevisionColumns 校验 program_rev 列'
);

$bumpBody = $methodBody(OrderWeddingWorkspace::class, 'bumpRevision');
$assertTrue(str_contains($bumpBody, 'Db::raw'), '8. bumpRevision 使用 Db::raw 原子自增');
$assertTrue(str_contains($bumpBody, 'REVISION_FIELDS'), '8. bumpRevision 按 REVISION_FIELDS 白名单过滤');
$assertTrue(str_contains($bumpBody, 'update_time'), '8. bumpRevision 同步刷新 update_time');

$controllerBody = $methodBody(WeddingLiveController::class, 'optionalNonNegativeIntParam');
$assertTrue(str_contains($controllerBody, '=== null'), '8. 控制器区分 null 与 0（未传返回 null）');
$assertTrue(str_contains($controllerBody, 'is_numeric($raw)'), '8. 控制器拒收非数字参数（防 undefined 误转为 0）');
$assertTrue(str_contains($controllerBody, '$value >= 0 ? $value : null'), '8. 控制器仅接受非负整数修订号并显式保留 0');

foreach ([
    'advanceLiveScene' => '8. advanceLiveScene 推进 program_rev',
    'updatePropHandover' => '8. updatePropHandover 推进 props_rev',
] as $method => $label) {
    $assertTrue(str_contains($methodBody(WeddingLiveExecutionService::class, $method), 'bumpRevision'), $label);
}

foreach ([
    'applyDayPlanTemplates' => '8. applyDayPlanTemplates 推进修订号',
    'saveTimelineNodes' => '8. saveTimelineNodes 推进修订号',
    'shiftTimelineCascade' => '8. shiftTimelineCascade 推进修订号',
    'resetTimelineDelay' => '8. resetTimelineDelay 推进修订号',
    'toggleTimelineDone' => '8. toggleTimelineDone 推进修订号',
    'coupleSaveTimelineNode' => '8. coupleSaveTimelineNode 推进修订号',
    'coupleDeleteTimelineNode' => '8. coupleDeleteTimelineNode 推进修订号',
    'saveMaterialsByStaff' => '8. saveMaterialsByStaff 推进修订号',
    'coupleUpdateMaterial' => '8. coupleUpdateMaterial 推进修订号',
    'coupleSaveMaterial' => '8. coupleSaveMaterial 推进修订号',
    'coupleDeleteMaterial' => '8. coupleDeleteMaterial 推进修订号',
] as $method => $label) {
    $assertTrue(str_contains($methodBody(WeddingTimelineService::class, $method), 'bumpRevision'), $label);
}

foreach ([
    'publishProgram' => '8. publishProgram 推进 program_rev',
    'coupleConfirmFinal' => '8. coupleConfirmFinal 推进 program_rev',
    'coupleSwapTrack' => '8. coupleSwapTrack 推进 program_rev',
    'coupleSceneFeedback' => '8. coupleSceneFeedback 推进 program_rev',
    'coupleBatchConfirmScenes' => '8. coupleBatchConfirmScenes 推进 program_rev',
    'applyFlowTemplate' => '8. applyFlowTemplate 推进 program_rev',
    'saveProgramDraft' => '8. saveProgramDraft 推进 program_rev',
] as $method => $label) {
    $assertTrue(str_contains($methodBody(WeddingWorkspaceService::class, $method), 'bumpRevision'), $label);
}

echo "OK: {$assertions} assertions passed\n";
