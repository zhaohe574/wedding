<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 工作人员验证器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\validate\staff;

use app\common\validate\BaseValidate;
use app\common\model\staff\Staff;
use app\common\model\user\User;

/**
 * 工作人员验证器
 * Class StaffValidate
 * @package app\adminapi\validate\staff
 */
class StaffValidate extends BaseValidate
{
    /**
     * @notes 验证规则
     * @var array
     */
    protected $rule = [
        'id' => 'require|checkStaff',
        'user_id' => 'integer|egt:0|checkUser',
        'name' => 'require|length:1,50',
        'category_id' => 'require|integer|gt:0',
        'mobile' => 'mobile',
        'experience_years' => 'integer|egt:0',
        'avatar' => 'max:255',
        'list_intro' => 'max:36',
        'profile' => 'max:500',
        'service_desc' => 'max:1000',
        'long_detail' => 'max:60000',
        'tag_ids' => 'array',
        'badge_ids' => 'array',
        'staff_ids' => 'require|array',
        'mode' => 'require|in:replace,append,clear',
        'monthly_report_material' => 'array',
        'sort' => 'integer|egt:0',
        'status' => 'require|in:0,1',
        'is_recommend' => 'in:0,1',
        'is_top' => 'in:0,1',
        'top_sort' => 'integer|egt:0|elt:9999',
        'preset' => 'in:balanced,reputation,popularity,manual',
        'rotation_enabled' => 'in:0,1',
        'rotation_window_hours' => 'in:1,2,4,12,24',
        'rotation_bucket_size' => 'integer|egt:1|elt:20',
        'recommend_bonus' => 'integer|egt:0|elt:40',
        'newcomer_boost_enabled' => 'in:0,1',
        'manual_sort_cap' => 'integer|egt:0|elt:30',
        'price_bonus_cap' => 'integer|egt:0|elt:20',
    ];

    /**
     * @notes 错误提示
     * @var array
     */
    protected $message = [
        'id.require' => '请选择工作人员',
        'user_id.require' => '请选择系统用户',
        'user_id.integer' => '系统用户ID格式错误',
        'user_id.egt' => '系统用户ID不能小于0',
        'user_id.gt' => '请选择系统用户',
        'name.require' => '请输入姓名',
        'name.length' => '姓名长度为1-50个字符',
        'category_id.require' => '请选择服务分类',
        'category_id.integer' => '服务分类参数错误',
        'category_id.gt' => '请选择服务分类',
        'mobile.mobile' => '手机号格式不正确',
        'experience_years.integer' => '从业年限格式不正确',
        'experience_years.egt' => '从业年限不能小于0',
        'avatar.max' => '头像地址长度不能超过255个字符',
        'list_intro.max' => '列表页简介最多36个字符',
        'profile.max' => '个人简介长度不能超过500个字符',
        'service_desc.max' => '服务说明长度不能超过1000个字符',
        'long_detail.max' => '长图详情内容过长',
        'tag_ids.array' => '标签格式错误',
        'badge_ids.array' => '官方头衔格式错误',
        'staff_ids.require' => '请选择服务人员',
        'staff_ids.array' => '服务人员列表格式错误',
        'mode.require' => '请选择批量设置模式',
        'mode.in' => '批量设置模式参数错误',
        'monthly_report_material.array' => '月报素材格式错误',
        'sort.integer' => '排序格式不正确',
        'sort.egt' => '排序不能小于0',
        'status.require' => '请选择状态',
        'status.in' => '状态参数错误',
        'is_recommend.in' => '推荐参数错误',
        'is_top.in' => '置顶参数错误',
        'top_sort.integer' => '置顶排序格式不正确',
        'top_sort.egt' => '置顶排序不能小于0',
        'top_sort.elt' => '置顶排序不能大于9999',
        'preset.in' => '推荐策略参数错误',
        'rotation_enabled.in' => '轮换开关参数错误',
        'rotation_window_hours.in' => '轮换时间窗参数错误',
        'rotation_bucket_size.integer' => '分桶粒度格式不正确',
        'rotation_bucket_size.egt' => '分桶粒度不能小于1',
        'rotation_bucket_size.elt' => '分桶粒度不能大于20',
        'recommend_bonus.integer' => '推荐加分格式不正确',
        'recommend_bonus.egt' => '推荐加分不能小于0',
        'recommend_bonus.elt' => '推荐加分不能大于40',
        'newcomer_boost_enabled.in' => '新人加权开关参数错误',
        'manual_sort_cap.integer' => '人工排序权重格式不正确',
        'manual_sort_cap.egt' => '人工排序权重不能小于0',
        'manual_sort_cap.elt' => '人工排序权重不能大于30',
        'price_bonus_cap.integer' => '高报价加分上限格式不正确',
        'price_bonus_cap.egt' => '高报价加分上限不能小于0',
        'price_bonus_cap.elt' => '高报价加分上限不能大于20',
    ];

    /**
     * @notes 添加场景
     * @return StaffValidate
     */
    public function sceneAdd(): StaffValidate
    {
        return $this->only(['user_id', 'name', 'category_id', 'mobile', 'experience_years', 'avatar', 'list_intro', 'profile', 'service_desc', 'long_detail', 'tag_ids', 'badge_ids', 'monthly_report_material', 'sort', 'status', 'is_recommend', 'is_top', 'top_sort'])
            ->append('user_id', 'require|gt:0');
    }

    /**
     * @notes 编辑场景
     * @return StaffValidate
     */
    public function sceneEdit(): StaffValidate
    {
        return $this->only(['id', 'user_id', 'name', 'category_id', 'mobile', 'experience_years', 'avatar', 'list_intro', 'profile', 'service_desc', 'long_detail', 'tag_ids', 'badge_ids', 'monthly_report_material', 'sort', 'status', 'is_recommend', 'is_top', 'top_sort']);
    }

    /**
     * @notes 设置人员置顶场景
     * @return StaffValidate
     */
    public function sceneChangeTop(): StaffValidate
    {
        return $this->only(['id', 'is_top', 'top_sort'])
            ->append('is_top', 'require|in:0,1');
    }

    /**
     * @notes 设置人员推荐场景
     * @return StaffValidate
     */
    public function sceneChangeRecommend(): StaffValidate
    {
        return $this->only(['id', 'is_recommend'])
            ->append('is_recommend', 'require|in:0,1');
    }

    /**
     * @notes 保存推荐排序配置场景
     * @return StaffValidate
     */
    public function sceneSaveRankConfig(): StaffValidate
    {
        return $this->only(['preset', 'rotation_enabled', 'rotation_window_hours', 'rotation_bucket_size', 'recommend_bonus', 'newcomer_boost_enabled', 'manual_sort_cap', 'price_bonus_cap']);
    }

    /**
     * @notes 批量设置官方头衔场景
     * @return StaffValidate
     */
    public function sceneBatchAssignBadges(): StaffValidate
    {
        return $this->only(['staff_ids', 'badge_ids', 'mode']);
    }

    /**
     * @notes 服务人员中心-我的资料场景
     * @return StaffValidate
     */
    public function sceneMyProfile(): StaffValidate
    {
        return $this->only(['id', 'name', 'mobile', 'experience_years', 'avatar', 'list_intro', 'profile', 'service_desc', 'long_detail', 'tag_ids', 'monthly_report_material']);
    }

    /**
     * @notes 详情场景
     * @return StaffValidate
     */
    public function sceneDetail(): StaffValidate
    {
        return $this->only(['id']);
    }

    /**
     * @notes 删除场景
     * @return StaffValidate
     */
    public function sceneDelete(): StaffValidate
    {
        return $this->only(['id']);
    }

    /**
     * @notes 状态修改场景
     * @return StaffValidate
     */
    public function sceneStatus(): StaffValidate
    {
        return $this->only(['id', 'status']);
    }

    /**
     * @notes 重置后台账号密码场景
     */
    public function sceneResetAdmin(): StaffValidate
    {
        return $this->only(['id']);
    }

    /**
     * @notes 检查工作人员是否存在
     * @param $value
     * @param $rule
     * @param $data
     * @return bool|string
     */
    public function checkStaff($value, $rule, $data)
    {
        $staff = Staff::find($value);
        if (!$staff) {
            return '工作人员不存在';
        }
        return true;
    }

    /**
     * @notes 检查系统用户是否存在（允许为空或0）
     * @param $value
     * @param $rule
     * @param $data
     * @return bool|string
     */
    public function checkUser($value, $rule, $data)
    {
        if (empty($value) || (int) $value === 0) {
            return true;
        }
        $user = User::find($value);
        if (!$user) {
            return '系统用户不存在';
        }
        return true;
    }
}
