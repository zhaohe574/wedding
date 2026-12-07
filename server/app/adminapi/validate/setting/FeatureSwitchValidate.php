<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 功能开关验证
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\validate\setting;

use app\common\service\UserRiskControlService;
use app\common\validate\BaseValidate;

/**
 * 功能开关验证
 * Class FeatureSwitchValidate
 * @package app\adminapi\validate\setting
 */
class FeatureSwitchValidate extends BaseValidate
{
    protected $rule = [
        // 按字段子集局部保存：字段均非 require —— 未传入时跳过校验，传入时仍严格按类型与范围校验
        'staff_center' => 'in:0,1',
        // 写能力灰度开关：非 require —— 旧版后台前端不传时不校验，兼容后端先行上线
        'staff_center_write' => 'in:0,1',
        'staff_admin' => 'in:0,1',
        'staff_tag_review_enabled' => 'in:0,1',
        'comment_review_enabled' => 'in:0,1',
        'wechat_text_check_enabled' => 'in:0,1',
        'wechat_text_check_profile_prob' => 'integer|egt:0|elt:100',
        'wechat_text_check_comment_prob' => 'integer|egt:0|elt:100',
        'wechat_text_check_review_as_hit' => 'in:0,1',
        'risk_rank_permissions' => 'array|checkRiskRankPermissions',
        'mini_program_review_mode' => 'in:0,1',
        'admin_dashboard' => 'in:0,1',
        'order_complete_by_user' => 'in:0,1',
        'order_complete_by_staff' => 'in:0,1',
        'enable_deposit_mode' => 'in:0,1',
        'deposit_type' => 'requireIf:enable_deposit_mode,1|in:fixed,ratio',
        'deposit_value' => 'requireIf:enable_deposit_mode,1|float|gt:0|checkDepositValue',
        'deposit_remark' => 'max:255',
        'deposit_rounding_enabled' => 'in:0,1',
        'deposit_rounding_unit' => 'in:1,10,100',
        'offline_collection_enabled' => 'in:0,1',
        'booking_butler_self_pick' => 'in:0,1',
        'booking_director_self_pick' => 'in:0,1',
        'booking_butler_uniform_price' => 'float|egt:0|elt:999999',
        'booking_director_uniform_price' => 'float|egt:0|elt:999999',
    ];

    protected $message = [
        'staff_center.require' => '请选择服务人员中心开关',
        'staff_center.in' => '服务人员中心开关值错误',
        'staff_center_write.in' => '服务人员中心写能力开关值错误',
        'staff_admin.require' => '请选择服务人员后台开关',
        'staff_admin.in' => '服务人员后台开关值错误',
        'staff_tag_review_enabled.require' => '请选择标签审核开关',
        'staff_tag_review_enabled.in' => '标签审核开关值错误',
        'comment_review_enabled.require' => '请选择评论审核开关',
        'comment_review_enabled.in' => '评论审核开关值错误',
        'wechat_text_check_enabled.require' => '请选择微信文本检测开关',
        'wechat_text_check_enabled.in' => '微信文本检测开关值错误',
        'wechat_text_check_profile_prob.require' => '请填写资料检测最低置信度',
        'wechat_text_check_profile_prob.integer' => '资料检测最低置信度必须为整数',
        'wechat_text_check_profile_prob.egt' => '资料检测最低置信度不能小于0',
        'wechat_text_check_profile_prob.elt' => '资料检测最低置信度不能大于100',
        'wechat_text_check_comment_prob.require' => '请填写评论检测最低置信度',
        'wechat_text_check_comment_prob.integer' => '评论检测最低置信度必须为整数',
        'wechat_text_check_comment_prob.egt' => '评论检测最低置信度不能小于0',
        'wechat_text_check_comment_prob.elt' => '评论检测最低置信度不能大于100',
        'wechat_text_check_review_as_hit.require' => '请选择review处理方式',
        'wechat_text_check_review_as_hit.in' => 'review处理方式错误',
        'risk_rank_permissions.require' => '请配置风险等级权限',
        'risk_rank_permissions.array' => '风险等级权限格式错误',
        'risk_rank_permissions.checkRiskRankPermissions' => '风险等级权限配置错误',
        'mini_program_review_mode.require' => '请选择小程序送审模式开关',
        'mini_program_review_mode.in' => '小程序送审模式开关值错误',
        'admin_dashboard.require' => '请选择管理员看板开关',
        'admin_dashboard.in' => '管理员看板开关值错误',
        'order_complete_by_user.require' => '请选择用户完成服务开关',
        'order_complete_by_user.in' => '用户完成服务开关值错误',
        'order_complete_by_staff.require' => '请选择服务人员完成服务开关',
        'order_complete_by_staff.in' => '服务人员完成服务开关值错误',
        'enable_deposit_mode.require' => '请选择是否开启定金模式',
        'enable_deposit_mode.in' => '定金模式开关值错误',
        'deposit_type.requireIf' => '请选择定金计算方式',
        'deposit_type.in' => '定金计算方式错误',
        'deposit_value.requireIf' => '请填写定金值',
        'deposit_value.float' => '定金值格式错误',
        'deposit_value.gt' => '定金值必须大于0',
        'deposit_value.checkDepositValue' => '定金比例必须大于0且小于100',
        'deposit_remark.max' => '定金说明最多255个字符',
        'deposit_rounding_enabled.in' => '尾款向上凑整开关值错误',
        'deposit_rounding_unit.in' => '尾款凑整单位只能为个位、十位或百位',
        'offline_collection_enabled.require' => '请选择用户端线下收款开关',
        'offline_collection_enabled.in' => '用户端线下收款开关值错误',
        'booking_butler_self_pick.in' => '自主挑选婚礼管家开关值错误',
        'booking_director_self_pick.in' => '自主挑选婚礼督导开关值错误',
        'booking_butler_uniform_price.float' => '婚礼管家统一价格式错误',
        'booking_butler_uniform_price.egt' => '婚礼管家统一价不能小于0',
        'booking_butler_uniform_price.elt' => '婚礼管家统一价不能超过999999',
        'booking_director_uniform_price.float' => '婚礼督导统一价格式错误',
        'booking_director_uniform_price.egt' => '婚礼督导统一价不能小于0',
        'booking_director_uniform_price.elt' => '婚礼督导统一价不能超过999999',
    ];

    public function sceneSetConfig(): FeatureSwitchValidate
    {
        return $this->only([
            'staff_center',
            'staff_center_write',
            'staff_admin',
            'staff_tag_review_enabled',
            'comment_review_enabled',
            'wechat_text_check_enabled',
            'wechat_text_check_profile_prob',
            'wechat_text_check_comment_prob',
            'wechat_text_check_review_as_hit',
            'risk_rank_permissions',
            'mini_program_review_mode',
            'admin_dashboard',
            'order_complete_by_user',
            'order_complete_by_staff',
            'enable_deposit_mode',
            'deposit_type',
            'deposit_value',
            'deposit_remark',
            'deposit_rounding_enabled',
            'deposit_rounding_unit',
            'offline_collection_enabled',
            'booking_butler_self_pick',
            'booking_director_self_pick',
            'booking_butler_uniform_price',
            'booking_director_uniform_price',
        ]);
    }

    /**
     * @notes 校验风险等级权限矩阵
     */
    public function checkRiskRankPermissions($value): bool
    {
        return UserRiskControlService::validateRankPermissions($value);
    }


    /**
     * @notes 校验定金值
     */
    public function checkDepositValue($value, $rule, array $data = []): bool
    {
        if ((int) ($data['enable_deposit_mode'] ?? 0) !== 1) {
            return true;
        }

        $type = (string) ($data['deposit_type'] ?? '');
        $depositValue = (float) $value;
        if ($type === 'ratio' && ($depositValue <= 0 || $depositValue >= 100)) {
            return false;
        }

        return true;
    }
}
