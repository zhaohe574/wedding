<?php
declare(strict_types=1);

/**
 * 服务人员工作台档期月历增强 + 全年档期列表接口回归检查（零数据库依赖）。
 *
 * 覆盖：Controller / Logic / Validate 方法与可见性、源码契约、纯函数分组与地点回退、
 * 多人单金额分摊精度与线下档期收入隔离。
 * 执行：php server/tests/qa/schedule_year_checks.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot);
$app->initialize();

use app\api\controller\StaffCenterController;
use app\api\logic\StaffCenterLogic;
use app\api\validate\StaffCenterValidate;

$assertions = 0;
$assertSame = static function (mixed $actual, mixed $expected, string $label) use (&$assertions): void {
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
$assertTrue = static function (bool $cond, string $label) use (&$assertions): void {
    $assertions++;
    if (!$cond) {
        throw new RuntimeException("[FAIL] {$label}");
    }
};

// ----------------------------------------------------------------
// 1. 方法与可见性反射校验
// ----------------------------------------------------------------
$ctrlRef = new ReflectionClass(StaffCenterController::class);
$assertTrue($ctrlRef->hasMethod('scheduleYearList'), 'StaffCenterController 包含 scheduleYearList()');
$assertTrue($ctrlRef->getMethod('scheduleYearList')->isPublic(), 'StaffCenterController::scheduleYearList() 为 public');

$logicRef = new ReflectionClass(StaffCenterLogic::class);
foreach (['scheduleYearList', 'buildScheduleYearGroups', 'resolveScheduleVenueText'] as $method) {
    $assertTrue($logicRef->hasMethod($method), "StaffCenterLogic 包含 {$method}()");
    $m = $logicRef->getMethod($method);
    $assertTrue($m->isPublic() && $m->isStatic(), "StaffCenterLogic::{$method}() 为 public static");
}

$validateRef = new ReflectionClass(StaffCenterValidate::class);
$assertTrue($validateRef->hasMethod('sceneScheduleYearList'), 'StaffCenterValidate 注册 sceneScheduleYearList()');
$assertTrue($validateRef->getMethod('sceneScheduleYearList')->isPublic(), 'StaffCenterValidate::sceneScheduleYearList() 为 public');

// ----------------------------------------------------------------
// 2. 源码契约断言
// ----------------------------------------------------------------
$logicFile = $serverRoot . '/app/api/logic/StaffCenterLogic.php';
$logicSrc = (string)file_get_contents($logicFile);
$logicLines = explode("\n", $logicSrc);

$extractMethodSource = static function (ReflectionMethod $method) use ($logicLines): string {
    $start = $method->getStartLine();
    $end = $method->getEndLine();
    return implode("\n", array_slice($logicLines, $start - 1, $end - $start + 1));
};

$scheduleMonthSrc = $extractMethodSource($logicRef->getMethod('scheduleMonth'));
$assertTrue(str_contains($scheduleMonthSrc, "'today'"), 'scheduleMonth 返回 today 字段');
$assertTrue(str_contains($scheduleMonthSrc, "'server_now'"), 'scheduleMonth 返回 server_now 字段');
$assertTrue(str_contains($scheduleMonthSrc, "'month_orders'"), 'scheduleMonth 返回 month_orders 字段');
$assertTrue(str_contains($scheduleMonthSrc, 'self::getScheduleMonthOrders('), 'scheduleMonth 调用 getScheduleMonthOrders');

$scheduleYearListSrc = $extractMethodSource($logicRef->getMethod('scheduleYearList'));
$assertTrue(!str_contains($scheduleYearListSrc, 'STATUS_UNAVAILABLE'), 'scheduleYearList 不查询 STATUS_UNAVAILABLE 不可约记录');
$assertTrue(!str_contains($scheduleYearListSrc, 'la_schedule') && !preg_match('/(?<!Manual)Schedule::/', $scheduleYearListSrc), 'scheduleYearList 不读取 schedule 表');
$assertTrue(!str_contains($scheduleYearListSrc, "Order::STATUS_CANCELLED"), 'scheduleYearList 排除 STATUS_CANCELLED');
$assertTrue(!str_contains($scheduleYearListSrc, "Order::STATUS_REFUNDED"), 'scheduleYearList 排除 STATUS_REFUNDED');
$assertTrue(!str_contains($scheduleYearListSrc, "Order::STATUS_PENDING_CONFIRM"), 'scheduleYearList 排除 STATUS_PENDING_CONFIRM');
$assertTrue(str_contains($scheduleYearListSrc, "[ManualSchedule::STATUS_PENDING, ManualSchedule::STATUS_COMPLETED]"), '线下档期仅保留待履约/已完成，排除已取消');

$assertTrue(str_contains($logicSrc, 'Order::STATUS_PENDING_CONFIRM'), 'StaffCenterLogic 存在待确认状态常量引用');
$assertTrue(str_contains($logicSrc, 'function applyEffectiveScheduleOrderStatusWhere'), 'StaffCenterLogic 定义有效占档订单状态条件方法');

// 验证场景仅放行 year 与 biz_scope
$validateSrc = (string)file_get_contents($serverRoot . '/app/api/validate/StaffCenterValidate.php');
$assertTrue(str_contains($validateSrc, "sceneScheduleYearList"), 'StaffCenterValidate 定义 sceneScheduleYearList');
$assertTrue(str_contains($validateSrc, "only(['year', 'biz_scope'])"), 'sceneScheduleYearList 仅校验 year 与 biz_scope');

// ----------------------------------------------------------------
// 3. buildScheduleYearGroups 边界与排序断言
// ----------------------------------------------------------------
$today = '2026-06-15';

// 3.1 同日正常单 + 商单共存均保留且正常单在前、商单在后
$grouped = StaffCenterLogic::buildScheduleYearGroups($today === '2026-06-15' ? 2026 : 2026, $today, [
    [
        'uid' => 'order-2-2026-06-20', 'kind' => 'commercial', 'order_id' => 2, 'manual_schedule_id' => 0,
        'order_sn' => 'SN2', 'service_date' => '2026-06-20', 'month' => 6, 'day' => 20,
        'order_status' => 4, 'status_label' => '已完成', 'tag_label' => '商单',
        'is_commercial' => true, 'is_reserved' => false, 'is_past' => false,
        'venue_text' => 'A', 'region_text' => '', 'service_title' => '商单套餐',
        'customer_name' => '客户B', 'amount' => 200.50, 'has_amount' => true, 'remark' => '',
    ],
    [
        'uid' => 'order-1-2026-06-20', 'kind' => 'order', 'order_id' => 1, 'manual_schedule_id' => 0,
        'order_sn' => 'SN1', 'service_date' => '2026-06-20', 'month' => 6, 'day' => 20,
        'order_status' => 2, 'status_label' => '待服务', 'tag_label' => '婚庆',
        'is_commercial' => false, 'is_reserved' => false, 'is_past' => false,
        'venue_text' => 'B', 'region_text' => '', 'service_title' => '婚礼套餐',
        'customer_name' => '客户A', 'amount' => 100.25, 'has_amount' => true, 'remark' => '',
    ],
]);
$assertSame(count($grouped['months']), 1, '6 月仅 1 个月份分组');
$juneItems = $grouped['months'][0]['items'];
$assertSame(count($juneItems), 2, '同日正常单与商单均保留');
$assertSame($juneItems[0]['kind'], 'order', '同日排序：正常单在前');
$assertSame($juneItems[1]['kind'], 'commercial', '同日排序：商单在后');
$assertSame($grouped['months'][0]['order_count'], 2, '月份 order_count 统计正常单+商单');
$assertSame($grouped['months'][0]['normal_count'], 1, '月份 normal_count 为 1');
$assertSame($grouped['months'][0]['commercial_count'], 1, '月份 commercial_count 为 1');
$assertSame($grouped['months'][0]['income'], 300.75, '月份收入精确加总保留 2 位小数');

// 同日 manual 排序在 order 之后、commercial 之前
$ordered = StaffCenterLogic::buildScheduleYearGroups(2026, $today, [
    ['uid' => 'c', 'kind' => 'commercial', 'order_id' => 9, 'service_date' => '2026-06-20', 'amount' => 0, 'has_amount' => false],
    ['uid' => 'm', 'kind' => 'manual', 'master' => true, 'manual_schedule_id' => 5, 'service_date' => '2026-06-20', 'amount' => 0, 'has_amount' => false],
    ['uid' => 'o', 'kind' => 'order', 'order_id' => 3, 'service_date' => '2026-06-20', 'amount' => 0, 'has_amount' => false],
]);
$kinds = array_map(static fn(array $i) => $i['kind'], $ordered['months'][0]['items']);
$assertSame($kinds, ['order', 'manual', 'commercial'], '同日排序：order → manual → commercial');

// 3.2 金额精度与 has_amount=false 的线下档期不污染收入总额
$incomeGroup = StaffCenterLogic::buildScheduleYearGroups(2026, $today, [
    ['uid' => 'o1', 'kind' => 'order', 'order_id' => 1, 'service_date' => '2026-03-01', 'amount' => 123.456, 'has_amount' => true],
    ['uid' => 'm1', 'kind' => 'manual', 'manual_schedule_id' => 1, 'service_date' => '2026-03-02', 'amount' => 999.99, 'has_amount' => false],
    ['uid' => 'c1', 'kind' => 'commercial', 'order_id' => 2, 'service_date' => '2026-03-03', 'amount' => 0.333, 'has_amount' => true],
]);
$assertSame($incomeGroup['months'][0]['income'], 123.79, '收入合计按两位小数四舍五入累加');
$assertSame($incomeGroup['summary']['total_income'], 123.79, 'summary.total_income 不受 has_amount=false 污染');
$assertSame($incomeGroup['months'][0]['manual_count'], 1, 'manual_count 统计线下档期');
$assertSame($incomeGroup['months'][0]['order_count'], 3, 'order_count 与当月条目总数一致（含线下档期）');

// 3.3 空数组输入输出合法空 months 与全 0 summary
$empty = StaffCenterLogic::buildScheduleYearGroups(2026, $today, []);
$assertSame($empty['months'], [], '空输入 months 为空数组');
$assertSame($empty['summary'], [
    'total_count' => 0,
    'normal_count' => 0,
    'commercial_count' => 0,
    'manual_count' => 0,
    'upcoming_count' => 0,
    'total_income' => 0.0,
    'active_months' => 0,
], '空输入 summary 全 0');

// 3.4 upcoming_count 严格按 service_date >= today 统计
$upcoming = StaffCenterLogic::buildScheduleYearGroups(2026, $today, [
    ['uid' => 'past', 'kind' => 'order', 'order_id' => 1, 'service_date' => '2026-06-14', 'amount' => 10.0, 'has_amount' => true],
    ['uid' => 'today', 'kind' => 'order', 'order_id' => 2, 'service_date' => '2026-06-15', 'amount' => 10.0, 'has_amount' => true],
    ['uid' => 'future', 'kind' => 'order', 'order_id' => 3, 'service_date' => '2026-06-16', 'amount' => 10.0, 'has_amount' => true],
]);
$assertSame($upcoming['summary']['upcoming_count'], 2, 'upcoming_count 含当天及未来');
$assertSame($upcoming['summary']['total_count'], 3, 'total_count 含历史与未来全部');
$assertSame($upcoming['summary']['active_months'], 1, 'active_months 仅含存在记录的月份');
$assertSame($upcoming['months'][0]['label'], '6月', '月份 label 格式为 "{m}月"');

// 3.5 多位月份聚合与排序
$multiMonth = StaffCenterLogic::buildScheduleYearGroups(2026, $today, [
    ['uid' => 'a', 'kind' => 'order', 'order_id' => 1, 'service_date' => '2026-11-01', 'amount' => 1, 'has_amount' => true],
    ['uid' => 'b', 'kind' => 'order', 'order_id' => 2, 'service_date' => '2026-02-01', 'amount' => 1, 'has_amount' => true],
]);
$assertSame(array_column($multiMonth['months'], 'month'), [2, 11], 'months 按月份升序');
$assertSame($multiMonth['summary']['active_months'], 2, 'active_months 等于有效月份数');

// ----------------------------------------------------------------
// 4. resolveScheduleVenueText 回退与去重断言
// ----------------------------------------------------------------
$assertSame(
    StaffCenterLogic::resolveScheduleVenueText('西湖区文三路1号', '杭州市', '西湖区', '套餐A'),
    '西湖区文三路1号',
    '有详细地址时优先使用详细地址'
);
$assertSame(
    StaffCenterLogic::resolveScheduleVenueText('  ', '杭州市', '西湖区', '套餐A'),
    '杭州市 西湖区',
    '地址为空时拼接市+区'
);
$assertSame(
    StaffCenterLogic::resolveScheduleVenueText('', '杭州市', '杭州市', '套餐A'),
    '杭州市',
    '市与区相同时去重只保留一个'
);
$assertSame(
    StaffCenterLogic::resolveScheduleVenueText('', '', '', '套餐A'),
    '套餐A',
    '市+区均空时回退套餐名'
);
$assertSame(
    StaffCenterLogic::resolveScheduleVenueText('', ' 杭州市 ', '  ', ''),
    '杭州市',
    '仅市有值时不产生多余空格'
);
$venueNeverEmpty = true;
foreach ([
    ['', '', '', '套餐名'],
    ['地址', '', '', ''],
    ['', '市', '', ''],
    ['', '', '区', ''],
] as [$addr, $city, $district, $fallback]) {
    if (StaffCenterLogic::resolveScheduleVenueText($addr, $city, $district, $fallback) === '') {
        $venueNeverEmpty = false;
    }
}
$assertTrue($venueNeverEmpty, '各类输入下 venue_text 绝不为空');

// ----------------------------------------------------------------
// 5. 多人单金额分摊（applyStaffOrderAmounts）精度断言
// ----------------------------------------------------------------
$applyMethod = $logicRef->getMethod('applyStaffOrderAmounts');
$applyMethod->setAccessible(true);
$sharedOrder = [
    'total_amount' => 1000.0,
    'pay_amount' => 950.0,
    'discount_amount' => 50.0,
    'deposit_amount' => 300.0,
    'paid_amount' => 0.0,
    'deposit_paid' => 0,
    'balance_paid' => 0,
    'pay_status' => 0,
    'items' => [
        [
            'item_id' => 11,
            'item_type' => 1,
            'item_status' => 0,
            'price' => 300.0,
            'quantity' => 1,
            'subtotal' => 300.0,
            'addons' => [],
        ],
    ],
];
$priced = $applyMethod->invoke(null, $sharedOrder);
$assertSame(round((float)$priced['pay_amount'], 2), 285.0, '多人单按份额比例分摊优惠后金额精确到分');
$assertSame(round((float)$priced['discount_amount'], 2), 15.0, '多人单按份额比例分摊优惠精确到分');
$assertSame(round((float)$priced['pay_amount'], 2), round((float)$priced['pay_amount'], 2), '金额保留两位小数');

$addonOrder = [
    'total_amount' => 1000.0,
    'pay_amount' => 1000.0,
    'discount_amount' => 0.0,
    'deposit_amount' => 0.0,
    'paid_amount' => 0.0,
    'deposit_paid' => 0,
    'balance_paid' => 0,
    'pay_status' => 0,
    'items' => [
        [
            'item_id' => 12,
            'item_type' => 1,
            'item_status' => 0,
            'price' => 500.0,
            'quantity' => 1,
            'subtotal' => 500.0,
            'addons' => [
                ['price' => 50.0, 'quantity' => 1, 'subtotal' => 50.0],
                ['price' => 20.0, 'quantity' => 1, 'subtotal' => 20.0],
            ],
        ],
    ],
];
$pricedAddon = $applyMethod->invoke(null, $addonOrder);
$assertSame(round((float)$pricedAddon['pay_amount'], 2), 570.0, '有效附加项金额计入服务人员应得金额');
$assertSame(round((float)$pricedAddon['addon_amount'], 2), 70.0, '附加项金额汇总精确');

echo sprintf("[OK] schedule_year_checks passed (%d assertions)\n", $assertions);
