<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 官方头衔标签列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\staff;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\lists\ListsSearchInterface;
use app\common\model\service\ServiceCategory;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadge;
use app\common\model\staff\StaffBadgeRelation;

/**
 * 官方头衔标签列表
 */
class StaffBadgeLists extends BaseAdminDataLists implements ListsSearchInterface
{
    /**
     * @notes 搜索条件
     */
    public function setSearch(): array
    {
        return [
            '%like%' => ['name'],
            '=' => ['style_key', 'category_id', 'is_filterable', 'status'],
        ];
    }

    /**
     * @notes 列表
     */
    public function lists(): array
    {
        $list = StaffBadge::where($this->searchWhere)
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        if (empty($list)) {
            return [];
        }

        $badgeIds = array_values(array_map('intval', array_column($list, 'id')));

        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', array_column($list, 'category_id')),
            static fn (int $categoryId): bool => $categoryId > 0
        )));
        $categoryNameMap = [];
        if (!empty($categoryIds)) {
            $categoryNameMap = ServiceCategory::whereIn('id', $categoryIds)->column('name', 'id');
        }

        $staffCountMap = StaffBadgeRelation::alias('r')
            ->join((new Staff())->getTable() . ' s', 's.id = r.staff_id')
            ->whereIn('r.badge_id', $badgeIds)
            ->whereNull('s.delete_time')
            ->group('r.badge_id')
            ->column('COUNT(DISTINCT r.staff_id) as staff_count', 'r.badge_id');

        foreach ($list as &$item) {
            $categoryId = (int)$item['category_id'];
            $createTime = (int)($item['create_time'] ?? 0);
            $updateTime = (int)($item['update_time'] ?? 0);

            $item['category_name'] = $categoryId > 0
                ? (string)($categoryNameMap[$categoryId] ?? '')
                : '全部分类通用';
            $item['staff_count'] = (int)($staffCountMap[(int)$item['id']] ?? 0);
            $item['style_label'] = StaffBadge::getStyleLabel((string)$item['style_key']);
            $item['icon_label'] = StaffBadge::getIconLabel((string)$item['icon_key']);
            $item['status_desc'] = (int)$item['status'] ? '启用' : '停用';
            $item['create_time_text'] = $createTime > 0 ? date('Y-m-d H:i:s', $createTime) : '';
            $item['update_time_text'] = $updateTime > 0 ? date('Y-m-d H:i:s', $updateTime) : '';
        }
        unset($item);

        return $list;
    }

    /**
     * @notes 总数
     */
    public function count(): int
    {
        return StaffBadge::where($this->searchWhere)->count();
    }
}
