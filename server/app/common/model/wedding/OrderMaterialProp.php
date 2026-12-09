<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 备婚物资与现场贵重道具模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

/**
 * 备婚物资核对与现场贵重道具点收归还模型
 * Class OrderMaterialProp
 * @package app\common\model\wedding
 */
class OrderMaterialProp extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_material_prop';
    protected $deleteTime = 'delete_time';

    // 备婚物资准备状态
    public const PREPARE_TODO = 'todo';
    public const PREPARE_READY = 'ready';

    // 贵重道具交接状态
    public const HANDOVER_WITH_KEEPER = 'with_keeper';
    public const HANDOVER_DIRECTOR_RECEIVED = 'director_received';
    public const HANDOVER_RETURNED = 'returned';

    /**
     * @notes 输出对齐 WeddingMaterialPropDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'workspace_id' => (int)($row['workspace_id'] ?? 0),
            'category' => (string)($row['category'] ?? 'ceremony'),
            'item_name' => (string)($row['item_name'] ?? ''),
            'quantity_text' => (string)($row['quantity_text'] ?? ''),
            'source_party' => (string)($row['source_party'] ?? 'couple'),
            'is_critical_prop' => (int)($row['is_critical_prop'] ?? 0) === 1 ? 1 : 0,
            'prepare_status' => (string)($row['prepare_status'] ?? self::PREPARE_TODO),
            'keeper_name' => (string)($row['keeper_name'] ?? ''),
            'keeper_mobile' => (string)($row['keeper_mobile'] ?? ''),
            'handover_status' => (string)($row['handover_status'] ?? self::HANDOVER_WITH_KEEPER),
            'received_by_staff_id' => (int)($row['received_by_staff_id'] ?? 0),
            'received_at' => (int)($row['received_at'] ?? 0),
            'returned_to_name' => (string)($row['returned_to_name'] ?? ''),
            'returned_at' => (int)($row['returned_at'] ?? 0),
            'remark' => (string)($row['remark'] ?? ''),
            'sort' => (int)($row['sort'] ?? 0),
        ];
    }
}
