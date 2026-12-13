<?php
declare(strict_types=1);

/**
 * 婚礼现场道具聚合优化与协作者索引化纯内存无库单测（P2-15，严禁连接或写入任何数据库）。
 *
 * 仅通过 vendor/autoload.php 加载服务类与模型类，调用纯静态方法：
 *   - WeddingLiveExecutionService::normalizePropsSummaryRow
 *   - OrderWeddingCollaborator::buildCollaboratorRows
 *   - WeddingWorkspaceQueryService::mergeUniqueOrderIds
 * 并用反射对源码接线做契约断言；不启动 ThinkPHP 应用、不触碰任何数据表。
 *
 * 直接执行：
 *   php server/tests/unit/WeddingLivePerfAndCollaboratorTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\model\wedding\OrderWeddingCollaborator;
use app\common\service\WeddingLiveExecutionService;
use app\common\service\WeddingWorkspaceQueryService;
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

$methodBody = static function (string $class, string $method): string {
    $rm = new ReflectionMethod($class, $method);
    $lines = file($rm->getFileName());
    return implode('', array_slice($lines, $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
};

// ---------------------------------------------------------------------------
// 1. normalizePropsSummaryRow 正反与边界
// ---------------------------------------------------------------------------
$assertSame(
    ['props_updated_at' => 0, 'critical_count' => 0, 'received_count' => 0, 'returned_count' => 0],
    WeddingLiveExecutionService::normalizePropsSummaryRow(null),
    '1. null 输入归全 0'
);
$assertSame(
    ['props_updated_at' => 0, 'critical_count' => 0, 'received_count' => 0, 'returned_count' => 0],
    WeddingLiveExecutionService::normalizePropsSummaryRow([]),
    '1. 空数组归全 0'
);
$assertSame(
    ['props_updated_at' => 1760000123, 'critical_count' => 5, 'received_count' => 3, 'returned_count' => 1],
    WeddingLiveExecutionService::normalizePropsSummaryRow([
        'max_update_time' => '1760000123',
        'critical_count' => '5',
        'received_count' => '3',
        'returned_count' => '1',
    ]),
    '1. PDO 字符串数字正确转整型'
);
$assertSame(
    ['props_updated_at' => 0, 'critical_count' => 0, 'received_count' => 0, 'returned_count' => 0],
    WeddingLiveExecutionService::normalizePropsSummaryRow([
        'max_update_time' => null,
        'critical_count' => null,
        'received_count' => null,
        'returned_count' => null,
    ]),
    '1. 空表 SUM() 返回 null 时归 0'
);
$assertSame(
    ['props_updated_at' => 0, 'critical_count' => 0, 'received_count' => 0, 'returned_count' => 0],
    WeddingLiveExecutionService::normalizePropsSummaryRow([
        'max_update_time' => -5,
        'critical_count' => -1,
        'received_count' => -99,
        'returned_count' => -3,
    ]),
    '1. 负异常值归 0'
);

// ---------------------------------------------------------------------------
// 2. buildCollaboratorRows 正反与边界
// ---------------------------------------------------------------------------
$assertSame(
    [],
    OrderWeddingCollaborator::buildCollaboratorRows(0, 100, [['staff_id' => 1, 'role' => 'mc']]),
    '2. workspaceId<=0 返回空数组'
);
$assertSame(
    [],
    OrderWeddingCollaborator::buildCollaboratorRows(1, 0, [['staff_id' => 1, 'role' => 'mc']]),
    '2. orderId<=0 返回空数组'
);

$rows = OrderWeddingCollaborator::buildCollaboratorRows(100, 200, [
    ['staff_id' => 10, 'role' => 'director'],
    ['staff_id' => 10, 'role' => 'director'],
    ['staff_id' => 10, 'role' => 'mc'],
    ['staff_id' => 0, 'role' => 'mc'],
    'not-an-array',
    ['staff_id' => 11, 'role' => 'unknown'],
], 1700000000);

$assertSame(3, count($rows), '2. 过滤 staff_id<=0 / 非数组 / 重复 (10,director) 去重后恰 3 条');
$assertSame(10, $rows[0]['staff_id'], '2. 首条 staff_id=10');
$assertSame('director', $rows[0]['role'], '2. 首条 role=director（重复项去重为 1 条）');
$assertSame(10, $rows[1]['staff_id'], '2. 次条 staff_id=10');
$assertSame('mc', $rows[1]['role'], '2. 次条 role=mc（同人双角色均保留）');
$assertSame(11, $rows[2]['staff_id'], '2. 末条 staff_id=11');
$assertSame('mc', $rows[2]['role'], '2. 末条非法角色 unknown 归一为 mc');
$assertSame(1700000000, $rows[0]['create_time'], '2. create_time 采用传入时间戳');
$assertSame(1700000000, $rows[0]['update_time'], '2. update_time 采用传入时间戳');
$assertSame(100, $rows[0]['workspace_id'], '2. workspace_id 落行');
$assertSame(200, $rows[0]['order_id'], '2. order_id 落行');

// ---------------------------------------------------------------------------
// 3. mergeUniqueOrderIds 合并去重 / 过滤 / 保持顺序
// ---------------------------------------------------------------------------
$assertSame(
    [1, 2, 4, 5, 6, 7],
    WeddingWorkspaceQueryService::mergeUniqueOrderIds(
        [1, '2', 0, -3, 4],
        [4, 5, '6'],
        [7, 1]
    ),
    '3. 多组来源合并去重、过滤 0/负数、字符串数值转整型并保持首次出现顺序'
);
$assertSame([], WeddingWorkspaceQueryService::mergeUniqueOrderIds([], [0, -1, -2]), '3. 全空 / 非法值返回空数组');
$assertSame([8], WeddingWorkspaceQueryService::mergeUniqueOrderIds([8]), '3. 单值正常返回');

// ---------------------------------------------------------------------------
// 4. 源码结构守卫（反射读取方法体，不触库）
// ---------------------------------------------------------------------------
$assembleBody = $methodBody(WeddingLiveExecutionService::class, 'assembleLiveState');
$assertTrue(str_contains($assembleBody, 'queryPropsSummary'), '4. assembleLiveState 调用 queryPropsSummary 聚合查询');
$assertTrue(!str_contains($assembleBody, '->count()'), '4. assembleLiveState 不再包含独立 count() 查询');

$queryPropsBody = $methodBody(WeddingLiveExecutionService::class, 'queryPropsSummary');
$assertTrue(str_contains($queryPropsBody, 'SUM(CASE WHEN'), '4. queryPropsSummary 使用 SUM(CASE WHEN 条件聚合');
$assertTrue(str_contains($queryPropsBody, 'HANDOVER_DIRECTOR_RECEIVED'), '4. queryPropsSummary 引用 HANDOVER_DIRECTOR_RECEIVED 常量');
$assertTrue(str_contains($queryPropsBody, 'HANDOVER_RETURNED'), '4. queryPropsSummary 引用 HANDOVER_RETURNED 常量');
$assertTrue(str_contains($queryPropsBody, 'fieldRaw'), '4. queryPropsSummary 使用 fieldRaw 表达式查询');

$resolveBody = $methodBody(WeddingWorkspaceQueryService::class, 'resolveStaffOrderIds');
$assertTrue(str_contains($resolveBody, 'OrderWeddingCollaborator::hasTable()'), '4. resolveStaffOrderIds 优先探测索引表');
$assertTrue(str_contains($resolveBody, 'listOrderIdsByStaff'), '4. resolveStaffOrderIds 走索引表快路径');
$assertTrue(str_contains($resolveBody, 'extra_collaborators_json'), '4. resolveStaffOrderIds 保留旧库 LIKE 兜底');

$saveMetaBody = $methodBody(WeddingWorkspaceService::class, 'saveWorkspaceMeta');
$assertTrue(str_contains($saveMetaBody, 'Db::transaction'), '4. saveWorkspaceMeta 事务内原子落库');
$assertTrue(str_contains($saveMetaBody, 'syncForWorkspace'), '4. saveWorkspaceMeta 事务内双写 syncForWorkspace');
$assertTrue(str_contains($saveMetaBody, 'extra_collaborators_json'), '4. saveWorkspaceMeta 保留 extra_collaborators_json 双写');

$listOrdersBody = $methodBody(WeddingWorkspaceService::class, 'listAccessibleOrders');
$assertTrue(str_contains($listOrdersBody, 'WeddingWorkspaceQueryService::listAccessibleOrders'), '4. listAccessibleOrders 薄委托查询子服务');

echo "OK: {$assertions} assertions passed\n";
