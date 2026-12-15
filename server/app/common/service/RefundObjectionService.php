<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\notification\Notification;
use app\common\model\order\Order;
use app\common\model\order\OrderLog;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use app\common\model\user\User;
use think\facade\Db;

/**
 * V11 5A 退款去向披露、一键异议单笔暂停与客服班次 SLA 计时服务。
 *
 * 定稿铁律（02-全角色权限与业务状态.md）：
 * 1. 一键异议立即暂停该笔退款执行（其他退款与婚礼其他订单不受影响），已打款不回写。
 * 2. 时限按后台配置的客服工作班次累计：首次响应 2 个客服工作小时，核实结论 24 个客服工作小时，非工作时间顺延。
 * 3. 超时升级主管并通知双方，绝不自动放款。
 */
class RefundObjectionService
{
    public const CONFIG_TYPE = 'customer_service_sla';

    public const STATUS_PENDING = 'pending';
    public const STATUS_VERIFYING = 'verifying';
    public const STATUS_ESCALATED = 'escalated';
    public const STATUS_RESOLVED_RESUME = 'resolved_resume';
    public const STATUS_RESOLVED_REJECT = 'resolved_reject';
    public const STATUS_CANCELLED = 'cancelled';

    public static function defaultShiftConfig(): array
    {
        return [
            'enabled' => 1,
            'workdays' => [1, 2, 3, 4, 5, 6, 7], // ISO-8601: 1=周一..7=周日
            'shift_start' => '09:00',
            'shift_end' => '21:00',
            'holidays' => [],
            'first_response_hours' => 2.0,
            'verify_hours' => 24.0,
            'supervisor_admin_ids' => [],
        ];
    }

    public static function getShiftConfig(): array
    {
        $defaults = self::defaultShiftConfig();
        $workdays = ConfigService::get(self::CONFIG_TYPE, 'workdays', $defaults['workdays']);
        if (is_string($workdays)) {
            $decoded = json_decode($workdays, true);
            $workdays = is_array($decoded) ? $decoded : $defaults['workdays'];
        }
        $holidays = ConfigService::get(self::CONFIG_TYPE, 'holidays', $defaults['holidays']);
        if (is_string($holidays)) {
            $decoded = json_decode($holidays, true);
            $holidays = is_array($decoded) ? $decoded : [];
        }
        $supervisors = ConfigService::get(self::CONFIG_TYPE, 'supervisor_admin_ids', $defaults['supervisor_admin_ids']);
        if (is_string($supervisors)) {
            $decoded = json_decode($supervisors, true);
            $supervisors = is_array($decoded) ? $decoded : [];
        }

        $workdays = array_values(array_unique(array_filter(
            array_map('intval', is_array($workdays) ? $workdays : $defaults['workdays']),
            static fn (int $d): bool => $d >= 1 && $d <= 7
        )));
        if (empty($workdays)) {
            $workdays = $defaults['workdays'];
        }

        $start = self::normalizeTimeStr((string)ConfigService::get(self::CONFIG_TYPE, 'shift_start', $defaults['shift_start']), '09:00');
        $end = self::normalizeTimeStr((string)ConfigService::get(self::CONFIG_TYPE, 'shift_end', $defaults['shift_end']), '21:00');
        if (self::timeToMinutes($end) <= self::timeToMinutes($start)) {
            $start = '09:00';
            $end = '21:00';
        }

        return [
            'enabled' => (int)ConfigService::get(self::CONFIG_TYPE, 'enabled', 1),
            'workdays' => $workdays,
            'shift_start' => $start,
            'shift_end' => $end,
            'holidays' => array_values(array_unique(array_filter(array_map('trim', is_array($holidays) ? $holidays : [])))),
            'first_response_hours' => max(0.5, (float)ConfigService::get(self::CONFIG_TYPE, 'first_response_hours', 2)),
            'verify_hours' => max(1.0, (float)ConfigService::get(self::CONFIG_TYPE, 'verify_hours', 24)),
            'supervisor_admin_ids' => array_values(array_unique(array_filter(array_map('intval', is_array($supervisors) ? $supervisors : [])))),
        ];
    }

    public static function saveShiftConfig(array $params): array
    {
        $current = self::getShiftConfig();
        $workdays = $params['workdays'] ?? $current['workdays'];
        if (is_string($workdays)) {
            $workdays = json_decode($workdays, true) ?: $current['workdays'];
        }
        $workdays = array_values(array_unique(array_filter(
            array_map('intval', (array)$workdays),
            static fn (int $d): bool => $d >= 1 && $d <= 7
        )));
        if (empty($workdays)) {
            throw new \InvalidArgumentException('至少需配置一个客服工作日');
        }
        $start = self::normalizeTimeStr((string)($params['shift_start'] ?? $current['shift_start']), '');
        $end = self::normalizeTimeStr((string)($params['shift_end'] ?? $current['shift_end']), '');
        if ($start === '' || $end === '' || self::timeToMinutes($end) <= self::timeToMinutes($start)) {
            throw new \InvalidArgumentException('班次结束时间必须晚于开始时间');
        }

        $holidays = $params['holidays'] ?? $current['holidays'];
        if (is_string($holidays)) {
            $holidays = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $holidays) ?: []));
        }
        $holidays = array_values(array_unique(array_filter(
            array_map('trim', (array)$holidays),
            static fn (string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        )));

        $supervisors = $params['supervisor_admin_ids'] ?? $current['supervisor_admin_ids'];
        if (is_string($supervisors)) {
            $supervisors = json_decode($supervisors, true) ?: [];
        }
        $supervisors = array_values(array_unique(array_filter(array_map('intval', (array)$supervisors))));

        $firstHours = max(0.5, round((float)($params['first_response_hours'] ?? $current['first_response_hours']), 2));
        $verifyHours = max($firstHours, round((float)($params['verify_hours'] ?? $current['verify_hours']), 2));

        ConfigService::set(self::CONFIG_TYPE, 'enabled', (int)($params['enabled'] ?? 1));
        ConfigService::set(self::CONFIG_TYPE, 'workdays', json_encode($workdays));
        ConfigService::set(self::CONFIG_TYPE, 'shift_start', $start);
        ConfigService::set(self::CONFIG_TYPE, 'shift_end', $end);
        ConfigService::set(self::CONFIG_TYPE, 'holidays', json_encode($holidays));
        ConfigService::set(self::CONFIG_TYPE, 'first_response_hours', $firstHours);
        ConfigService::set(self::CONFIG_TYPE, 'verify_hours', $verifyHours);
        ConfigService::set(self::CONFIG_TYPE, 'supervisor_admin_ids', json_encode($supervisors));

        return self::getShiftConfig();
    }

    /**
     * 按客服工作班次计算截止时间戳（纯函数，Asia/Shanghai）。
     * 示例：09:00-21:00 在岗，周一 20:30 提交 -> 2h=周二 10:30，24h=周三 20:30；遇休班/节假日顺延。
     */
    public static function calculateWorkingDeadline(int $startTs, float $workingHours, array $shiftConfig): int
    {
        $remainingSeconds = (int)round(max(0.0, $workingHours) * 3600);
        if ($remainingSeconds === 0) {
            return $startTs;
        }

        $tz = new \DateTimeZone('Asia/Shanghai');
        $workdays = array_map('intval', (array)($shiftConfig['workdays'] ?? [1, 2, 3, 4, 5, 6, 7]));
        if (empty($workdays)) {
            $workdays = [1, 2, 3, 4, 5, 6, 7];
        }
        $holidaySet = array_flip(array_map('trim', (array)($shiftConfig['holidays'] ?? [])));
        $startStr = self::normalizeTimeStr((string)($shiftConfig['shift_start'] ?? '09:00'), '09:00');
        $endStr = self::normalizeTimeStr((string)($shiftConfig['shift_end'] ?? '21:00'), '21:00');
        [$startH, $startM] = array_map('intval', explode(':', $startStr));
        [$endH, $endM] = array_map('intval', explode(':', $endStr));
        if (($endH * 60 + $endM) <= ($startH * 60 + $startM)) {
            $startH = 9;
            $startM = 0;
            $endH = 21;
            $endM = 0;
        }

        $cursor = (new \DateTimeImmutable('@' . $startTs))->setTimezone($tz);
        $dayCursor = $cursor->setTime(0, 0, 0);

        for ($guard = 0; $guard < 366; $guard++) {
            $dateStr = $dayCursor->format('Y-m-d');
            $isoDow = (int)$dayCursor->format('N');
            if (in_array($isoDow, $workdays, true) && !isset($holidaySet[$dateStr])) {
                $shiftStartTs = $dayCursor->setTime($startH, $startM, 0)->getTimestamp();
                $shiftEndTs = $dayCursor->setTime($endH, $endM, 0)->getTimestamp();
                $effectiveStart = max($startTs, $shiftStartTs);
                if ($effectiveStart < $shiftEndTs) {
                    $available = $shiftEndTs - $effectiveStart;
                    if ($remainingSeconds <= $available) {
                        return $effectiveStart + $remainingSeconds;
                    }
                    $remainingSeconds -= $available;
                }
            }
            $dayCursor = $dayCursor->modify('+1 day');
        }

        return $startTs + (int)round($workingHours * 3600);
    }

    /**
     * 5A 退款高危确认抽屉数据：展示分笔实付来源、原路退回对象、待核实标记与实时知会伴侣。
     */
    public static function buildRefundPreview(int $orderId, int $actorUserId): array
    {
        $access = WeddingAccessService::canAccessOrder($actorUserId, $orderId);
        if (!$access['allowed'] || !$access['can_view_order']) {
            throw new \RuntimeException('无权查看该订单的退款信息');
        }

        $order = Order::with(['items'])->find($orderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $refundable = OrderRefundService::getRefundableAmount($orderId);
        $payments = Payment::where('order_id', $orderId)
            ->where('pay_status', Payment::STATUS_PAID)
            ->order('id', 'asc')
            ->select();

        $payerIds = [];
        foreach ($payments as $p) {
            $pid = (int)($p->payer_user_id ?: $p->user_id);
            if ($pid > 0) {
                $payerIds[] = $pid;
            }
        }
        $userNames = !empty($payerIds)
            ? User::whereIn('id', array_unique($payerIds))->column('nickname', 'id')
            : [];

        $destinations = [];
        $hasNonSelf = false;
        $hasUnverified = false;
        foreach ($payments as $p) {
            $rem = $p->getRefundableAmount();
            if ($rem <= 0) {
                continue;
            }
            $payerUid = (int)($p->payer_user_id ?: $p->user_id);
            $isSelf = $payerUid > 0 && $payerUid === $actorUserId;
            if (!$isSelf) {
                $hasNonSelf = true;
            }
            $verified = (int)($p->payer_verified ?? 1) === 1;
            if (!$verified) {
                $hasUnverified = true;
            }
            $payerName = trim((string)($p->payer_name ?: ($userNames[$payerUid] ?? '')));
            if ($payerName === '') {
                $payerName = $isSelf ? '本人' : '原付款人';
            }
            $payWay = (int)$p->pay_way;
            $destDesc = $payWay === Payment::WAY_WECHAT
                ? ($payerName . ' · 微信原路退回')
                : ($verified
                    ? ($payerName . ' · 线下原渠道核实退回')
                    : '原付款人待财务核实后原渠道退回');

            $destinations[] = [
                'payment_id' => (int)$p->id,
                'payment_sn' => (string)$p->payment_sn,
                'pay_way' => $payWay,
                'pay_way_desc' => Payment::getPayWayText($payWay),
                'amount' => $rem,
                'payer_user_id' => $payerUid,
                'payer_name' => $payerName,
                'is_self_paid' => $isSelf,
                'payer_verified' => $verified,
                'destination_desc' => $destDesc,
            ];
        }

        $notifyPartner = null;
        if ((int)$access['partner_user_id'] > 0 && (int)$access['wedding_id'] > 0) {
            $pm = Db::name('wedding_member')
                ->where('wedding_id', (int)$access['wedding_id'])
                ->where('user_id', (int)$access['partner_user_id'])
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->find();
            if ($pm) {
                $notifyPartner = [
                    'user_id' => (int)$pm['user_id'],
                    'display_name' => (string)($pm['display_name'] ?: WeddingAccessService::roleLabel((string)$pm['seat_role'])),
                    'seat_role_label' => WeddingAccessService::roleLabel((string)$pm['seat_role']),
                ];
            }
        }

        $existingRefund = Refund::where('order_id', $orderId)
            ->whereIn('refund_status', Refund::getPendingStatuses())
            ->order('id', 'desc')
            ->find();

        $firstItem = $order->items[0] ?? null;
        $title = $firstItem
            ? trim(($firstItem->package_name ?: '婚庆服务') . ($firstItem->staff_name ? ' · ' . $firstItem->staff_name : ''))
            : '婚庆订单';

        return [
            'order_id' => $orderId,
            'order_sn' => (string)$order->order_sn,
            'order_title' => $title,
            'refundable_amount' => $refundable,
            'has_non_self_payer' => $hasNonSelf,
            'has_unverified_payer' => $hasUnverified,
            'destinations' => $destinations,
            'notify_partner' => $notifyPartner,
            'existing_refund_id' => (int)($existingRefund->id ?? 0),
            'existing_refund_status' => (int)($existingRefund->refund_status ?? -1),
        ];
    }

    /**
     * 一键提出退款异议：
     * - 立即原子暂停本笔 refund_id（objection_paused = 1），不影响同婚礼其他退款或订单；
     * - 已打款（STATUS_COMPLETED）拒绝暂停并保留原始打款事实；
     * - 计时按当前客服班次快照计算 first_response_deadline(2h) 与 verify_deadline(24h)。
     */
    public static function submitObjection(
        int $refundId,
        int $userId,
        string $reason,
        array $images = [],
        ?int $now = null
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('请填写异议说明');
        }
        $now = $now ?? time();
        $shift = self::getShiftConfig();
        $notifyUsers = [];
        $objectionData = null;

        Db::transaction(function () use ($refundId, $userId, $reason, $images, $now, $shift, &$notifyUsers, &$objectionData): void {
            $lookup = Refund::where('id', $refundId)->find();
            if (!$lookup) {
                throw new \RuntimeException('退款申请不存在');
            }
            $orderId = (int)$lookup->order_id;
            $access = WeddingAccessService::canAccessOrder($userId, $orderId);
            if (!$access['allowed'] || !$access['can_object_refund']) {
                throw new \RuntimeException('无权对该退款申请提出异议');
            }

            // 与 OrderRefundService 保持统一锁顺序：先锁 order 再锁 refund
            Order::where('id', $orderId)->lock(true)->find();
            $refund = Refund::where('id', $refundId)->lock(true)->find();
            if (!$refund) {
                throw new \RuntimeException('退款申请不存在');
            }

            $status = (int)$refund->refund_status;
            if ($status === Refund::STATUS_COMPLETED) {
                throw new \RuntimeException('该笔退款已完成打款，无法暂停执行，原始打款记录保持不变');
            }
            if ($status === Refund::STATUS_REJECTED) {
                throw new \RuntimeException('该笔退款申请已驳回，无需提出异议');
            }

            // 幂等：已有生效中异议直接返回
            if ((int)$refund->objection_paused === 1 && (int)$refund->active_objection_id > 0) {
                $existing = Db::name('refund_objection')->where('id', (int)$refund->active_objection_id)->find();
                if ($existing) {
                    $objectionData = self::formatObjectionRow($existing);
                    return;
                }
            }

            $firstDeadline = self::calculateWorkingDeadline($now, (float)$shift['first_response_hours'], $shift);
            $verifyDeadline = self::calculateWorkingDeadline($now, (float)$shift['verify_hours'], $shift);
            $objectionSn = 'OBJ' . date('ymdHis', $now) . strtoupper(bin2hex(random_bytes(3)));

            $objId = (int)Db::name('refund_objection')->insertGetId([
                'objection_sn' => $objectionSn,
                'refund_id' => $refundId,
                'order_id' => $orderId,
                'wedding_id' => (int)$access['wedding_id'],
                'user_id' => $userId,
                'status' => self::STATUS_PENDING,
                'reason' => mb_substr($reason, 0, 500),
                'evidence_images' => json_encode(array_values(array_slice($images, 0, 9)), JSON_UNESCAPED_UNICODE),
                'shift_snapshot' => json_encode($shift, JSON_UNESCAPED_UNICODE),
                'submitted_at' => $now,
                'first_response_deadline' => $firstDeadline,
                'verify_deadline' => $verifyDeadline,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $refund->objection_paused = 1;
            $refund->active_objection_id = $objId;
            $refund->update_time = $now;
            $refund->save();

            OrderLog::addLog(
                $orderId,
                OrderLog::OPERATOR_USER,
                $userId,
                'refund_objection',
                (int)$refund->refund_status,
                (int)$refund->refund_status,
                '提出退款异议并暂停本笔退款执行：' . mb_substr($reason, 0, 200)
            );
            WeddingRelationService::logAudit(
                (int)$access['wedding_id'],
                $orderId,
                'refund_objection',
                $objId,
                'submit_objection',
                'user',
                $userId,
                ['refund_status' => $status, 'objection_paused' => 0],
                ['objection_paused' => 1, 'first_response_deadline' => $firstDeadline, 'verify_deadline' => $verifyDeadline],
                $reason
            );

            $notifyUsers = WeddingAccessService::getOrderRecipientUserIds($orderId, 'refund_objection', $userId);
            $objectionData = self::formatObjectionRow(Db::name('refund_objection')->where('id', $objId)->find());
        });

        foreach ($notifyUsers as $uid) {
            StationNotificationService::send(
                $uid,
                Notification::TYPE_ORDER,
                '退款申请已因异议暂停执行',
                sprintf('退款单 #%d 已收到异议，本笔打款已立即暂停并交由客服限时核实，其他订单不受影响。', $refundId),
                'refund_objection',
                (int)($objectionData['id'] ?? $refundId),
                $userId,
                ['event' => 'refund_objection_submitted', 'instance' => $refundId . ':' . ($objectionData['id'] ?? 0) . ':' . $uid]
            );
        }

        return $objectionData;
    }

    /**
     * 客服首次响应（进入核实中）。
     */
    public static function firstRespond(int $objectionId, int $adminId, string $note = '', ?int $now = null): array
    {
        $now = $now ?? time();
        return Db::transaction(function () use ($objectionId, $adminId, $note, $now): array {
            $row = Db::name('refund_objection')->where('id', $objectionId)->lock(true)->find();
            if (!$row) {
                throw new \RuntimeException('异议记录不存在');
            }
            if (!in_array((string)$row['status'], [self::STATUS_PENDING, self::STATUS_ESCALATED], true)) {
                return self::formatObjectionRow($row);
            }
            Db::name('refund_objection')->where('id', $objectionId)->update([
                'status' => self::STATUS_VERIFYING,
                'first_responded_at' => (int)($row['first_responded_at'] ?: $now),
                'handler_admin_id' => $adminId,
                'resolution_note' => trim($note) !== '' ? mb_substr(trim($note), 0, 500) : (string)$row['resolution_note'],
                'update_time' => $now,
            ]);
            WeddingRelationService::logAudit(
                (int)$row['wedding_id'],
                (int)$row['order_id'],
                'refund_objection',
                $objectionId,
                'first_respond',
                'admin',
                $adminId,
                ['status' => $row['status']],
                ['status' => self::STATUS_VERIFYING],
                $note
            );
            return self::formatObjectionRow(Db::name('refund_objection')->where('id', $objectionId)->find());
        });
    }

    /**
     * 客服核实裁定：
     * - decision = 'resume': 解除暂停，允许财务后续执行本笔退款（不自动放款）；
     * - decision = 'reject_refund': 核实异议成立，驳回未执行的退款申请并恢复原订单状态。
     */
    public static function resolveObjection(
        int $objectionId,
        int $adminId,
        string $decision,
        string $note = '',
        ?int $now = null
    ): array {
        if (!in_array($decision, ['resume', 'reject_refund'], true)) {
            throw new \InvalidArgumentException('无效的核实结论');
        }
        $note = trim($note);
        if ($note === '') {
            throw new \InvalidArgumentException('请填写核实结论说明');
        }
        $now = $now ?? time();
        $notifyUsers = [];
        $formatted = null;

        Db::transaction(function () use ($objectionId, $adminId, $decision, $note, $now, &$notifyUsers, &$formatted): void {
            $row = Db::name('refund_objection')->where('id', $objectionId)->lock(true)->find();
            if (!$row) {
                throw new \RuntimeException('异议记录不存在');
            }
            if (in_array((string)$row['status'], [self::STATUS_RESOLVED_RESUME, self::STATUS_RESOLVED_REJECT, self::STATUS_CANCELLED], true)) {
                $formatted = self::formatObjectionRow($row);
                return;
            }

            $orderId = (int)$row['order_id'];
            $refundId = (int)$row['refund_id'];
            $order = Order::where('id', $orderId)->lock(true)->find();
            $refund = Refund::where('id', $refundId)->lock(true)->find();
            if (!$refund) {
                throw new \RuntimeException('关联退款单不存在');
            }

            if ($decision === 'resume') {
                $newObjStatus = self::STATUS_RESOLVED_RESUME;
                $refund->objection_paused = 0;
                $refund->active_objection_id = 0;
                $refund->update_time = $now;
                $refund->save();
            } else {
                // 若已有部分或全部子项打款成功，禁止直接退回申请
                $completedItems = RefundItem::where('refund_id', $refundId)
                    ->whereIn('refund_status', [RefundItem::STATUS_COMPLETED, RefundItem::STATUS_PROCESSING])
                    ->count();
                if ($completedItems > 0 || (int)$refund->refund_status === Refund::STATUS_COMPLETED) {
                    throw new \RuntimeException('该退款已有在途或已打款分笔，请核实渠道结果后处理，不可直接退回');
                }
                $newObjStatus = self::STATUS_RESOLVED_REJECT;
                $refund->objection_paused = 0;
                $refund->active_objection_id = 0;
                $refund->refund_status = Refund::STATUS_REJECTED;
                $refund->audit_admin_id = $adminId;
                $refund->audit_time = $now;
                $refund->audit_remark = mb_substr('异议核实成立退回：' . $note, 0, 255);
                $refund->update_time = $now;
                $refund->save();

                if ($order && (int)$order->order_status === Order::STATUS_REFUNDING) {
                    $restoreStatus = (int)($refund->source_order_status ?: Order::STATUS_PENDING_SERVICE);
                    $order->order_status = $restoreStatus;
                    $order->update_time = $now;
                    $order->save();
                }
            }

            Db::name('refund_objection')->where('id', $objectionId)->update([
                'status' => $newObjStatus,
                'first_responded_at' => (int)($row['first_responded_at'] ?: $now),
                'resolved_at' => $now,
                'handler_admin_id' => $adminId,
                'resolution_note' => mb_substr($note, 0, 500),
                'update_time' => $now,
            ]);

            WeddingRelationService::logAudit(
                (int)$row['wedding_id'],
                $orderId,
                'refund_objection',
                $objectionId,
                'resolve_' . $decision,
                'admin',
                $adminId,
                ['status' => $row['status']],
                ['status' => $newObjStatus, 'refund_status' => (int)$refund->refund_status],
                $note
            );

            $notifyUsers = WeddingAccessService::getOrderRecipientUserIds($orderId, 'refund_objection');
            $formatted = self::formatObjectionRow(Db::name('refund_objection')->where('id', $objectionId)->find());
        });

        $title = $decision === 'resume' ? '退款异议核实完成（解除暂停）' : '退款异议核实成立（申请已退回）';
        $content = $decision === 'resume'
            ? '客服已完成退款异议核实并解除暂停，财务将按原渠道另行处理：' . $note
            : '客服已核实异议成立并退回原退款申请，订单已恢复原状态：' . $note;
        foreach ($notifyUsers as $uid) {
            StationNotificationService::send(
                $uid,
                Notification::TYPE_ORDER,
                $title,
                $content,
                'refund_objection',
                $objectionId,
                0,
                ['event' => 'refund_objection_resolved', 'instance' => $objectionId . ':' . $decision . ':' . $uid]
            );
        }

        return $formatted;
    }

    /**
     * 扫描超时未响应/未核实的异议并升级主管（不自动放款）。
     */
    public static function scanOverdueObjections(?int $now = null): array
    {
        $now = $now ?? time();
        $rows = Db::name('refund_objection')
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_VERIFYING])
            ->where(function ($query) use ($now) {
                $query->where(function ($q1) use ($now) {
                    $q1->where('status', self::STATUS_PENDING)->where('first_response_deadline', '<=', $now);
                })->whereOr(function ($q2) use ($now) {
                    $q2->where('verify_deadline', '<=', $now);
                });
            })
            ->select()
            ->toArray();

        $escalatedIds = [];
        $shift = self::getShiftConfig();
        $supervisorIds = (array)($shift['supervisor_admin_ids'] ?? []);
        $primarySupervisor = (int)($supervisorIds[0] ?? 0);

        foreach ($rows as $row) {
            $objId = (int)$row['id'];
            $updated = Db::name('refund_objection')
                ->where('id', $objId)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_VERIFYING])
                ->update([
                    'status' => self::STATUS_ESCALATED,
                    'escalated_at' => $now,
                    'escalate_admin_id' => $primarySupervisor,
                    'update_time' => $now,
                ]);
            if (!$updated) {
                continue;
            }
            $escalatedIds[] = $objId;
            WeddingRelationService::logAudit(
                (int)$row['wedding_id'],
                (int)$row['order_id'],
                'refund_objection',
                $objId,
                'sla_escalated',
                'system',
                0,
                ['status' => $row['status']],
                ['status' => self::STATUS_ESCALATED, 'escalate_admin_id' => $primarySupervisor],
                '客服班次计时超时，自动升级主管（保持暂停，不自动放款）'
            );

            foreach (WeddingAccessService::getOrderRecipientUserIds((int)$row['order_id'], 'refund_objection') as $uid) {
                StationNotificationService::send(
                    $uid,
                    Notification::TYPE_ORDER,
                    '退款异议已升级主管督办',
                    '您的退款异议已超时升级主管优先核实，本笔退款继续保持暂停。',
                    'refund_objection',
                    $objId,
                    0,
                    ['event' => 'refund_objection_escalated', 'instance' => $objId . ':' . $uid]
                );
            }
        }

        return ['escalated_count' => count($escalatedIds), 'escalated_ids' => $escalatedIds];
    }

    public static function detailByRefund(int $refundId, int $userId = 0, bool $isAdmin = false): ?array
    {
        $row = Db::name('refund_objection')->where('refund_id', $refundId)->order('id', 'desc')->find();
        if (!$row) {
            return null;
        }
        if (!$isAdmin) {
            $access = WeddingAccessService::canAccessOrder($userId, (int)$row['order_id']);
            if (!$access['allowed']) {
                return null;
            }
        }
        return self::formatObjectionRow($row);
    }

    public static function detailById(int $objectionId, int $userId = 0, bool $isAdmin = false): ?array
    {
        $row = Db::name('refund_objection')->where('id', $objectionId)->find();
        if (!$row) {
            return null;
        }
        if (!$isAdmin) {
            $access = WeddingAccessService::canAccessOrder($userId, (int)$row['order_id']);
            if (!$access['allowed']) {
                return null;
            }
        }
        return self::formatObjectionRow($row);
    }

    public static function adminLists(array $params): array
    {
        $page = max(1, (int)($params['page_no'] ?? $params['page'] ?? 1));
        $limit = min(100, max(1, (int)($params['page_size'] ?? $params['limit'] ?? 20)));
        $status = trim((string)($params['status'] ?? ''));
        $refundId = (int)($params['refund_id'] ?? 0);

        $query = Db::name('refund_objection');
        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($refundId > 0) {
            $query->where('refund_id', $refundId);
        }

        $total = (int)$query->count();
        $rows = $query->order('id', 'desc')->page($page, $limit)->select()->toArray();
        $lists = array_map(static fn (array $r) => self::formatObjectionRow($r), $rows);

        return [
            'lists' => $lists,
            'count' => $total,
            'page_no' => $page,
            'page_size' => $limit,
        ];
    }

    public static function statusText(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => '待客服首响',
            self::STATUS_VERIFYING => '客服核实中',
            self::STATUS_ESCALATED => '超时已升级主管',
            self::STATUS_RESOLVED_RESUME => '核实完成·解除暂停',
            self::STATUS_RESOLVED_REJECT => '异议成立·退回退款',
            self::STATUS_CANCELLED => '已撤回',
            default => '未知',
        };
    }

    public static function formatObjectionRow(array $row): array
    {
        $now = time();
        $status = (string)$row['status'];
        $isOverdue = ($status === self::STATUS_PENDING && (int)$row['first_response_deadline'] > 0 && $now > (int)$row['first_response_deadline'])
            || (in_array($status, [self::STATUS_PENDING, self::STATUS_VERIFYING], true) && (int)$row['verify_deadline'] > 0 && $now > (int)$row['verify_deadline'])
            || $status === self::STATUS_ESCALATED;

        $applicantName = (string)(User::where('id', (int)$row['user_id'])->value('nickname') ?: '新人/出资人');
        $images = json_decode((string)($row['evidence_images'] ?? '[]'), true);
        $shift = json_decode((string)($row['shift_snapshot'] ?? 'null'), true);

        return [
            'id' => (int)$row['id'],
            'objection_sn' => (string)$row['objection_sn'],
            'refund_id' => (int)$row['refund_id'],
            'order_id' => (int)$row['order_id'],
            'wedding_id' => (int)$row['wedding_id'],
            'user_id' => (int)$row['user_id'],
            'applicant_name' => $applicantName,
            'status' => $status,
            'status_text' => self::statusText($status),
            'reason' => (string)$row['reason'],
            'evidence_images' => is_array($images) ? $images : [],
            'submitted_at' => (int)$row['submitted_at'],
            'first_response_deadline' => (int)$row['first_response_deadline'],
            'verify_deadline' => (int)$row['verify_deadline'],
            'first_responded_at' => (int)$row['first_responded_at'],
            'resolved_at' => (int)$row['resolved_at'],
            'escalated_at' => (int)$row['escalated_at'],
            'is_overdue' => $isOverdue,
            'resolution_note' => (string)($row['resolution_note'] ?? ''),
            'shift_snapshot' => is_array($shift) ? $shift : null,
        ];
    }

    private static function normalizeTimeStr(string $value, string $fallback): string
    {
        $value = trim($value);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value)) {
            return $fallback;
        }
        return $value;
    }

    private static function timeToMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $m;
    }
}
