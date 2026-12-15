<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端订单验证器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\validate;

use app\common\validate\BaseValidate;

/**
 * 订单验证器
 * Class OrderValidate
 * @package app\api\validate
 */
class OrderValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|integer|gt:0',
        'order_id' => 'require|integer|gt:0',
        'order_item_id' => 'require|integer|gt:0',
        'staff_id' => 'require|integer|gt:0',
        'package_id' => 'require|integer|gt:0',
        'date' => 'require|date',
        'contact_name' => 'require|max:50',
        'contact_mobile' => 'require|mobile',
        'service_date' => 'date',
        'province_code' => 'require|max:12',
        'province_name' => 'require|max:50',
        'city_code' => 'require|max:12',
        'city_name' => 'require|max:50',
        'district_code' => 'require|max:12',
        'district_name' => 'require|max:50',
        'service_address' => 'max:255',
        'remark' => 'max:500',
        'addon_ids' => 'array',
        'butler_staff_id' => 'integer|egt:0',
        'butler_package_id' => 'integer|egt:0',
        'butler_needed' => 'in:0,1',
        'director_staff_id' => 'integer|egt:0',
        'director_package_id' => 'integer|egt:0',
        'director_needed' => 'in:0,1',
        'reason' => 'max:255',
        'amount' => 'float|gt:0',
        'voucher' => 'require|max:500',
        'waitlist_id' => 'integer|gt:0',
        'quote_hash' => 'max:128',
        'booking_role' => 'in:groom,bride,proxy',
        'wedding_id' => 'integer|egt:0',
    ];

    protected $message = [
        'id.require' => '请选择订单',
        'id.integer' => '订单ID格式错误',
        'order_id.require' => '请选择订单',
        'order_id.integer' => '订单参数错误',
        'order_id.gt' => '订单参数错误',
        'order_item_id.require' => '请选择协作服务项',
        'order_item_id.integer' => '协作服务项参数错误',
        'order_item_id.gt' => '协作服务项参数错误',
        'staff_id.require' => '请选择服务人员',
        'staff_id.integer' => '服务人员参数错误',
        'staff_id.gt' => '服务人员参数错误',
        'package_id.require' => '请选择套餐',
        'package_id.integer' => '套餐参数错误',
        'package_id.gt' => '套餐参数错误',
        'date.require' => '请选择预约日期',
        'date.date' => '预约日期格式错误',
        'contact_name.require' => '请填写联系人',
        'contact_name.max' => '联系人姓名最多50个字符',
        'contact_mobile.require' => '请填写联系电话',
        'contact_mobile.mobile' => '联系电话格式错误',
        'province_code.require' => '请选择服务省份',
        'province_name.require' => '请选择服务省份',
        'city_code.require' => '请选择服务城市',
        'city_name.require' => '请选择服务城市',
        'district_code.require' => '请选择服务区县',
        'district_name.require' => '请选择服务区县',
        'service_date.date' => '服务日期格式错误',
        'service_address.max' => '服务地址最多255个字符',
        'remark.max' => '备注最多500个字符',
        'addon_ids.array' => '预约附加项参数错误',
        'reason.max' => '原因最多255个字符',
        'amount.gt' => '退款金额必须大于0',
        'voucher.require' => '请上传支付凭证',
        'voucher.max' => '支付凭证地址过长',
        'waitlist_id.integer' => '候补记录参数错误',
        'waitlist_id.gt' => '候补记录参数错误',
    ];

    /**
     * @notes 详情场景
     * @return OrderValidate
     */
    public function sceneDetail()
    {
        return $this->only(['id']);
    }

    /**
     * @notes 创建订单场景
     * @return OrderValidate
     */
    public function sceneCreate()
    {
        return $this->only([
            'staff_id',
            'package_id',
            'date',
            'province_code',
            'province_name',
            'city_code',
            'city_name',
            'district_code',
            'district_name',
            'contact_name',
            'contact_mobile',
            'service_address',
            'remark',
            'addon_ids',
            'waitlist_id',
            'butler_staff_id',
            'butler_package_id',
            'butler_needed',
            'director_staff_id',
            'director_package_id',
            'director_needed',
            'quote_hash',
            'booking_role',
            'wedding_id'
        ]);
    }

    /**
     * @notes 直购选择场景
     * @return OrderValidate
     */
    public function sceneSelection()
    {
        return $this->only([
            'staff_id',
            'package_id',
            'date',
            'province_code',
            'province_name',
            'city_code',
            'city_name',
            'district_code',
            'district_name',
            'addon_ids',
            'waitlist_id',
            'butler_staff_id',
            'butler_package_id',
            'butler_needed',
            'director_staff_id',
            'director_package_id',
            'director_needed'
        ]);
    }

    /**
     * @notes 取消场景
     * @return OrderValidate
     */
    public function sceneCancel()
    {
        return $this->only(['id', 'reason']);
    }

    /**
     * @notes 退款场景
     * @return OrderValidate
     */
    public function sceneRefund()
    {
        return $this->only(['id', 'reason'])
            ->append('reason', 'require');
    }

    /**
     * @notes 上传凭证场景
     * @return OrderValidate
     */
    public function sceneUploadVoucher()
    {
        return $this->only(['id', 'voucher']);
    }

    /**
     * @notes 重新挑选协作人员：候选列表场景
     * @return OrderValidate
     */
    public function sceneReselectCandidates()
    {
        return $this->only(['order_id', 'order_item_id']);
    }

    /**
     * @notes 重新挑选协作人员：提交场景
     * @return OrderValidate
     */
    public function sceneReselectCollaborator()
    {
        return $this->only(['order_id', 'order_item_id', 'staff_id', 'package_id']);
    }

    /**
     * @notes 重新挑选协作人员：关闭提醒场景
     * @return OrderValidate
     */
    public function sceneDismissReselect()
    {
        return $this->only(['order_id', 'order_item_id']);
    }

}
