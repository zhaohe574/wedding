<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务队伍列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\staff;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\lists\ListsSearchInterface;
use app\common\model\staff\StaffTeam;
use app\common\model\staff\StaffTeamMember;
use app\common\service\StaffTeamService;

/**
 * 服务队伍列表
 */
class StaffTeamLists extends BaseAdminDataLists implements ListsSearchInterface
{
    /**
     * @notes 搜索条件
     */
    public function setSearch(): array
    {
        $likeFields = ['name'];
        $equalFields = ['leader_staff_id', 'status'];
        if (StaffTeamService::hasTeamBadgeColumns()) {
            $likeFields[] = 'short_name';
            $equalFields[] = 'show_badge';
        }

        return [
            '%like%' => $likeFields,
            '=' => $equalFields,
        ];
    }

    /**
     * @notes 列表
     */
    public function lists(): array
    {
        $list = StaffTeam::with(['leader', 'members.staff'])
            ->where($this->searchWhere)
            ->order(['sort' => 'desc', 'id' => 'desc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        foreach ($list as &$item) {
            $members = array_values(array_filter($item['members'] ?? [], static function ($member): bool {
                return !empty($member['staff']);
            }));
            $item['members'] = $members;
            $item['member_count'] = count($members);
            $item['active_member_count'] = count(array_filter($members, static function ($member): bool {
                return (int)($member['status'] ?? 0) === StaffTeamMember::STATUS_ENABLED;
            }));
            $item['member_ids'] = array_values(array_filter(array_map(
                static fn ($member): int => (int)($member['staff_id'] ?? 0),
                $members
            )));
            $item['short_name'] = trim((string)($item['short_name'] ?? ''));
            $item['display_name'] = $item['short_name'] !== '' ? $item['short_name'] : (string)$item['name'];
            $item['show_badge'] = (int)($item['show_badge'] ?? 1);
            $item['status_text'] = StaffTeam::getStatusDesc((int)$item['status']);
        }
        unset($item);

        return $list;
    }

    /**
     * @notes 总数
     */
    public function count(): int
    {
        return StaffTeam::where($this->searchWhere)->count();
    }
}
