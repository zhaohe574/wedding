<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务人员与官方头衔关联模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\staff;

use app\common\model\BaseModel;

/**
 * 服务人员与官方头衔关联模型
 * Class StaffBadgeRelation
 * @package app\common\model\staff
 */
class StaffBadgeRelation extends BaseModel
{
    protected $name = 'staff_badge_relation';

    /**
     * @notes 服务人员
     */
    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id', 'id');
    }

    /**
     * @notes 官方头衔
     */
    public function badge()
    {
        return $this->belongsTo(StaffBadge::class, 'badge_id', 'id');
    }

    /**
     * @notes 获取服务人员已绑定头衔ID
     * @return int[]
     */
    public static function getBadgeIds(int $staffId): array
    {
        if ($staffId <= 0) {
            return [];
        }

        $ids = self::where('staff_id', $staffId)->column('badge_id');
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * @notes 覆盖式设置服务人员头衔
     * @param int[] $badgeIds
     */
    public static function setBadges(int $staffId, array $badgeIds): void
    {
        if ($staffId <= 0) {
            return;
        }

        $badgeIds = array_values(array_unique(array_filter(array_map('intval', $badgeIds))));

        self::where('staff_id', $staffId)->delete();
        if (empty($badgeIds)) {
            return;
        }

        $now = time();
        $rows = [];
        foreach ($badgeIds as $badgeId) {
            $rows[] = [
                'staff_id' => $staffId,
                'badge_id' => $badgeId,
                'create_time' => $now,
            ];
        }

        self::insertAll($rows);
    }
}
