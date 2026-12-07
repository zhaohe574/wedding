<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 官方头衔标签逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\staff;

use app\common\logic\BaseLogic;
use app\common\model\service\ServiceCategory;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadge;
use app\common\model\staff\StaffBadgeRelation;
use think\facade\Db;

/**
 * 官方头衔标签逻辑
 */
class StaffBadgeLogic extends BaseLogic
{
    /**
     * @notes 详情
     */
    public static function detail(int $id): array
    {
        $badge = StaffBadge::find($id);
        if (!$badge) {
            return [];
        }

        $data = $badge->toArray();
        $data['category_name'] = self::getCategoryName((int)$data['category_id']);
        $data['style_label'] = StaffBadge::getStyleLabel((string)$data['style_key']);
        $data['icon_label'] = StaffBadge::getIconLabel((string)$data['icon_key']);

        return $data;
    }

    /**
     * @notes 新增头衔标签
     */
    public static function add(array $params): bool
    {
        try {
            $name = trim((string)($params['name'] ?? ''));
            $categoryId = (int)($params['category_id'] ?? 0);

            if (self::isNameDuplicated($name, $categoryId, 0)) {
                throw new \RuntimeException('相同适用分类下已存在同名头衔标签');
            }
            if ($categoryId > 0 && !ServiceCategory::find($categoryId)) {
                throw new \RuntimeException('适用服务分类不存在');
            }

            $now = time();
            StaffBadge::create([
                'name' => $name,
                'style_key' => (string)($params['style_key'] ?? StaffBadge::DEFAULT_STYLE_KEY),
                'icon_key' => (string)($params['icon_key'] ?? ''),
                'category_id' => $categoryId,
                'is_filterable' => (int)($params['is_filterable'] ?? 0),
                'sort' => (int)($params['sort'] ?? 0),
                'status' => (int)($params['status'] ?? StaffBadge::STATUS_ENABLE),
                'remark' => (string)($params['remark'] ?? ''),
                'create_time' => $now,
                'update_time' => $now,
            ]);

            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑头衔标签
     */
    public static function edit(array $params): bool
    {
        try {
            $badge = StaffBadge::find((int)$params['id']);
            if (!$badge) {
                throw new \RuntimeException('官方头衔标签不存在');
            }

            $badgeId = (int)$badge->id;
            $name = trim((string)($params['name'] ?? ''));
            $categoryId = array_key_exists('category_id', $params)
                ? (int)$params['category_id']
                : (int)$badge->category_id;

            if (self::isNameDuplicated($name, $categoryId, $badgeId)) {
                throw new \RuntimeException('相同适用分类下已存在同名头衔标签');
            }
            if ($categoryId > 0 && !ServiceCategory::find($categoryId)) {
                throw new \RuntimeException('适用服务分类不存在');
            }

            Db::transaction(function () use ($badge, $params, $name, $categoryId, $badgeId): void {
                $badge->name = $name;
                $badge->style_key = (string)($params['style_key'] ?? $badge->style_key);
                $badge->icon_key = (string)($params['icon_key'] ?? $badge->icon_key);
                $badge->category_id = $categoryId;
                $badge->is_filterable = array_key_exists('is_filterable', $params)
                    ? (int)$params['is_filterable']
                    : (int)$badge->is_filterable;
                $badge->sort = array_key_exists('sort', $params)
                    ? (int)$params['sort']
                    : (int)$badge->sort;
                $badge->status = array_key_exists('status', $params)
                    ? (int)$params['status']
                    : (int)$badge->status;
                $badge->remark = array_key_exists('remark', $params)
                    ? (string)$params['remark']
                    : (string)$badge->remark;
                $badge->update_time = time();
                $badge->save();

                // 缩小为特定分类后，清理已绑定但分类不兼容的脏关联
                if ($categoryId > 0) {
                    $incompatibleStaffIds = Staff::where('category_id', '<>', $categoryId)
                        ->whereNull('delete_time')
                        ->column('id');
                    if (!empty($incompatibleStaffIds)) {
                        StaffBadgeRelation::where('badge_id', $badgeId)
                            ->whereIn('staff_id', $incompatibleStaffIds)
                            ->delete();
                    }
                }
            });

            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除头衔标签
     */
    public static function delete(array $params): bool
    {
        try {
            $badgeId = (int)$params['id'];
            Db::transaction(function () use ($badgeId): void {
                StaffBadge::destroy($badgeId);
                StaffBadgeRelation::where('badge_id', $badgeId)->delete();
            });

            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 修改状态
     */
    public static function changeStatus(array $params): bool
    {
        try {
            $badge = StaffBadge::find((int)$params['id']);
            if (!$badge) {
                self::setError('官方头衔标签不存在');
                return false;
            }

            if (array_key_exists('status', $params)) {
                $badge->status = (int)$params['status'];
            }
            if (array_key_exists('is_filterable', $params)) {
                $badge->is_filterable = (int)$params['is_filterable'];
            }
            $badge->update_time = time();

            return (bool)$badge->save();
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 全部头衔标签选项
     */
    public static function getAll(array $params = []): array
    {
        $query = StaffBadge::whereNull('delete_time');
        if ((int)($params['include_disabled'] ?? 0) !== 1) {
            $query->where('status', StaffBadge::STATUS_ENABLE);
        }
        $categoryId = (int)($params['category_id'] ?? 0);
        if ($categoryId > 0) {
            $query->whereIn('category_id', [0, $categoryId]);
        }

        $list = $query->field('id, name, style_key, icon_key, category_id, is_filterable, sort, status')
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();

        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', array_column($list, 'category_id')),
            static fn (int $categoryId): bool => $categoryId > 0
        )));
        $categoryNameMap = [];
        if (!empty($categoryIds)) {
            $categoryNameMap = ServiceCategory::whereIn('id', $categoryIds)->column('name', 'id');
        }

        foreach ($list as &$item) {
            $itemCategoryId = (int)$item['category_id'];
            $item['category_name'] = $itemCategoryId > 0
                ? (string)($categoryNameMap[$itemCategoryId] ?? '')
                : '全部分类通用';
            $item['style_label'] = StaffBadge::getStyleLabel((string)$item['style_key']);
        }
        unset($item);

        return $list;
    }

    /**
     * @notes 预设样式选项
     */
    public static function styleOptions(): array
    {
        return [
            'styles' => StaffBadge::getStyleOptions(),
            'icons' => StaffBadge::getIconOptions(),
        ];
    }

    /**
     * @notes 同分类下名称是否重复
     */
    protected static function isNameDuplicated(string $name, int $categoryId, int $excludeId = 0): bool
    {
        $query = StaffBadge::where('name', $name)->where('category_id', $categoryId);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }

        return $query->count() > 0;
    }

    /**
     * @notes 获取适用分类名称
     */
    protected static function getCategoryName(int $categoryId): string
    {
        if ($categoryId <= 0) {
            return '全部分类通用';
        }

        return (string)(ServiceCategory::where('id', $categoryId)->value('name') ?? '');
    }
}
