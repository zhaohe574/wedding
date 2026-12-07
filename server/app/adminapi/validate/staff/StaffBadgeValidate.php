<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 官方头衔标签验证器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\validate\staff;

use app\common\model\staff\StaffBadge;
use app\common\validate\BaseValidate;

/**
 * 官方头衔标签验证器
 */
class StaffBadgeValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|integer|gt:0',
        'name' => 'require|max:32',
        'style_key' => 'require|max:32|checkStyleKey',
        'icon_key' => 'max:32|checkIconKey',
        'category_id' => 'integer|egt:0',
        'is_filterable' => 'in:0,1',
        'sort' => 'integer|between:0,9999',
        'status' => 'in:0,1',
        'remark' => 'max:120',
    ];

    protected $message = [
        'id.require' => '请选择官方头衔标签',
        'id.integer' => '官方头衔标签参数错误',
        'id.gt' => '官方头衔标签参数错误',
        'name.require' => '请输入头衔标签名称',
        'name.max' => '头衔标签名称最多32个字符',
        'style_key.require' => '请选择头衔视觉风格',
        'style_key.max' => '头衔视觉风格参数错误',
        'icon_key.max' => '头衔图标参数错误',
        'category_id.integer' => '适用服务分类参数错误',
        'category_id.egt' => '适用服务分类参数错误',
        'is_filterable.in' => '筛选露出状态值错误',
        'sort.integer' => '排序必须是整数',
        'sort.between' => '排序必须在0-9999之间',
        'status.in' => '状态值错误',
        'remark.max' => '内部说明最多120个字符',
    ];

    protected $scene = [
        'detail' => ['id'],
        'add' => ['name', 'style_key', 'icon_key', 'category_id', 'is_filterable', 'sort', 'status', 'remark'],
        'edit' => ['id', 'name', 'style_key', 'icon_key', 'category_id', 'is_filterable', 'sort', 'status', 'remark'],
        'delete' => ['id'],
        'status' => ['id', 'status'],
    ];

    /**
     * @notes 校验视觉风格编码是否为内置预设
     */
    protected function checkStyleKey($value, $rule, $data)
    {
        return StaffBadge::isValidStyleKey((string)$value) ? true : '请选择有效的头衔视觉风格';
    }

    /**
     * @notes 校验图标编码是否为内置预设
     */
    protected function checkIconKey($value, $rule, $data)
    {
        return StaffBadge::isValidIconKey((string)$value) ? true : '请选择有效的头衔图标';
    }
}
