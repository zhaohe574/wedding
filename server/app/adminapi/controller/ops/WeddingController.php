<?php
declare(strict_types=1);

namespace app\adminapi\controller\ops;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\order\OrderLists;
use app\common\cache\AdminAuthCache;
use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\service\RefundObjectionService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingDeliveryService;
use app\common\service\WeddingRelationService;
use think\facade\Db;

/**
 * V11 运营后台婚礼360°、双人邀请、纠偏、统一审核索引与出资明细控制器。
 */
class WeddingController extends BaseAdminController
{
    /**
     * 解析当前后台操作人的岗位能力，用于婚礼360°六区权限过滤与私密投诉隔离。
     */
    private function resolveViewerCaps(): array
    {
        $isRoot = (int)($this->adminInfo['root'] ?? 0) === 1;
        $perms = [];
        if (!$isRoot && $this->adminId > 0) {
            try {
                $raw = (new AdminAuthCache($this->adminId))->getAdminUri();
                if (is_array($raw)) {
                    $perms = array_map(static fn ($v) => strtolower(trim((string)$v)), $raw);
                }
            } catch (\Throwable $e) {
                $perms = [];
            }
        }
        $has = static fn (array $candidates): bool => $isRoot
            || !empty(array_intersect(array_map('strtolower', $candidates), $perms));

        $canCorrect = $has(['ops.wedding/correctRelation']);
        $canInvite = $has(['ops.wedding/createInvite']);
        $canPrivateComplaints = $has(['ops.aftersaleTicket/complaintLists', 'ops.aftersaleTicket/handleComplaint']);
        $canFinance = $has(['finance.flow/lists', 'ops.refund/lists', 'ops.refund/audit']);
        $canWorkspace = $has(['ops.weddingWorkspace/orderLists', 'ops.weddingWorkspace/dualReceipts', 'ops.weddingWorkspace/recordVerbalConfirm']);
        $canCrm = $has(['crm.customer/lists', 'crm.followRecord/lists']);

        $primaryRole = 'ops';
        if ($isRoot || $canCorrect) {
            $primaryRole = 'admin';
        } elseif ($canPrivateComplaints && !$canFinance) {
            $primaryRole = 'cs';
        } elseif ($canFinance && !$canCrm && !$canWorkspace) {
            $primaryRole = 'finance';
        } elseif ($canWorkspace && !$canCrm) {
            $primaryRole = 'planner';
        } elseif ($canCrm) {
            $primaryRole = 'advisor';
        }

        return [
            'is_root' => $isRoot,
            'primary_role' => $primaryRole,
            'can_correct_relation' => $canCorrect,
            'can_create_invite' => $canInvite,
            'can_view_private_complaints' => $canPrivateComplaints,
            'can_view_finance' => $canFinance,
            'can_manage_workspace' => $canWorkspace,
            'can_manage_crm' => $canCrm,
        ];
    }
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

        $viewerCaps = $this->resolveViewerCaps();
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

        // 4区：结构化档案 SSOT + 主执行工作台 + 仪式终版双签回执 + 多单合并冲突 + 三合一任务 + 确认函回执
        $profile = WeddingDeliveryService::getProfile($weddingId);
        $primaryWorkspace = WeddingDeliveryService::findPrimaryWorkspaceForWedding($weddingId);
        $workspaceInfo = null;
        if ($primaryWorkspace) {
            $wsId = (int)$primaryWorkspace['id'];
            $wsOrderId = (int)($primaryWorkspace['order_id'] ?? 0);
            $latestProgramRow = Db::name('order_ceremony_program')
                ->where('workspace_id', $wsId)
                ->whereNull('delete_time')
                ->order('version_no', 'desc')
                ->order('id', 'desc')
                ->find();
            $program = $latestProgramRow ? OrderCeremonyProgram::formatRow($latestProgramRow) : null;
            $programVersion = $program
                ? max(1, (int)($program['version_no'] ?? 1))
                : max(1, (int)($primaryWorkspace['confirmed_version'] ?? ($primaryWorkspace['published_version'] ?? 1)));
            $snapshotHash = $program ? (string)($program['content_hash'] ?? '') : '';
            $isLocked = $program ? ((int)($program['is_locked_snapshot'] ?? 0) === 1) : false;
            $workspaceInfo = [
                'id' => $wsId,
                'order_id' => $wsOrderId,
                'program_version' => $programVersion,
                'program_status' => (string)($primaryWorkspace['ceremony_status'] ?? 'draft'),
                'sign_mode' => (string)($primaryWorkspace['sign_mode'] ?? 'online'),
                'emergency_execute' => (int)($primaryWorkspace['emergency_execute'] ?? 0),
                'emergency_remark' => (string)($primaryWorkspace['emergency_remark'] ?? ''),
                'couple_confirmed_at' => (int)($primaryWorkspace['confirmed_at'] ?? 0),
                'dual_receipt' => WeddingDeliveryService::buildDualReceiptSummary(
                    WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                    $wsId,
                    $programVersion,
                    $snapshotHash,
                    $wsOrderId,
                    0,
                    $isLocked,
                    (string)($primaryWorkspace['sign_mode'] ?? 'online'),
                    (int)($primaryWorkspace['emergency_execute'] ?? 0) === 1,
                    (string)($primaryWorkspace['emergency_remark'] ?? '')
                ),
            ];
        }
        $mergeConflicts = Db::name('wedding_merge_request')
            ->where('target_wedding_id', $weddingId)
            ->order('id', 'desc')
            ->limit(20)
            ->select()
            ->toArray();
        $tasks = WeddingDeliveryService::listTasks($weddingId);

        $confirmLettersRaw = Db::name('staff_schedule_confirm_letter')
            ->where(function ($q) use ($weddingId, $orderIds) {
                $q->where('wedding_id', $weddingId);
                if (!empty($orderIds)) {
                    $q->whereOr('order_id', 'in', $orderIds);
                }
            })
            ->order('id', 'desc')
            ->limit(15)
            ->select()
            ->toArray();
        $confirmLetters = [];
        foreach ($confirmLettersRaw as $cl) {
            $clId = (int)$cl['id'];
            $clOrderId = (int)($cl['order_id'] ?? 0);
            $clVersion = max(1, (int)($cl['version'] ?? 1));
            $clSnapshotHash = (string)($cl['snapshot_hash'] ?? '');
            $confirmLetters[] = [
                'id' => $clId,
                'order_id' => $clOrderId,
                'staff_id' => (int)($cl['staff_id'] ?? 0),
                'config_name' => (string)($cl['config_name'] ?? ''),
                'version' => $clVersion,
                'is_outdated' => (int)($cl['is_outdated'] ?? 0),
                'confirm_date' => (string)($cl['confirm_date'] ?? ''),
                'create_time' => (int)($cl['create_time'] ?? 0),
                'dual_receipt' => WeddingDeliveryService::buildDualReceiptSummary(
                    WeddingDeliveryService::DOC_CONFIRM_LETTER,
                    $clId,
                    $clVersion,
                    $clSnapshotHash,
                    $clOrderId
                ),
            ];
        }

        // 5区：CRM 客户档案与跟进记录
        $memberUserIds = array_values(array_unique(array_filter(array_map(
            static fn (array $m) => (int)($m['user_id'] ?? 0),
            $summary['members'] ?? []
        ))));
        $memberMobiles = array_values(array_unique(array_filter(array_map(
            static fn (array $m) => trim((string)($m['contact_mobile'] ?? '')),
            $summary['members'] ?? []
        ))));
        foreach ($orders as $o) {
            $cm = trim((string)($o['contact_mobile'] ?? ''));
            if ($cm !== '') {
                $memberMobiles[] = $cm;
            }
        }
        $memberMobiles = array_values(array_unique($memberMobiles));
        $crmCustomer = null;
        $followRecords = [];
        if (!empty($memberUserIds) || !empty($memberMobiles)) {
            $crmCustomer = Db::name('customer')
                ->whereNull('delete_time')
                ->where(function ($q) use ($memberUserIds, $memberMobiles) {
                    if (!empty($memberUserIds)) {
                        $q->where('user_id', 'in', $memberUserIds);
                    }
                    if (!empty($memberMobiles)) {
                        if (!empty($memberUserIds)) {
                            $q->whereOr('customer_mobile', 'in', $memberMobiles);
                        } else {
                            $q->where('customer_mobile', 'in', $memberMobiles);
                        }
                    }
                })
                ->order('id', 'desc')
                ->find();
            if ($crmCustomer) {
                $followRecords = Db::name('follow_record')
                    ->where('customer_id', (int)$crmCustomer['id'])
                    ->order('id', 'desc')
                    ->limit(30)
                    ->select()
                    ->toArray();
            }
        }

        // 6区：售后工单、双人评价与严格隔离的私密投诉
        $tickets = Db::name('after_sale_ticket')
            ->whereNull('delete_time')
            ->where(function ($q) use ($weddingId, $orderIds) {
                $q->where('wedding_id', $weddingId);
                if (!empty($orderIds)) {
                    $q->whereOr('order_id', 'in', $orderIds);
                }
            })
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->toArray();

        $reviews = [];
        if (!empty($orderIds)) {
            $reviewsRaw = Db::name('review')
                ->whereNull('delete_time')
                ->whereIn('order_id', $orderIds)
                ->order('id', 'desc')
                ->limit(30)
                ->select()
                ->toArray();
            foreach ($reviewsRaw as $rv) {
                $rv['role_label'] = (int)($rv['is_primary'] ?? 1) === 1 ? '主评分' : '补充印象';
                $reviews[] = $rv;
            }
        }

        $complaints = [];
        $maskedPrivateComplaintCount = 0;
        if (!empty($orderIds)) {
            $complaintsRaw = Db::name('complaint')
                ->whereNull('delete_time')
                ->whereIn('order_id', $orderIds)
                ->order('id', 'desc')
                ->limit(30)
                ->select()
                ->toArray();
            foreach ($complaintsRaw as $cp) {
                $isPrivate = (int)($cp['is_private'] ?? 1) === 1;
                if ($isPrivate && !$viewerCaps['can_view_private_complaints']) {
                    $maskedPrivateComplaintCount++;
                    $complaints[] = [
                        'id' => (int)$cp['id'],
                        'complaint_sn' => (string)($cp['complaint_sn'] ?? ''),
                        'order_id' => (int)($cp['order_id'] ?? 0),
                        'status' => (int)($cp['status'] ?? 0),
                        'is_private' => 1,
                        'is_masked' => 1,
                        'title' => '【私密投诉已脱敏】',
                        'content' => '私密投诉内容仅售后专岗与授权管理员可见',
                        'create_time' => (int)($cp['create_time'] ?? 0),
                    ];
                    continue;
                }
                $cp['is_masked'] = 0;
                $complaints[] = $cp;
            }
        }

        // 右侧决策栏风险与阻塞汇总
        $risks = [];
        if ((int)($summary['dispute_status'] ?? 0) === 1) {
            $risks[] = ['code' => 'dispute_frozen', 'level' => 'danger', 'title' => '关系争议冻结中', 'desc' => '已暂停敏感变更与非出资访问，需管理员审计核实'];
        }
        $activeObjections = array_filter($objections, static fn (array $o) => in_array((string)($o['status'] ?? ''), ['pending', 'verifying', 'escalated'], true));
        if (!empty($activeObjections)) {
            $risks[] = ['code' => 'refund_objection_paused', 'level' => 'danger', 'title' => '存在退款异议待核实（' . count($activeObjections) . '笔）', 'desc' => '目标退款单已暂停打款，按客服工作班次 SLA 追踪'];
        }
        $openMergeConflicts = array_filter($mergeConflicts, static fn (array $m) => (string)($m['status'] ?? '') === 'conflict_deferred');
        if (!empty($openMergeConflicts)) {
            $risks[] = ['code' => 'merge_conflict', 'level' => 'warning', 'title' => '多单合并双锁版冲突（' . count($openMergeConflicts) . '笔）', 'desc' => '需策划负责人或管理员选定唯一执行主方案'];
        }
        if ($workspaceInfo) {
            $dr = $workspaceInfo['dual_receipt'] ?? [];
            if (!empty($workspaceInfo['emergency_execute'])) {
                $risks[] = ['code' => 'ceremony_emergency_pending', 'level' => 'warning', 'title' => '仪式方案处于应急执行待补确认', 'desc' => (string)($workspaceInfo['emergency_remark'] ?: '缺席方尚未补签确认')];
            } elseif (!empty($dr['needs_supplemental_confirm'])) {
                $risks[] = ['code' => 'ceremony_supplemental_confirm', 'level' => 'warning', 'title' => '先锁版后绑定：待后加入方补确认', 'desc' => '版本 V' . (int)$workspaceInfo['program_version'] . ' 待另一半确认'];
            } elseif (empty($dr['is_locked']) && (string)($workspaceInfo['program_status'] ?? '') !== 'locked') {
                $risks[] = ['code' => 'ceremony_pending_confirm', 'level' => 'info', 'title' => '仪式方案尚未锁版', 'desc' => '可前往方案编辑页跟进双人回执'];
            }
        }
        $pendingVouchers = array_filter($orders, static fn (array $o) => (int)($o['payment_channel'] ?? 1) === 2 && !empty($o['pay_voucher']) && (int)($o['pay_voucher_status'] ?? -1) === 0);
        if (!empty($pendingVouchers)) {
            $risks[] = ['code' => 'pending_voucher', 'level' => 'warning', 'title' => '线下收款凭证待审核（' . count($pendingVouchers) . '笔）', 'desc' => '请及时核验收款凭证以锁定档期'];
        }
        if ((string)($summary['binding_stage'] ?? '') !== 'dual') {
            $risks[] = ['code' => 'unclaimed_partner', 'level' => 'info', 'title' => '另一半尚未完成认领绑定', 'desc' => '当前为' . (string)($summary['binding_stage_label'] ?? '单人筹备') . '，可由顾问/工作人员代发邀请'];
        }

        return $this->data([
            'wedding' => $summary,
            'profile' => $profile,
            'orders' => $orders,
            'payments' => $payments,
            'refunds' => $refunds,
            'invitations' => $invitations,
            'objections' => $objections,
            'workspace' => $workspaceInfo,
            'merge_conflicts' => $mergeConflicts,
            'tasks' => $tasks,
            'confirm_letters' => $confirmLetters,
            'crm' => [
                'customer' => $crmCustomer ?: null,
                'follow_records' => $followRecords,
            ],
            'tickets' => $tickets,
            'reviews' => $reviews,
            'complaints' => $complaints,
            'masked_private_complaint_count' => $maskedPrivateComplaintCount,
            'risks' => $risks,
            'viewer_caps' => $viewerCaps,
            'audit_logs' => $auditLogs,
        ]);
    }

    /**
     * V11 第四期：统一审核中心六队列实时待办索引（汇总各权威业务表，不新造孤立审批引擎）。
     */
    public function auditSummary()
    {
        $pendingVouchers = count(OrderLists::pendingVoucherIds());
        $pendingRefunds = (int)Refund::where('refund_status', Refund::STATUS_PENDING)->count();
        $pendingObjections = (int)Db::name('refund_objection')
            ->whereIn('status', ['pending', 'verifying', 'escalated'])
            ->count();
        $overdueObjections = (int)Db::name('refund_objection')
            ->where('status', 'escalated')
            ->count();
        $pendingChanges = (int)Db::name('order_change')
            ->where('change_status', 0)
            ->whereNull('delete_time')
            ->count();
        $pendingPauses = (int)Db::name('order_pause')
            ->where('pause_status', 0)
            ->whereNull('delete_time')
            ->count();
        $relationDisputes = (int)Db::name('wedding')
            ->where('dispute_status', 1)
            ->count();
        $inviteConflicts = (int)Db::name('wedding_invitation')
            ->where('status', 'conflict')
            ->count();
        $mergeConflicts = (int)Db::name('wedding_merge_request')
            ->where('status', 'conflict_deferred')
            ->count();
        $pendingReviews = (int)Db::name('review')
            ->where('status', 0)
            ->whereNull('delete_time')
            ->count();
        $pendingWorks = (int)Db::name('staff_work')
            ->where('audit_status', 0)
            ->whereNull('delete_time')
            ->count();
        $pendingCertificates = (int)Db::name('staff_certificate')
            ->where('verify_status', 0)
            ->whereNull('delete_time')
            ->count();
        $pendingDynamics = (int)Db::name('dynamic')
            ->where('status', 0)
            ->whereNull('delete_time')
            ->count();

        $counts = [
            'pending_vouchers' => $pendingVouchers,
            'pending_refunds' => $pendingRefunds,
            'pending_objections' => $pendingObjections,
            'overdue_objections' => $overdueObjections,
            'pending_changes' => $pendingChanges,
            'pending_pauses' => $pendingPauses,
            'relation_disputes' => $relationDisputes,
            'invite_conflicts' => $inviteConflicts,
            'merge_conflicts' => $mergeConflicts,
            'pending_reviews' => $pendingReviews,
            'pending_works' => $pendingWorks,
            'pending_certificates' => $pendingCertificates,
            'pending_dynamics' => $pendingDynamics,
        ];

        $queues = [
            [
                'key' => 'voucher',
                'label' => '线下收款凭证',
                'count' => $pendingVouchers,
                'urgent' => $pendingVouchers > 0,
                'target_menu_key' => 'page.order.lists',
                'query' => ['biz_scope' => 'all', 'has_voucher_pending' => 1],
            ],
            [
                'key' => 'refund_objection',
                'label' => '退款与异议核实',
                'count' => $pendingRefunds + $pendingObjections,
                'sub' => $pendingObjections > 0 ? ("含 {$pendingObjections} 笔异议" . ($overdueObjections > 0 ? " / {$overdueObjections} 超时升级" : '')) : '',
                'urgent' => $pendingObjections > 0 || $overdueObjections > 0,
                'target_menu_key' => 'page.order.refund',
                'query' => $pendingObjections > 0 ? ['tab' => 'objection'] : ['refund_status' => 0],
            ],
            [
                'key' => 'change_pause',
                'label' => '改期与暂停审核',
                'count' => $pendingChanges + $pendingPauses,
                'sub' => "改期 {$pendingChanges} · 暂停 {$pendingPauses}",
                'urgent' => false,
                'target_menu_key' => $pendingChanges >= $pendingPauses ? 'page.order.change' : 'page.order.pause',
                'query' => $pendingChanges >= $pendingPauses ? ['change_status' => 0] : ['pause_status' => 0],
            ],
            [
                'key' => 'relation_dispute',
                'label' => '关系争议与合并冲突',
                'count' => $relationDisputes + $inviteConflicts + $mergeConflicts,
                'sub' => "冻结 {$relationDisputes} · 认领冲突 {$inviteConflicts} · 合并冲突 {$mergeConflicts}",
                'urgent' => ($relationDisputes + $inviteConflicts + $mergeConflicts) > 0,
                'target_menu_key' => 'page.order.lists',
                'query' => ['biz_scope' => 'normal'],
            ],
            [
                'key' => 'review',
                'label' => '评价与双人主评待审',
                'count' => $pendingReviews,
                'urgent' => false,
                'target_menu_key' => 'page.review.hub',
                'query' => ['status' => 0],
            ],
            [
                'key' => 'staff_material',
                'label' => '人员材料与动态待审',
                'count' => $pendingWorks + $pendingCertificates + $pendingDynamics,
                'sub' => "作品 {$pendingWorks} · 证书 {$pendingCertificates} · 动态 {$pendingDynamics}",
                'urgent' => false,
                'target_menu_key' => 'page.staff.work',
                'query' => ['audit_status' => 0],
            ],
        ];

        $totalPending = array_sum(array_map(static fn (array $q) => (int)$q['count'], $queues));

        return $this->data([
            'total_pending' => $totalPending,
            'counts' => $counts,
            'queues' => $queues,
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
