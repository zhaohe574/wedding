<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务队伍通用服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\schedule\Schedule;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffTeam;
use app\common\model\staff\StaffTeamMember;
use think\facade\Db;

/**
 * 服务队伍通用服务
 */
class StaffTeamService
{
    /**
     * la_staff_team 是否已具备团队标签列
     */
    protected static ?bool $teamBadgeColumnsReady = null;

    /**
     * @notes la_staff_team 是否已具备 short_name / show_badge 列
     */
    public static function hasTeamBadgeColumns(): bool
    {
        if (self::$teamBadgeColumnsReady !== null) {
            return self::$teamBadgeColumnsReady;
        }

        try {
            $table = (new StaffTeam())->getTable();
            $columns = [];
            foreach (Db::query("SHOW COLUMNS FROM `{$table}`") as $column) {
                $columns[] = (string)($column['Field'] ?? '');
            }
            self::$teamBadgeColumnsReady = in_array('short_name', $columns, true)
                && in_array('show_badge', $columns, true);
        } catch (\Throwable $e) {
            self::$teamBadgeColumnsReady = false;
        }

        return self::$teamBadgeColumnsReady;
    }

    /**
     * @notes 获取服务人员当前有效队伍（队长优先）
     */
    public static function getActiveTeamByStaffId(int $staffId): array
    {
        if ($staffId <= 0) {
            return [];
        }

        $leaderTeam = self::getLeaderTeam($staffId);
        if (!empty($leaderTeam)) {
            return $leaderTeam;
        }

        $hasBadgeColumns = self::hasTeamBadgeColumns();
        $field = 'm.id as member_id, t.id as team_id, t.name as team_name, t.leader_staff_id';
        if ($hasBadgeColumns) {
            $field .= ', t.short_name, t.show_badge';
        }

        $member = StaffTeamMember::alias('m')
            ->leftJoin((new StaffTeam())->getTable() . ' t', 't.id = m.team_id')
            ->where('m.staff_id', $staffId)
            ->where('m.status', StaffTeamMember::STATUS_ENABLED)
            ->where('t.status', StaffTeam::STATUS_ENABLED)
            ->whereNull('m.delete_time')
            ->whereNull('t.delete_time')
            ->field($field)
            ->order('m.id', 'desc')
            ->find();
        if (!$member) {
            return [];
        }

        $row = $member->getData();
        $shortName = $hasBadgeColumns ? trim((string)($row['short_name'] ?? '')) : '';
        $teamName = (string)($row['team_name'] ?? '');

        return [
            'team_id' => (int)$row['team_id'],
            'team_name' => $teamName,
            'short_name' => $shortName,
            'display_name' => $shortName !== '' ? $shortName : $teamName,
            'show_badge' => $hasBadgeColumns ? (int)($row['show_badge'] ?? 1) : 1,
            'leader_staff_id' => (int)$row['leader_staff_id'],
            'member_id' => (int)$row['member_id'],
            'role' => 'member',
        ];
    }

    /**
     * @notes 获取队长当前有效队伍
     */
    public static function getLeaderTeam(int $leaderStaffId): array
    {
        if ($leaderStaffId <= 0) {
            return [];
        }

        $team = StaffTeam::where('leader_staff_id', $leaderStaffId)
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->find();
        if (!$team) {
            return [];
        }

        $row = $team->getData();
        $teamName = (string)($row['name'] ?? '');
        $shortName = self::hasTeamBadgeColumns() ? trim((string)($row['short_name'] ?? '')) : '';

        return [
            'team_id' => (int)$row['id'],
            'team_name' => $teamName,
            'short_name' => $shortName,
            'display_name' => $shortName !== '' ? $shortName : $teamName,
            'show_badge' => self::hasTeamBadgeColumns() ? (int)($row['show_badge'] ?? 1) : 1,
            'leader_staff_id' => (int)$row['leader_staff_id'],
            'role' => 'leader',
        ];
    }

    /**
     * @notes 当前服务人员是否有效队长
     */
    public static function isLeader(int $staffId): bool
    {
        return !empty(self::getLeaderTeam($staffId));
    }

    /**
     * @notes 获取队长可管理队员ID
     */
    public static function getLeaderMemberStaffIds(int $leaderStaffId, bool $includeSelf = false): array
    {
        $team = self::getLeaderTeam($leaderStaffId);
        if (empty($team['team_id'])) {
            return $includeSelf && $leaderStaffId > 0 ? [$leaderStaffId] : [];
        }

        $ids = StaffTeamMember::where('team_id', (int)$team['team_id'])
            ->where('status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->column('staff_id');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if (!$includeSelf) {
            return array_values(array_filter($ids, static fn (int $id): bool => $id !== $leaderStaffId));
        }

        $ids[] = $leaderStaffId;
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @notes 获取服务人员角色在后台可管理的人员范围
     */
    public static function getManageStaffIdsByStaffId(int $staffId, bool $includeSelf = true): array
    {
        if ($staffId <= 0) {
            return [];
        }

        if (!self::isLeader($staffId)) {
            return $includeSelf ? [$staffId] : [];
        }

        return self::getLeaderMemberStaffIds($staffId, $includeSelf);
    }

    /**
     * @notes 判断队长是否可管理目标人员
     */
    public static function isLeaderOfStaff(int $leaderStaffId, int $targetStaffId): bool
    {
        if ($leaderStaffId <= 0 || $targetStaffId <= 0) {
            return false;
        }

        return in_array($targetStaffId, self::getLeaderMemberStaffIds($leaderStaffId, false), true);
    }

    /**
     * @notes 批量获取人员的团队徽章信息（队长优先于队员）
     */
    public static function getTeamBadgeMapByStaffIds(array $staffIds, bool $respectShowBadge = true): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (empty($staffIds)) {
            return [];
        }

        $hasBadgeColumns = self::hasTeamBadgeColumns();
        $map = [];

        $teamField = 'id, name, leader_staff_id';
        if ($hasBadgeColumns) {
            $teamField .= ', short_name, show_badge';
        }

        $leaderTeams = Db::name('staff_team')
            ->whereIn('leader_staff_id', $staffIds)
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->field($teamField)
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();
        foreach ($leaderTeams as $team) {
            $staffId = (int)($team['leader_staff_id'] ?? 0);
            if ($staffId <= 0 || isset($map[$staffId])) {
                continue;
            }
            $badge = self::buildTeamBadge($team, 'leader', $respectShowBadge);
            if ($badge !== null) {
                $map[$staffId] = $badge;
            }
        }

        $memberField = 'm.staff_id, t.id as team_id, t.name as team_name, t.leader_staff_id';
        if ($hasBadgeColumns) {
            $memberField .= ', t.short_name, t.show_badge';
        }
        $memberTeams = Db::name('staff_team_member')
            ->alias('m')
            ->join((new StaffTeam())->getTable() . ' t', 't.id = m.team_id')
            ->whereIn('m.staff_id', $staffIds)
            ->where('m.status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('m.delete_time')
            ->where('t.status', StaffTeam::STATUS_ENABLED)
            ->whereNull('t.delete_time')
            ->field($memberField)
            ->order('t.sort', 'desc')
            ->order('t.id', 'desc')
            ->select()
            ->toArray();
        foreach ($memberTeams as $member) {
            $staffId = (int)($member['staff_id'] ?? 0);
            if ($staffId <= 0 || isset($map[$staffId])) {
                continue;
            }
            $badge = self::buildTeamBadge([
                'id' => $member['team_id'] ?? 0,
                'name' => $member['team_name'] ?? '',
                'leader_staff_id' => $member['leader_staff_id'] ?? 0,
                'short_name' => $member['short_name'] ?? '',
                'show_badge' => $member['show_badge'] ?? 1,
            ], 'member', $respectShowBadge);
            if ($badge !== null) {
                $map[$staffId] = $badge;
            }
        }

        return $map;
    }

    /**
     * @notes 构造团队徽章输出结构
     */
    protected static function buildTeamBadge(array $team, string $role, bool $respectShowBadge): ?array
    {
        $teamName = (string)($team['name'] ?? '');
        $shortName = trim((string)($team['short_name'] ?? ''));
        $showBadge = (int)($team['show_badge'] ?? 1);
        if ($respectShowBadge && $showBadge === 0) {
            return null;
        }

        $displayName = $shortName !== '' ? $shortName : $teamName;
        $roleLabel = $role === 'leader' ? '队长' : '队员';

        return [
            'team_id' => (int)($team['id'] ?? 0),
            'team_name' => $teamName,
            'short_name' => $shortName,
            'display_name' => $displayName,
            'role' => $role,
            'role_label' => $roleLabel,
            'label' => $displayName . ' · ' . $roleLabel,
            'show_badge' => $showBadge,
        ];
    }

    /**
     * @notes 一人一队全局互斥断言
     */
    public static function assertStaffTeamExclusivity(int $leaderStaffId, array $memberIds, int $excludeTeamId = 0): void
    {
        $memberIds = array_values(array_unique(array_filter(
            array_map('intval', $memberIds),
            static fn (int $id): bool => $id > 0 && $id !== $leaderStaffId
        )));

        if ($leaderStaffId > 0) {
            $leaderTeamQuery = StaffTeam::where('leader_staff_id', $leaderStaffId)
                ->where('status', StaffTeam::STATUS_ENABLED)
                ->whereNull('delete_time');
            if ($excludeTeamId > 0) {
                $leaderTeamQuery->where('id', '<>', $excludeTeamId);
            }
            $leaderTeam = $leaderTeamQuery->order('id', 'desc')->find();
            if ($leaderTeam) {
                throw new \RuntimeException(sprintf(
                    '人员「%s」已是团队「%s」的队长，一人只能加入一个团队',
                    self::resolveStaffName($leaderStaffId),
                    (string)$leaderTeam->name
                ));
            }

            $memberTeamName = self::findMemberTeamName($leaderStaffId, $excludeTeamId);
            if ($memberTeamName !== '') {
                throw new \RuntimeException(sprintf(
                    '人员「%s」已在团队「%s」中，一人只能加入一个团队',
                    self::resolveStaffName($leaderStaffId),
                    $memberTeamName
                ));
            }
        }

        if (empty($memberIds)) {
            return;
        }

        $leaderTeamQuery = StaffTeam::whereIn('leader_staff_id', $memberIds)
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->field('id, name, leader_staff_id');
        if ($excludeTeamId > 0) {
            $leaderTeamQuery->where('id', '<>', $excludeTeamId);
        }
        $leaderTeams = $leaderTeamQuery->order('id', 'desc')->select()->toArray();
        $leaderOccupied = [];
        foreach ($leaderTeams as $team) {
            $staffId = (int)($team['leader_staff_id'] ?? 0);
            if ($staffId > 0 && !isset($leaderOccupied[$staffId])) {
                $leaderOccupied[$staffId] = (string)($team['name'] ?? '');
            }
        }

        $memberQuery = Db::name('staff_team_member')
            ->alias('m')
            ->join((new StaffTeam())->getTable() . ' t', 't.id = m.team_id')
            ->whereIn('m.staff_id', $memberIds)
            ->where('m.status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('m.delete_time')
            ->where('t.status', StaffTeam::STATUS_ENABLED)
            ->whereNull('t.delete_time')
            ->field('m.staff_id, t.name');
        if ($excludeTeamId > 0) {
            $memberQuery->where('t.id', '<>', $excludeTeamId);
        }
        $memberRows = $memberQuery->order('m.id', 'desc')->select()->toArray();
        $memberOccupied = [];
        foreach ($memberRows as $row) {
            $staffId = (int)($row['staff_id'] ?? 0);
            if ($staffId > 0 && !isset($memberOccupied[$staffId])) {
                $memberOccupied[$staffId] = (string)($row['name'] ?? '');
            }
        }

        foreach ($memberIds as $staffId) {
            if (isset($leaderOccupied[$staffId])) {
                throw new \RuntimeException(sprintf(
                    '人员「%s」已是团队「%s」的队长，一人只能加入一个团队',
                    self::resolveStaffName($staffId),
                    $leaderOccupied[$staffId]
                ));
            }
            if (isset($memberOccupied[$staffId])) {
                throw new \RuntimeException(sprintf(
                    '人员「%s」已在团队「%s」中，一人只能加入一个团队',
                    self::resolveStaffName($staffId),
                    $memberOccupied[$staffId]
                ));
            }
        }
    }

    /**
     * @notes 获取人员已加入的团队名称
     */
    protected static function findMemberTeamName(int $staffId, int $excludeTeamId = 0): string
    {
        if ($staffId <= 0) {
            return '';
        }

        $query = Db::name('staff_team_member')
            ->alias('m')
            ->join((new StaffTeam())->getTable() . ' t', 't.id = m.team_id')
            ->where('m.staff_id', $staffId)
            ->where('m.status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('m.delete_time')
            ->where('t.status', StaffTeam::STATUS_ENABLED)
            ->whereNull('t.delete_time');
        if ($excludeTeamId > 0) {
            $query->where('t.id', '<>', $excludeTeamId);
        }

        $row = $query->field('t.name')->order('m.id', 'desc')->find();
        return (string)($row['name'] ?? '');
    }

    /**
     * @notes 获取人员展示名（用于异常提示）
     */
    protected static function resolveStaffName(int $staffId): string
    {
        $name = (string)(Staff::where('id', $staffId)->value('name') ?? '');
        return $name !== '' ? $name : 'ID ' . $staffId;
    }

    /**
     * @notes 获取团队占用映射，供后台团队选择器标注
     */
    public static function getTeamOccupancyMap(int $excludeTeamId = 0): array
    {
        $teamQuery = Db::name('staff_team')
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->field('id, name, leader_staff_id');
        if ($excludeTeamId > 0) {
            $teamQuery->where('id', '<>', $excludeTeamId);
        }
        $teams = $teamQuery->order('sort', 'desc')->order('id', 'desc')->select()->toArray();

        $map = [];
        $teamIds = [];
        foreach ($teams as $team) {
            $teamId = (int)($team['id'] ?? 0);
            if ($teamId <= 0) {
                continue;
            }
            $teamIds[] = $teamId;
            $leaderStaffId = (int)($team['leader_staff_id'] ?? 0);
            if ($leaderStaffId > 0) {
                $map[$leaderStaffId] = [
                    'team_id' => $teamId,
                    'team_name' => (string)($team['name'] ?? ''),
                    'role' => 'leader',
                    'role_label' => '队长',
                ];
            }
        }

        if (empty($teamIds)) {
            return $map;
        }

        $memberRows = Db::name('staff_team_member')
            ->whereIn('team_id', $teamIds)
            ->where('status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->field('staff_id, team_id')
            ->order('id', 'desc')
            ->select()
            ->toArray();
        $teamNameMap = [];
        foreach ($teams as $team) {
            $teamNameMap[(int)($team['id'] ?? 0)] = (string)($team['name'] ?? '');
        }
        foreach ($memberRows as $row) {
            $staffId = (int)($row['staff_id'] ?? 0);
            $teamId = (int)($row['team_id'] ?? 0);
            if ($staffId <= 0 || $teamId <= 0 || isset($map[$staffId])) {
                continue;
            }
            $map[$staffId] = [
                'team_id' => $teamId,
                'team_name' => $teamNameMap[$teamId] ?? '',
                'role' => 'member',
                'role_label' => '队员',
            ];
        }

        return $map;
    }

    /**
     * @notes 按团队名称/简称搜索人员ID
     */
    public static function findStaffIdsByTeamKeyword(string $keyword): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $hasBadgeColumns = self::hasTeamBadgeColumns();
        $query = StaffTeam::where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time');
        if ($hasBadgeColumns) {
            $query->where('show_badge', 1);
        }
        $query->where(function ($subQuery) use ($keyword, $hasBadgeColumns): void {
            $subQuery->where('name', 'like', '%' . $keyword . '%');
            if ($hasBadgeColumns) {
                $subQuery->whereOr('short_name', 'like', '%' . $keyword . '%');
            }
        });

        $teams = $query->field('id, leader_staff_id')->select()->toArray();
        if (empty($teams)) {
            return [];
        }

        $teamIds = [];
        $staffIds = [];
        foreach ($teams as $team) {
            $teamId = (int)($team['id'] ?? 0);
            if ($teamId > 0) {
                $teamIds[] = $teamId;
            }
            $leaderStaffId = (int)($team['leader_staff_id'] ?? 0);
            if ($leaderStaffId > 0) {
                $staffIds[] = $leaderStaffId;
            }
        }

        if (!empty($teamIds)) {
            $memberIds = StaffTeamMember::whereIn('team_id', $teamIds)
                ->where('status', StaffTeamMember::STATUS_ENABLED)
                ->whereNull('delete_time')
                ->column('staff_id');
            foreach ($memberIds as $memberId) {
                $staffIds[] = (int)$memberId;
            }
        }

        return array_values(array_unique(array_filter($staffIds)));
    }

    /**
     * @notes C 端公开同队阵容
     */
    public static function getPublicTeamRoster(int $teamId, string $date = '', array $regionContext = [], int $userId = 0): ?array
    {
        if ($teamId <= 0) {
            return null;
        }

        $hasBadgeColumns = self::hasTeamBadgeColumns();
        $teamQuery = StaffTeam::where('id', $teamId)
            ->where('status', StaffTeam::STATUS_ENABLED)
            ->whereNull('delete_time');
        if ($hasBadgeColumns) {
            $teamQuery->where('show_badge', 1);
        }
        $team = $teamQuery->find();
        if (!$team) {
            return null;
        }

        $teamData = $team->getData();
        $teamName = (string)($teamData['name'] ?? '');
        $shortName = $hasBadgeColumns ? trim((string)($teamData['short_name'] ?? '')) : '';
        $displayName = $shortName !== '' ? $shortName : $teamName;
        $leaderStaffId = (int)($teamData['leader_staff_id'] ?? 0);

        $memberIds = StaffTeamMember::where('team_id', $teamId)
            ->where('status', StaffTeamMember::STATUS_ENABLED)
            ->whereNull('delete_time')
            ->column('staff_id');
        $memberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds))));

        $allIds = $memberIds;
        if ($leaderStaffId > 0) {
            $allIds[] = $leaderStaffId;
        }
        $allIds = array_values(array_unique(array_filter($allIds)));

        $members = [];
        if (!empty($allIds)) {
            $members = Staff::field('id, sn, name, avatar, category_id, rating, order_count, review_count, experience_years, list_intro, is_recommend, sort')
                ->whereIn('id', $allIds)
                ->where('status', Staff::STATUS_ENABLE)
                ->where('audit_status', Staff::AUDIT_PASS)
                ->whereNull('delete_time')
                ->append(['category_name'])
                ->select()
                ->toArray();
        }

        usort($members, static function (array $a, array $b) use ($leaderStaffId): int {
            $aLeader = (int)($a['id'] ?? 0) === $leaderStaffId;
            $bLeader = (int)($b['id'] ?? 0) === $leaderStaffId;
            if ($aLeader !== $bLeader) {
                return $aLeader ? -1 : 1;
            }

            $aRecommend = (int)($a['is_recommend'] ?? 0);
            $bRecommend = (int)($b['is_recommend'] ?? 0);
            if ($aRecommend !== $bRecommend) {
                return $bRecommend <=> $aRecommend;
            }

            $aSort = (int)($a['sort'] ?? 0);
            $bSort = (int)($b['sort'] ?? 0);
            if ($aSort !== $bSort) {
                return $bSort <=> $aSort;
            }

            return (int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0);
        });

        if (!empty($members)) {
            Staff::injectServiceStats($members);
            StaffPriceService::injectDisplayPrice($members, 'id', $regionContext);
            StaffBadgeService::injectBadgesAndTeam($members, 'id', true);
        }

        $date = trim($date);
        if ($date !== '') {
            foreach ($members as &$member) {
                [$available, $message] = Schedule::checkAvailabilityForUserWithReason((int)$member['id'], $date, $userId, 0);
                $member['schedule_available'] = (bool)$available;
                $member['schedule_message'] = (string)$message;
            }
            unset($member);
        } else {
            foreach ($members as &$member) {
                $member['schedule_available'] = true;
                $member['schedule_message'] = '';
            }
            unset($member);
        }

        foreach ($members as &$member) {
            $isLeader = (int)$member['id'] === $leaderStaffId;
            $member['is_leader'] = $isLeader ? 1 : 0;
            $member['team_role'] = $isLeader ? 'leader' : 'member';
            unset($member['sort']);
        }
        unset($member);

        return [
            'team' => [
                'id' => (int)$teamId,
                'name' => $teamName,
                'short_name' => $shortName,
                'display_name' => $displayName,
                'remark' => (string)($teamData['remark'] ?? ''),
                'leader_staff_id' => $leaderStaffId,
                'member_count' => count($members),
            ],
            'members' => $members,
        ];
    }
}
