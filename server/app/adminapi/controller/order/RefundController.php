<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 退款管理控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\controller\order;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\order\RefundLists;
use app\adminapi\logic\order\RefundLogic;
use app\adminapi\validate\order\RefundValidate;
use app\common\model\order\OrderItem;
use app\common\model\order\Refund;
use app\common\service\OrderRefundService;
use app\common\service\RefundObjectionService;
use app\common\service\StaffService;

/**
 * 退款管理控制器
 * Class RefundController
 * @package app\adminapi\controller\order
 */
class RefundController extends BaseAdminController
{
    /**
     * @notes 退款列表
     * @return \think\response\Json
     */
    public function lists()
    {
        return $this->dataLists(new RefundLists());
    }

    /**
     * @notes 退款详情
     * @return \think\response\Json
     */
    public function detail()
    {
        $params = (new RefundValidate())->goCheck('detail');
        if ($response = $this->checkRefundScope((int)$params['id'])) {
            return $response;
        }
        $result = RefundLogic::detail((int)$params['id']);
        if ($result === null) {
            return $this->fail('退款记录不存在');
        }
        return $this->data($result);
    }

    /**
     * @notes 审核退款
     * @return \think\response\Json
     */
    public function audit()
    {
        $approved = $this->request->post('approved', null);
        $validateData = [];
        if (is_bool($approved)) {
            $validateData['approved'] = $approved ? 1 : 0;
        }

        $params = (new RefundValidate())->post()->goCheck('audit', $validateData);
        if ($response = $this->checkRefundScope((int)$params['id'])) {
            return $response;
        }
        $approved = filter_var($params['approved'], FILTER_VALIDATE_BOOLEAN);
        $result = RefundLogic::audit((int)$params['id'], $this->adminId, $approved, $params['remark'] ?? '');
        if (true === $result) {
            return $this->success('审核成功');
        }
        return $this->fail(RefundLogic::getError());
    }

    /**
     * @notes 确认退款完成（线下退款）
     * @return \think\response\Json
     */
    public function confirmRefund()
    {
        $params = (new RefundValidate())->post()->goCheck('confirm');
        if ($response = $this->checkRefundScope((int)$params['id'])) {
            return $response;
        }
        $result = RefundLogic::confirmRefund((int)$params['id'], $this->adminId, $params['transaction_id'] ?? '', $params['refund_voucher'] ?? '');
        if (true === $result) {
            return $this->success('确认成功');
        }
        return $this->fail(RefundLogic::getError());
    }

    /**
     * @notes 管理员发起退款
     * @return \think\response\Json
     */
    public function apply()
    {
        $params = (new RefundValidate())->post()->goCheck('apply');
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $orderId = (int)($params['order_id'] ?? 0);
            $totalCount = OrderItem::where('order_id', $orderId)->count();
            $ownedCount = OrderItem::where('order_id', $orderId)
                ->where('staff_id', $staffScopeId)
                ->count();
            if ($totalCount <= 0 || $totalCount !== $ownedCount) {
                return $this->fail('共享订单不支持当前退款操作');
            }
        }
        $params['admin_id'] = $this->adminId;
        $result = RefundLogic::adminApply($params);
        if (true === $result) {
            return $this->success('退款申请成功');
        }
        return $this->fail(RefundLogic::getError());
    }

    /**
     * @notes 退款统计
     * @return \think\response\Json
     */
    public function statistics()
    {
        $params = $this->request->get();
        $params['staff_scope_id'] = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        $result = RefundLogic::statistics($params);
        return $this->data($result);
    }

    public function objectionLists()
    {
        return $this->data(RefundObjectionService::adminLists($this->request->get()));
    }

    public function objectionRespond()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $note = trim((string)$this->request->post('note', ''));
            $result = RefundObjectionService::firstRespond($id, $this->adminId, $note);
            return $this->success('已登记客服首次响应', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function objectionResolve()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $decision = trim((string)$this->request->post('decision', ''));
            $note = trim((string)$this->request->post('note', ''));
            $result = RefundObjectionService::resolveObjection($id, $this->adminId, $decision, $note);
            return $this->success('已提交退款异议核实结论', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function slaConfig()
    {
        return $this->data(RefundObjectionService::getShiftConfig());
    }

    public function saveSlaConfig()
    {
        try {
            $result = RefundObjectionService::saveShiftConfig($this->request->post());
            return $this->success('客服班次 SLA 配置已保存', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 获取退款状态选项
     * @return \think\response\Json
     */
    public function retry()
    {
        $params = (new RefundValidate())->post()->goCheck('detail');
        if ($response = $this->checkRefundScope((int)$params['id'])) {
            return $response;
        }
        [$success, $message, $notifyCompleted, $notifyFailed] = array_pad(OrderRefundService::retryRefund((int)$params['id']), 4, false);
        if ($notifyCompleted || $notifyFailed) {
            try {
                OrderRefundService::dispatchRefundNotifications((int)$params['id'], (bool)$notifyCompleted, (bool)$notifyFailed);
            } catch (\Throwable $e) {
                \think\facade\Log::error('重试退款通知发送失败 refund_id=' . (int)$params['id'] . ' error=' . $e->getMessage());
            }
        }
        return $success ? $this->success($message) : $this->fail($message);
    }

    protected function checkRefundScope(int $refundId)
    {
        $scopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($scopeId <= 0) {
            return null;
        }
        $orderId = (int)Refund::where('id', $refundId)->value('order_id');
        $total = OrderItem::where('order_id', $orderId)->count();
        $owned = OrderItem::where('order_id', $orderId)->where('staff_id', $scopeId)->count();
        return $total > 0 && $total === $owned ? null : $this->fail('无权操作此退款');
    }

    public function statusOptions()
    {
        $result = RefundLogic::getStatusOptions();
        return $this->data($result);
    }
}
