<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端工作人员列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\lists\staff;

use app\api\lists\BaseApiDataLists;
use app\common\lists\ListsExtendInterface;
use app\common\lists\ListsSearchInterface;
use app\common\model\schedule\Schedule;
use app\common\model\staff\Staff;
use app\common\model\staff\Favorite;
use app\common\model\staff\StaffTag;
use app\common\model\staff\StaffTeam;
use app\common\model\staff\StaffTeamMember;
use app\common\service\PackageRegionPriceService;
use app\common\service\ScheduleAvailabilityService;
use app\common\service\StaffBadgeService;
use app\common\service\StaffPriceService;
use app\common\service\StaffRankService;
use app\common\service\StaffTeamService;

/**
 * 工作人员列表（小程序端）
 * Class StaffLists
 * @package app\api\lists\staff
 */
class StaffLists extends BaseApiDataLists implements ListsSearchInterface, ListsExtendInterface
{
    /**
     * @var int|null
     */
    protected ?int $manualCount = null;

    /**
     * @var array|null
     */
    protected ?array $resolvedRegionContext = null;

    /**
     * @var string 本次列表实际使用的排序轮换种子（供前端翻页回传）
     */
    protected string $activeRankSeed = '';

    /**
     * @notes 扩展字段
     * @return array
     */
    public function extend(): array
    {
        return ['rank_seed' => $this->activeRankSeed];
    }

    /**
     * @notes 搜索条件
     * @return array
     */
    public function setSearch(): array
    {
        return [
            '=' => ['category_id'],
        ];
    }

    /**
     * @notes 自定义查询条件
     * @return array
     */
    public function queryWhere(): array
    {
        $where = [];
        $where[] = ['status', '=', Staff::STATUS_ENABLE];
        $where[] = ['audit_status', '=', Staff::AUDIT_PASS];
        $where[] = ['delete_time', '=', null];

        // 从业年限筛选
        if (!empty($this->params['experience_min'])) {
            $where[] = ['experience_years', '>=', intval($this->params['experience_min'])];
        }

        return $where;
    }

    /**
     * @notes 获取工作人员列表
     * @return array
     */
    public function lists(): array
    {
        $this->manualCount = null;
        $this->activeRankSeed = '';
        $sortType = (string)($this->params['sort'] ?? 'default');
        $field = 'id, sn, name, avatar, category_id, rating, order_count, experience_years, list_intro, profile, is_recommend';
        $regionContext = $this->getResolvedRegionContext();
        $selectedDate = $this->getSelectedDate();
        $hasTopColumns = StaffRankService::hasTopColumns();
        if ($hasTopColumns) {
            $field .= ', is_top, top_sort';
        }

        $tagStaffIds = $this->getTagStaffIds();
        if ($tagStaffIds !== null && empty($tagStaffIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        $keywordStaffIds = $this->getKeywordStaffIds();
        if ($keywordStaffIds !== null && empty($keywordStaffIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        $badgeStaffIds = $this->getBadgeStaffIds();
        if ($badgeStaffIds !== null && empty($badgeStaffIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        $teamStaffIds = $this->getTeamStaffIds();
        if ($teamStaffIds !== null && empty($teamStaffIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        $baseQuery = Staff::where($this->queryWhere())
            ->where($this->searchWhere);

        if ($tagStaffIds !== null) {
            $baseQuery->whereIn('id', $tagStaffIds);
        }
        if ($keywordStaffIds !== null) {
            $baseQuery->whereIn('id', $keywordStaffIds);
        }
        if ($badgeStaffIds !== null) {
            $baseQuery->whereIn('id', $badgeStaffIds);
        }
        if ($teamStaffIds !== null) {
            $baseQuery->whereIn('id', $teamStaffIds);
        }

        $result = [];
        $needPriceMemoryMode = $this->needPriceMemoryMode();
        $allIds = (clone $baseQuery)
            ->orderRaw('id desc')
            ->column('id');

        if (empty($allIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        $allIds = array_map('intval', $allIds);
        $priceMap = [];
        $filteredIds = $allIds;
        if ($needPriceMemoryMode) {
            $priceMap = StaffPriceService::getDisplayPriceMap($allIds, $regionContext);
            $filteredIds = $this->filterIdsByContext($allIds, $priceMap, $regionContext, $selectedDate);
        }

        if (empty($filteredIds)) {
            $this->manualCount = 0;
            $this->activeRankSeed = StaffRankService::resolveRankSeed((string)($this->params['rank_seed'] ?? ''));
            return [];
        }

        // 所有排序统一走推荐排序引擎：置顶优先 + 综合分 + 同梯队轮换
        $ranked = StaffRankService::rankStaffIds($filteredIds, $sortType, [
            'price_map' => !empty($priceMap) ? $priceMap : null,
            'region_context' => $regionContext,
            'keyword' => trim((string)($this->params['keyword'] ?? '')),
            'tag_ids' => $this->getRequestedTagIds(),
            'rank_seed' => (string)($this->params['rank_seed'] ?? ''),
        ]);
        $this->activeRankSeed = (string)$ranked['rank_seed'];
        $orderedIds = $ranked['ids'];

        $this->manualCount = count($orderedIds);
        $pageIds = array_slice($orderedIds, $this->limitOffset, $this->limitLength);
        if (empty($pageIds)) {
            return [];
        }

        $rows = Staff::field($field)
            ->whereIn('id', $pageIds)
            ->append(['category_name'])
            ->select()
            ->toArray();

        $rowMap = [];
        foreach ($rows as $row) {
            $rowMap[(int)$row['id']] = $row;
        }

        foreach ($pageIds as $staffId) {
            if (!isset($rowMap[$staffId])) {
                continue;
            }
            $row = $rowMap[$staffId];
            if (!$hasTopColumns) {
                $row['is_top'] = 0;
                $row['top_sort'] = 0;
            }
            if ($needPriceMemoryMode) {
                $display = $priceMap[$staffId] ?? ['price' => null, 'has_price' => false, 'price_text' => '面议'];
                $row['price'] = $display['price'];
                $row['has_price'] = $display['has_price'];
                $row['price_text'] = $display['price_text'];
            }
            $row['is_top'] = (int)($row['is_top'] ?? 0);
            $row['top_sort'] = (int)($row['top_sort'] ?? 0);
            $row['is_recommend'] = (int)($row['is_recommend'] ?? 0);
            $result[] = $row;
        }

        if (!$needPriceMemoryMode) {
            StaffPriceService::injectDisplayPrice($result, 'id', $regionContext);
        }

        Staff::injectServiceStats($result);

        // 获取用户收藏状态
        if ($this->userId > 0) {
            $staffIds = array_column($result, 'id');
            $favoriteIds = Favorite::where('user_id', $this->userId)
                ->whereIn('staff_id', $staffIds)
                ->column('staff_id');

            foreach ($result as &$item) {
                $item['is_favorite'] = in_array($item['id'], $favoriteIds);
            }
        } else {
            foreach ($result as &$item) {
                $item['is_favorite'] = false;
            }
        }

        // 获取工作人员的标签信息
        if (!empty($result)) {
            $staffIds = array_column($result, 'id');
            
            // 查询标签关联
            $staffTags = \app\common\model\staff\StaffTag::alias('st')
                ->leftJoin('style_tag tag', 'st.tag_id = tag.id')
                ->whereIn('st.staff_id', $staffIds)
                ->where('tag.delete_time', null)
                ->where('tag.is_show', 1)
                ->field('st.staff_id, tag.name')
                ->select()
                ->toArray();
            
            // 按工作人员ID分组标签
            $tagsByStaff = [];
            foreach ($staffTags as $staffTag) {
                $tagsByStaff[$staffTag['staff_id']][] = $staffTag['name'];
            }
            
            // 将标签添加到结果中
            foreach ($result as &$item) {
                $item['tags'] = $tagsByStaff[$item['id']] ?? [];
            }

            StaffBadgeService::injectBadgesAndTeam($result, 'id', true);
        }

        return $result;
    }

    /**
     * @notes 获取工作人员数量
     * @return int
     */
    public function count(): int
    {
        if ($this->manualCount !== null) {
            return $this->manualCount;
        }

        $tagStaffIds = $this->getTagStaffIds();
        if ($tagStaffIds !== null && empty($tagStaffIds)) {
            return 0;
        }

        $keywordStaffIds = $this->getKeywordStaffIds();
        if ($keywordStaffIds !== null && empty($keywordStaffIds)) {
            return 0;
        }

        $badgeStaffIds = $this->getBadgeStaffIds();
        if ($badgeStaffIds !== null && empty($badgeStaffIds)) {
            return 0;
        }

        $teamStaffIds = $this->getTeamStaffIds();
        if ($teamStaffIds !== null && empty($teamStaffIds)) {
            return 0;
        }

        $query = Staff::where($this->searchWhere)
            ->where($this->queryWhere());

        if ($tagStaffIds !== null) {
            $query->whereIn('id', $tagStaffIds);
        }
        if ($keywordStaffIds !== null) {
            $query->whereIn('id', $keywordStaffIds);
        }
        if ($badgeStaffIds !== null) {
            $query->whereIn('id', $badgeStaffIds);
        }
        if ($teamStaffIds !== null) {
            $query->whereIn('id', $teamStaffIds);
        }

        if ($this->needPriceMemoryMode()) {
            $allIds = $query->column('id');
            $allIds = array_map('intval', $allIds);
            $priceMap = StaffPriceService::getDisplayPriceMap($allIds, $this->getResolvedRegionContext());
            return count($this->filterIdsByContext(
                $allIds,
                $priceMap,
                $this->getResolvedRegionContext(),
                $this->getSelectedDate()
            ));
        }

        return $query->count();
    }

    /**
     * @notes 批量统计一批日期各自的可约人数
     *
     * 复用列表自身的筛选条件（类型 / 标签 / 关键词 / 地区价格 / 上架审核状态），
     * 保证日历角标上的数字与点进列表看到的 count 是同一套口径。
     * 与 count() 的唯一差异：不做 price_min / price_max 过滤（浮层不需要）。
     *
     * @param array $dates YYYY-MM-DD 列表
     * @return array<string,int> date => count
     */
    public function countsByDate(array $dates): array
    {
        $dates = array_values(array_unique(array_filter(
            array_map(static fn ($d): string => trim((string)$d), $dates),
            static fn (string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        )));
        sort($dates);

        if (empty($dates)) {
            return [];
        }

        $zeros = array_fill_keys($dates, 0);

        $tagStaffIds = $this->getTagStaffIds();
        if ($tagStaffIds !== null && empty($tagStaffIds)) {
            return $zeros;
        }

        $keywordStaffIds = $this->getKeywordStaffIds();
        if ($keywordStaffIds !== null && empty($keywordStaffIds)) {
            return $zeros;
        }

        $badgeStaffIds = $this->getBadgeStaffIds();
        if ($badgeStaffIds !== null && empty($badgeStaffIds)) {
            return $zeros;
        }

        $teamStaffIds = $this->getTeamStaffIds();
        if ($teamStaffIds !== null && empty($teamStaffIds)) {
            return $zeros;
        }

        $query = Staff::where($this->searchWhere)->where($this->queryWhere());

        if ($tagStaffIds !== null) {
            $query->whereIn('id', $tagStaffIds);
        }
        if ($keywordStaffIds !== null) {
            $query->whereIn('id', $keywordStaffIds);
        }
        if ($badgeStaffIds !== null) {
            $query->whereIn('id', $badgeStaffIds);
        }
        if ($teamStaffIds !== null) {
            $query->whereIn('id', $teamStaffIds);
        }

        $staffIds = array_values(array_filter(array_map('intval', $query->column('id'))));
        if (empty($staffIds)) {
            return $zeros;
        }

        // 与 filterIdsByContext() 对齐：选了区县就只保留该地区有报价的人员
        $regionContext = $this->getResolvedRegionContext();
        if (PackageRegionPriceService::hasRegionContext($regionContext)) {
            $priceMap = StaffPriceService::getDisplayPriceMap($staffIds, $regionContext);
            $staffIds = array_values(array_filter(
                $staffIds,
                static fn (int $id): bool => (bool)($priceMap[$id]['has_price'] ?? false)
            ));
        }

        if (empty($staffIds)) {
            return $zeros;
        }

        return ScheduleAvailabilityService::countByDates($staffIds, $dates);
    }

    /**
     * @notes 是否需要进入价格内存过滤/排序模式
     * @return bool
     */
    protected function needPriceMemoryMode(): bool
    {
        $sortType = (string)($this->params['sort'] ?? 'default');
        if (in_array($sortType, ['price_asc', 'price_desc'], true)) {
            return true;
        }

        return ($this->params['price_min'] ?? '') !== ''
            || ($this->params['price_max'] ?? '') !== ''
            || $this->getSelectedDate() !== ''
            || PackageRegionPriceService::hasRegionContext($this->getResolvedRegionContext());
    }

    /**
     * @notes 官方头衔筛选对应的 staff_id 列表
     * @return array|null
     */
    protected function getBadgeStaffIds(): ?array
    {
        $badgeId = (int)($this->params['badge_id'] ?? 0);
        if ($badgeId <= 0) {
            return null;
        }

        return StaffBadgeService::getStaffIdsByBadgeId($badgeId);
    }

    /**
     * @notes 服务团队筛选对应的 staff_id 列表
     * @return array|null
     */
    protected function getTeamStaffIds(): ?array
    {
        $teamId = (int)($this->params['team_id'] ?? 0);
        if ($teamId <= 0) {
            return null;
        }

        $teamQuery = StaffTeam::where('id', $teamId)
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time');
        if (StaffTeamService::hasTeamBadgeColumns()) {
            $teamQuery->where('show_badge', 1);
        }
        $team = $teamQuery->find();
        if (!$team) {
            return [];
        }

        $staffIds = [(int)$team->leader_staff_id];
        $memberIds = StaffTeamMember::where('team_id', $teamId)
            ->where('status', 1)
            ->whereNull('delete_time')
            ->column('staff_id');
        foreach ($memberIds as $memberId) {
            $staffIds[] = (int)$memberId;
        }

        return array_values(array_unique(array_filter($staffIds)));
    }

    /**
     * @notes 标签筛选对应的 staff_id 列表
     * @return array|null
     */
    protected function getTagStaffIds(): ?array
    {
        if (empty($this->params['tag_ids'])) {
            return null;
        }

        $tagIds = $this->getRequestedTagIds();

        if (empty($tagIds)) {
            return [];
        }

        return StaffTag::whereIn('tag_id', $tagIds)
            ->group('staff_id')
            ->column('staff_id');
    }

    /**
     * @notes 前端传入的标签筛选ID（供排序引擎计算命中率）
     * @return array
     */
    protected function getRequestedTagIds(): array
    {
        if (empty($this->params['tag_ids'])) {
            return [];
        }

        $tagIds = is_array($this->params['tag_ids'])
            ? $this->params['tag_ids']
            : explode(',', (string)$this->params['tag_ids']);

        return array_values(array_unique(array_filter(array_map('intval', $tagIds))));
    }

    /**
     * @notes 关键词匹配对应的 staff_id 列表
     * @return array|null
     */
    protected function getKeywordStaffIds(): ?array
    {
        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword === '') {
            return null;
        }

        $keywordLike = '%' . $keyword . '%';

        $staffIds = Staff::where(function ($query) use ($keywordLike) {
            // 不要用 whereOrLike：ThinkORM 在当前版本会把表达式解析成 `PROFILE` 并抛
            // “查询表达式错误:PROFILE”。显式 where(..., 'like', ...) 生成
            // `(name LIKE ? OR profile LIKE ? OR list_intro LIKE ?)` 才是稳定写法。
            $query->where('name', 'like', $keywordLike)
                ->whereOr('profile', 'like', $keywordLike)
                ->whereOr('list_intro', 'like', $keywordLike);
        })->column('id');

        $tagStaffIds = StaffTag::alias('st')
            ->leftJoin('style_tag tag', 'st.tag_id = tag.id')
            ->where('tag.delete_time', null)
            ->where('tag.is_show', 1)
            ->whereLike('tag.name', $keywordLike)
            ->column('st.staff_id');

        $staffIds = array_merge($staffIds, $tagStaffIds);
        $staffIds = array_merge($staffIds, StaffBadgeService::findStaffIdsByKeyword($keyword));
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));

        return $staffIds;
    }

    /**
     * @notes 按自动价口径筛选 staff_id
     * @param array $staffIds
     * @param array $priceMap
     * @return array
     */
    protected function filterIdsByContext(
        array $staffIds,
        array $priceMap,
        array $regionContext,
        string $selectedDate
    ): array
    {
        $priceMin = ($this->params['price_min'] ?? '') !== '' ? (float)$this->params['price_min'] : null;
        $priceMax = ($this->params['price_max'] ?? '') !== '' ? (float)$this->params['price_max'] : null;
        $requireRegionPrice = PackageRegionPriceService::hasRegionContext($regionContext);

        $filtered = [];
        foreach ($staffIds as $staffId) {
            $display = $priceMap[$staffId] ?? ['price' => null, 'has_price' => false];

            if ($requireRegionPrice && !($display['has_price'] ?? false)) {
                continue;
            }

            if ($selectedDate !== '' && !Schedule::isAvailable((int)$staffId, $selectedDate, 0)) {
                continue;
            }

            if ($priceMin === null && $priceMax === null) {
                $filtered[] = (int)$staffId;
                continue;
            }

            if (!($display['has_price'] ?? false)) {
                continue;
            }

            $price = (float)($display['price'] ?? 0);
            if ($priceMin !== null && $price < $priceMin) {
                continue;
            }
            if ($priceMax !== null && $price > $priceMax) {
                continue;
            }
            $filtered[] = (int)$staffId;
        }

        return $filtered;
    }

    /**
     * @notes 获取地区上下文
     * @return array
     */
    protected function getResolvedRegionContext(): array
    {
        if ($this->resolvedRegionContext !== null) {
            return $this->resolvedRegionContext;
        }

        $context = PackageRegionPriceService::normalizeRegionContext([
            'province_code' => (string)($this->params['province_code'] ?? ''),
            'province_name' => (string)($this->params['province_name'] ?? ''),
            'city_code' => (string)($this->params['city_code'] ?? ''),
            'city_name' => (string)($this->params['city_name'] ?? ''),
            'district_code' => (string)($this->params['district_code'] ?? ''),
            'district_name' => (string)($this->params['district_name'] ?? ''),
        ]);

        $hasRegionInput = $context['province_code'] !== ''
            || $context['city_code'] !== ''
            || $context['district_code'] !== '';

        if ($hasRegionInput) {
            try {
                $context = PackageRegionPriceService::validateEnabledRegion($context);
            } catch (\Throwable $e) {
                $context = [];
            }
        }

        $this->resolvedRegionContext = $context;
        return $this->resolvedRegionContext;
    }

    /**
     * @notes 获取预约日期
     * @return string
     */
    protected function getSelectedDate(): string
    {
        $date = trim((string)($this->params['date'] ?? ''));
        if ($date === '') {
            return '';
        }

        $timestamp = strtotime($date);
        if ($timestamp === false) {
            return '';
        }

        return date('Y-m-d', $timestamp);
    }
}
