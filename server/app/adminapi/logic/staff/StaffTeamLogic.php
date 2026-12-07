<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务队伍逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\staff;

use app\common\logic\BaseLogic;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffTeam;
use app\common\model\staff\StaffTeamMember;
use app\common\service\StaffTeamService;
use think\facade\Db;

/**
 * 服务队伍逻辑
 */
class StaffTeamLogic extends BaseLogic
{
    /**
     * @notes 详情
     */
    public static function detail(int $id): array
    {
        $team = StaffTeam::with(['leader', 'members.staff'])->find($id);
        if (!$team) {
            return [];
        }

        $data = $team->toArray();
        $data['member_ids'] = array_values(array_filter(array_map(
            static fn ($member): int => (int)($member['staff_id'] ?? 0),
            $data['members'] ?? []
        )));
        $hasBadgeColumns = StaffTeamService::hasTeamBadgeColumns();
        $shortName = $hasBadgeColumns ? trim((string)($data['short_name'] ?? '')) : '';
        $data['short_name'] = $shortName;
        $data['display_name'] = $shortName !== '' ? $shortName : (string)$data['name'];
        $data['show_badge'] = $hasBadgeColumns ? (int)($data['show_badge'] ?? 1) : 1;
        $data['status_text'] = StaffTeam::getStatusDesc((int)$data['status']);
        return $data;
    }

    /**
     * @notes 新增队伍
     */
    public static function add(array $params): bool
    {
        try {
            self::saveTeam(0, $params);
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑队伍
     */
    public static function edit(array $params): bool
    {
        try {
            self::saveTeam((int)$params['id'], $params);
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除队伍
     */
    public static function delete(int $id): bool
    {
        try {
            $team = StaffTeam::find($id);
            if (!$team) {
                self::setError('服务队伍不存在');
                return false;
            }

            Db::transaction(function () use ($team) {
                StaffTeamMember::where('team_id', (int)$team->id)->delete();
                $team->delete();
            });
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 修改状态（兼容单改 status 或单改 show_badge）
     */
    public static function changeStatus(array $params): bool
    {
        try {
            $team = StaffTeam::find((int)$params['id']);
            if (!$team) {
                self::setError('服务队伍不存在');
                return false;
            }

            $hasStatus = isset($params['status']) && $params['status'] !== '';
            $hasShowBadge = isset($params['show_badge'])
                && $params['show_badge'] !== ''
                && StaffTeamService::hasTeamBadgeColumns();
            if (!$hasStatus && !$hasShowBadge) {
                self::setError('请指定要更新的状态');
                return false;
            }

            if ($hasStatus) {
                $team->status = (int)$params['status'];
            }
            if ($hasShowBadge) {
                $team->show_badge = (int)$params['show_badge'];
            }
            $team->update_time = time();

            return $team->save();
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 队伍选项
     */
    public static function options(): array
    {
        $hasBadgeColumns = StaffTeamService::hasTeamBadgeColumns();

        return StaffTeam::with(['leader'])
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->order(['sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->map(static function (StaffTeam $team) use ($hasBadgeColumns): array {
                $shortName = $hasBadgeColumns ? trim((string)($team->short_name ?? '')) : '';
                $teamName = (string)$team->name;

                return [
                    'id' => (int)$team->id,
                    'name' => $teamName,
                    'short_name' => $shortName,
                    'display_name' => $shortName !== '' ? $shortName : $teamName,
                    'show_badge' => $hasBadgeColumns ? (int)($team->show_badge ?? 1) : 1,
                    'leader_staff_id' => (int)$team->leader_staff_id,
                    'leader_name' => $team->leader ? (string)$team->leader->name : '',
                ];
            })
            ->toArray();
    }

    /**
     * @notes 保存队伍及成员
     */
    protected static function saveTeam(int $id, array $params): void
    {
        Db::transaction(function () use ($id, $params) {
            $leaderStaffId = (int)$params['leader_staff_id'];
            $leader = Staff::where('id', $leaderStaffId)->whereNull('delete_time')->find();
            if (!$leader) {
                throw new \RuntimeException('队长服务人员不存在');
            }

            $memberIds = self::normalizeMemberIds($params['member_ids'] ?? []);
            if (in_array($leaderStaffId, $memberIds, true)) {
                $memberIds = array_values(array_filter($memberIds, static fn (int $memberId): bool => $memberId !== $leaderStaffId));
            }

            self::assertStaffExists($memberIds);
            StaffTeamService::assertStaffTeamExclusivity($leaderStaffId, $memberIds, $id);

            $team = $id > 0 ? StaffTeam::find($id) : new StaffTeam();
            if (!$team) {
                throw new \RuntimeException('服务队伍不存在');
            }

            $team->name = trim((string)$params['name']);
            $team->leader_staff_id = $leaderStaffId;
            $team->status = (int)($params['status'] ?? StaffTeam::STATUS_ENABLED);
            $team->sort = (int)($params['sort'] ?? 0);
            $team->remark = (string)($params['remark'] ?? '');
            if (StaffTeamService::hasTeamBadgeColumns()) {
                $team->short_name = trim((string)($params['short_name'] ?? ''));
                $team->show_badge = array_key_exists('show_badge', $params)
                    ? (int)$params['show_badge']
                    : ($id > 0 ? (int)($team->show_badge ?? 1) : 1);
            }
            $team->update_time = time();
            if ($id <= 0) {
                $team->create_time = time();
            }
            $team->save();

            self::syncMembers((int)$team->id, $memberIds, $leaderStaffId);
        });
    }

    /**
     * @notes 差量同步队伍成员（保留队长在工作台设置的启用/停用状态）
     */
    protected static function syncMembers(int $teamId, array $memberIds, int $leaderStaffId): void
    {
        $existingRows = StaffTeamMember::withTrashed()
            ->where('team_id', $teamId)
            ->select();

        $existingByStaffId = [];
        foreach ($existingRows as $row) {
            $staffId = (int)$row->staff_id;
            if (!isset($existingByStaffId[$staffId])) {
                $existingByStaffId[$staffId] = $row;
                continue;
            }
            if ($existingByStaffId[$staffId]->trashed() && !$row->trashed()) {
                $existingByStaffId[$staffId] = $row;
            }
        }

        $now = time();
        $targetStaffIds = [];
        foreach ($memberIds as $memberId) {
            $targetStaffIds[$memberId] = true;

            if (isset($existingByStaffId[$memberId])) {
                $row = $existingByStaffId[$memberId];
                if ($row->trashed()) {
                    $row->restore();
                    $row->status = StaffTeamMember::STATUS_ENABLED;
                }
                $row->update_time = $now;
                $row->save();
                continue;
            }

            $member = new StaffTeamMember();
            $member->team_id = $teamId;
            $member->staff_id = $memberId;
            $member->status = StaffTeamMember::STATUS_ENABLED;
            $member->create_time = $now;
            $member->update_time = $now;
            $member->save();
        }

        foreach ($existingByStaffId as $staffId => $row) {
            if ($row->trashed()) {
                continue;
            }
            if (!isset($targetStaffIds[$staffId]) || $staffId === $leaderStaffId) {
                $row->delete();
            }
        }
    }

    /**
     * @notes 归一化队员ID
     */
    protected static function normalizeMemberIds($memberIds): array
    {
        if (!is_array($memberIds)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $memberIds))));
    }

    /**
     * @notes 校验队员真实存在
     */
    protected static function assertStaffExists(array $memberIds): void
    {
        if (empty($memberIds)) {
            return;
        }

        $existsIds = Staff::whereIn('id', $memberIds)
            ->whereNull('delete_time')
            ->column('id');
        $existsIds = array_values(array_unique(array_map('intval', $existsIds)));
        $missingIds = array_values(array_diff($memberIds, $existsIds));
        if (!empty($missingIds)) {
            throw new \RuntimeException('队员服务人员不存在：#' . implode('、#', $missingIds));
        }
    }
}
