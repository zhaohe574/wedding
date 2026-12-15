<?php
declare(strict_types=1);

namespace app\api\controller;

use app\common\model\aftersale\Complaint;
use app\common\service\RefundObjectionService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\StaffService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingDeliveryService;
use app\common\service\WeddingRelationService;
use app\common\service\WeddingWorkspaceAccessService;

/**
 * V11 小程序端婚礼关系、双人认领、出资保护与 5A 退款异议控制器。
 */
class WeddingController extends BaseApiController
{
    public array $notNeedLogin = ['invitePreview'];

    public function summary()
    {
        $weddings = WeddingAccessService::getWeddingSummariesForUser($this->userId);
        $funding = WeddingAccessService::getMyFundingSummary($this->userId);
        return $this->data([
            'active_wedding' => $weddings[0] ?? null,
            'weddings' => $weddings,
            'funding_summary' => [
                'order_count' => count($funding['orders']),
                'total_paid_amount' => $funding['total_paid_amount'],
                'total_refunded_amount' => $funding['total_refunded_amount'],
                'active_refund_count' => $funding['active_refund_count'],
            ],
        ]);
    }

    public function invite()
    {
        try {
            $params = $this->request->post();
            $result = WeddingRelationService::createInvitation([
                'wedding_id' => (int)($params['wedding_id'] ?? 0),
                'order_id' => (int)($params['order_id'] ?? 0),
                'invite_kind' => (string)($params['invite_kind'] ?? 'partner'),
                'my_role' => (string)($params['my_role'] ?? ''),
                'target_role' => (string)($params['target_role'] ?? 'any'),
                'expected_mobile' => (string)($params['expected_mobile'] ?? ''),
                'expected_name' => (string)($params['expected_name'] ?? ''),
                'force_new' => !empty($params['force_new']),
                'inviter_type' => 'user',
                'inviter_id' => $this->userId,
            ]);
            return $this->success('邀请已生成', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function invitePreview()
    {
        try {
            $code = trim((string)$this->request->get('code', $this->request->get('invite_code', '')));
            $result = WeddingRelationService::previewInvitation($code, (int)$this->userId);
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function acceptInvite()
    {
        try {
            $params = $this->request->post();
            $code = trim((string)($params['code'] ?? $params['invite_code'] ?? ''));
            $result = WeddingRelationService::acceptInvitation(
                $code,
                $this->userId,
                trim((string)($params['seat_role'] ?? $params['role'] ?? '')),
                trim((string)($params['display_name'] ?? '')),
                trim((string)($params['contact_mobile'] ?? ''))
            );
            return $this->success('已确认加入婚礼', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function rejectInvite()
    {
        try {
            $code = trim((string)$this->request->post('code', $this->request->post('invite_code', '')));
            $result = WeddingRelationService::rejectInvitation($code, $this->userId);
            return $this->success('已拒绝邀请', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function revokeInvite()
    {
        try {
            $code = trim((string)$this->request->post('code', $this->request->post('invite_code', '')));
            $result = WeddingRelationService::revokeInvitation($code, 'user', $this->userId);
            return $this->success('已撤销邀请', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function unbindPreview()
    {
        $weddingId = (int)$this->request->get('wedding_id', 0);
        return $this->data(WeddingRelationService::previewUnbindImpact($this->userId, $weddingId));
    }

    public function unbind()
    {
        try {
            $params = $this->request->post();
            $mode = trim((string)($params['mode'] ?? 'relationship'));
            if (!in_array($mode, ['relationship', 'wedding_member'], true)) {
                $mode = 'relationship';
            }
            $result = WeddingRelationService::unbind(
                $this->userId,
                $mode,
                (int)($params['wedding_id'] ?? 0),
                trim((string)($params['reason'] ?? ''))
            );
            return $this->success('已处理解除申请', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function setPrimaryContact()
    {
        try {
            $weddingId = (int)$this->request->post('wedding_id', 0);
            $memberId = (int)$this->request->post('member_id', 0);
            $result = WeddingRelationService::setPrimaryContact($weddingId, $this->userId, $memberId);
            return $this->success('主联系人已更新', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function updateContact()
    {
        try {
            $weddingId = (int)$this->request->post('wedding_id', 0);
            $displayName = trim((string)$this->request->post('display_name', ''));
            $contactMobile = trim((string)$this->request->post('contact_mobile', ''));
            $result = WeddingRelationService::updateMyContact($weddingId, $this->userId, $displayName, $contactMobile);
            return $this->success('联系方式已更新', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function myFunding()
    {
        return $this->data(WeddingAccessService::getMyFundingSummary($this->userId));
    }

    public function refundPreview()
    {
        try {
            $orderId = (int)$this->request->get('order_id', 0);
            return $this->data(RefundObjectionService::buildRefundPreview($orderId, $this->userId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function refundObjection()
    {
        try {
            $params = $this->request->post();
            $refundId = (int)($params['refund_id'] ?? 0);
            $reason = trim((string)($params['reason'] ?? ''));
            $images = is_array($params['evidence_images'] ?? null) ? $params['evidence_images'] : [];
            $result = RefundObjectionService::submitObjection($refundId, $this->userId, $reason, $images);
            return $this->success('已提出异议，本笔退款已暂停并交由客服限时核实', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function refundObjectionDetail()
    {
        $refundId = (int)$this->request->get('refund_id', 0);
        $objectionId = (int)$this->request->get('id', 0);
        $detail = $objectionId > 0
            ? RefundObjectionService::detailById($objectionId, $this->userId, false)
            : RefundObjectionService::detailByRefund($refundId, $this->userId, false);
        if (!$detail) {
            return $this->fail('未找到相关异议记录');
        }
        return $this->data($detail);
    }

    public function shareComplaint()
    {
        $complaintId = (int)$this->request->post('id', 0);
        $share = !empty($this->request->post('share_with_partner', 0)) ? 1 : 0;
        $complaint = Complaint::where('id', $complaintId)->where('user_id', $this->userId)->find();
        if (!$complaint) {
            return $this->fail('仅投诉发起人可调整共享状态');
        }
        $complaint->share_with_partner = $share;
        $complaint->update_time = time();
        $complaint->save();
        return $this->success($share ? '已同步给伴侣查看' : '已设为仅本人与平台专岗可见', [
            'id' => $complaintId,
            'share_with_partner' => $share,
        ]);
    }

    public function staffClaimCard()
    {
        try {
            $orderId = (int)$this->request->post('order_id', $this->request->get('order_id', 0));
            $staffId = StaffService::getStaffIdByUserId($this->userId);
            if ($staffId <= 0) {
                return $this->fail('仅在岗服务人员可签发双人认领卡');
            }
            $role = WeddingWorkspaceAccessService::resolveRole($staffId, $orderId);
            if (empty($role['allowed'])) {
                return $this->fail('无权为该订单签发双人认领卡');
            }
            $result = WeddingRelationService::createInvitation([
                'order_id' => $orderId,
                'invite_kind' => 'dual_claim',
                'target_role' => trim((string)$this->request->post('target_role', 'any')) ?: 'any',
                'expected_mobile' => trim((string)$this->request->post('expected_mobile', '')),
                'expected_name' => trim((string)$this->request->post('expected_name', '')),
                'inviter_type' => 'staff',
                'inviter_id' => $this->userId,
            ]);
            return $this->success('双人认领卡已生成', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** V11 第三期：结构化共同婚礼档案读取/更新（SSOT） */
    public function profile()
    {
        try {
            $weddingId = (int)$this->request->param('wedding_id', 0);
            $orderId = (int)$this->request->param('order_id', 0);
            if ($weddingId <= 0 && $orderId > 0) {
                $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder($orderId);
            }
            if ($weddingId <= 0) {
                return $this->fail('未找到对应婚礼档案');
            }
            if ($this->request->isPost()) {
                $post = $this->request->post();
                $expectedVer = isset($post['expected_profile_version']) ? (int)$post['expected_profile_version'] : null;
                $saved = WeddingDeliveryService::saveProfile($weddingId, $post, 'user', $this->userId, $expectedVer);
                return $this->success('共同婚礼档案已保存', $saved);
            }
            return $this->data(WeddingDeliveryService::getProfile($weddingId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** V11 第三期：三合一统一任务列表（筹备/自检/物资） */
    public function tasks()
    {
        $weddingId = (int)$this->request->get('wedding_id', 0);
        $orderId = (int)$this->request->get('order_id', 0);
        $group = trim((string)$this->request->get('task_group', ''));
        return $this->data(['lists' => WeddingDeliveryService::listTasks($weddingId, $orderId, $group)]);
    }

    public function createTask()
    {
        try {
            $post = $this->request->post();
            $result = WeddingDeliveryService::createTask((int)($post['wedding_id'] ?? 0), (int)($post['order_id'] ?? 0), $post);
            return $this->success('任务已添加', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function toggleTask()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $status = trim((string)$this->request->post('status', 'done'));
            $staffId = StaffService::getStaffIdByUserId($this->userId);
            $opType = $staffId > 0 && !empty($this->request->post('as_staff', 0)) ? 'staff' : 'user';
            $result = WeddingDeliveryService::toggleTask($id, $status, $opType, $opType === 'staff' ? $staffId : $this->userId);
            return $this->success('任务状态已更新', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** V11 P0-05：新人查看档期确认函及双人独立回执 */
    public function confirmLetters()
    {
        try {
            $orderId = (int)$this->request->get('order_id', 0);
            return $this->data(['lists' => StaffScheduleConfirmLetterService::getCoupleLettersForOrder($orderId, $this->userId)]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** V11 P0-05：新人本人在线确认档期确认函 */
    public function confirmLetterSign()
    {
        try {
            $letterId = (int)$this->request->post('letter_id', 0);
            $signerName = trim((string)$this->request->post('signer_name', ''));
            $result = StaffScheduleConfirmLetterService::coupleConfirmLetter($letterId, $this->userId, $signerName);
            return $this->success('已确认档期确认函', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** V11 P0-12 & 8.2：多单合并申请（双锁版自动暂缓） */
    public function requestMerge()
    {
        try {
            $targetWeddingId = (int)$this->request->post('target_wedding_id', 0);
            $sourceOrderId = (int)$this->request->post('source_order_id', 0);
            $result = WeddingDeliveryService::requestOrderMerge($targetWeddingId, $sourceOrderId, $this->userId);
            $msg = ($result['status'] ?? '') === 'conflict_deferred'
                ? '检测到双方均已锁定仪式方案，已暂缓自动合并并交由主负责人核对'
                : '订单已关联至同一场婚礼';
            return $this->success($msg, $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
