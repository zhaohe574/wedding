<?php
declare(strict_types=1);

namespace app\adminapi\controller\ops;

use app\adminapi\controller\BaseAdminController;
use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\service\RefundObjectionService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingRelationService;
use think\facade\Db;

/**
 * V11 运营后台婚礼关系、双人邀请、纠偏与出资明细控制器。
 */
class WeddingController extends BaseAdminController
{
    public function lists()
    {
        $page = max(1, (int)$this->request->get('page_no', 1));
        $limit = min(100, max(1, (int)$this->request->get('page_size', 20)));
        $keyword = trim((string)$this->request->get('keyword', ''));
        $disputeOnly = (int)$this->request->get('dispute_only', 0);

        $query = Db::name('wedding');
        if ($keyword !== '') {
            $matchedWeddingIds = Db::name('wedding_member')
                ->where('display_name|contact_mobile', 'like', '%' . $keyword . '%')
                ->column('wedding_id');
            $query->where(function ($q) use ($keyword, $matchedWeddingIds) {
                $q->where('wedding_no|title|venue_name', 'like', '%' . $keyword . '%');
                if (!empty($matchedWeddingIds)) {
                    $q->whereOr('id', 'in', array_unique(array_map('intval', $matchedWeddingIds)));
                }
            });
        }
        if ($disputeOnly === 1) {
            $query->where('dispute_status', 1);
        }

        $total = (int)$query->count();
        $rows = $query->order('id', 'desc')->page($page, $limit)->select()->toArray();
        $lists = [];
        foreach ($rows as $row) {
            $summary = WeddingAccessService::buildWeddingSummary((int)$row['id'], 0, $row);
            if ($summary) {
                $lists[] = $summary;
            }
        }

        return $this->data([
            'lists' => $lists,
            'count' => $total,
            'page_no' => $page,
            'page_size' => $limit,
        ]);
    }

    public function detail()
    {
        $weddingId = (int)$this->request->get('id', $this->request->get('wedding_id', 0));
        $orderId = (int)$this->request->get('order_id', 0);
        if ($weddingId <= 0 && $orderId > 0) {
            $order = Order::find($orderId);
            if ($order && WeddingAccessService::isWeddingEligibleOrder($order)) {
                $ensured = WeddingAccessService::ensureWeddingForOrder($order, ['admin_id' => $this->adminId, 'source' => 'admin_invite']);
                $weddingId = (int)($ensured['id'] ?? 0);
            }
        }
        $summary = WeddingAccessService::buildWeddingSummary($weddingId, 0);
        if (!$summary) {
            return $this->fail('婚礼档案不存在');
        }

        $orderIds = $summary['order_ids'];
        $orders = !empty($orderIds)
            ? Order::with(['items'])->whereIn('id', $orderIds)->order('id', 'desc')->select()->toArray()
            : [];
        $payments = !empty($orderIds)
            ? Payment::whereIn('order_id', $orderIds)->order('id', 'desc')->select()->toArray()
            : [];
        $refunds = !empty($orderIds)
            ? Refund::whereIn('order_id', $orderIds)->order('id', 'desc')->select()->toArray()
            : [];
        $invitations = Db::name('wedding_invitation')
            ->where('wedding_id', $weddingId)
            ->order('id', 'desc')
            ->limit(20)
            ->select()
            ->toArray();
        $objections = !empty($orderIds)
            ? array_map(
                static fn (array $r) => RefundObjectionService::formatObjectionRow($r),
                Db::name('refund_objection')->whereIn('order_id', $orderIds)->order('id', 'desc')->select()->toArray()
            )
            : [];
        $auditLogs = Db::name('wedding_audit_log')
            ->where('wedding_id', $weddingId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();

        return $this->data([
            'wedding' => $summary,
            'orders' => $orders,
            'payments' => $payments,
            'refunds' => $refunds,
            'invitations' => $invitations,
            'objections' => $objections,
            'audit_logs' => $auditLogs,
        ]);
    }

    public function createInvite()
    {
        try {
            $params = $this->request->post();
            $result = WeddingRelationService::createInvitation([
                'wedding_id' => (int)($params['wedding_id'] ?? 0),
                'order_id' => (int)($params['order_id'] ?? 0),
                'invite_kind' => (string)($params['invite_kind'] ?? 'admin_invite'),
                'target_role' => (string)($params['target_role'] ?? 'any'),
                'expected_mobile' => (string)($params['expected_mobile'] ?? ''),
                'expected_name' => (string)($params['expected_name'] ?? ''),
                'force_new' => !empty($params['force_new']),
                'inviter_type' => 'admin',
                'inviter_id' => $this->adminId,
            ]);
            return $this->success('邀请已生成', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function correctRelation()
    {
        try {
            $params = $this->request->post();
            $result = WeddingRelationService::adminCorrectRelation($this->adminId, $params);
            return $this->success('已记录审计纠偏处理', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
