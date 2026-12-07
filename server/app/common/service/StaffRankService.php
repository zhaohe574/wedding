<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 人员推荐排序引擎
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\schedule\Schedule;
use app\common\model\service\ServiceCategory;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadge;
use app\common\model\staff\StaffWork;
use think\facade\Db;

/**
 * 人员推荐排序引擎
 *
 * 列表「综合排序」、首页「本期推荐」与后台推荐预览共用同一套打分与置顶规则：
 *   - 置顶层：is_top = 1，严格按 top_sort DESC 固化，不参与轮换；
 *   - 非置顶池：按综合分分桶，同桶内按时间窗种子确定性轮换（防止长期头部固化）。
 *
 * calculateBayesianRating / scoreCandidate / sortCandidates 为纯函数，
 * 不依赖数据库，可直接单元测试。
 */
class StaffRankService
{
    /**
     * 4 套内置策略预设
     */
    public const PRESETS = [
        'balanced' => [
            'label' => '平衡推荐',
            'weights' => ['rating' => 30, 'order' => 20, 'completeness' => 15, 'authority' => 15],
        ],
        'reputation' => [
            'label' => '口碑优先',
            'weights' => ['rating' => 45, 'order' => 15, 'completeness' => 10, 'authority' => 10],
        ],
        'popularity' => [
            'label' => '热度成交优先',
            'weights' => ['rating' => 20, 'order' => 35, 'completeness' => 10, 'authority' => 15],
        ],
        'manual' => [
            'label' => '纯人工优先',
            'weights' => ['rating' => 25, 'order' => 15, 'completeness' => 15, 'authority' => 15],
        ],
    ];

    /**
     * 允许的轮换时间窗（小时）
     */
    public const ROTATION_WINDOW_HOURS = [1, 2, 4, 12, 24];

    /**
     * 高报价加分起步基准价：≤ 800 元不额外加分
     */
    public const PRICE_BONUS_FLOOR = 800.0;

    /**
     * 高报价加分封顶价：≥ 4000 元拿满上限，防天价刷分
     */
    public const PRICE_BONUS_CEILING = 4000.0;

    /**
     * la_staff 是否已具备独立置顶列（缓存一次）
     */
    protected static ?bool $topColumnsReady = null;

    /**
     * @notes la_staff 是否同时存在 is_top / top_sort 两列
     */
    public static function hasTopColumns(bool $forceRefresh = false): bool
    {
        if (self::$topColumnsReady !== null && !$forceRefresh) {
            return self::$topColumnsReady;
        }

        try {
            $table = (new Staff())->getTable();
            $columns = array_column(Db::query("SHOW COLUMNS FROM `{$table}`"), 'Field');
            self::$topColumnsReady = in_array('is_top', $columns, true)
                && in_array('top_sort', $columns, true);
        } catch (\Throwable $e) {
            self::$topColumnsReady = false;
        }

        return self::$topColumnsReady;
    }

    /**
     * @notes 读取并规范化推荐排序配置
     */
    public static function getConfig(): array
    {
        $raw = ConfigService::get('staff_rank');
        return self::normalizeConfig(is_array($raw) ? $raw : []);
    }

    /**
     * @notes 保存推荐排序配置（校验归一化后写库）
     * @param array $params
     * @return array 最新配置
     */
    public static function saveConfig(array $params): array
    {
        $current = self::getConfig();
        $merged = array_merge($current, array_intersect_key($params, array_flip([
            'preset',
            'rotation_enabled',
            'rotation_window_hours',
            'rotation_bucket_size',
            'recommend_bonus',
            'newcomer_boost_enabled',
            'manual_sort_cap',
            'price_bonus_cap',
        ])));

        $normalized = self::normalizeConfig($merged);

        foreach ([
            'preset',
            'rotation_enabled',
            'rotation_window_hours',
            'rotation_bucket_size',
            'recommend_bonus',
            'newcomer_boost_enabled',
            'manual_sort_cap',
            'price_bonus_cap',
        ] as $key) {
            ConfigService::set('staff_rank', $key, $normalized[$key]);
        }

        return self::getConfig();
    }

    /**
     * @notes 策略预设选项（供后台下拉）
     */
    public static function getPresetOptions(): array
    {
        $options = [];
        foreach (self::PRESETS as $value => $preset) {
            $options[] = [
                'value' => $value,
                'label' => $preset['label'],
                'weights' => $preset['weights'],
            ];
        }

        return $options;
    }

    /**
     * @notes 解析排序轮换种子
     *
     * 合法 seed 原样沿用（同一用户翻页时保持顺序稳定）；
     * 缺失或非法时按时间窗生成：w + Ymd + _ + 两位窗口序号。
     */
    public static function resolveRankSeed(string $incomingSeed = '', ?array $config = null, ?int $now = null): string
    {
        $incomingSeed = trim($incomingSeed);
        if ($incomingSeed !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,40}$/', $incomingSeed)) {
            return $incomingSeed;
        }

        $config = $config ?? self::getConfig();
        $windowHours = self::normalizeRotationWindowHours($config['rotation_window_hours'] ?? 2);
        $ts = $now ?? time();

        $windowIndex = (int)floor((int)date('G', $ts) / $windowHours);

        return 'w' . date('Ymd', $ts) . '_' . str_pad((string)$windowIndex, 2, '0', STR_PAD_LEFT);
    }

    /**
     * @notes 贝叶斯口碑平滑：小样本向先验均值收缩
     */
    public static function calculateBayesianRating(
        float $rating,
        int $reviewCount,
        float $priorMean = 4.6,
        int $minReviews = 5
    ): float {
        if ($reviewCount <= 0 || $rating <= 0) {
            return $priorMean;
        }

        return round(($reviewCount * $rating + $minReviews * $priorMean) / ($reviewCount + $minReviews), 4);
    }

    /**
     * @notes 计算单个候选人的综合得分（纯函数，零数据库）
     * @param array $candidate
     * @param array $config
     * @param array $context 支持 keyword / has_region_filter / now
     */
    public static function scoreCandidate(array $candidate, array $config, array $context = []): array
    {
        $config = self::normalizeConfig($config);
        $weights = $config['weights'];

        $id = (int)($candidate['id'] ?? 0);
        $isRecommend = (int)($candidate['is_recommend'] ?? 0);
        $sort = (int)($candidate['sort'] ?? 0);
        $rating = (float)($candidate['rating'] ?? 0);
        $reviewCount = (int)($candidate['review_count'] ?? 0);
        $orderCount = (int)($candidate['order_count'] ?? 0);
        $experienceYears = (int)($candidate['experience_years'] ?? 0);
        $favoriteCount = (int)($candidate['favorite_count'] ?? 0);
        $viewCount = (int)($candidate['view_count'] ?? 0);
        $createTime = (int)($candidate['create_time'] ?? 0);
        $hasRealAvatar = (bool)($candidate['has_real_avatar'] ?? false);
        $hasPrice = (bool)($candidate['has_price'] ?? false);
        $hasListIntro = (bool)($candidate['has_list_intro'] ?? false);
        $hasProfile = (bool)($candidate['has_profile'] ?? false);
        $workCount = (int)($candidate['work_count'] ?? 0);
        $badgeCount = (int)($candidate['badge_count'] ?? 0);
        $maxBadgeSort = (int)($candidate['max_badge_sort'] ?? 0);
        $name = (string)($candidate['name'] ?? '');
        $listIntro = (string)($candidate['list_intro'] ?? '');
        $profile = (string)($candidate['profile'] ?? '');
        $matchedTagCount = (int)($candidate['matched_tag_count'] ?? 0);
        $requestedTagCount = (int)($candidate['requested_tag_count'] ?? 0);
        $badgeOrTagKeywordHit = (bool)($candidate['badge_or_tag_keyword_hit'] ?? false);

        $keyword = trim((string)($context['keyword'] ?? ''));
        $hasRegionFilter = (bool)($context['has_region_filter'] ?? false);
        $now = (int)($context['now'] ?? time());

        // 1. 口碑：贝叶斯平滑后映射到 0~100
        $bayesianRating = self::calculateBayesianRating($rating, $reviewCount);
        $ratingRaw = max(0.0, min(100.0, (($bayesianRating - 3.0) / 2.0) * 100.0));
        $ratingPoints = round($ratingRaw * ($weights['rating'] / 100.0), 2);

        // 2. 成交热度：对数衰减，避免大场次直接碾压
        $orderRaw = min(100.0, 100.0 * (log(1 + max(0, $orderCount)) / log(51)));
        $orderPoints = round($orderRaw * ($weights['order'] / 100.0), 2);

        // 3. 资料完整度
        $completenessRaw = 0.0;
        $completenessRaw += $hasRealAvatar ? 30 : 0;
        $completenessRaw += $hasPrice ? 30 : 0;
        $completenessRaw += $hasListIntro ? 20 : ($hasProfile ? 10 : 0);
        $completenessRaw += $workCount > 0 ? 20 : 0;

        $completenessPenalty = 0.0;
        if (!$hasRealAvatar) {
            $completenessPenalty -= 12.0;
        }
        if (!$hasPrice && !$hasRegionFilter) {
            $completenessPenalty -= 6.0;
        }
        $completenessPoints = round($completenessRaw * ($weights['completeness'] / 100.0) + $completenessPenalty, 2);

        // 4. 权威度：官方头衔 + 从业年限 + 热度
        $authorityRaw = 0.0;
        if ($badgeCount > 0) {
            $authorityRaw += min(45.0, 20.0 + min($badgeCount, 3) * 5.0 + min(max($maxBadgeSort, 0), 100) * 0.1);
        }
        $authorityRaw += min(max($experienceYears, 0), 10) * 3.0;
        $authorityRaw += min(15.0, 15.0 * (log(1 + max(0, $favoriteCount)) / log(101)));
        $authorityRaw += min(10.0, 10.0 * (log(1 + max(0, $viewCount)) / log(501)));
        $authorityPoints = round(min(100.0, $authorityRaw) * ($weights['authority'] / 100.0), 2);

        // 5. 推荐加分
        $recommendPoints = $isRecommend === 1 ? (float)$config['recommend_bonus'] : 0.0;

        // 6. 新人冷启动：30 天内且资料完整度达标
        $newcomerPoints = 0.0;
        if (
            (int)$config['newcomer_boost_enabled'] === 1
            && $createTime > 0
            && ($now - $createTime) <= 30 * 86400
            && $completenessRaw >= 70
        ) {
            $newcomerPoints = 8.0;
        }

        // 7. 人工排序权重
        $manualSortPoints = round(min(max($sort, 0), 100) / 100.0 * (float)$config['manual_sort_cap'], 2);

        // 8. 搜索相关性
        $relevancePoints = 0.0;
        if ($keyword !== '') {
            if (mb_strtolower($name) === mb_strtolower($keyword)) {
                $relevancePoints += 18.0;
            } elseif (mb_stripos($name, $keyword) !== false) {
                $relevancePoints += 12.0;
            } elseif ($badgeOrTagKeywordHit) {
                $relevancePoints += 6.0;
            } elseif (mb_stripos($listIntro, $keyword) !== false || mb_stripos($profile, $keyword) !== false) {
                $relevancePoints += 2.0;
            }
        }
        if ($requestedTagCount > 0 && $matchedTagCount > 0) {
            $relevancePoints += round(min(1.0, $matchedTagCount / $requestedTagCount) * 10.0, 2);
        }

        // 9. 高报价加分：800 元以下不加，4000 元封顶
        $priceValue = isset($candidate['price']) && $candidate['price'] !== null ? (float)$candidate['price'] : null;
        $priceTierPoints = 0.0;
        $priceBonusCap = (float)$config['price_bonus_cap'];
        if ($hasPrice && $priceValue !== null && $priceValue > self::PRICE_BONUS_FLOOR && $priceBonusCap > 0) {
            $ratio = min(
                1.0,
                ($priceValue - self::PRICE_BONUS_FLOOR) / (self::PRICE_BONUS_CEILING - self::PRICE_BONUS_FLOOR)
            );
            $priceTierPoints = round($ratio * $priceBonusCap, 2);
        }

        $totalScore = round(
            $ratingPoints
            + $orderPoints
            + $completenessPoints
            + $authorityPoints
            + $recommendPoints
            + $newcomerPoints
            + $manualSortPoints
            + $relevancePoints
            + $priceTierPoints,
            2
        );

        return [
            'id' => $id,
            'is_top' => (int)($candidate['is_top'] ?? 0),
            'top_sort' => (int)($candidate['top_sort'] ?? 0),
            'sort' => $sort,
            'review_count' => $reviewCount,
            'order_count' => $orderCount,
            'experience_years' => $experienceYears,
            'has_price' => $hasPrice,
            'price' => isset($candidate['price']) && $candidate['price'] !== null ? (float)$candidate['price'] : null,
            'total_score' => $totalScore,
            'bayesian_rating' => $bayesianRating,
            'completeness_raw' => $completenessRaw,
            'breakdown' => [
                'rating' => $ratingPoints,
                'order' => $orderPoints,
                'completeness' => $completenessPoints,
                'authority' => $authorityPoints,
                'recommend' => $recommendPoints,
                'newcomer' => $newcomerPoints,
                'manual_sort' => $manualSortPoints,
                'relevance' => $relevancePoints,
                'price_tier' => $priceTierPoints,
            ],
        ];
    }

    /**
     * @notes 对候选池打分并排序（纯函数，零数据库）
     * @param array $candidates
     * @param string $sortType default|rating|order_count|price_asc|price_desc|experience
     * @param array $config
     * @param string $rankSeed
     * @param array $context
     * @return array ['ids' => int[], 'scores' => array<int, array>, 'rank_seed' => string]
     */
    public static function sortCandidates(
        array $candidates,
        string $sortType,
        array $config,
        string $rankSeed,
        array $context = []
    ): array {
        $config = self::normalizeConfig($config);
        $sortType = in_array($sortType, ['rating', 'order_count', 'price_asc', 'price_desc', 'experience'], true)
            ? $sortType
            : 'default';

        $entries = [];
        $scores = [];
        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $id = (int)($candidate['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $score = self::scoreCandidate($candidate, $config, $context);
            $scores[$id] = $score;
            $entries[] = [
                'id' => $id,
                'is_top' => (int)($candidate['is_top'] ?? 0),
                'top_sort' => (int)($candidate['top_sort'] ?? 0),
                'sort' => (int)($candidate['sort'] ?? 0),
                'score' => $score,
            ];
        }

        usort($entries, static function (array $a, array $b) use ($sortType, $config, $rankSeed): int {
            $aScore = $a['score'];
            $bScore = $b['score'];

            switch ($sortType) {
                case 'rating':
                    return ($bScore['bayesian_rating'] <=> $aScore['bayesian_rating'])
                        ?: ($bScore['review_count'] <=> $aScore['review_count'])
                        ?: ($bScore['order_count'] <=> $aScore['order_count'])
                        ?: ($bScore['total_score'] <=> $aScore['total_score'])
                        ?: ($b['id'] <=> $a['id']);

                case 'order_count':
                    return ($bScore['order_count'] <=> $aScore['order_count'])
                        ?: ($bScore['bayesian_rating'] <=> $aScore['bayesian_rating'])
                        ?: ($bScore['total_score'] <=> $aScore['total_score'])
                        ?: ($b['id'] <=> $a['id']);

                case 'price_asc':
                case 'price_desc':
                    $aHasPrice = (bool)$aScore['has_price'];
                    $bHasPrice = (bool)$bScore['has_price'];
                    if ($aHasPrice !== $bHasPrice) {
                        return $aHasPrice ? -1 : 1;
                    }
                    if ($aHasPrice && $bHasPrice) {
                        $aPrice = (float)($aScore['price'] ?? 0);
                        $bPrice = (float)($bScore['price'] ?? 0);
                        if ($aPrice !== $bPrice) {
                            return $sortType === 'price_desc'
                                ? ($bPrice <=> $aPrice)
                                : ($aPrice <=> $bPrice);
                        }
                    }
                    return ($bScore['total_score'] <=> $aScore['total_score'])
                        ?: ($b['id'] <=> $a['id']);

                case 'experience':
                    return ($bScore['experience_years'] <=> $aScore['experience_years'])
                        ?: ($bScore['total_score'] <=> $aScore['total_score'])
                        ?: ($b['id'] <=> $a['id']);

                default:
                    return 0;
            }
        });

        if ($sortType === 'default') {
            $topEntries = [];
            $normalEntries = [];
            foreach ($entries as $entry) {
                if ($entry['is_top'] === 1) {
                    $topEntries[] = $entry;
                } else {
                    $normalEntries[] = $entry;
                }
            }

            usort($topEntries, static function (array $a, array $b): int {
                return ($b['top_sort'] <=> $a['top_sort'])
                    ?: ($b['score']['total_score'] <=> $a['score']['total_score'])
                    ?: ($b['id'] <=> $a['id']);
            });

            if ($config['preset'] === 'manual') {
                usort($normalEntries, static function (array $a, array $b): int {
                    return ($b['sort'] <=> $a['sort'])
                        ?: ($b['score']['total_score'] <=> $a['score']['total_score'])
                        ?: ($b['id'] <=> $a['id']);
                });
            } else {
                $bucketSize = max(1, (int)$config['rotation_bucket_size']);
                $rotationEnabled = (int)$config['rotation_enabled'] === 1;

                // 先算好分桶与轮换哈希，保证比较器稳定、可复现
                foreach ($normalEntries as &$entry) {
                    $entry['bucket'] = (int)floor($entry['score']['total_score'] / $bucketSize);
                    $entry['rotation_hash'] = (int)sprintf('%u', crc32($rankSeed . ':' . $entry['id']));
                }
                unset($entry);

                usort($normalEntries, static function (array $a, array $b) use ($rotationEnabled): int {
                    if ($a['bucket'] !== $b['bucket']) {
                        return $b['bucket'] <=> $a['bucket'];
                    }

                    if ($rotationEnabled) {
                        if ($a['rotation_hash'] !== $b['rotation_hash']) {
                            return $b['rotation_hash'] <=> $a['rotation_hash'];
                        }
                        return $b['id'] <=> $a['id'];
                    }

                    return ($b['score']['total_score'] <=> $a['score']['total_score'])
                        ?: ($b['id'] <=> $a['id']);
                });
            }

            $entries = array_merge($topEntries, $normalEntries);
        }

        $ids = [];
        foreach ($entries as $entry) {
            $ids[] = $entry['id'];
        }

        return [
            'ids' => $ids,
            'scores' => $scores,
            'rank_seed' => $rankSeed,
        ];
    }

    /**
     * @notes 按人员ID批量装载信号并排序（列表 / 首页推荐 / 后台预览共用）
     * @param array $staffIds
     * @param string $sortType
     * @param array $options price_map|region_context|keyword|tag_ids|rank_seed|config|now
     */
    public static function rankStaffIds(array $staffIds, string $sortType = 'default', array $options = []): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        $config = isset($options['config']) && is_array($options['config'])
            ? self::normalizeConfig($options['config'])
            : self::getConfig();
        $now = (int)($options['now'] ?? time());
        $rankSeed = self::resolveRankSeed((string)($options['rank_seed'] ?? ''), $config, $now);

        if (empty($staffIds)) {
            return ['ids' => [], 'scores' => [], 'rank_seed' => $rankSeed, 'config' => $config];
        }

        $hasTopColumns = self::hasTopColumns();
        $field = 'id, name, avatar, category_id, rating, review_count, order_count, experience_years, '
            . 'favorite_count, view_count, create_time, sort, is_recommend, list_intro, profile';
        if ($hasTopColumns) {
            $field .= ', is_top, top_sort';
        }

        $rows = Db::name('staff')
            ->whereIn('id', $staffIds)
            ->field($field)
            ->select()
            ->toArray();

        $staffMap = [];
        foreach ($rows as $row) {
            $staffMap[(int)($row['id'] ?? 0)] = $row;
        }

        $statsMap = Staff::calculateServiceStatsBatch($staffIds);

        // 有效作品数
        $workCountMap = [];
        $workRows = Db::name('staff_work')
            ->whereIn('staff_id', $staffIds)
            ->whereNull('delete_time')
            ->where('is_show', 1)
            ->where('audit_status', StaffWork::AUDIT_PASS)
            ->field('staff_id, COUNT(*) AS total')
            ->group('staff_id')
            ->select()
            ->toArray();
        foreach ($workRows as $workRow) {
            $workCountMap[(int)($workRow['staff_id'] ?? 0)] = (int)($workRow['total'] ?? 0);
        }

        // 官方头衔聚合（头衔数 + 最高权重）
        $badgeStatsMap = [];
        $badgeNameMap = [];
        if (StaffBadgeService::isSchemaReady()) {
            $badgeRows = Db::name('staff_badge_relation')
                ->alias('r')
                ->join((new StaffBadge())->getTable() . ' b', 'b.id = r.badge_id')
                ->whereIn('r.staff_id', $staffIds)
                ->where('b.status', StaffBadge::STATUS_ENABLE)
                ->whereNull('b.delete_time')
                ->field('r.staff_id, b.name, b.sort, b.category_id')
                ->select()
                ->toArray();
            foreach ($badgeRows as $badgeRow) {
                $badgeStaffId = (int)($badgeRow['staff_id'] ?? 0);
                if ($badgeStaffId <= 0) {
                    continue;
                }
                $badgeCategoryId = (int)($badgeRow['category_id'] ?? 0);
                if ($badgeCategoryId !== 0 && $badgeCategoryId !== (int)($staffMap[$badgeStaffId]['category_id'] ?? 0)) {
                    continue;
                }
                $badgeStatsMap[$badgeStaffId]['badge_count'] = (int)($badgeStatsMap[$badgeStaffId]['badge_count'] ?? 0) + 1;
                $badgeStatsMap[$badgeStaffId]['max_badge_sort'] = max(
                    (int)($badgeStatsMap[$badgeStaffId]['max_badge_sort'] ?? 0),
                    (int)($badgeRow['sort'] ?? 0)
                );
                $badgeNameMap[$badgeStaffId][] = (string)($badgeRow['name'] ?? '');
            }
        }

        // 价格映射：优先复用调用方已算好的结果
        $regionContext = is_array($options['region_context'] ?? null) ? $options['region_context'] : [];
        $priceMap = is_array($options['price_map'] ?? null) && !empty($options['price_map'])
            ? $options['price_map']
            : StaffPriceService::getDisplayPriceMap($staffIds, $regionContext);

        // 标签命中数
        $matchedTagMap = [];
        $tagIds = $options['tag_ids'] ?? [];
        if (!is_array($tagIds)) {
            $tagIds = explode(',', (string)$tagIds);
        }
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));
        if (!empty($tagIds)) {
            $tagRows = Db::name('staff_tag')
                ->whereIn('staff_id', $staffIds)
                ->whereIn('tag_id', $tagIds)
                ->field('staff_id, COUNT(DISTINCT tag_id) AS matched')
                ->group('staff_id')
                ->select()
                ->toArray();
            foreach ($tagRows as $tagRow) {
                $matchedTagMap[(int)($tagRow['staff_id'] ?? 0)] = (int)($tagRow['matched'] ?? 0);
            }
        }
        $requestedTagCount = count($tagIds);

        // 关键词是否命中头衔/标签
        $keyword = trim((string)($options['keyword'] ?? ''));
        $badgeOrTagHitMap = [];
        if ($keyword !== '') {
            $tagNameRows = Db::name('staff_tag')
                ->alias('st')
                ->leftJoin('style_tag tag', 'st.tag_id = tag.id')
                ->whereIn('st.staff_id', $staffIds)
                ->whereNull('tag.delete_time')
                ->where('tag.is_show', 1)
                ->field('st.staff_id, tag.name')
                ->select()
                ->toArray();
            foreach ($tagNameRows as $tagNameRow) {
                $tagStaffId = (int)($tagNameRow['staff_id'] ?? 0);
                if ($tagStaffId > 0 && mb_stripos((string)($tagNameRow['name'] ?? ''), $keyword) !== false) {
                    $badgeOrTagHitMap[$tagStaffId] = true;
                }
            }
            foreach ($badgeNameMap as $badgeStaffId => $badgeNames) {
                foreach ($badgeNames as $badgeName) {
                    if (mb_stripos($badgeName, $keyword) !== false) {
                        $badgeOrTagHitMap[$badgeStaffId] = true;
                        break;
                    }
                }
            }
        }

        $candidates = [];
        foreach ($staffIds as $staffId) {
            $row = $staffMap[$staffId] ?? null;
            if ($row === null) {
                continue;
            }

            $stats = $statsMap[$staffId] ?? ['rating' => 0.0, 'review_count' => 0, 'order_count' => 0];
            $display = $priceMap[$staffId] ?? ['price' => null, 'has_price' => false];

            $candidates[] = [
                'id' => $staffId,
                'is_top' => (int)($row['is_top'] ?? 0),
                'top_sort' => (int)($row['top_sort'] ?? 0),
                'is_recommend' => (int)($row['is_recommend'] ?? 0),
                'sort' => (int)($row['sort'] ?? 0),
                'rating' => (float)($stats['rating'] ?? 0),
                'review_count' => (int)($stats['review_count'] ?? 0),
                'order_count' => (int)($stats['order_count'] ?? 0),
                'experience_years' => (int)($row['experience_years'] ?? 0),
                'favorite_count' => (int)($row['favorite_count'] ?? 0),
                'view_count' => (int)($row['view_count'] ?? 0),
                'create_time' => (int)($row['create_time'] ?? 0),
                // 头像必须看原始库值：模型获取器会把空头像替换成默认图
                'has_real_avatar' => trim((string)($row['avatar'] ?? '')) !== '',
                'has_price' => (bool)($display['has_price'] ?? false),
                'price' => $display['price'] ?? null,
                'has_list_intro' => trim((string)($row['list_intro'] ?? '')) !== '',
                'has_profile' => trim((string)($row['profile'] ?? '')) !== '',
                'work_count' => (int)($workCountMap[$staffId] ?? 0),
                'badge_count' => (int)($badgeStatsMap[$staffId]['badge_count'] ?? 0),
                'max_badge_sort' => (int)($badgeStatsMap[$staffId]['max_badge_sort'] ?? 0),
                'name' => (string)($row['name'] ?? ''),
                'list_intro' => (string)($row['list_intro'] ?? ''),
                'profile' => (string)($row['profile'] ?? ''),
                'matched_tag_count' => (int)($matchedTagMap[$staffId] ?? 0),
                'requested_tag_count' => $requestedTagCount,
                'badge_or_tag_keyword_hit' => (bool)($badgeOrTagHitMap[$staffId] ?? false),
            ];
        }

        $result = self::sortCandidates($candidates, $sortType, $config, $rankSeed, [
            'keyword' => $keyword,
            'has_region_filter' => PackageRegionPriceService::hasRegionContext($regionContext),
            'now' => $now,
        ]);

        return [
            'ids' => $result['ids'],
            'scores' => $result['scores'],
            'rank_seed' => $result['rank_seed'],
            'config' => $config,
        ];
    }

    /**
     * @notes 对已查出的行数组排序（按 rankStaffIds 的结果重排）
     * @param array $rows
     * @param string $sortType
     * @param array $options
     * @return array
     */
    public static function rankStaffRows(array $rows, string $sortType = 'default', array $options = []): array
    {
        if (empty($rows)) {
            return [];
        }

        $ids = [];
        $rowMap = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $staffId = (int)($row['id'] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $ids[] = $staffId;
            $rowMap[$staffId] = $row;
        }

        $ranked = self::rankStaffIds($ids, $sortType, $options);

        $result = [];
        foreach ($ranked['ids'] as $staffId) {
            if (isset($rowMap[$staffId])) {
                $result[] = $rowMap[$staffId];
            }
        }

        return $result;
    }

    /**
     * @notes 后台榜单预览：按当前或临时策略对有效人员实时排序
     * @param array $params category_id|date|limit|rank_seed|preset|rotation_enabled|
     *                      rotation_window_hours|rotation_bucket_size|recommend_bonus|
     *                      newcomer_boost_enabled|manual_sort_cap
     * @return array ['rank_seed' => string, 'total_candidates' => int, 'config' => array, 'list' => array]
     */
    public static function previewRanking(array $params = []): array
    {
        $categoryId = (int)($params['category_id'] ?? 0);
        $date = trim((string)($params['date'] ?? ''));
        $limit = max(1, min(50, (int)($params['limit'] ?? 30)));
        $rankSeed = (string)($params['rank_seed'] ?? '');

        // 临时策略覆盖：仅合并后台可调项，未传则沿用当前库内配置
        $config = self::getConfig();
        $overrideKeys = [
            'preset',
            'rotation_enabled',
            'rotation_window_hours',
            'rotation_bucket_size',
            'recommend_bonus',
            'newcomer_boost_enabled',
            'manual_sort_cap',
            'price_bonus_cap',
        ];
        $overrides = array_filter(
            array_intersect_key($params, array_flip($overrideKeys)),
            static fn ($v): bool => $v !== null && $v !== ''
        );
        if (!empty($overrides)) {
            $config = self::normalizeConfig(array_merge($config, $overrides));
        }

        $query = Db::name('staff')
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->whereNull('delete_time');
        if ($categoryId > 0) {
            $query->where('category_id', $categoryId);
        }
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $query->column('id')))));

        if ($date !== '') {
            $staffIds = array_values(array_filter($staffIds, static function (int $staffId) use ($date): bool {
                return Schedule::isAvailable($staffId, $date, 0);
            }));
        }

        $totalCandidates = count($staffIds);
        $ranked = self::rankStaffIds($staffIds, 'default', [
            'rank_seed' => $rankSeed,
            'config' => $config,
        ]);

        $pageIds = array_slice($ranked['ids'], 0, $limit);

        $list = [];
        if (!empty($pageIds)) {
            $hasTopColumns = self::hasTopColumns();
            $field = 'id, sn, name, avatar, category_id, experience_years, sort, is_recommend';
            if ($hasTopColumns) {
                $field .= ', is_top, top_sort';
            }
            $rows = Db::name('staff')
                ->whereIn('id', $pageIds)
                ->field($field)
                ->select()
                ->toArray();
            $rowMap = [];
            foreach ($rows as $row) {
                $rowMap[(int)($row['id'] ?? 0)] = $row;
            }

            $statsMap = Staff::calculateServiceStatsBatch($pageIds);
            $priceMap = StaffPriceService::getDisplayPriceMap($pageIds);
            $categoryIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'category_id')))));
            $categoryNames = empty($categoryIds)
                ? []
                : ServiceCategory::whereIn('id', $categoryIds)->column('name', 'id');
            $bucketSize = max(1, (int)$config['rotation_bucket_size']);

            $rank = 0;
            foreach ($pageIds as $staffId) {
                $row = $rowMap[$staffId] ?? null;
                $score = $ranked['scores'][$staffId] ?? null;
                if ($row === null || $score === null) {
                    continue;
                }
                $rank++;

                $isTop = (int)($row['is_top'] ?? 0) === 1 ? 1 : 0;
                $stats = $statsMap[$staffId] ?? ['rating' => 0.0, 'review_count' => 0, 'order_count' => 0];
                $display = $priceMap[$staffId] ?? ['price' => null, 'has_price' => false, 'price_text' => ''];
                $avatarRaw = trim((string)($row['avatar'] ?? ''));

                $list[] = [
                    'rank' => $rank,
                    'id' => (int)$row['id'],
                    'sn' => (string)($row['sn'] ?? ''),
                    'name' => (string)($row['name'] ?? ''),
                    'avatar' => FileService::getFileUrl(
                        $avatarRaw !== ''
                            ? $avatarRaw
                            : (string)(config('project.default_image.user_avatar') ?? '')
                    ),
                    'category_id' => (int)($row['category_id'] ?? 0),
                    'category_name' => (string)($categoryNames[(int)($row['category_id'] ?? 0)] ?? ''),
                    'is_top' => $isTop,
                    'top_sort' => (int)($row['top_sort'] ?? 0),
                    'is_recommend' => (int)($row['is_recommend'] ?? 0) === 1 ? 1 : 0,
                    'sort' => (int)($row['sort'] ?? 0),
                    'tier' => $isTop === 1 ? 'top' : 'normal',
                    'tier_label' => $isTop === 1 ? '硬置顶' : '推荐池',
                    'rating' => (float)($stats['rating'] ?? 0),
                    'review_count' => (int)($stats['review_count'] ?? 0),
                    'order_count' => (int)($stats['order_count'] ?? 0),
                    'experience_years' => (int)($row['experience_years'] ?? 0),
                    'has_price' => (bool)($display['has_price'] ?? false),
                    'price_text' => (string)($display['price_text'] ?? ''),
                    'total_score' => (float)$score['total_score'],
                    'bayesian_rating' => (float)$score['bayesian_rating'],
                    'completeness_raw' => (float)$score['completeness_raw'],
                    'bucket' => $isTop === 1
                        ? null
                        : (int)floor((float)$score['total_score'] / $bucketSize),
                    'breakdown' => $score['breakdown'],
                ];
            }
        }

        return [
            'rank_seed' => (string)$ranked['rank_seed'],
            'total_candidates' => $totalCandidates,
            'config' => $config,
            'list' => $list,
        ];
    }

    /**
     * @notes 配置归一化（缺省值 / 取值范围 / 预设权重）
     */
    protected static function normalizeConfig(array $raw): array
    {
        $preset = (string)($raw['preset'] ?? 'balanced');
        if (!isset(self::PRESETS[$preset])) {
            $preset = 'balanced';
        }

        return [
            'preset' => $preset,
            'rotation_enabled' => (int)($raw['rotation_enabled'] ?? 1) === 1 ? 1 : 0,
            'rotation_window_hours' => self::normalizeRotationWindowHours($raw['rotation_window_hours'] ?? 2),
            'rotation_bucket_size' => self::clampInt($raw['rotation_bucket_size'] ?? 5, 1, 20, 5),
            'recommend_bonus' => self::clampInt($raw['recommend_bonus'] ?? 15, 0, 40, 15),
            'newcomer_boost_enabled' => (int)($raw['newcomer_boost_enabled'] ?? 1) === 1 ? 1 : 0,
            'manual_sort_cap' => self::clampInt($raw['manual_sort_cap'] ?? 10, 0, 30, 10),
            'price_bonus_cap' => self::clampInt($raw['price_bonus_cap'] ?? 8, 0, 20, 8),
            'weights' => self::PRESETS[$preset]['weights'],
        ];
    }

    /**
     * @notes 轮换时间窗归一化：只允许 1/2/4/12/24
     */
    protected static function normalizeRotationWindowHours($value): int
    {
        $hours = (int)$value;
        return in_array($hours, self::ROTATION_WINDOW_HOURS, true) ? $hours : 2;
    }

    /**
     * @notes 整数区间夹取，非法值回默认
     */
    protected static function clampInt($value, int $min, int $max, int $default): int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int)$value));
    }
}
