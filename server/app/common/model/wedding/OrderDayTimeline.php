<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 管家全天动态时间轴节点模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

/**
 * 管家全天动态时间轴与亲友角色切片节点模型
 * Class OrderDayTimeline
 * @package app\common\model\wedding
 */
class OrderDayTimeline extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_day_timeline';
    protected $deleteTime = 'delete_time';

    /** 时间轴可见角色：铁三角 + 亲友切片 */
    public const ROLES = ['mc', 'butler', 'director', 'parents', 'car_captain', 'bridesmaid', 'chief'];

    /** 节点归属方：双方共同 / 男方 / 女方 */
    public const PARTY_SIDES = ['both', 'groom', 'bride'];

    /** 相对婚期天数偏移下限（婚前一天） */
    public const DAY_OFFSET_MIN = -30;
    /** 相对婚期天数偏移上限（婚后一周） */
    public const DAY_OFFSET_MAX = 7;

    /**
     * @notes 输出对齐 WeddingDayTimelineNodeDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $partySide = (string)($row['party_side'] ?? 'both');

        return [
            'id' => (int)($row['id'] ?? 0),
            'workspace_id' => (int)($row['workspace_id'] ?? 0),
            'module_key' => (string)($row['module_key'] ?? ''),
            'day_offset' => (int)($row['day_offset'] ?? 0),
            'party_side' => in_array($partySide, self::PARTY_SIDES, true) ? $partySide : 'both',
            'base_time' => (string)($row['base_time'] ?? '08:00'),
            'delay_offset_min' => (int)($row['delay_offset_min'] ?? 0),
            'effective_time' => (string)($row['effective_time'] ?? '08:00'),
            'title' => (string)($row['title'] ?? ''),
            'location_name' => (string)($row['location_name'] ?? ''),
            'address' => (string)($row['address'] ?? ''),
            'latitude' => self::formatCoordinate($row['latitude'] ?? null),
            'longitude' => self::formatCoordinate($row['longitude'] ?? null),
            'visible_roles' => self::formatRoles($row['visible_roles_json'] ?? ($row['visible_roles'] ?? [])),
            'role_tips' => self::formatRoleTips($row['role_tips_json'] ?? ($row['role_tips'] ?? [])),
            'contacts' => self::formatContacts($row['contacts_json'] ?? ($row['contacts'] ?? [])),
            'is_done' => (int)($row['is_done'] ?? 0) === 1 ? 1 : 0,
            'done_time' => (int)($row['done_time'] ?? 0),
            'sort' => (int)($row['sort'] ?? 0),
        ];
    }

    /**
     * @notes 解码 JSON 数组字段
     * @param mixed $raw
     * @return array
     */
    public static function decodeArray($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * @notes 坐标：非空转 float，否则 null
     * @param mixed $value
     * @return float|null
     */
    private static function formatCoordinate($value): ?float
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        return (float)$value;
    }

    /**
     * @notes 可见角色白名单过滤
     */
    private static function formatRoles($raw): array
    {
        $roles = [];
        foreach (self::decodeArray($raw) as $role) {
            $value = trim((string)$role);
            if ($value !== '' && in_array($value, self::ROLES, true) && !in_array($value, $roles, true)) {
                $roles[] = $value;
            }
        }
        return $roles;
    }

    /**
     * @notes 分角色提示：仅保留白名单角色文案
     */
    private static function formatRoleTips($raw): array
    {
        $tips = [];
        foreach (self::decodeArray($raw) as $role => $tip) {
            $role = trim((string)$role);
            $tip = trim((string)$tip);
            if ($role === '' || $tip === '' || !in_array($role, self::ROLES, true)) {
                continue;
            }
            $tips[$role] = $tip;
        }
        return $tips;
    }

    /**
     * @notes 联系人清单
     */
    private static function formatContacts($raw): array
    {
        $contacts = [];
        foreach (self::decodeArray($raw) as $contact) {
            if (!is_array($contact)) {
                continue;
            }
            $name = trim((string)($contact['name'] ?? ''));
            $mobile = trim((string)($contact['mobile'] ?? ''));
            if ($name === '' && $mobile === '') {
                continue;
            }
            $role = trim((string)($contact['role'] ?? ''));
            $contacts[] = [
                'name' => $name,
                'mobile' => $mobile,
                'role' => in_array($role, self::ROLES, true) ? $role : '',
            ];
        }
        return $contacts;
    }
}
