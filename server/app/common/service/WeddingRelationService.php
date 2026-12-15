<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\notification\Notification;
use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\user\User;
use think\facade\Db;

/**
 * V11 双人绑定、双人认领卡、代办接管、关系解除与后台审计纠偏服务。
 */
class WeddingRelationService
{
    public const INVITE_TTL_SECONDS = 7 * 86400;

    private static function generateCode(string $prefix = 'W'): string
    {
        return $prefix . strtoupper(bin2hex(random_bytes(4)));
    }

    public static function logAudit(
        int $weddingId,
        int $orderId,
        string $targetType,
        int $targetId,
        string $action,
        string $operatorType,
        int $operatorId,
        array $before = [],
        array $after = [],
        string $reason = '',
        array $evidence = []
    ): void {
        Db::name('wedding_audit_log')->insert([
            'wedding_id' => $weddingId,
            'order_id' => $orderId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $action,
            'operator_type' => $operatorType,
            'operator_id' => $operatorId,
            'before_snapshot' => !empty($before) ? json_encode($before, JSON_UNESCAPED_UNICODE) : '',
            'after_snapshot' => !empty($after) ? json_encode($after, JSON_UNESCAPED_UNICODE) : '',
            'reason' => mb_substr(trim($reason), 0, 500),
            'evidence_json' => !empty($evidence) ? json_encode($evidence, JSON_UNESCAPED_UNICODE) : '',
            'create_time' => time(),
        ]);
    }

    /**
     * 创建或复用邀请 / 双人认领卡。
     *
     * params:
     * - wedding_id | order_id
     * - invite_kind: partner | dual_claim | admin_invite
     * - target_role: groom | bride | any
     * - my_role: groom | bride (当发起人尚未选定席位时先锁定本人席位)
     * - inviter_type: user | proxy | staff | admin
     * - inviter_id: int
     * - expected_mobile, expected_name
     */
    public static function createInvitation(array $params): array
    {
        $inviterType = trim((string)($params['inviter_type'] ?? 'user'));
        $inviterId = (int)($params['inviter_id'] ?? 0);
        $inviteKind = trim((string)($params['invite_kind'] ?? 'partner'));
        if (!in_array($inviteKind, ['partner', 'dual_claim', 'admin_invite'], true)) {
            $inviteKind = 'partner';
        }
        $weddingId = (int)($params['wedding_id'] ?? 0);
        $orderId = (int)($params['order_id'] ?? 0);
        $myRole = trim((string)($params['my_role'] ?? ''));
        $targetRole = trim((string)($params['target_role'] ?? 'any'));
        $expectedMobile = trim((string)($params['expected_mobile'] ?? ''));
        $expectedName = trim((string)($params['expected_name'] ?? ''));
        $forceNew = !empty($params['force_new']);

        return Db::transaction(function () use (
            $inviterType, $inviterId, $inviteKind, $weddingId, $orderId,
            $myRole, $targetRole, $expectedMobile, $expectedName, $forceNew
        ): array {
            if ($weddingId <= 0 && $orderId > 0) {
                $order = Order::where('id', $orderId)->lock(true)->find();
                if (!$order || !WeddingAccessService::isWeddingEligibleOrder($order)) {
                    throw new \RuntimeException('该订单不支持发起婚礼邀请或认领');
                }
                $ensured = WeddingAccessService::ensureWeddingForOrder($order, [
                    'source' => $inviterType === 'staff' ? 'staff_claim' : ($inviterType === 'admin' ? 'admin_invite' : 'invite'),
                    'admin_id' => $inviterType === 'admin' ? $inviterId : 0,
                ]);
                if (!$ensured) {
                    throw new \RuntimeException('无法为当前订单建立婚礼档案');
                }
                $weddingId = (int)$ensured['id'];
            }

            $wedding = Db::name('wedding')->where('id', $weddingId)->lock(true)->find();
            if (!$wedding) {
                throw new \RuntimeException('婚礼档案不存在');
            }
            if ((int)$wedding['dispute_status'] === 1 && $inviterType !== 'admin') {
                throw new \RuntimeException('当前婚礼处于关系核实冻结状态，暂不可发出新邀请');
            }

            // 权限校验 + 若发起新人尚未明确新郎/新娘席位，先锁定发起人席位
            if (in_array($inviterType, ['user', 'proxy'], true)) {
                $selfMember = Db::name('wedding_member')
                    ->where('wedding_id', $weddingId)
                    ->where('user_id', $inviterId)
                    ->where('member_status', WeddingAccessService::STATUS_JOINED)
                    ->lock(true)
                    ->find();
                if (!$selfMember) {
                    throw new \RuntimeException('当前身份无权发起该婚礼的邀请');
                }
                if ((string)$selfMember['seat_role'] === WeddingAccessService::ROLE_PROXY) {
                    $inviterType = 'proxy';
                    $inviteKind = 'dual_claim';
                    $targetRole = in_array($targetRole, [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE], true)
                        ? $targetRole
                        : 'any';
                } else {
                    $currentSeat = (string)$selfMember['seat_role'];
                    if ($currentSeat === WeddingAccessService::ROLE_UNASSIGNED) {
                        if (!in_array($myRole, [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE], true)) {
                            throw new \RuntimeException('请先选择您的婚礼身份（新郎或新娘）');
                        }
                        self::assignSeatForUnassignedMember($weddingId, (int)$selfMember['id'], $inviterId, $myRole);
                        $currentSeat = $myRole;
                    }
                    $targetRole = $currentSeat === WeddingAccessService::ROLE_GROOM
                        ? WeddingAccessService::ROLE_BRIDE
                        : WeddingAccessService::ROLE_GROOM;
                }
            } elseif (!in_array($targetRole, [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE, 'any'], true)) {
                $targetRole = 'any';
            }

            // 校验目标席位是否仍有空缺
            $occupied = self::occupiedCoupleRoles($weddingId);
            if ($targetRole !== 'any' && isset($occupied[$targetRole])) {
                throw new \RuntimeException(WeddingAccessService::roleLabel($targetRole) . '席位已被认领，无需重复邀请');
            }
            if ($targetRole === 'any' && count($occupied) >= 2) {
                throw new \RuntimeException('新郎与新娘席位均已认领完成');
            }

            $now = time();
            // 复用有效同目标邀请，防止服务人员/新人反复点开刷出重复任务
            if (!$forceNew) {
                $existing = Db::name('wedding_invitation')
                    ->where('wedding_id', $weddingId)
                    ->where('invite_kind', $inviteKind)
                    ->where('target_role', $targetRole)
                    ->whereIn('status', ['sent', 'opened'])
                    ->where('expire_time', '>', $now)
                    ->order('id', 'desc')
                    ->find();
                if ($existing) {
                    return self::formatInvitationRow($existing, $wedding);
                }
            }

            $code = self::generateCode($inviteKind === 'dual_claim' ? 'CLM' : 'INV');
            $expireTime = $now + self::INVITE_TTL_SECONDS;
            $invId = (int)Db::name('wedding_invitation')->insertGetId([
                'invite_code' => $code,
                'wedding_id' => $weddingId,
                'order_id' => $orderId,
                'invite_kind' => $inviteKind,
                'target_role' => $targetRole,
                'expected_mobile' => mb_substr($expectedMobile, 0, 32),
                'expected_name' => mb_substr($expectedName, 0, 64),
                'inviter_type' => $inviterType,
                'inviter_id' => $inviterId,
                'status' => 'sent',
                'expire_time' => $expireTime,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $row = Db::name('wedding_invitation')->where('id', $invId)->find();
            self::logAudit($weddingId, $orderId, 'invitation', $invId, 'create_invite', $inviterType, $inviterId, [], [
                'invite_code' => $code,
                'invite_kind' => $inviteKind,
                'target_role' => $targetRole,
            ]);

            return self::formatInvitationRow($row, $wedding);
        });
    }

    /**
     * 脱敏预览邀请卡（支持未登录查看脱敏摘要，绝不泄露完整手机号与隐私资料）。
     */
    public static function previewInvitation(string $inviteCode, int $viewerUserId = 0): array
    {
        $code = strtoupper(trim($inviteCode));
        if ($code === '') {
            throw new \RuntimeException('邀请码无效');
        }
        $inv = Db::name('wedding_invitation')->where('invite_code', $code)->find();
        if (!$inv) {
            throw new \RuntimeException('邀请链接不存在或已失效');
        }

        $now = time();
        $status = (string)$inv['status'];
        if (in_array($status, ['sent', 'opened'], true) && (int)$inv['expire_time'] > 0 && (int)$inv['expire_time'] <= $now) {
            Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
                'status' => 'expired',
                'update_time' => $now,
            ]);
            $status = 'expired';
            $inv['status'] = 'expired';
        } elseif ($status === 'sent') {
            Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
                'status' => 'opened',
                'opened_at' => (int)($inv['opened_at'] ?: $now),
                'update_time' => $now,
            ]);
            $status = 'opened';
            $inv['status'] = 'opened';
        }

        $weddingId = (int)$inv['wedding_id'];
        $wedding = Db::name('wedding')->where('id', $weddingId)->find();
        if (!$wedding) {
            throw new \RuntimeException('关联婚礼已失效');
        }

        $occupied = self::occupiedCoupleRoles($weddingId);
        $occupiedRoles = array_keys($occupied);
        $availableRoles = [];
        foreach ([WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE] as $r) {
            if (!isset($occupied[$r]) && ($inv['target_role'] === 'any' || $inv['target_role'] === $r)) {
                $availableRoles[] = $r;
            }
        }

        $alreadyJoined = false;
        $mySeatRole = '';
        if ($viewerUserId > 0) {
            foreach ($occupied as $r => $uid) {
                if ((int)$uid === $viewerUserId) {
                    $alreadyJoined = true;
                    $mySeatRole = $r;
                    break;
                }
            }
        }

        $hasActiveProxy = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('seat_role', WeddingAccessService::ROLE_PROXY)
            ->where('member_status', WeddingAccessService::STATUS_JOINED)
            ->count() > 0;

        $inviterName = self::resolveInviterMaskedName($inv);
        $inviterRoleLabel = match ((string)$inv['inviter_type']) {
            'proxy' => '代办人',
            'staff' => '服务人员',
            'admin' => '婚礼顾问',
            default => '伴侣',
        };

        return [
            'invite_code' => $code,
            'invite_kind' => (string)$inv['invite_kind'],
            'target_role' => (string)$inv['target_role'],
            'status' => $status,
            'status_text' => self::inviteStatusText($status),
            'wedding_id' => $weddingId,
            'wedding_title' => (string)($wedding['title'] ?: '我们的婚礼'),
            'event_date' => (string)($wedding['event_date'] ?? ''),
            'venue_name' => (string)($wedding['venue_name'] ?? ''),
            'inviter_name' => $inviterName,
            'inviter_role_label' => $inviterRoleLabel,
            'available_roles' => $availableRoles,
            'occupied_roles' => $occupiedRoles,
            'requires_mobile_verify' => trim((string)$inv['expected_mobile']) !== '',
            'expected_mobile_masked' => WeddingAccessService::maskMobile((string)$inv['expected_mobile']),
            'is_proxy_handover' => $hasActiveProxy && empty($occupiedRoles),
            'expire_time' => (int)$inv['expire_time'],
            'already_joined' => $alreadyJoined,
            'my_seat_role' => $mySeatRole,
            'conflict_reason' => (string)($inv['conflict_reason'] ?? ''),
        ];
    }

    /**
     * 本人确认接受邀请或认领席位。
     * 严格并发保护：行锁 + 数据库唯一索引 uk_active_seat / uk_active_wedding_user / uk_active_user。
     */
    public static function acceptInvitation(
        string $inviteCode,
        int $userId,
        string $chosenRole = '',
        string $displayName = '',
        string $contactMobile = ''
    ): array {
        $code = strtoupper(trim($inviteCode));
        if ($code === '' || $userId <= 0) {
            throw new \RuntimeException('请先登录后再确认认领');
        }

        $notifyPlan = [];
        $conflictException = null;
        $result = Db::transaction(function () use (
            $code, $userId, $chosenRole, $displayName, $contactMobile, &$notifyPlan, &$conflictException
        ): array {
            $user = User::where('id', $userId)->where('is_disable', 0)->lock(true)->find();
            if (!$user) {
                throw new \RuntimeException('当前账号不可用');
            }

            $inv = Db::name('wedding_invitation')->where('invite_code', $code)->lock(true)->find();
            if (!$inv) {
                throw new \RuntimeException('邀请链接不存在');
            }

            $now = time();
            $weddingId = (int)$inv['wedding_id'];
            $wedding = Db::name('wedding')->where('id', $weddingId)->lock(true)->find();
            if (!$wedding) {
                throw new \RuntimeException('关联婚礼不存在');
            }

            // 幂等：当前用户已经作为本场新郎/新娘加入，直接返回已有结果
            $already = Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->where('user_id', $userId)
                ->whereIn('seat_role', [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE])
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->find();
            if ($already) {
                return [
                    'accepted' => true,
                    'already_joined' => true,
                    'wedding_id' => $weddingId,
                    'seat_role' => (string)$already['seat_role'],
                    'proxy_handed_over' => false,
                    'partner_bound' => count(self::occupiedCoupleRoles($weddingId)) === 2,
                ];
            }

            if ((int)$wedding['dispute_status'] === 1) {
                throw new \RuntimeException('该婚礼处于关系核实中，暂不可认领');
            }

            $status = (string)$inv['status'];
            if (in_array($status, ['revoked', 'rejected', 'expired'], true)) {
                throw new \RuntimeException('该邀请' . self::inviteStatusText($status) . '，请重新获取');
            }
            if ((int)$inv['expire_time'] > 0 && (int)$inv['expire_time'] <= $now) {
                Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
                    'status' => 'expired',
                    'update_time' => $now,
                ]);
                $conflictException = '邀请已过期，请联系对方重新发送';
                return ['accepted' => false];
            }
            if ($status === 'accepted' && (string)$inv['target_role'] !== 'any') {
                throw new \RuntimeException('该邀请已被使用');
            }
            if ($status === 'conflict') {
                throw new \RuntimeException('该邀请存在归属冲突，已转人工核实');
            }

            // 定向手机号核验：不匹配转核实，提交冲突状态与审计后再抛错（不能随事务回滚丢失）
            $expectedMobile = trim((string)($inv['expected_mobile'] ?? ''));
            $userMobile = trim((string)($user->mobile ?? ''));
            if ($expectedMobile !== '' && $userMobile !== '' && $expectedMobile !== $userMobile) {
                $reason = '认领账号手机号与预留联系方式不一致，已转人工核实';
                Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
                    'status' => 'conflict',
                    'conflict_reason' => $reason,
                    'update_time' => $now,
                ]);
                self::logAudit($weddingId, (int)$inv['order_id'], 'invitation', (int)$inv['id'], 'claim_conflict_mobile', 'user', $userId, [], [], $reason);
                $conflictException = $reason;
                return ['accepted' => false];
            }

            // 确定目标席位
            $targetRole = (string)$inv['target_role'];
            if ($targetRole === 'any') {
                if (!in_array($chosenRole, [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE], true)) {
                    throw new \RuntimeException('请选择您的婚礼身份（新郎或新娘）');
                }
                $seatRole = $chosenRole;
            } else {
                if ($chosenRole !== '' && $chosenRole !== $targetRole) {
                    throw new \RuntimeException('定向邀请仅限认领' . WeddingAccessService::roleLabel($targetRole) . '席位');
                }
                $seatRole = $targetRole;
            }

            // 禁止同一账号兼占两席（也检查当前是否已是另一席）
            $occupied = self::occupiedCoupleRoles($weddingId);
            if (in_array($userId, array_map('intval', array_values($occupied)), true)) {
                throw new \RuntimeException('同一账号不能同时认领新郎与新娘席位');
            }
            if (isset($occupied[$seatRole])) {
                $reason = WeddingAccessService::roleLabel($seatRole) . '席位已被其他账号认领，如有疑问请申请人工核实';
                self::logAudit($weddingId, (int)$inv['order_id'], 'invitation', (int)$inv['id'], 'claim_conflict_seat', 'user', $userId, [], [], $reason);
                $conflictException = $reason;
                return ['accepted' => false];
            }

            // 若另一席已加入，先校验双方伴侣关系是否存在第三者冲突
            $otherRole = $seatRole === WeddingAccessService::ROLE_GROOM
                ? WeddingAccessService::ROLE_BRIDE
                : WeddingAccessService::ROLE_GROOM;
            $otherUserId = (int)($occupied[$otherRole] ?? 0);
            if ($otherUserId > 0) {
                $partnerConflict = self::detectConflictingPartnerRelationship($userId, $otherUserId, $weddingId, (int)$inv['id']);
                if ($partnerConflict !== '') {
                    $conflictException = $partnerConflict;
                    return ['accepted' => false];
                }
            }

            // 写入婚礼成员席位（数据库唯一索引兜底防并发双占）
            $finalName = mb_substr(trim($displayName) ?: trim((string)($user->nickname ?? '')) ?: WeddingAccessService::roleLabel($seatRole), 0, 64);
            $finalMobile = mb_substr(trim($contactMobile) ?: $userMobile, 0, 32);
            $hasAnyPrimary = Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->whereIn('seat_role', [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE])
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->where('is_primary_contact', 1)
                ->count() > 0;

            try {
                Db::name('wedding_member')->insert([
                    'wedding_id' => $weddingId,
                    'seat_role' => $seatRole,
                    'active_seat_key' => $weddingId . ':' . $seatRole,
                    'active_user_key' => $weddingId . ':' . $userId,
                    'user_id' => $userId,
                    'member_status' => WeddingAccessService::STATUS_JOINED,
                    'display_name' => $finalName,
                    'contact_mobile' => $finalMobile,
                    'is_primary_contact' => $hasAnyPrimary ? 0 : 1,
                    'granted_scopes' => '',
                    'grant_expire_time' => 0,
                    'source' => (string)$inv['invite_kind'],
                    'joined_at' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                if (str_contains($e->getMessage(), '1062') || stripos($e->getMessage(), 'Duplicate') !== false) {
                    throw new \RuntimeException('该席位已被抢先认领，请刷新后查看最新状态');
                }
                throw $e;
            }

            // 11.1 代办转交：首位新人认领成功，代办人立即退出日常管理并永久保留原单与本人出资权益
            $proxyHandedOver = false;
            $activeProxies = Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->where('seat_role', WeddingAccessService::ROLE_PROXY)
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->lock(true)
                ->select()
                ->toArray();
            if (!empty($activeProxies)) {
                $proxyHandedOver = true;
                Db::name('wedding_member')
                    ->where('wedding_id', $weddingId)
                    ->where('seat_role', WeddingAccessService::ROLE_PROXY)
                    ->where('member_status', WeddingAccessService::STATUS_JOINED)
                    ->update([
                        'member_status' => WeddingAccessService::STATUS_HANDOVER_DONE,
                        'is_primary_contact' => 0,
                        'exited_at' => $now,
                        'exit_reason' => '首位新人已认领接管婚礼',
                        'update_time' => $now,
                    ]);
                foreach ($activeProxies as $p) {
                    $proxyUid = (int)$p['user_id'];
                    if ($proxyUid > 0 && $proxyUid !== $userId) {
                        $notifyPlan[] = [
                            'user_id' => $proxyUid,
                            'title' => '新人已接管婚礼筹备',
                            'content' => sprintf('%s（%s）已认领婚礼，您已退出日常筹备管理，本人原下单及出资记录可在「我的出资」持续查看。', $finalName, WeddingAccessService::roleLabel($seatRole)),
                            'target_type' => 'my_funding',
                            'target_id' => (int)($inv['order_id'] ?: 0),
                            'event' => 'wedding_proxy_handover',
                            'instance' => $weddingId . ':' . $userId . ':' . $proxyUid,
                        ];
                    }
                }
            }

            // 更新邀请消费状态：双人认领卡按席位分别消费，首人认领后保留另一空位
            $invUpdate = ['update_time' => $now, 'handled_at' => $now];
            if ($seatRole === WeddingAccessService::ROLE_GROOM) {
                $invUpdate['groom_claimed_user_id'] = $userId;
            } else {
                $invUpdate['bride_claimed_user_id'] = $userId;
            }
            $invUpdate['claimed_user_id'] = $userId;
            $invUpdate['claimed_role'] = $seatRole;

            $newOccupied = self::occupiedCoupleRoles($weddingId);
            if ($targetRole !== 'any' || count($newOccupied) >= 2) {
                $invUpdate['status'] = 'accepted';
            } else {
                $invUpdate['status'] = 'opened';
            }
            Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update($invUpdate);

            // 若双方均已就位，建立或关联伴侣关系
            $partnerBound = false;
            if (count($newOccupied) === 2) {
                $relId = self::ensurePartnerRelationship(
                    (int)$newOccupied[WeddingAccessService::ROLE_GROOM],
                    (int)$newOccupied[WeddingAccessService::ROLE_BRIDE],
                    $now
                );
                Db::name('wedding')->where('id', $weddingId)->update([
                    'relationship_id' => $relId,
                    'version' => (int)$wedding['version'] + 1,
                    'update_time' => $now,
                ]);
                $partnerBound = true;
            }

            if ($otherUserId > 0) {
                $notifyPlan[] = [
                    'user_id' => $otherUserId,
                    'title' => '另一半已加入我们的婚礼',
                    'content' => sprintf('%s（%s）已确认加入共同筹备，现在可以一起查看订单、付款与筹备进度。', $finalName, WeddingAccessService::roleLabel($seatRole)),
                    'target_type' => 'order',
                    'target_id' => (int)($inv['order_id'] ?: Db::name('wedding_order')->where('wedding_id', $weddingId)->where('link_status', 1)->value('order_id')),
                    'event' => 'wedding_partner_joined',
                    'instance' => $weddingId . ':' . $userId,
                ];
            }

            self::logAudit($weddingId, (int)$inv['order_id'], 'member', $userId, 'accept_invite', 'user', $userId, [], [
                'seat_role' => $seatRole,
                'invite_code' => $code,
                'proxy_handed_over' => $proxyHandedOver,
                'partner_bound' => $partnerBound,
            ]);

            return [
                'accepted' => true,
                'already_joined' => false,
                'wedding_id' => $weddingId,
                'seat_role' => $seatRole,
                'proxy_handed_over' => $proxyHandedOver,
                'partner_bound' => $partnerBound,
            ];
        });

        if ($conflictException !== null) {
            throw new \RuntimeException($conflictException);
        }

        foreach ($notifyPlan as $n) {
            StationNotificationService::send(
                (int)$n['user_id'],
                Notification::TYPE_ORDER,
                $n['title'],
                $n['content'],
                $n['target_type'],
                (int)$n['target_id'],
                $userId,
                ['event' => $n['event'], 'instance' => $n['instance']]
            );
        }

        return $result;
    }

    public static function rejectInvitation(string $inviteCode, int $userId): array
    {
        $code = strtoupper(trim($inviteCode));
        $now = time();
        $inv = Db::name('wedding_invitation')->where('invite_code', $code)->find();
        if (!$inv || !in_array((string)$inv['status'], ['sent', 'opened'], true)) {
            throw new \RuntimeException('当前邀请状态不可拒绝');
        }
        Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
            'status' => 'rejected',
            'handled_at' => $now,
            'update_time' => $now,
        ]);
        self::logAudit((int)$inv['wedding_id'], (int)$inv['order_id'], 'invitation', (int)$inv['id'], 'reject_invite', 'user', $userId);
        return ['rejected' => true, 'invite_code' => $code];
    }

    public static function revokeInvitation(string $inviteCode, string $actorType, int $actorId): array
    {
        $code = strtoupper(trim($inviteCode));
        $now = time();
        $inv = Db::name('wedding_invitation')->where('invite_code', $code)->find();
        if (!$inv) {
            throw new \RuntimeException('邀请记录不存在');
        }
        if ($actorType === 'user' && !WeddingAccessService::isActiveWeddingMember((int)$inv['wedding_id'], $actorId)) {
            throw new \RuntimeException('无权撤销该邀请');
        }
        if (!in_array((string)$inv['status'], ['sent', 'opened'], true)) {
            return ['revoked' => true, 'invite_code' => $code];
        }
        Db::name('wedding_invitation')->where('id', (int)$inv['id'])->update([
            'status' => 'revoked',
            'handled_at' => $now,
            'update_time' => $now,
        ]);
        self::logAudit((int)$inv['wedding_id'], (int)$inv['order_id'], 'invitation', (int)$inv['id'], 'revoke_invite', $actorType, $actorId);
        return ['revoked' => true, 'invite_code' => $code];
    }

    /**
     * 8.3 解绑前逐场影响与出资保护披露。
     */
    public static function previewUnbindImpact(int $userId, int $weddingId = 0): array
    {
        $partnerName = '';
        $hasRel = false;
        $relMember = Db::name('partner_member')
            ->where('user_id', $userId)
            ->where('status', WeddingAccessService::PARTNER_ACTIVE)
            ->find();
        if ($relMember) {
            $hasRel = true;
            $otherUid = (int)Db::name('partner_member')
                ->where('relationship_id', (int)$relMember['relationship_id'])
                ->where('user_id', '<>', $userId)
                ->value('user_id');
            if ($otherUid > 0) {
                $partnerName = (string)(User::where('id', $otherUid)->value('nickname') ?: '另一半');
            }
        }

        $query = Db::name('wedding_member')
            ->where('user_id', $userId)
            ->whereIn('seat_role', [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE, WeddingAccessService::ROLE_UNASSIGNED])
            ->where('member_status', WeddingAccessService::STATUS_JOINED);
        if ($weddingId > 0) {
            $query->where('wedding_id', $weddingId);
        }
        $memberships = $query->select()->toArray();

        $weddings = [];
        foreach ($memberships as $m) {
            $wid = (int)$m['wedding_id'];
            $w = Db::name('wedding')->where('id', $wid)->find();
            if (!$w) {
                continue;
            }
            $orderIds = array_map('intval', Db::name('wedding_order')
                ->where('wedding_id', $wid)
                ->where('link_status', 1)
                ->column('order_id'));

            $fundedFen = 0;
            $pendingRefundCount = 0;
            if (!empty($orderIds)) {
                $pays = Db::name('payment')
                    ->whereIn('order_id', $orderIds)
                    ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
                    ->where(function ($q) use ($userId) {
                        $q->where('payer_user_id', $userId)
                            ->whereOr(function ($l) use ($userId) {
                                $l->where('payer_user_id', 0)->where('user_id', $userId);
                            });
                    })
                    ->column('pay_amount');
                foreach ($pays as $amt) {
                    $fundedFen += MoneyService::yuanToFen($amt);
                }
                $pendingRefundCount = (int)Db::name('refund')
                    ->whereIn('order_id', $orderIds)
                    ->whereIn('refund_status', Refund::getPendingStatuses())
                    ->count();
            }

            $fundedYuan = round($fundedFen / 100, 2);
            $lines = [];
            if ($fundedFen > 0) {
                $lines[] = sprintf('保留本人已支付的 ¥%s 款项只读记录', number_format($fundedYuan, 2));
                $lines[] = '保留退款进度跟踪、异议提出与异常申诉权益';
            }
            $lines[] = '停止查看和编辑本场婚礼的流程、问卷与共同待办';

            $weddings[] = [
                'wedding_id' => $wid,
                'wedding_title' => (string)($w['title'] ?: '我们的婚礼'),
                'event_date' => (string)($w['event_date'] ?? ''),
                'my_seat_role' => (string)$m['seat_role'],
                'my_funded_amount' => $fundedYuan,
                'pending_refund_count' => $pendingRefundCount,
                'order_count' => count($orderIds),
                'retains_funding_access' => $fundedFen > 0,
                'summary_lines' => $lines,
            ];
        }

        return [
            'has_partner_relationship' => $hasRel,
            'partner_name' => $partnerName,
            'weddings' => $weddings,
        ];
    }

    /**
     * 解除伴侣关系或退出指定婚礼（保留历史付款/退款/原单事实，撤销未来筹备权限与未用邀请）。
     */
    public static function unbind(int $userId, string $mode = 'relationship', int $weddingId = 0, string $reason = ''): array
    {
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录');
        }
        $now = time();
        $notifyPartnerIds = [];

        $result = Db::transaction(function () use ($userId, $mode, $weddingId, $reason, $now, &$notifyPartnerIds): array {
            $exitedWeddingIds = [];
            $relationshipEnded = false;

            if ($mode === 'relationship') {
                $relMember = Db::name('partner_member')
                    ->where('user_id', $userId)
                    ->where('status', WeddingAccessService::PARTNER_ACTIVE)
                    ->lock(true)
                    ->find();
                if ($relMember) {
                    $relId = (int)$relMember['relationship_id'];
                    $others = Db::name('partner_member')
                        ->where('relationship_id', $relId)
                        ->where('user_id', '<>', $userId)
                        ->column('user_id');
                    foreach ($others as $oid) {
                        $notifyPartnerIds[] = (int)$oid;
                    }
                    Db::name('partner_relationship')->where('id', $relId)->update([
                        'status' => WeddingAccessService::PARTNER_ENDED,
                        'ended_at' => $now,
                        'ended_by_user_id' => $userId,
                        'end_reason' => mb_substr(trim($reason), 0, 255),
                        'update_time' => $now,
                    ]);
                    Db::name('partner_member')->where('relationship_id', $relId)->update([
                        'status' => WeddingAccessService::PARTNER_ENDED,
                        'active_user_id' => null,
                        'ended_at' => $now,
                        'update_time' => $now,
                    ]);
                    $relationshipEnded = true;
                    self::logAudit(0, 0, 'relationship', $relId, 'unbind_relationship', 'user', $userId, [], ['status' => 'ended'], $reason);
                }
            }

            $memberQuery = Db::name('wedding_member')
                ->where('user_id', $userId)
                ->whereIn('seat_role', [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE, WeddingAccessService::ROLE_UNASSIGNED])
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->lock(true);
            if ($weddingId > 0) {
                $memberQuery->where('wedding_id', $weddingId);
            }
            $memberships = $memberQuery->select()->toArray();

            foreach ($memberships as $m) {
                $wid = (int)$m['wedding_id'];
                // 只有在双人场（存在另一名有效成员）或显式指定单场退出时才退出筹备；若仅自己一人且解除关系，则无需把唯一成员踢空
                $otherUid = WeddingAccessService::findOtherJoinedCoupleUserId($wid, $userId);
                if ($otherUid <= 0 && $mode === 'relationship' && $weddingId <= 0) {
                    continue;
                }
                if ($otherUid > 0) {
                    $notifyPartnerIds[] = $otherUid;
                }
                Db::name('wedding_member')->where('id', (int)$m['id'])->update([
                    'member_status' => WeddingAccessService::STATUS_EXITED,
                    'active_seat_key' => null,
                    'active_user_key' => null,
                    'is_primary_contact' => 0,
                    'exited_at' => $now,
                    'exit_reason' => mb_substr(trim($reason) ?: '主动退出共同筹备', 0, 255),
                    'update_time' => $now,
                ]);
                // 撤销退出人发出的未消费邀请
                Db::name('wedding_invitation')
                    ->where('wedding_id', $wid)
                    ->where('inviter_type', 'user')
                    ->where('inviter_id', $userId)
                    ->whereIn('status', ['sent', 'opened'])
                    ->update(['status' => 'revoked', 'handled_at' => $now, 'update_time' => $now]);

                $exitedWeddingIds[] = $wid;
                self::logAudit($wid, 0, 'member', (int)$m['id'], 'exit_wedding', 'user', $userId, [
                    'seat_role' => $m['seat_role'],
                ], [
                    'member_status' => WeddingAccessService::STATUS_EXITED,
                ], $reason);
            }

            return [
                'relationship_ended' => $relationshipEnded,
                'exited_wedding_ids' => $exitedWeddingIds,
            ];
        });

        foreach (array_values(array_unique(array_filter($notifyPartnerIds))) as $pid) {
            StationNotificationService::send(
                $pid,
                Notification::TYPE_SYSTEM,
                '伴侣关系与婚礼协作已更新',
                '对方已退出共同筹备，您可继续推进婚礼，已产生的款项与退款记录均保持原交易归属不变。',
                '',
                0,
                $userId,
                ['event' => 'wedding_partner_unbound', 'instance' => $userId . ':' . $pid . ':' . $now]
            );
        }

        return $result;
    }

    public static function setPrimaryContact(int $weddingId, int $actorUserId, int $memberId): array
    {
        if (!WeddingAccessService::isActiveWeddingMember($weddingId, $actorUserId)) {
            throw new \RuntimeException('无权设置该婚礼的主联系人');
        }
        return Db::transaction(function () use ($weddingId, $actorUserId, $memberId): array {
            $target = Db::name('wedding_member')
                ->where('id', $memberId)
                ->where('wedding_id', $weddingId)
                ->where('member_status', WeddingAccessService::STATUS_JOINED)
                ->lock(true)
                ->find();
            if (!$target) {
                throw new \RuntimeException('目标成员不存在');
            }
            $now = time();
            Db::name('wedding_member')->where('wedding_id', $weddingId)->update([
                'is_primary_contact' => 0,
                'update_time' => $now,
            ]);
            Db::name('wedding_member')->where('id', $memberId)->update([
                'is_primary_contact' => 1,
                'update_time' => $now,
            ]);
            self::logAudit($weddingId, 0, 'member', $memberId, 'set_primary_contact', 'user', $actorUserId);
            return ['member_id' => $memberId, 'is_primary_contact' => true];
        });
    }

    public static function updateMyContact(int $weddingId, int $userId, string $displayName, string $contactMobile): array
    {
        $member = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('user_id', $userId)
            ->where('member_status', WeddingAccessService::STATUS_JOINED)
            ->find();
        if (!$member) {
            throw new \RuntimeException('无权修改该婚礼联系方式');
        }
        $update = ['update_time' => time()];
        if (trim($displayName) !== '') {
            $update['display_name'] = mb_substr(trim($displayName), 0, 64);
        }
        if (trim($contactMobile) !== '') {
            $update['contact_mobile'] = mb_substr(trim($contactMobile), 0, 32);
        }
        Db::name('wedding_member')->where('id', (int)$member['id'])->update($update);
        return ['updated' => true, 'member_id' => (int)$member['id']];
    }

    /**
     * 后台可审计关系纠偏（严禁修改历史付款/退款/已签回执）。
     * action: freeze | unfreeze | force_unbind | resolve_conflict | grant_proxy_scope
     */
    public static function adminCorrectRelation(int $adminId, array $params): array
    {
        $weddingId = (int)($params['wedding_id'] ?? 0);
        $action = trim((string)($params['action'] ?? ''));
        $reason = trim((string)($params['reason'] ?? ''));
        $memberId = (int)($params['member_id'] ?? 0);
        $evidence = is_array($params['evidence'] ?? null) ? $params['evidence'] : [];

        if ($weddingId <= 0 || $reason === '') {
            throw new \RuntimeException('纠偏操作必须指定婚礼并填写处理原因');
        }

        $now = time();
        $notifyUserIds = [];

        $result = Db::transaction(function () use (
            $adminId, $weddingId, $action, $reason, $memberId, $evidence, $params, $now, &$notifyUserIds
        ): array {
            $wedding = Db::name('wedding')->where('id', $weddingId)->lock(true)->find();
            if (!$wedding) {
                throw new \RuntimeException('婚礼档案不存在');
            }
            $before = ['wedding' => $wedding];

            if ($action === 'freeze') {
                Db::name('wedding')->where('id', $weddingId)->update([
                    'dispute_status' => 1,
                    'dispute_reason' => mb_substr($reason, 0, 255),
                    'version' => (int)$wedding['version'] + 1,
                    'update_time' => $now,
                ]);
                if ($memberId > 0) {
                    Db::name('wedding_member')->where('id', $memberId)->where('wedding_id', $weddingId)->update([
                        'member_status' => WeddingAccessService::STATUS_DISPUTED,
                        'update_time' => $now,
                    ]);
                }
                $notifyUserIds = self::allWeddingMemberUserIds($weddingId);
            } elseif ($action === 'unfreeze') {
                Db::name('wedding')->where('id', $weddingId)->update([
                    'dispute_status' => 0,
                    'dispute_reason' => '',
                    'version' => (int)$wedding['version'] + 1,
                    'update_time' => $now,
                ]);
                Db::name('wedding_member')
                    ->where('wedding_id', $weddingId)
                    ->where('member_status', WeddingAccessService::STATUS_DISPUTED)
                    ->update(['member_status' => WeddingAccessService::STATUS_JOINED, 'update_time' => $now]);
                $notifyUserIds = self::allWeddingMemberUserIds($weddingId);
            } elseif ($action === 'force_unbind') {
                if ($memberId <= 0) {
                    throw new \RuntimeException('强制解除需指定目标成员');
                }
                $member = Db::name('wedding_member')->where('id', $memberId)->where('wedding_id', $weddingId)->lock(true)->find();
                if (!$member) {
                    throw new \RuntimeException('成员记录不存在');
                }
                $before['member'] = $member;
                Db::name('wedding_member')->where('id', $memberId)->update([
                    'member_status' => WeddingAccessService::STATUS_EXITED,
                    'active_seat_key' => null,
                    'active_user_key' => null,
                    'is_primary_contact' => 0,
                    'exited_at' => $now,
                    'exit_reason' => mb_substr('后台审计纠偏：' . $reason, 0, 255),
                    'update_time' => $now,
                ]);
                // 若关联了伴侣关系，同步终止
                if ((int)$wedding['relationship_id'] > 0) {
                    Db::name('partner_relationship')->where('id', (int)$wedding['relationship_id'])->update([
                        'status' => WeddingAccessService::PARTNER_ENDED,
                        'ended_at' => $now,
                        'end_reason' => mb_substr('后台审计纠偏：' . $reason, 0, 255),
                        'update_time' => $now,
                    ]);
                    Db::name('partner_member')->where('relationship_id', (int)$wedding['relationship_id'])->update([
                        'status' => WeddingAccessService::PARTNER_ENDED,
                        'active_user_id' => null,
                        'ended_at' => $now,
                        'update_time' => $now,
                    ]);
                }
                $notifyUserIds = array_values(array_unique(array_merge(
                    [(int)$member['user_id']],
                    self::allWeddingMemberUserIds($weddingId)
                )));
            } elseif ($action === 'resolve_conflict') {
                $invitationId = (int)($params['invitation_id'] ?? 0);
                if ($invitationId > 0) {
                    Db::name('wedding_invitation')->where('id', $invitationId)->where('wedding_id', $weddingId)->update([
                        'status' => 'revoked',
                        'conflict_reason' => mb_substr($reason, 0, 255),
                        'handled_at' => $now,
                        'update_time' => $now,
                    ]);
                }
                Db::name('wedding')->where('id', $weddingId)->update([
                    'dispute_status' => 0,
                    'dispute_reason' => '',
                    'update_time' => $now,
                ]);
                $notifyUserIds = self::allWeddingMemberUserIds($weddingId);
            } elseif ($action === 'grant_proxy_scope') {
                if ($memberId <= 0) {
                    throw new \RuntimeException('请指定代办成员');
                }
                $scopes = trim((string)($params['granted_scopes'] ?? ''));
                $expireTime = (int)($params['grant_expire_time'] ?? ($now + 7 * 86400));
                Db::name('wedding_member')
                    ->where('id', $memberId)
                    ->where('wedding_id', $weddingId)
                    ->where('seat_role', WeddingAccessService::ROLE_PROXY)
                    ->update([
                        'granted_scopes' => mb_substr($scopes, 0, 255),
                        'grant_expire_time' => $expireTime,
                        'update_time' => $now,
                    ]);
                $notifyUserIds = self::allWeddingMemberUserIds($weddingId);
            } else {
                throw new \RuntimeException('不支持的纠偏动作');
            }

            $after = [
                'wedding' => Db::name('wedding')->where('id', $weddingId)->find(),
                'members' => Db::name('wedding_member')->where('wedding_id', $weddingId)->select()->toArray(),
            ];
            self::logAudit($weddingId, 0, 'relationship', $weddingId, 'admin_' . $action, 'admin', $adminId, $before, $after, $reason, $evidence);

            return ['ok' => true, 'wedding_id' => $weddingId, 'action' => $action];
        });

        foreach (array_values(array_unique(array_filter($notifyUserIds))) as $uid) {
            StationNotificationService::send(
                $uid,
                Notification::TYPE_SYSTEM,
                '婚礼关系核实处理通知',
                '平台已完成婚礼关系核实处理：' . $reason . '。历史出资与退款记录均保持不变。',
                'relation_verify',
                $weddingId,
                0,
                ['event' => 'wedding_relation_corrected', 'instance' => $weddingId . ':' . $action . ':' . $now . ':' . $uid]
            );
        }

        return $result;
    }

    private static function assignSeatForUnassignedMember(int $weddingId, int $memberId, int $userId, string $role): void
    {
        $occupied = self::occupiedCoupleRoles($weddingId);
        if (isset($occupied[$role]) && (int)$occupied[$role] !== $userId) {
            throw new \RuntimeException(WeddingAccessService::roleLabel($role) . '席位已被占用');
        }
        Db::name('wedding_member')->where('id', $memberId)->update([
            'seat_role' => $role,
            'active_seat_key' => $weddingId . ':' . $role,
            'active_user_key' => $weddingId . ':' . $userId,
            'update_time' => time(),
        ]);
    }

    private static function occupiedCoupleRoles(int $weddingId): array
    {
        $rows = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->whereIn('seat_role', [WeddingAccessService::ROLE_GROOM, WeddingAccessService::ROLE_BRIDE])
            ->whereIn('member_status', [WeddingAccessService::STATUS_JOINED, WeddingAccessService::STATUS_DISPUTED])
            ->where('user_id', '>', 0)
            ->field('seat_role,user_id')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(string)$r['seat_role']] = (int)$r['user_id'];
        }
        return $map;
    }

    private static function detectConflictingPartnerRelationship(int $userA, int $userB, int $weddingId, int $invitationId): string
    {
        foreach ([$userA => $userB, $userB => $userA] as $uid => $expectedPartner) {
            $activeRelId = (int)Db::name('partner_member')
                ->where('user_id', $uid)
                ->where('status', WeddingAccessService::PARTNER_ACTIVE)
                ->value('relationship_id');
            if ($activeRelId > 0) {
                $existingPartner = (int)Db::name('partner_member')
                    ->where('relationship_id', $activeRelId)
                    ->where('user_id', '<>', $uid)
                    ->where('status', WeddingAccessService::PARTNER_ACTIVE)
                    ->value('user_id');
                if ($existingPartner > 0 && $existingPartner !== $expectedPartner) {
                    $reason = '账号已存在其他有效伴侣关系，已暂停加入并转人工核实';
                    Db::name('wedding_invitation')->where('id', $invitationId)->update([
                        'status' => 'conflict',
                        'conflict_reason' => $reason,
                        'update_time' => time(),
                    ]);
                    self::logAudit($weddingId, 0, 'invitation', $invitationId, 'claim_conflict_partner', 'user', $userA, [], [], $reason);
                    return $reason;
                }
            }
        }
        return '';
    }

    private static function ensurePartnerRelationship(int $groomUserId, int $brideUserId, int $now): int
    {
        $existingRelId = (int)Db::name('partner_member')
            ->where('user_id', $groomUserId)
            ->where('status', WeddingAccessService::PARTNER_ACTIVE)
            ->value('relationship_id');
        if ($existingRelId > 0) {
            $hasBride = Db::name('partner_member')
                ->where('relationship_id', $existingRelId)
                ->where('user_id', $brideUserId)
                ->where('status', WeddingAccessService::PARTNER_ACTIVE)
                ->count() > 0;
            if ($hasBride) {
                return $existingRelId;
            }
        }

        $relId = (int)Db::name('partner_relationship')->insertGetId([
            'relation_no' => 'REL' . date('ymdHis') . strtoupper(bin2hex(random_bytes(3))),
            'status' => WeddingAccessService::PARTNER_ACTIVE,
            'confirmed_at' => $now,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        foreach ([$groomUserId, $brideUserId] as $uid) {
            Db::name('partner_member')->insert([
                'relationship_id' => $relId,
                'user_id' => $uid,
                'active_user_id' => $uid,
                'status' => WeddingAccessService::PARTNER_ACTIVE,
                'confirmed_at' => $now,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
        return $relId;
    }

    private static function allWeddingMemberUserIds(int $weddingId): array
    {
        return array_values(array_unique(array_filter(array_map('intval', Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('user_id', '>', 0)
            ->whereIn('member_status', [
                WeddingAccessService::STATUS_JOINED,
                WeddingAccessService::STATUS_DISPUTED,
                WeddingAccessService::STATUS_HANDOVER_DONE,
            ])
            ->column('user_id')))));
    }

    private static function resolveInviterMaskedName(array $inv): string
    {
        $type = (string)$inv['inviter_type'];
        $id = (int)$inv['inviter_id'];
        if ($id <= 0) {
            return '婚礼协作方';
        }
        if (in_array($type, ['user', 'proxy'], true)) {
            $memberName = (string)Db::name('wedding_member')
                ->where('wedding_id', (int)$inv['wedding_id'])
                ->where('user_id', $id)
                ->value('display_name');
            $raw = $memberName ?: (string)(User::where('id', $id)->value('nickname') ?: '');
            return self::maskName($raw ?: ($type === 'proxy' ? '代办人' : '新人'));
        }
        if ($type === 'staff') {
            $staffName = (string)Db::name('staff')->where('user_id', $id)->value('name');
            return $staffName ?: '专属服务人员';
        }
        return '婚礼顾问';
    }

    private static function maskName(string $name): string
    {
        $name = trim($name);
        $len = mb_strlen($name);
        if ($len <= 1) {
            return $name ?: '新人';
        }
        if ($len === 2) {
            return mb_substr($name, 0, 1) . '*';
        }
        return mb_substr($name, 0, 1) . str_repeat('*', $len - 2) . mb_substr($name, -1);
    }

    private static function inviteStatusText(string $status): string
    {
        return match ($status) {
            'sent' => '待接受',
            'opened' => '待本人确认',
            'accepted' => '已接受',
            'rejected' => '已拒绝',
            'revoked' => '已撤销',
            'expired' => '已过期',
            'conflict' => '归属核实中',
            default => '未知',
        };
    }

    private static function formatInvitationRow(array $inv, array $wedding): array
    {
        return [
            'id' => (int)$inv['id'],
            'invite_code' => (string)$inv['invite_code'],
            'wedding_id' => (int)$inv['wedding_id'],
            'order_id' => (int)$inv['order_id'],
            'invite_kind' => (string)$inv['invite_kind'],
            'target_role' => (string)$inv['target_role'],
            'status' => (string)$inv['status'],
            'status_text' => self::inviteStatusText((string)$inv['status']),
            'expire_time' => (int)$inv['expire_time'],
            'share_path' => '/packages/pkg-wedding/pages/claim/claim?code=' . $inv['invite_code'],
            'wedding_title' => (string)($wedding['title'] ?: '我们的婚礼'),
            'event_date' => (string)($wedding['event_date'] ?? ''),
            'venue_name' => (string)($wedding['venue_name'] ?? ''),
        ];
    }
}
