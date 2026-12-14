<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端售后工单验证器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\validate;

use app\common\validate\BaseValidate;

/**
 * 小程序端售后工单验证器
 * Class AfterSaleValidate
 * @package app\api\validate
 */
class AfterSaleValidate extends BaseValidate
{
    protected $rule = [
        'submit_key' => 'alphaDash|max:64',
        'id' => 'require|integer|gt:0',
        'order_id' => 'integer|egt:0',
        'staff_id' => 'integer|egt:0',
        'type' => 'require|in:1,2,3,4,5',
        'priority' => 'integer|in:1,2,3,4',
        'title' => 'require|max:200',
        'content' => 'max:5000',
        'images' => 'array',
        'videos' => 'array',
        'contact_name' => 'max:50',
        'contact_mobile' => 'mobile',
        'contact_phone' => 'mobile',
        'satisfaction' => 'integer|between:1,5',
        'remark' => 'max:500',
        'reason' => 'require|max:500',
        'level' => 'in:1,2,3',
        'expect_result' => 'max:500',
        'score' => 'integer|between:1,5',
        'score_service' => 'integer|between:1,5',
        'score_professional' => 'integer|between:1,5',
        'score_punctual' => 'integer|between:1,5',
        'score_overall' => 'integer|between:1,5',
        'feedback' => 'max:1000',
        'questionnaire_id' => 'integer|egt:0',
        'answers' => 'array',
    ];

    protected $message = [
        'id.require' => 'ID不能为空',
        'id.integer' => 'ID必须为整数',
        'id.gt' => 'ID必须大于0',
        'order_id.require' => '订单ID不能为空',
        'type.require' => '类型不能为空',
        'type.in' => '类型值不正确',
        'title.require' => '标题不能为空',
        'title.max' => '标题最多200个字符',
        'content.max' => '内容最多5000个字符',
        'contact_name.require' => '联系人不能为空',
        'contact_name.max' => '联系人最多50个字符',
        'contact_mobile.require' => '联系电话不能为空',
        'contact_mobile.mobile' => '联系电话格式错误',
        'satisfaction.between' => '满意度评分必须在1-5之间',
        'reason.require' => '请填写拒绝原因',
        'reason.max' => '拒绝原因最多500个字符',
        'level.in' => '等级值不正确',
        'score.between' => '评分必须在1-5之间',
    ];

    protected $scene = [
        'detail' => ['id'],
        'createTicket' => [
            'submit_key',
            'order_id',
            'type',
            'priority',
            'title',
            'content',
            'images',
            'contact_name',
            'contact_phone',
        ],
        'confirm' => ['id'],
        'rejectConfirm' => ['id', 'reason'],
        'rate' => ['id', 'satisfaction'],
        'submitQuestionnaire' => ['id'],
    ];

    /**
     * @notes 提交投诉场景
     * @return AfterSaleValidate
     */
    public function sceneSubmitComplaint(): AfterSaleValidate
    {
        return $this->only([
            'order_id',
            'type',
            'title',
            'level',
            'content',
            'images',
            'videos',
            'expect_result',
            'contact_name',
            'contact_mobile',
        ])->append('order_id', 'require|gt:0')
            ->append('contact_name', 'require')
            ->append('contact_mobile', 'require');
    }
}
