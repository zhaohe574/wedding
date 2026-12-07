<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 工作人员列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\staff;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\lists\ListsSearchInterface;
use app\common\lists\ListsSortInterface;
use app\common\lists\ListsExcelInterface;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadgeRelation;
use app\common\model\staff\StaffTeam;
use app\common\model\staff\StaffTeamMember;
use app\common\model\service\ServiceCategory;
use app\common\service\StaffBadgeService;
use app\common\service\StaffPriceService;
use app\common\service\StaffRankService;

/**
 * 工作人员列表
 * Class StaffLists
 * @package app\adminapi\lists\staff
 */
class StaffLists extends BaseAdminDataLists implements ListsSearchInterface, ListsSortInterface, ListsExcelInterface
{
    /**
     * @notes 设置搜索条件
     * @return array
     */
    public function setSearch(): array
    {
        $search = [
            '%like%' => ['name', 'sn', 'mobile_full'],
            '=' => ['category_id', 'status', 'is_recommend', 'audit_status'],
        ];
        if (StaffRankService::hasTopColumns()) {
            $search['='][] = 'is_top';
        }
        return $search;
    }

    /**
     * @notes 设置排序字段
     * @return array
     */
    public function setSortFields(): array
    {
        $fields = [
            'id' => 'id',
            'sort' => 'sort',
            'rating' => 'rating',
            'order_count' => 'order_count',
            'create_time' => 'create_time',
        ];
        if (StaffRankService::hasTopColumns()) {
            $fields['is_top'] = 'is_top';
            $fields['top_sort'] = 'top_sort';
        }
        return $fields;
    }

    /**
     * @notes 设置默认排序
     * @return array
     */
    public function setDefaultOrder(): array
    {
        if (StaffRankService::hasTopColumns()) {
            return ['is_top' => 'desc', 'top_sort' => 'desc', 'sort' => 'desc', 'id' => 'desc'];
        }
        return ['sort' => 'desc', 'id' => 'desc'];
    }

    /**
     * @notes 获取列表
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function lists(): array
    {
        $fields = [
            'id', 'sn', 'name', 'avatar', 'mobile', 'category_id',
            'experience_years', 'list_intro', 'rating', 'order_count',
            'review_count', 'favorite_count', 'view_count',
            'sort', 'is_recommend', 'status', 'audit_status',
            'create_time', 'update_time'
        ];
        $hasTopColumns = StaffRankService::hasTopColumns();
        if ($hasTopColumns) {
            $fields[] = 'is_top';
            $fields[] = 'top_sort';
        }

        $lists = $this->buildFilteredQuery()
            ->field($fields)
            ->order($this->sortOrder)
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        // 获取分类名称
        $categoryIds = array_column($lists, 'category_id');
        $categories = ServiceCategory::whereIn('id', $categoryIds)
            ->column('name', 'id');

        foreach ($lists as &$item) {
            $item['category_name'] = $categories[$item['category_id']] ?? '';
            $item['status_desc'] = $item['status'] ? '启用' : '禁用';
            $item['is_recommend_desc'] = $item['is_recommend'] ? '是' : '否';
            $item['audit_status_desc'] = ['待审核', '已通过', '已拒绝'][$item['audit_status']] ?? '未知';
            $item['is_top'] = (int)($item['is_top'] ?? 0) === 1 ? 1 : 0;
            $item['top_sort'] = (int)($item['top_sort'] ?? 0);
            $item['is_top_desc'] = $item['is_top'] ? '是' : '否';
        }
        unset($item);
        StaffPriceService::injectDisplayPrice($lists);

        // 后台展示真实归属团队/头衔，不受前端展示开关影响
        StaffBadgeService::injectBadgesAndTeam($lists, 'id', false);
        foreach ($lists as &$item) {
            $item['admin_badge_names'] = implode(' / ', array_column($item['admin_badges'] ?? [], 'name'));
            $item['team_badge_label'] = (string)($item['team_badge']['label'] ?? '');
        }
        unset($item);

        return $lists;
    }

    /**
     * @notes 构造带权限范围与头衔/团队筛选的查询
     * @return mixed
     */
    protected function buildFilteredQuery()
    {
        $query = Staff::where($this->searchWhere);

        if ($this->isStaffRole()) {
            $staffIds = $this->getStaffManageScopeIds(true);
            if (empty($staffIds)) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn('id', $staffIds);
        }

        // 官方头衔筛选
        $badgeId = (int)($this->params['badge_id'] ?? 0);
        if ($badgeId > 0 && StaffBadgeService::isSchemaReady()) {
            $badgeStaffIds = StaffBadgeRelation::where('badge_id', $badgeId)->column('staff_id');
            if (empty($badgeStaffIds)) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn('id', $badgeStaffIds);
        }

        // 团队筛选（队长或队员）
        $teamId = (int)($this->params['team_id'] ?? 0);
        if ($teamId > 0) {
            $teamStaffIds = [];
            $leaderStaffId = (int)StaffTeam::where('id', $teamId)
                ->whereNull('delete_time')
                ->value('leader_staff_id');
            if ($leaderStaffId > 0) {
                $teamStaffIds[] = $leaderStaffId;
            }
            $memberStaffIds = StaffTeamMember::where('team_id', $teamId)
                ->whereNull('delete_time')
                ->column('staff_id');
            $teamStaffIds = array_values(array_unique(array_filter(array_map('intval', array_merge($teamStaffIds, $memberStaffIds)))));
            if (empty($teamStaffIds)) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn('id', $teamStaffIds);
        }

        // 团队身份筛选
        $teamRole = trim((string)($this->params['team_role'] ?? ''));
        if ($teamRole !== '') {
            $leaderIds = array_values(array_unique(array_filter(array_map('intval', StaffTeam::where('status', StaffTeam::STATUS_ENABLED)
                ->whereNull('delete_time')
                ->column('leader_staff_id')))));

            // 所有启用且未软删团队的有效队员
            $memberIds = array_values(array_unique(array_filter(array_map('intval', StaffTeamMember::alias('m')
                ->join((new StaffTeam())->getTable() . ' t', 't.id = m.team_id')
                ->where('m.status', StaffTeamMember::STATUS_ENABLED)
                ->where('t.status', StaffTeam::STATUS_ENABLED)
                ->whereNull('m.delete_time')
                ->whereNull('t.delete_time')
                ->column('m.staff_id')))));

            if ($teamRole === 'leader') {
                if (empty($leaderIds)) {
                    return $query->whereRaw('1 = 0');
                }
                $query->whereIn('id', $leaderIds);
            } elseif ($teamRole === 'member') {
                $pureMemberIds = array_values(array_diff($memberIds, $leaderIds));
                if (empty($pureMemberIds)) {
                    return $query->whereRaw('1 = 0');
                }
                $query->whereIn('id', $pureMemberIds);
            } elseif ($teamRole === 'none') {
                $occupiedIds = array_values(array_unique(array_merge($leaderIds, $memberIds)));
                if (!empty($occupiedIds)) {
                    $query->whereNotIn('id', $occupiedIds);
                }
            }
        }

        return $query;
    }

    /**
     * @notes 获取数量
     * @return int
     */
    public function count(): int
    {
        return $this->buildFilteredQuery()->count();
    }

    /**
     * @notes 设置导出字段
     * @return array
     */
    public function setExcelFields(): array
    {
        return [
            'sn' => '工号',
            'name' => '姓名',
            'category_name' => '分类',
            'mobile' => '手机号',
            'price_text' => '服务价格',
            'experience_years' => '从业年限',
            'rating' => '评分',
            'order_count' => '接单数',
            'review_count' => '评价数',
            'status_desc' => '状态',
            'create_time' => '创建时间',
        ];
    }

    /**
     * @notes 设置导出文件名
     * @return string
     */
    public function setFileName(): string
    {
        return '工作人员列表';
    }
}
