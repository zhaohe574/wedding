<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 整场仪式组合母版模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

/**
 * 整场仪式组合母版模型
 * Class StaffCeremonyFlowTpl
 * @package app\common\model\wedding
 */
class StaffCeremonyFlowTpl extends BaseModel
{
    use SoftDelete;

    protected $name = 'staff_ceremony_flow_tpl';
    protected $deleteTime = 'delete_time';

    public const OWNER_PLATFORM = 'platform';
    public const OWNER_STAFF = 'staff';

    /**
     * @notes 输出对齐 WeddingCeremonyFlowTplDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $actsSchema = StaffMusicTrack::decodeArray($row['acts_schema_json'] ?? ($row['acts_schema'] ?? []));

        return [
            'id' => (int)($row['id'] ?? 0),
            'owner_type' => (string)($row['owner_type'] ?? self::OWNER_STAFF),
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'tpl_name' => (string)($row['tpl_name'] ?? ''),
            'style_tag' => (string)($row['style_tag'] ?? ''),
            'acts_schema' => $actsSchema,
            'is_default' => (int)($row['is_default'] ?? 0),
            'sort' => (int)($row['sort'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
        ];
    }
}
