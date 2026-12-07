<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 服务人员官方头衔标签模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\staff;

use app\common\model\BaseModel;
use app\common\model\service\ServiceCategory;
use think\model\concern\SoftDelete;

/**
 * 服务人员官方头衔标签模型
 * Class StaffBadge
 * @package app\common\model\staff
 */
class StaffBadge extends BaseModel
{
    use SoftDelete;

    protected $name = 'staff_badge';
    protected $deleteTime = 'delete_time';

    public const STATUS_DISABLE = 0;
    public const STATUS_ENABLE = 1;

    public const DEFAULT_STYLE_KEY = 'obsidian_gold';

    /**
     * 内置视觉风格预设
     */
    public const STYLE_PRESETS = [
        'obsidian_gold' => [
            'key' => 'obsidian_gold',
            'label' => '黑金主理',
            'desc' => '玄黑底衬鎏金描边，主理人身份的最强背书',
        ],
        'champagne_filled' => [
            'key' => 'champagne_filled',
            'label' => '香槟实心',
            'desc' => '香槟金实心底，旗舰级识别度',
        ],
        'champagne_outline' => [
            'key' => 'champagne_outline',
            'label' => '暖金描边',
            'desc' => '暖金细描边，克制耐看',
        ],
        'jade_seal' => [
            'key' => 'jade_seal',
            'label' => '松石青印',
            'desc' => '松石青印章质感，官方认证气质',
        ],
        'cinnabar_warm' => [
            'key' => 'cinnabar_warm',
            'label' => '朱砂暖绯',
            'desc' => '朱砂暖色，突出热度与口碑',
        ],
        'ivory_minimal' => [
            'key' => 'ivory_minimal',
            'label' => '素雅暖灰',
            'desc' => '暖灰素色，低调不抢主视觉',
        ],
    ];

    /**
     * 内置图标预设
     */
    public const ICON_PRESETS = [
        '' => [
            'key' => '',
            'label' => '无图标',
        ],
        'crown' => [
            'key' => 'crown',
            'label' => '皇冠',
        ],
        'star' => [
            'key' => 'star',
            'label' => '星章',
        ],
        'medal' => [
            'key' => 'medal',
            'label' => '勋章',
        ],
        'shield' => [
            'key' => 'shield',
            'label' => '严选盾',
        ],
        'fire' => [
            'key' => 'fire',
            'label' => '热度',
        ],
        'sparkles' => [
            'key' => 'sparkles',
            'label' => '星芒',
        ],
    ];

    /**
     * @notes 适用服务分类
     */
    public function category()
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id', 'id');
    }

    /**
     * @notes 官方头衔视觉风格选项
     */
    public static function getStyleOptions(): array
    {
        return array_values(self::STYLE_PRESETS);
    }

    /**
     * @notes 官方头衔图标选项
     */
    public static function getIconOptions(): array
    {
        return array_values(self::ICON_PRESETS);
    }

    /**
     * @notes 是否为有效视觉风格编码
     */
    public static function isValidStyleKey(string $key): bool
    {
        return isset(self::STYLE_PRESETS[$key]);
    }

    /**
     * @notes 是否为有效图标编码
     */
    public static function isValidIconKey(string $key): bool
    {
        return isset(self::ICON_PRESETS[$key]);
    }

    /**
     * @notes 获取视觉风格名称
     */
    public static function getStyleLabel(string $key): string
    {
        return (string)(self::STYLE_PRESETS[$key]['label'] ?? '');
    }

    /**
     * @notes 获取图标名称
     */
    public static function getIconLabel(string $key): string
    {
        return (string)(self::ICON_PRESETS[$key]['label'] ?? '');
    }
}
