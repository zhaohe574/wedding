<?php
declare(strict_types=1);

/**
 * 人员推荐排序引擎纯函数单元测试（零数据库）。
 *
 * 直接执行：
 *   php server/tests/unit/StaffRankServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot);
$app->initialize();

use app\common\service\StaffRankService;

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

$assertNear = static function (float $actual, float $expected, string $label, float $epsilon = 0.01) use (&$assertions): void {
    $assertions++;
    if (abs($actual - $expected) > $epsilon) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s (+-%s)\n  actual:   %s",
            $label,
            $expected,
            $epsilon,
            $actual
        ));
    }
};

$candidate = static function (array $overrides = []): array {
    return array_merge([
        'id' => 1,
        'is_top' => 0,
        'top_sort' => 0,
        'is_recommend' => 0,
        'sort' => 0,
        'rating' => 0.0,
        'review_count' => 0,
        'order_count' => 0,
        'experience_years' => 0,
        'favorite_count' => 0,
        'view_count' => 0,
        'create_time' => 0,
        'has_real_avatar' => true,
        'has_price' => true,
        'price' => 1000.0,
        'has_list_intro' => true,
        'has_profile' => true,
        'work_count' => 3,
        'badge_count' => 0,
        'max_badge_sort' => 0,
        'name' => '',
        'list_intro' => '',
        'profile' => '',
        'matched_tag_count' => 0,
        'requested_tag_count' => 0,
        'badge_or_tag_keyword_hit' => false,
    ], $overrides);
};

$balanced = [
    'preset' => 'balanced',
    'rotation_enabled' => 1,
    'rotation_window_hours' => 2,
    'rotation_bucket_size' => 5,
    'recommend_bonus' => 15,
    'newcomer_boost_enabled' => 1,
    'manual_sort_cap' => 10,
];
$now = strtotime('2026-12-07 15:00:00');

// ---- 1. 置顶硬锁定：置顶层永不轮换，层内 top_sort DESC -> total_score DESC -> id DESC ----
$topPool = [
    $candidate(['id' => 5, 'is_top' => 1, 'top_sort' => 10, 'rating' => 5.0, 'review_count' => 40, 'order_count' => 40]),
    $candidate(['id' => 6, 'is_top' => 1, 'top_sort' => 20]),
    $candidate(['id' => 7, 'is_top' => 1, 'top_sort' => 20]),
    $candidate(['id' => 11, 'rating' => 5.0, 'review_count' => 60, 'order_count' => 60, 'experience_years' => 10]),
    $candidate(['id' => 12, 'rating' => 4.9, 'review_count' => 30]),
];
$topSeedA = StaffRankService::sortCandidates($topPool, 'default', $balanced, 'seed_a', ['now' => $now]);
$topSeedB = StaffRankService::sortCandidates($topPool, 'default', $balanced, 'seed_b', ['now' => $now]);
$assertSame([7, 6, 5], array_slice($topSeedA['ids'], 0, 3), '置顶层按 top_sort DESC、同权按 id DESC');
$assertSame(array_slice($topSeedA['ids'], 0, 3), array_slice($topSeedB['ids'], 0, 3), '切换 rank_seed 置顶层顺序完全不变');
$assertSame([11, 12], array_slice($topSeedA['ids'], 3), '非置顶高口碑不得越过置顶层');

// ---- 2. 推荐加分：非硬置顶，可被高口碑高场次反超；同等质量推荐号领先 ----
$recommendLow = $candidate(['id' => 21, 'is_recommend' => 1, 'rating' => 0, 'review_count' => 0, 'order_count' => 0]);
$normalGood = $candidate(['id' => 22, 'rating' => 4.9, 'review_count' => 30, 'order_count' => 30, 'experience_years' => 5]);
$recommendBattle = StaffRankService::sortCandidates([$recommendLow, $normalGood], 'default', $balanced, 'seed_recommend', ['now' => $now]);
$assertSame(22, $recommendBattle['ids'][0], '低质量推荐号可被高口碑高场次普通老师反超');

$normalTwin = $candidate(['id' => 23, 'rating' => 4.7, 'review_count' => 12, 'order_count' => 8]);
$recommendTwin = $candidate(['id' => 24, 'is_recommend' => 1, 'rating' => 4.7, 'review_count' => 12, 'order_count' => 8]);
$twinRank = StaffRankService::sortCandidates([$normalTwin, $recommendTwin], 'default', $balanced, 'seed_twin', ['now' => $now]);
$assertSame(24, $twinRank['ids'][0], '同等质量下推荐号领先');
$assertNear(
    $twinRank['scores'][24]['total_score'] - $twinRank['scores'][23]['total_score'],
    15.0,
    '推荐加分固定 recommend_bonus'
);

// ---- 3. 贝叶斯口碑平滑：30 条 4.9 > 1 条 5.0（default 与 rating 均成立）----
$manyGood = $candidate(['id' => 31, 'rating' => 4.9, 'review_count' => 30]);
$fewPerfect = $candidate(['id' => 32, 'rating' => 5.0, 'review_count' => 1]);
$assertTrue(
    StaffRankService::calculateBayesianRating(4.9, 30) > StaffRankService::calculateBayesianRating(5.0, 1),
    '贝叶斯平滑后 30 条 4.9 分高于 1 条 5.0 分'
);
$bayesDefault = StaffRankService::sortCandidates(
    [$fewPerfect, $manyGood],
    'default',
    array_merge($balanced, ['rotation_enabled' => 0]),
    'seed_bayes',
    ['now' => $now]
);
$bayesRating = StaffRankService::sortCandidates([$fewPerfect, $manyGood], 'rating', $balanced, 'seed_bayes', ['now' => $now]);
$assertSame([31, 32], $bayesDefault['ids'], 'default 排序体现贝叶斯平滑');
$assertSame([31, 32], $bayesRating['ids'], 'rating 排序体现贝叶斯平滑');

// ---- 4. 场次对数衰减 + order_count 排序 ----
$orderHigh = $candidate(['id' => 41, 'order_count' => 50]);
$orderLow = $candidate(['id' => 42, 'order_count' => 10, 'rating' => 5.0, 'review_count' => 30]);
$orderScoreHigh = StaffRankService::scoreCandidate($orderHigh, $balanced, ['now' => $now]);
$orderScoreLow = StaffRankService::scoreCandidate($orderLow, $balanced, ['now' => $now]);
$assertNear($orderScoreHigh['breakdown']['order'], 20.0, '50 单打满场次权重');
$assertTrue($orderScoreHigh['breakdown']['order'] > $orderScoreLow['breakdown']['order'], '场次分随单量对数递增');
$orderRank = StaffRankService::sortCandidates([$orderLow, $orderHigh], 'order_count', $balanced, 'seed_order', ['now' => $now]);
$assertSame([41, 42], $orderRank['ids'], 'order_count 排序按真实场次降序');

// ---- 5. 资料完整度加分与缺头像/无报价降权 ----
$completeCandidate = $candidate(['id' => 51]);
$incompleteCandidate = $candidate([
    'id' => 52,
    'has_real_avatar' => false,
    'has_price' => false,
    'price' => null,
    'has_list_intro' => false,
    'has_profile' => false,
    'work_count' => 0,
]);
$completeScore = StaffRankService::scoreCandidate($completeCandidate, $balanced, ['now' => $now]);
$incompleteScore = StaffRankService::scoreCandidate($incompleteCandidate, $balanced, ['now' => $now]);
$assertNear($completeScore['completeness_raw'], 100.0, '资料齐全完整度满分');
$assertNear($completeScore['breakdown']['completeness'], 15.0, '资料齐全拿满完整度权重');
$assertNear($incompleteScore['completeness_raw'], 0.0, '缺头像/报价/简介/作品时完整度为 0');
$assertNear($incompleteScore['breakdown']['completeness'], -18.0, '缺头像 -12、无报价 -6 叠加完整度降权');
$assertTrue(
    $completeScore['total_score'] > $incompleteScore['total_score'],
    '资料完整者综合分高于资料残缺者'
);

// ---- 6. 新人 30 天冷启动仅在完整度 >= 70 时生效 ----
$newcomerComplete = $candidate(['id' => 61, 'create_time' => $now - 10 * 86400]);
$newcomerOld = $candidate(['id' => 62, 'create_time' => $now - 40 * 86400]);
$newcomerIncomplete = $candidate([
    'id' => 63,
    'create_time' => $now - 10 * 86400,
    'has_real_avatar' => false,
    'has_price' => false,
    'price' => null,
    'has_list_intro' => false,
    'has_profile' => false,
    'work_count' => 0,
]);
$newcomerBoostOff = StaffRankService::scoreCandidate(
    $newcomerComplete,
    array_merge($balanced, ['newcomer_boost_enabled' => 0]),
    ['now' => $now]
);
$assertNear(StaffRankService::scoreCandidate($newcomerComplete, $balanced, ['now' => $now])['breakdown']['newcomer'], 8.0, '30 天内完整资料新人加 8 分');
$assertNear(StaffRankService::scoreCandidate($newcomerOld, $balanced, ['now' => $now])['breakdown']['newcomer'], 0.0, '超过 30 天不再享受新人加分');
$assertNear(StaffRankService::scoreCandidate($newcomerIncomplete, $balanced, ['now' => $now])['breakdown']['newcomer'], 0.0, '资料残缺新人不享受新人加分');
$assertNear($newcomerBoostOff['breakdown']['newcomer'], 0.0, '关闭新人冷启动后不加分');

// ---- 7. 关键词姓名全中 > 姓名包含 > 简介命中；多标签命中率加分 ----
$nameExact = StaffRankService::scoreCandidate(
    $candidate(['id' => 71, 'name' => '李明']),
    $balanced,
    ['keyword' => '李明', 'now' => $now]
);
$nameContains = StaffRankService::scoreCandidate(
    $candidate(['id' => 72, 'name' => '李明华']),
    $balanced,
    ['keyword' => '李明', 'now' => $now]
);
$introHit = StaffRankService::scoreCandidate(
    $candidate(['id' => 73, 'name' => '王强', 'list_intro' => '擅长李明风格']),
    $balanced,
    ['keyword' => '李明', 'now' => $now]
);
$badgeHit = StaffRankService::scoreCandidate(
    $candidate(['id' => 74, 'name' => '王强', 'list_intro' => '擅长李明风格', 'badge_or_tag_keyword_hit' => true]),
    $balanced,
    ['keyword' => '李明', 'now' => $now]
);
$assertNear($nameExact['breakdown']['relevance'], 18.0, '姓名完全匹配加 18');
$assertNear($nameContains['breakdown']['relevance'], 12.0, '姓名包含加 12');
$assertNear($introHit['breakdown']['relevance'], 2.0, '简介命中加 2');
$assertNear($badgeHit['breakdown']['relevance'], 6.0, '头衔/标签命中加 6');
$tagRatio = StaffRankService::scoreCandidate(
    $candidate(['id' => 75, 'matched_tag_count' => 2, 'requested_tag_count' => 4]),
    $balanced,
    ['now' => $now]
);
$assertNear($tagRatio['breakdown']['relevance'], 5.0, '标签命中率 2/4 加 5 分（上限 10）');

// ---- 8. 同分桶确定性轮换 / 分页零重复零漏人 / 跨种子可变化 / 低分桶不越级 ----
$rotationPool = [];
for ($id = 81; $id <= 88; $id++) {
    $rotationPool[] = $candidate(['id' => $id]);
}
$rotationConfig = array_merge($balanced, ['rotation_bucket_size' => 100]);
$rotationFirst = StaffRankService::sortCandidates($rotationPool, 'default', $rotationConfig, 'w20261207_00', ['now' => $now]);
$rotationSecond = StaffRankService::sortCandidates($rotationPool, 'default', $rotationConfig, 'w20261207_00', ['now' => $now]);
$assertSame($rotationFirst['ids'], $rotationSecond['ids'], '同一 rank_seed 连续执行结果 100% 一致');

$pages = array_merge(
    array_slice($rotationFirst['ids'], 0, 3),
    array_slice($rotationFirst['ids'], 3, 3),
    array_slice($rotationFirst['ids'], 6, 3)
);
sort($pages);
$assertSame([81, 82, 83, 84, 85, 86, 87, 88], $pages, '分页切片零重复零漏人');

$alternateSeed = '';
$alternateIds = [];
$allIds = $rotationFirst['ids'];
sort($allIds);
foreach (['alpha', 'beta', 'gamma', 'delta', 'omega', 'seed_9'] as $seedCandidate) {
    $attempt = StaffRankService::sortCandidates($rotationPool, 'default', $rotationConfig, $seedCandidate, ['now' => $now]);
    $attemptIds = $attempt['ids'];
    sort($attemptIds);
    if ($attemptIds !== $allIds) {
        throw new RuntimeException('[FAIL] 轮换不得改变人员集合');
    }
    if ($attempt['ids'] !== $rotationFirst['ids']) {
        $alternateSeed = $seedCandidate;
        $alternateIds = $attempt['ids'];
        break;
    }
}
$assertTrue($alternateSeed !== '', '跨不同 rank_seed 同桶内顺序可产生变化');
$assertTrue($alternateIds !== $rotationFirst['ids'], '不同 seed 轮换顺序确实不同');

$bucketHigh = $candidate(['id' => 90, 'rating' => 5.0, 'review_count' => 80, 'order_count' => 45, 'experience_years' => 10]);
$bucketLow = $candidate(['id' => 91]);
foreach (['w20261207_00', 'w20261207_01', 'w20261207_02', 'alpha', 'beta'] as $seed) {
    $bucketRank = StaffRankService::sortCandidates([$bucketLow, $bucketHigh], 'default', $balanced, $seed, ['now' => $now]);
    $assertSame(90, $bucketRank['ids'][0], '低分桶绝不越级超过高分桶（seed=' . $seed . '）');
}

$rotationOff = array_merge($rotationConfig, ['rotation_enabled' => 0]);
$offRank = StaffRankService::sortCandidates([$rotationPool[0], $bucketHigh], 'default', $rotationOff, 'w20261207_00', ['now' => $now]);
$assertSame([90, 81], $offRank['ids'], '关闭轮换时回归精确分数降序');

// ---- 9. price_asc / price_desc：有价在前、无价在后，同价按综合分兜底 ----
$priceCheapLow = $candidate(['id' => 101, 'price' => 500.0, 'rating' => 4.2, 'review_count' => 5]);
$priceCheapHigh = $candidate(['id' => 102, 'price' => 500.0, 'rating' => 4.9, 'review_count' => 30]);
$priceExpensive = $candidate(['id' => 103, 'price' => 900.0]);
$priceNone = $candidate(['id' => 104, 'price' => null, 'has_price' => false]);
$priceAsc = StaffRankService::sortCandidates(
    [$priceNone, $priceExpensive, $priceCheapLow, $priceCheapHigh],
    'price_asc',
    $balanced,
    'seed_price',
    ['now' => $now]
);
$priceDesc = StaffRankService::sortCandidates(
    [$priceNone, $priceCheapLow, $priceExpensive, $priceCheapHigh],
    'price_desc',
    $balanced,
    'seed_price',
    ['now' => $now]
);
$assertSame([102, 101, 103, 104], $priceAsc['ids'], 'price_asc 有价在前、同价按综合分兜底、无价垫底');
$assertSame([103, 102, 101, 104], $priceDesc['ids'], 'price_desc 高价在前、同价按综合分兜底、无价垫底');

// ---- 10. experience：从业年限降序，同龄按综合分兜底 ----
$expSenior = $candidate(['id' => 111, 'experience_years' => 10]);
$expJuniorHigh = $candidate(['id' => 112, 'experience_years' => 5, 'rating' => 4.9, 'review_count' => 30]);
$expJuniorLow = $candidate(['id' => 113, 'experience_years' => 5]);
$expRank = StaffRankService::sortCandidates(
    [$expJuniorLow, $expSenior, $expJuniorHigh],
    'experience',
    $balanced,
    'seed_exp',
    ['now' => $now]
);
$assertSame([111, 112, 113], $expRank['ids'], 'experience 年限降序、同龄按综合分兜底');

// ---- 11. manual 预设：非置顶池按 sort DESC 主序 ----
$manualConfig = array_merge($balanced, ['preset' => 'manual']);
$manualRank = StaffRankService::sortCandidates(
    [
        $candidate(['id' => 121, 'sort' => 10, 'rating' => 5.0, 'review_count' => 80, 'order_count' => 60]),
        $candidate(['id' => 122, 'sort' => 50]),
        $candidate(['id' => 123, 'sort' => 20]),
        $candidate(['id' => 124, 'is_top' => 1, 'top_sort' => 1]),
    ],
    'default',
    $manualConfig,
    'seed_manual',
    ['now' => $now]
);
$assertSame([124, 122, 123, 121], $manualRank['ids'], 'manual 预设非置顶池按 sort DESC，置顶层仍最前');

// ---- 12. resolveRankSeed：合法透传与非法字符回落时间窗 ----
$assertSame('abc_123', StaffRankService::resolveRankSeed('abc_123'), '合法 seed 原样透传');
$assertSame('seed-9', StaffRankService::resolveRankSeed('  seed-9  '), '合法 seed 去空格后透传');
$windowSeed = StaffRankService::resolveRankSeed('非法 字符', $balanced, $now);
$assertSame('w20261207_07', $windowSeed, '非法 seed 回落时间窗生成（15 点 / 2 小时窗口 = 第 7 窗）');
$assertTrue((bool)preg_match('/^w\d{8}_\d{2}$/', $windowSeed), '时间窗 seed 形如 wYYYYMMDD_NN');

// ---- 13. 高报价加分 price_tier：800 以下不加、4000 封顶、后台可调上限 ----
$priceFloor = StaffRankService::scoreCandidate($candidate(['id' => 131, 'price' => 800.0]), $balanced, ['now' => $now]);
$assertSame(0.0, $priceFloor['breakdown']['price_tier'], '报价 800 元（起步基准价）不加分');

$priceMid = StaffRankService::scoreCandidate($candidate(['id' => 132, 'price' => 2400.0]), $balanced, ['now' => $now]);
$assertSame(4.0, $priceMid['breakdown']['price_tier'], '报价 2400 元（区间中点）默认上限 8 时加 4 分');

$priceCeiling = StaffRankService::scoreCandidate($candidate(['id' => 133, 'price' => 4000.0]), $balanced, ['now' => $now]);
$priceSkyHigh = StaffRankService::scoreCandidate($candidate(['id' => 134, 'price' => 99999.0]), $balanced, ['now' => $now]);
$assertSame(8.0, $priceCeiling['breakdown']['price_tier'], '报价 4000 元封顶加满 8 分');
$assertSame(8.0, $priceSkyHigh['breakdown']['price_tier'], '天价 99999 元同样封顶 8 分，防刷分');

$priceHighCandidate = $candidate(['id' => 135, 'price' => 3180.0]);
$priceLowCandidate = $candidate(['id' => 136, 'price' => 800.0]);
$priceTierRank = StaffRankService::sortCandidates(
    [$priceLowCandidate, $priceHighCandidate],
    'default',
    array_merge($balanced, ['rotation_enabled' => 0]),
    'seed_price_tier',
    ['now' => $now]
);
$priceTierScores = StaffRankService::sortCandidates([$priceHighCandidate, $priceLowCandidate], 'default', $balanced, 'seed_price_tier', ['now' => $now]);
$assertTrue(
    $priceTierScores['scores'][135]['total_score'] > $priceTierScores['scores'][136]['total_score'],
    '同等条件下高报价（3180）总分高于低报价（800）'
);
$assertSame([135, 136], $priceTierRank['ids'], '同等条件下高报价排名高于低报价');

$priceCapOff = StaffRankService::scoreCandidate(
    $candidate(['id' => 137, 'price' => 3180.0]),
    array_merge($balanced, ['price_bonus_cap' => 0]),
    ['now' => $now]
);
$assertSame(0.0, $priceCapOff['breakdown']['price_tier'], 'price_bonus_cap = 0 时不加高报价分');

echo "OK: {$assertions} assertions passed\n";
