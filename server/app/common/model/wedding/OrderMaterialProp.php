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

    // 筹备归属方：双方共同 / 男方 / 女方
    public const OWNER_SIDES = ['both', 'groom', 'bride'];

    // 携带时机：婚前送酒店 / 当天随身带
    public const BRING_STAGES = ['pre_hotel', 'wedding_day'];

    // 物资分类中文映射（兼容历史英文键）
    public const CATEGORY_LABELS = [
        'ceremony' => '仪式道具',
        'banquet' => '婚宴用品',
        'tea_ceremony' => '敬茶用品',
        'pickup_home' => '接亲用品',
        'first_look' => '初见用品',
        'rehearsal' => '彩排用品',
        'reception' => '迎宾签到',
        'bride_prep' => '新娘筹备',
        'custom' => '新人自备',
        'other' => '其他',
    ];

    /**
     * @notes 分类统一中文化：英文历史键映射为中文，未知值原样返回
     * @param mixed $raw
     * @param string $default
     * @return string
     */
    public static function normalizeCategory($raw, string $default = '仪式道具'): string
    {
        $val = trim((string)$raw);
        if ($val === '') {
            return $default;
        }
        $key = strtolower($val);
        return self::CATEGORY_LABELS[$key] ?? $val;
    }

    /**
     * @notes 输出对齐 WeddingMaterialPropDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $ownerSide = (string)($row['owner_side'] ?? 'both');
        $bringStage = (string)($row['bring_stage'] ?? 'wedding_day');

        return [
            'id' => (int)($row['id'] ?? 0),
            'workspace_id' => (int)($row['workspace_id'] ?? 0),
            'category' => self::normalizeCategory($row['category'] ?? '', '仪式道具'),
            'item_name' => (string)($row['item_name'] ?? ''),
            'quantity_text' => (string)($row['quantity_text'] ?? ''),
            'source_party' => (string)($row['source_party'] ?? 'couple'),
            'owner_side' => in_array($ownerSide, self::OWNER_SIDES, true) ? $ownerSide : 'both',
            'bring_stage' => in_array($bringStage, self::BRING_STAGES, true) ? $bringStage : 'wedding_day',
            'timeline_node_id' => (int)($row['timeline_node_id'] ?? 0),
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
