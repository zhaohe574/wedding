<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 管家全天模块与婚品致辞母版模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

/**
 * 管家全天模块与婚品致辞母版模型
 * Class StaffDayPlanTpl
 * @package app\common\model\wedding
 */
class StaffDayPlanTpl extends BaseModel
{
    use SoftDelete;

    protected $name = 'staff_day_plan_tpl';
    protected $deleteTime = 'delete_time';

    public const OWNER_PLATFORM = 'platform';
    public const OWNER_STAFF = 'staff';

    public const TYPE_TIMELINE_MODULE = 'timeline_module';
    public const TYPE_MATERIAL_PACK = 'material_pack';
    public const TYPE_SPEECH_SAMPLE = 'speech_sample';

    public const TYPES = [
        self::TYPE_TIMELINE_MODULE => '全天时间模块',
        self::TYPE_MATERIAL_PACK => '备婚物资包',
        self::TYPE_SPEECH_SAMPLE => '致辞范本',
    ];

    public const MODULE_KEYS = [
        'pickup_home' => '接亲出发与回家',
        'first_look' => '初见 / First Look',
        'tea_ceremony' => '敬茶改口',
        'rehearsal' => '仪式彩排',
        'banquet' => '婚宴开席',
        'custom' => '自定义模块',
    ];

    /**
     * @notes 输出对齐 WeddingDayPlanTplDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'owner_type' => (string)($row['owner_type'] ?? self::OWNER_STAFF),
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'tpl_type' => (string)($row['tpl_type'] ?? self::TYPE_TIMELINE_MODULE),
            'module_key' => (string)($row['module_key'] ?? ''),
            'tpl_name' => (string)($row['tpl_name'] ?? ''),
            'content' => self::decodeContent($row['content_json'] ?? ($row['content'] ?? [])),
            'sort' => (int)($row['sort'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
        ];
    }

    /**
     * @notes 解码母版内容（数组或对象）
     * @param mixed $raw
     * @return mixed
     */
    public static function decodeContent($raw)
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return $decoded === null ? [] : $decoded;
        }
        return [];
    }

    /**
     * @notes 获取母版类型下拉选项
     */
    public static function getTypeOptions(): array
    {
        $options = [];
        foreach (self::TYPES as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }

    /**
     * @notes 获取管家模块键下拉选项
     */
    public static function getModuleKeyOptions(): array
    {
        $options = [];
        foreach (self::MODULE_KEYS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }
}
