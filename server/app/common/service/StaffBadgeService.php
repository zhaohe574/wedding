<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务人员官方头衔与团队标签服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadge;
use app\common\model\staff\StaffBadgeRelation;
use think\facade\Db;

/**
 * 服务人员官方头衔与团队标签服务
 */
class StaffBadgeService
{
    /**
     * 官方头衔相关表是否已就绪
     */
    protected static ?bool $badgeTablesReady = null;

    /**
     * @notes 官方头衔相关表是否已落库
     */
    public static function isSchemaReady(): bool
    {
        if (self::$badgeTablesReady !== null) {
            return self::$badgeTablesReady;
        }

        try {
            $badgeTable = (new StaffBadge())->getTable();
            $relationTable = (new StaffBadgeRelation())->getTable();
            $tables = [];
            foreach (Db::query('SHOW TABLES') as $row) {
                $tables[] = (string)array_values((array)$row)[0];
            }
            self::$badgeTablesReady = in_array($badgeTable, $tables, true)
                && in_array($relationTable, $tables, true);
        } catch (\Throwable $e) {
            self::$badgeTablesReady = false;
        }

        return self::$badgeTablesReady;
    }

    /**
     * @notes 批量注入官方头衔与团队标签
     */
    public static function injectBadgesAndTeam(array &$rows, string $idKey = 'id', bool $respectShowBadge = true): void
    {
        if (empty($rows)) {
            return;
        }

        $staffIds = [];
        $categoryMap = [];
        $missingIds = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $staffId = (int)($row[$idKey] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $staffIds[] = $staffId;
            if (array_key_exists('category_id', $row)) {
                $categoryMap[$staffId] = (int)$row['category_id'];
            } else {
                $missingIds[] = $staffId;
            }
        }
        $staffIds = array_values(array_unique($staffIds));
        if (empty($staffIds)) {
            return;
        }

        if (!empty($missingIds)) {
            $missingIds = array_values(array_unique($missingIds));
            $fetched = Staff::whereIn('id', $missingIds)->column('category_id', 'id');
            foreach ($fetched as $staffId => $categoryId) {
                $categoryMap[(int)$staffId] = (int)$categoryId;
            }
        }

        $badgeMap = [];
        if (self::isSchemaReady()) {
            $badgeRows = Db::name('staff_badge_relation')
                ->alias('r')
                ->join((new StaffBadge())->getTable() . ' b', 'b.id = r.badge_id')
                ->whereIn('r.staff_id', $staffIds)
                ->where('b.status', StaffBadge::STATUS_ENABLE)
                ->whereNull('b.delete_time')
                ->field('r.staff_id, b.id, b.name, b.style_key, b.icon_key, b.category_id')
                ->order('b.sort', 'desc')
                ->order('b.id', 'asc')
                ->select()
                ->toArray();
            foreach ($badgeRows as $badge) {
                $staffId = (int)($badge['staff_id'] ?? 0);
                if ($staffId <= 0) {
                    continue;
                }
                $badgeCategoryId = (int)($badge['category_id'] ?? 0);
                $staffCategoryId = $categoryMap[$staffId] ?? 0;
                if ($badgeCategoryId !== 0 && $badgeCategoryId !== $staffCategoryId) {
                    continue;
                }
                $badgeMap[$staffId][] = [
                    'id' => (int)($badge['id'] ?? 0),
                    'name' => (string)($badge['name'] ?? ''),
                    'style_key' => (string)($badge['style_key'] ?? ''),
                    'icon_key' => (string)($badge['icon_key'] ?? ''),
                ];
            }
        }

        $teamMap = StaffTeamService::getTeamBadgeMapByStaffIds($staffIds, $respectShowBadge);

        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }
            $staffId = (int)($row[$idKey] ?? 0);
            if ($staffId <= 0) {
                continue;
            }

            $adminBadges = $badgeMap[$staffId] ?? [];
            $row['admin_badges'] = $adminBadges;
            if (!empty($adminBadges) && trim((string)($row['rank_name'] ?? '')) === '') {
                $row['rank_name'] = $adminBadges[0]['name'];
                $row['rank'] = $adminBadges[0]['name'];
            }

            $row['team_badge'] = $teamMap[$staffId] ?? null;
        }
        unset($row);
    }

    /**
     * @notes 单行注入官方头衔与团队标签
     */
    public static function injectBadgesAndTeamToRow(array $row, string $idKey = 'id', bool $respectShowBadge = true): array
    {
        $rows = [$row];
        self::injectBadgesAndTeam($rows, $idKey, $respectShowBadge);
        return $rows[0] ?? $row;
    }

    /**
     * @notes 覆盖式同步人员官方头衔
     */
    public static function syncStaffBadges(int $staffId, int $categoryId, array $badgeIds): void
    {
        $badgeIds = array_values(array_unique(array_filter(array_map('intval', $badgeIds))));

        if (!empty($badgeIds)) {
            $badges = StaffBadge::whereIn('id', $badgeIds)
                ->whereNull('delete_time')
                ->select();
            $found = [];
            foreach ($badges as $badge) {
                $found[(int)$badge->id] = $badge;
            }

            foreach ($badgeIds as $badgeId) {
                if (!isset($found[$badgeId])) {
                    throw new \RuntimeException('包含不存在或已删除的官方头衔标签');
                }
            }

            foreach ($badgeIds as $badgeId) {
                $badge = $found[$badgeId];
                $badgeCategoryId = (int)$badge->category_id;
                if ($badgeCategoryId > 0 && $categoryId > 0 && $badgeCategoryId !== $categoryId) {
                    throw new \RuntimeException("官方头衔「{$badge->name}」不适用于当前服务分类");
                }
                if ($categoryId <= 0 && $badgeCategoryId > 0) {
                    throw new \RuntimeException("官方头衔「{$badge->name}」不适用于当前服务分类");
                }
            }
        }

        StaffBadgeRelation::setBadges($staffId, $badgeIds);
    }

    /**
     * @notes 人员改分类后清理不兼容的专属头衔
     */
    public static function pruneIncompatibleCategoryBadges(int $staffId, int $newCategoryId): void
    {
        if ($staffId <= 0 || !self::isSchemaReady()) {
            return;
        }

        $badgeIds = StaffBadge::where('category_id', '>', 0)
            ->where('category_id', '<>', $newCategoryId)
            ->column('id');
        $badgeIds = array_values(array_unique(array_filter(array_map('intval', $badgeIds))));
        if (empty($badgeIds)) {
            return;
        }

        StaffBadgeRelation::where('staff_id', $staffId)
            ->whereIn('badge_id', $badgeIds)
            ->delete();
    }

    /**
     * @notes 批量设置官方头衔
     * @param int[] $staffIds
     * @param int[] $badgeIds
     */
    public static function batchAssignBadges(array $staffIds, array $badgeIds, string $mode = 'replace'): int
    {
        if (!in_array($mode, ['replace', 'append', 'clear'], true)) {
            throw new \InvalidArgumentException('不支持的批量设置模式');
        }

        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        $badgeIds = array_values(array_unique(array_filter(array_map('intval', $badgeIds))));

        $staffCategoryMap = Staff::whereIn('id', $staffIds)
            ->whereNull('delete_time')
            ->column('category_id', 'id');
        if (empty($staffCategoryMap)) {
            throw new \RuntimeException('未找到有效服务人员');
        }

        $normalizedStaffCategoryMap = [];
        foreach ($staffCategoryMap as $staffId => $categoryId) {
            $normalizedStaffCategoryMap[(int)$staffId] = (int)$categoryId;
        }

        return Db::transaction(function () use ($mode, $normalizedStaffCategoryMap, $badgeIds): int {
            if ($mode === 'clear') {
                StaffBadgeRelation::whereIn('staff_id', array_keys($normalizedStaffCategoryMap))->delete();
                return count($normalizedStaffCategoryMap);
            }

            if (empty($badgeIds)) {
                throw new \RuntimeException('请选择官方头衔；如需清空请使用 clear 模式');
            }

            $badgeCategoryMap = [];
            foreach (StaffBadge::whereIn('id', $badgeIds)->whereNull('delete_time')->column('category_id', 'id') as $badgeId => $categoryId) {
                $badgeCategoryMap[(int)$badgeId] = (int)$categoryId;
            }

            foreach ($normalizedStaffCategoryMap as $staffId => $staffCategoryId) {
                $targetIds = [];
                foreach ($badgeCategoryMap as $badgeId => $badgeCategoryId) {
                    if ($badgeCategoryId === 0 || $badgeCategoryId === $staffCategoryId) {
                        $targetIds[] = $badgeId;
                    }
                }
                if ($mode === 'append') {
                    $targetIds = array_merge(StaffBadgeRelation::getBadgeIds($staffId), $targetIds);
                }
                StaffBadgeRelation::setBadges($staffId, $targetIds);
            }

            return count($normalizedStaffCategoryMap);
        });
    }

    /**
     * @notes 获取小程序列表可筛选的官方头衔
     */
    public static function getFilterableBadges(int $categoryId = 0): array
    {
        if (!self::isSchemaReady()) {
            return [];
        }

        $query = StaffBadge::where('status', StaffBadge::STATUS_ENABLE)
            ->where('is_filterable', 1)
            ->whereNull('delete_time');
        if ($categoryId > 0) {
            $query->whereIn('category_id', [0, $categoryId]);
        }

        $rows = $query->field('id, name, style_key, icon_key, category_id, sort')
            ->order('sort', 'desc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => (int)($row['id'] ?? 0),
                'name' => (string)($row['name'] ?? ''),
                'style_key' => (string)($row['style_key'] ?? ''),
                'icon_key' => (string)($row['icon_key'] ?? ''),
                'category_id' => (int)($row['category_id'] ?? 0),
                'sort' => (int)($row['sort'] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @notes 获取绑定了指定官方头衔的人员ID
     */
    public static function getStaffIdsByBadgeId(int $badgeId): array
    {
        if ($badgeId <= 0 || !self::isSchemaReady()) {
            return [];
        }

        $enabled = StaffBadge::where('id', $badgeId)
            ->where('status', StaffBadge::STATUS_ENABLE)
            ->whereNull('delete_time')
            ->count();
        if ((int)$enabled <= 0) {
            return [];
        }

        $staffIds = StaffBadgeRelation::where('badge_id', $badgeId)->column('staff_id');
        return array_values(array_unique(array_filter(array_map('intval', $staffIds))));
    }

    /**
     * @notes 按官方头衔名称或团队名称搜索人员ID
     */
    public static function findStaffIdsByKeyword(string $keyword): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $staffIds = [];
        if (self::isSchemaReady()) {
            $badgeIds = StaffBadge::where('status', StaffBadge::STATUS_ENABLE)
                ->whereNull('delete_time')
                ->where('name', 'like', '%' . $keyword . '%')
                ->column('id');
            $badgeIds = array_values(array_unique(array_filter(array_map('intval', $badgeIds))));
            if (!empty($badgeIds)) {
                $relationStaffIds = StaffBadgeRelation::whereIn('badge_id', $badgeIds)->column('staff_id');
                foreach ($relationStaffIds as $staffId) {
                    $staffIds[] = (int)$staffId;
                }
            }
        }

        foreach (StaffTeamService::findStaffIdsByTeamKeyword($keyword) as $staffId) {
            $staffIds[] = (int)$staffId;
        }

        return array_values(array_unique(array_filter($staffIds)));
    }
}
