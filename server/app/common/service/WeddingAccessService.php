<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\user\User;
use think\facade\Db;

/**
 * V11 婚礼成员、代办与出资人统一访问控制与摘要服务。
 *
 * 铁律：
 * 1. 商单、企业活动单、纯线下档期严格隔离，永不进入婚礼模型。
 * 2. 代办人不占新郎/新娘席位；首位新人接管后代办退出日常管理，但永久保留原单及本人出资权益。
 * 3. 解除伴侣关系或退出婚礼后停止筹备权限，但持续保护实际出资人只读款项、退款与申诉权益。
 */
class WeddingAccessService
{
    public const ROLE_GROOM = 'groom';
    public const ROLE_BRIDE = 'bride';
    public const ROLE_PROXY = 'proxy';
    public const ROLE_UNASSIGNED = 'unassigned';

    public const STATUS_PLACEHOLDER = 'placeholder';
    public const STATUS_INVITED = 'invited';
    public const STATUS_JOINED = 'joined';
    public const STATUS_HANDOVER_DONE = 'handover_done';
    public const STATUS_DISPUTED = 'disputed';
    public const STATUS_EXITED = 'exited';

    public const PARTNER_ACTIVE = 1;
    public const PARTNER_DISPUTED = 2;
    public const PARTNER_ENDED = 3;

    public const CLOSED_ORDER_STATUSES = [
        Order::STATUS_CANCELLED,
        Order::STATUS_REFUNDED,
        Order::STATUS_USER_DELETED,
    ];

    private const SUMMARY_ORDER_FIELDS = 'id,order_type,order_status,pay_status,deposit_paid,balance_paid,deposit_amount,balance_amount,paid_amount,pay_amount,total_amount,is_paused,complete_time,service_date,pay_voucher,pay_voucher_status,delete_time';

    /**
     * 判断订单是否属于已关闭状态（取消/退款/用户删除/全额退款脏数据/软删/商单）。
     */
    public static function isClosedOrderState(array $order): bool
    {
        if (!empty($order['delete_time'])) {
            return true;
        }
        if ((int)($order['order_type'] ?? Order::TYPE_NORMAL) === Order::TYPE_COMMERCIAL) {
            return true;
        }
        if (in_array((int)($order['order_status'] ?? Order::STATUS_PENDING_CONFIRM), self::CLOSED_ORDER_STATUSES, true)) {
            return true;
        }
        if ((int)($order['pay_status'] ?? Order::PAY_STATUS_UNPAID) === Order::PAY_STATUS_FULL_REFUND) {
            return true;
        }
        return false;
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            self::ROLE_GROOM => '新郎',
            self::ROLE_BRIDE => '新娘',
            self::ROLE_PROXY => '代办人',
            default => '新人',
        };
    }

    public static function maskMobile(string $mobile): string
    {
        $clean = preg_replace('/\s+/', '', $mobile) ?? '';
        if (strlen($clean) >= 7) {
            return substr($clean, 0, 3) . '****' . substr($clean, -4);
        }
        return $clean;
    }

    public static function isWeddingEligibleOrder(array|Order $order): bool
    {
        $data = $order instanceof Order ? $order->getData() : $order;
        $orderType = (int)($data['order_type'] ?? Order::TYPE_NORMAL);
        $orderStatus = (int)($data['order_status'] ?? Order::STATUS_PENDING_CONFIRM);
        if ($orderType === Order::TYPE_COMMERCIAL) {
            return false;
        }
        if ($orderStatus === Order::STATUS_USER_DELETED) {
            return false;
        }
        return true;
    }

    /**
     * 为有效婚庆订单建立或复用婚礼主体与席位。
     * 商单直接返回 null，绝不挂入婚礼。
     */
    public static function ensureWeddingForOrder(Order $order, array $options = []): ?array
    {
        if (!self::isWeddingEligibleOrder($order)) {
            return null;
        }
        $orderId = (int)$order->id;
        if ($orderId <= 0) {
            return null;
        }

        $existingLink = Db::name('wedding_order')
            ->where('order_id', $orderId)
            ->where('link_status', 1)
            ->find();
        if ($existingLink) {
            return Db::name('wedding')->where('id', (int)$existingLink['wedding_id'])->find() ?: null;
        }

        $now = time();
        $userId = (int)$order->user_id;
        $bookingRole = trim((string)($options['booking_role'] ?? $order->booking_role ?? ''));
        if (!in_array($bookingRole, [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_PROXY, ''], true)) {
            $bookingRole = '';
        }
        $targetWeddingId = (int)($options['wedding_id'] ?? 0);
        $source = trim((string)($options['source'] ?? 'booking')) ?: 'booking';
        $adminId = (int)($options['admin_id'] ?? 0);

        $wedding = null;
        if ($targetWeddingId > 0) {
            $candidate = Db::name('wedding')->where('id', $targetWeddingId)->find();
            if ($candidate && ($adminId > 0 || ($userId > 0 && self::isActiveWeddingMember($targetWeddingId, $userId)))) {
                $wedding = $candidate;
            }
        }

        if (!$wedding) {
            $serviceDate = !empty($order->service_date) ? (string)$order->service_date : null;
            $venueName = trim((string)($options['venue_name'] ?? $order->service_address ?? ''));
            $eventType = trim((string)($options['event_type'] ?? 'main'));
            if (!in_array($eventType, ['main', 'return', 'other'], true)) {
                $eventType = 'main';
            }
            $title = trim((string)($options['title'] ?? ''));
            if ($title === '') {
                $title = match ($eventType) {
                    'return' => '回门宴',
                    'other' => '婚庆宴席',
                    default => '主婚宴',
                };
            }

            $weddingId = (int)Db::name('wedding')->insertGetId([
                'wedding_no' => 'WED' . date('ymdHis') . strtoupper(bin2hex(random_bytes(3))),
                'relationship_id' => 0,
                'event_type' => $eventType,
                'title' => $title,
                'event_date' => $serviceDate,
                'venue_name' => mb_substr($venueName, 0, 150),
                'lead_advisor_id' => (int)($options['lead_advisor_id'] ?? 0),
                'lead_staff_id' => (int)($options['lead_staff_id'] ?? 0),
                'lifecycle_status' => self::deriveLifecycleForOrder($order),
                'dispute_status' => 0,
                'dispute_reason' => '',
                'version' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $wedding = Db::name('wedding')->where('id', $weddingId)->find();

            if ($userId > 0) {
                $userRow = User::where('id', $userId)->field('id,nickname,mobile')->find();
                $displayName = trim((string)($order->contact_name ?: ($userRow->nickname ?? '')));
                $mobile = trim((string)($order->contact_mobile ?: ($userRow->mobile ?? '')));

                if ($bookingRole === self::ROLE_PROXY) {
                    Db::name('wedding_member')->insert([
                        'wedding_id' => $weddingId,
                        'seat_role' => self::ROLE_PROXY,
                        'active_seat_key' => null,
                        'active_user_key' => null,
                        'user_id' => $userId,
                        'member_status' => self::STATUS_JOINED,
                        'display_name' => mb_substr($displayName ?: '代办人', 0, 64),
                        'contact_mobile' => mb_substr($mobile, 0, 32),
                        'is_primary_contact' => 1,
                        'granted_scopes' => '',
                        'grant_expire_time' => 0,
                        'source' => $source,
                        'joined_at' => $now,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    if ((int)($order->proxy_user_id ?? 0) === 0) {
                        Db::name('order')->where('id', $orderId)->update([
                            'booking_role' => self::ROLE_PROXY,
                            'proxy_user_id' => $userId,
                        ]);
                        $order->booking_role = self::ROLE_PROXY;
                        $order->proxy_user_id = $userId;
                    }
                } else {
                    $seatRole = in_array($bookingRole, [self::ROLE_GROOM, self::ROLE_BRIDE], true)
                        ? $bookingRole
                        : self::ROLE_UNASSIGNED;
                    $activeSeatKey = in_array($seatRole, [self::ROLE_GROOM, self::ROLE_BRIDE], true)
                        ? $weddingId . ':' . $seatRole
                        : null;
                    Db::name('wedding_member')->insert([
                        'wedding_id' => $weddingId,
                        'seat_role' => $seatRole,
                        'active_seat_key' => $activeSeatKey,
                        'active_user_key' => $weddingId . ':' . $userId,
                        'user_id' => $userId,
                        'member_status' => self::STATUS_JOINED,
                        'display_name' => mb_substr($displayName, 0, 64),
                        'contact_mobile' => mb_substr($mobile, 0, 32),
                        'is_primary_contact' => 1,
                        'granted_scopes' => '',
                        'grant_expire_time' => 0,
                        'source' => $source,
                        'joined_at' => $now,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    if ($bookingRole !== '' && (string)($order->booking_role ?? '') === '') {
                        Db::name('order')->where('id', $orderId)->update(['booking_role' => $bookingRole]);
                        $order->booking_role = $bookingRole;
                    }
                }
            }
        }

        if ($wedding) {
            try {
                Db::name('wedding_order')->insert([
                    'wedding_id' => (int)$wedding['id'],
                    'order_id' => $orderId,
                    'active_order_id' => $orderId,
                    'link_status' => 1,
                    'link_source' => $source,
                    'linked_by_user_id' => $userId,
                    'linked_by_admin_id' => $adminId,
                    'linked_at' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                $existingLink = Db::name('wedding_order')
                    ->where('order_id', $orderId)
                    ->where('link_status', 1)
                    ->find();
                if ($existingLink) {
                    return Db::name('wedding')->where('id', (int)$existingLink['wedding_id'])->find() ?: null;
                }
                throw $e;
            }
        }

        return $wedding ?: null;
    }

    public static function deriveLifecycleForOrder(array|Order $order): string
    {
        $data = $order instanceof Order ? $order->getData() : $order;
        $today = date('Y-m-d');
        $serviceDate = (string)($data['service_date'] ?? '');
        if (self::isClosedOrderState($data)) {
            return 'closed';
        }
        $tracks = Order::tracks($data);
        if ($tracks['service_completed'] || ($serviceDate !== '' && $serviceDate < $today)) {
            return 'post_wedding';
        }
        if ($serviceDate !== '' && $serviceDate === $today && ($tracks['can_access_wedding'] || (int)($data['order_status'] ?? -1) === Order::STATUS_IN_SERVICE)) {
            return 'wedding_day';
        }
        if ($tracks['can_access_wedding'] || !empty($data['deposit_paid']) || (int)($data['pay_status'] ?? 0) === Order::PAY_STATUS_PAID) {
            return 'preparing';
        }
        return 'booking';
    }

    /**
     * 多订单聚合推导婚礼生命周期（关闭订单不参与），按优先级取最高状态。
     */
    public static function deriveLifecycleForOrders(array $orders, string $fallback = 'closed'): string
    {
        if (empty($orders)) {
            return $fallback;
        }
        $activeOrders = array_values(array_filter($orders, static fn (array $o): bool => !self::isClosedOrderState($o)));
        if (empty($activeOrders)) {
            return 'closed';
        }
        $priority = [
            'wedding_day' => 4,
            'preparing' => 3,
            'booking' => 2,
            'post_wedding' => 1,
            'closed' => 0,
        ];
        $best = 'closed';
        $bestPriority = 0;
        foreach ($activeOrders as $order) {
            $status = self::deriveLifecycleForOrder($order);
            $score = $priority[$status] ?? 0;
            if ($score > $bestPriority) {
                $bestPriority = $score;
                $best = $status;
            }
        }
        return $best;
    }

    /**
     * 从给定订单中挑选展示/跳转主订单：优先活跃单，完全关闭时按场景决定是否回退首条历史单。
     */
    public static function resolvePreferredOrderId(array $orders, int $preferredOrderId = 0, bool $fallbackClosed = false): int
    {
        $activeOrders = array_values(array_filter($orders, static fn (array $o): bool => !self::isClosedOrderState($o) && (int)($o['id'] ?? 0) > 0));
        if (empty($activeOrders)) {
            if ($fallbackClosed === true) {
                foreach ($orders as $o) {
                    $id = (int)($o['id'] ?? 0);
                    if ($id > 0) {
                        return $id;
                    }
                }
            }
            return 0;
        }
        if ($preferredOrderId > 0) {
            foreach ($activeOrders as $o) {
                if ((int)$o['id'] === $preferredOrderId) {
                    return $preferredOrderId;
                }
            }
        }
        $bestId = 0;
        $bestScore = -1;
        foreach ($activeOrders as $o) {
            $score = 0;
            if (Order::tracks($o)['can_access_wedding']) {
                $score = 3;
            } elseif (!empty($o['deposit_paid']) || (int)($o['pay_status'] ?? 0) === Order::PAY_STATUS_PAID || (float)($o['paid_amount'] ?? 0) > 0) {
                $score = 2;
            } elseif (in_array((int)($o['order_status'] ?? -1), [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY, Order::STATUS_PAUSED, Order::STATUS_REFUNDING], true)) {
                $score = 1;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = (int)$o['id'];
            }
        }
        return $bestId;
    }

    /**
     * 批量查询多个婚礼关联的有效订单（按 wedding_order.id 升序，跳过孤儿 ID）。
     */
    protected static function loadLinkedOrdersByWeddingIds(array $weddingIds): array
    {
        $weddingIds = array_values(array_unique(array_filter(array_map('intval', $weddingIds), static fn (int $id): bool => $id > 0)));
        if (empty($weddingIds)) {
            return [];
        }
        $links = Db::name('wedding_order')
            ->whereIn('wedding_id', $weddingIds)
            ->where('link_status', 1)
            ->order('id', 'asc')
            ->field('wedding_id,order_id')
            ->select()
            ->toArray();

        $orderIds = array_values(array_unique(array_filter(array_map(static fn ($l) => (int)$l['order_id'], $links), static fn (int $id): bool => $id > 0)));
        $orderMap = [];
        if (!empty($orderIds)) {
            $rows = Db::name('order')->whereIn('id', $orderIds)->field(self::SUMMARY_ORDER_FIELDS)->select()->toArray();
            foreach ($rows as $row) {
                $orderMap[(int)$row['id']] = $row;
            }
        }

        $grouped = [];
        $seen = [];
        foreach ($links as $link) {
            $wid = (int)$link['wedding_id'];
            $oid = (int)$link['order_id'];
            if ($oid <= 0 || !isset($orderMap[$oid])) {
                continue;
            }
            if (isset($seen[$wid][$oid])) {
                continue;
            }
            $seen[$wid][$oid] = true;
            $grouped[$wid][] = $orderMap[$oid];
        }
        return $grouped;
    }

    /**
     * 订单状态变更后联动同步所属婚礼的 lifecycle_status。
     */
    public static function syncWeddingLifecycleByOrderId(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        try {
            $weddingIds = Db::name('wedding_order')
                ->where('order_id', $orderId)
                ->where('link_status', 1)
                ->column('wedding_id');
            $weddingIds = array_values(array_unique(array_filter(array_map('intval', $weddingIds), static fn (int $id): bool => $id > 0)));
            if (empty($weddingIds)) {
                return;
            }
            $ordersByWedding = self::loadLinkedOrdersByWeddingIds($weddingIds);
            foreach ($weddingIds as $wid) {
                $lifecycle = self::deriveLifecycleForOrders($ordersByWedding[$wid] ?? [], 'closed');
                Db::name('wedding')
                    ->where('id', $wid)
                    ->where('lifecycle_status', '<>', $lifecycle)
                    ->update(['lifecycle_status' => $lifecycle, 'update_time' => time()]);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    public static function isActiveWeddingMember(int $weddingId, int $userId): bool
    {
        if ($weddingId <= 0 || $userId <= 0) {
            return false;
        }
        return Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('user_id', $userId)
            ->where('member_status', self::STATUS_JOINED)
            ->count() > 0;
    }

    public static function hasOwnPaidFunding(int $userId, int $orderId): bool
    {
        if ($userId <= 0 || $orderId <= 0) {
            return false;
        }
        return Db::name('payment')
            ->where('order_id', $orderId)
            ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
            ->where(function ($query) use ($userId) {
                $query->where('payer_user_id', $userId)
                    ->whereOr(function ($legacy) use ($userId) {
                        $legacy->where('payer_user_id', 0)->where('user_id', $userId);
                    });
            })
            ->count() > 0;
    }

    public static function emptyAccess(): array
    {
        return [
            'allowed' => false,
            'scope' => 'none',
            'wedding_id' => 0,
            'seat_role' => '',
            'can_view_order' => false,
            'can_pay' => false,
            'can_upload_voucher' => false,
            'can_edit_prep' => false,
            'can_high_risk' => false,
            'can_review' => false,
            'can_object_refund' => false,
            'can_view_funding' => false,
            'can_appeal' => false,
            'is_disputed' => false,
            'partner_user_id' => 0,
        ];
    }

    /**
     * 核心订单访问与动作能力判定（全链路唯一事实源）。
     */
    public static function canAccessOrder(int $userId, int $orderId): array
    {
        $denied = self::emptyAccess();
        if ($userId <= 0 || $orderId <= 0) {
            return $denied;
        }

        $order = Order::where('id', $orderId)->find();
        if (!$order || (int)$order->order_status === Order::STATUS_USER_DELETED) {
            return $denied;
        }

        $isOriginalBuyer = (int)$order->user_id === $userId;
        $isOriginalProxy = (int)($order->proxy_user_id ?? 0) === $userId;
        $hasOwnFunding = self::hasOwnPaidFunding($userId, $orderId);

        // 商单严禁通过伴侣/婚礼授权越权访问
        if ((int)$order->order_type === Order::TYPE_COMMERCIAL) {
            if ($isOriginalBuyer) {
                return [
                    'allowed' => true,
                    'scope' => 'owner',
                    'wedding_id' => 0,
                    'seat_role' => 'owner',
                    'can_view_order' => true,
                    'can_pay' => true,
                    'can_upload_voucher' => true,
                    'can_edit_prep' => false,
                    'can_high_risk' => true,
                    'can_review' => true,
                    'can_object_refund' => true,
                    'can_view_funding' => true,
                    'can_appeal' => true,
                    'is_disputed' => false,
                    'partner_user_id' => 0,
                ];
            }
            return $denied;
        }

        $link = Db::name('wedding_order')
            ->where('order_id', $orderId)
            ->where('link_status', 1)
            ->find();

        if ($link) {
            $weddingId = (int)$link['wedding_id'];
            $wedding = Db::name('wedding')->where('id', $weddingId)->find();
            $weddingDisputed = $wedding && (int)($wedding['dispute_status'] ?? 0) === 1;

            $member = Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->where('user_id', $userId)
                ->orderRaw("FIELD(member_status,'joined','disputed','handover_done','exited','invited','placeholder') ASC, id DESC")
                ->find();

            if ($member) {
                $role = (string)$member['seat_role'];
                $status = (string)$member['member_status'];
                $partnerId = self::findOtherJoinedCoupleUserId($weddingId, $userId);

                if (in_array($role, [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_UNASSIGNED], true)) {
                    if ($status === self::STATUS_JOINED) {
                        if ($weddingDisputed) {
                            return [
                                'allowed' => true,
                                'scope' => 'member',
                                'wedding_id' => $weddingId,
                                'seat_role' => $role,
                                'can_view_order' => true,
                                'can_pay' => false,
                                'can_upload_voucher' => false,
                                'can_edit_prep' => false,
                                'can_high_risk' => false,
                                'can_review' => false,
                                'can_object_refund' => $hasOwnFunding,
                                'can_view_funding' => true,
                                'can_appeal' => true,
                                'is_disputed' => true,
                                'partner_user_id' => $partnerId,
                            ];
                        }
                        return [
                            'allowed' => true,
                            'scope' => 'member',
                            'wedding_id' => $weddingId,
                            'seat_role' => $role,
                            'can_view_order' => true,
                            'can_pay' => true,
                            'can_upload_voucher' => true,
                            'can_edit_prep' => true,
                            'can_high_risk' => true,
                            'can_review' => true,
                            'can_object_refund' => true,
                            'can_view_funding' => true,
                            'can_appeal' => true,
                            'is_disputed' => false,
                            'partner_user_id' => $partnerId,
                        ];
                    }

                    if ($status === self::STATUS_DISPUTED) {
                        return [
                            'allowed' => true,
                            'scope' => 'payer_readonly',
                            'wedding_id' => $weddingId,
                            'seat_role' => $role,
                            'can_view_order' => true,
                            'can_pay' => false,
                            'can_upload_voucher' => false,
                            'can_edit_prep' => false,
                            'can_high_risk' => false,
                            'can_review' => false,
                            'can_object_refund' => $hasOwnFunding,
                            'can_view_funding' => $hasOwnFunding || $isOriginalBuyer,
                            'can_appeal' => true,
                            'is_disputed' => true,
                            'partner_user_id' => 0,
                        ];
                    }

                    // 已退出成员：筹备权限归零，保留本人出资与原单只读核查/申诉/异议（若出资）
                    if ($status === self::STATUS_EXITED) {
                        if ($hasOwnFunding || $isOriginalBuyer) {
                            return [
                                'allowed' => true,
                                'scope' => 'payer_readonly',
                                'wedding_id' => $weddingId,
                                'seat_role' => 'payer',
                                'can_view_order' => true,
                                'can_pay' => false,
                                'can_upload_voucher' => false,
                                'can_edit_prep' => false,
                                'can_high_risk' => false,
                                'can_review' => false,
                                'can_object_refund' => $hasOwnFunding,
                                'can_view_funding' => true,
                                'can_appeal' => true,
                                'is_disputed' => false,
                                'partner_user_id' => 0,
                            ];
                        }
                        return $denied;
                    }
                }

                if ($role === self::ROLE_PROXY) {
                    if ($status === self::STATUS_JOINED) {
                        return [
                            'allowed' => true,
                            'scope' => 'proxy_active',
                            'wedding_id' => $weddingId,
                            'seat_role' => self::ROLE_PROXY,
                            'can_view_order' => true,
                            'can_pay' => !$weddingDisputed,
                            'can_upload_voucher' => !$weddingDisputed,
                            'can_edit_prep' => false,
                            'can_high_risk' => !$weddingDisputed && ($isOriginalBuyer || $isOriginalProxy),
                            'can_review' => false,
                            'can_object_refund' => true,
                            'can_view_funding' => true,
                            'can_appeal' => true,
                            'is_disputed' => $weddingDisputed,
                            'partner_user_id' => 0,
                        ];
                    }
                    // 代办接管后（11.1）：默认退出日常管理，永久保留原单权益、出资只读、退款跟踪与申诉
                    if ($status === self::STATUS_HANDOVER_DONE) {
                        $scopes = self::parseValidProxyScopes($member);
                        if ($isOriginalBuyer || $isOriginalProxy || $hasOwnFunding || !empty($scopes)) {
                            return [
                                'allowed' => true,
                                'scope' => 'proxy_retained',
                                'wedding_id' => $weddingId,
                                'seat_role' => self::ROLE_PROXY,
                                'can_view_order' => true,
                                'can_pay' => in_array('pay', $scopes, true),
                                'can_upload_voucher' => in_array('upload_voucher', $scopes, true),
                                'can_edit_prep' => in_array('prep', $scopes, true),
                                'can_high_risk' => false,
                                'can_review' => false,
                                'can_object_refund' => $hasOwnFunding || $isOriginalBuyer,
                                'can_view_funding' => true,
                                'can_appeal' => true,
                                'is_disputed' => $weddingDisputed,
                                'partner_user_id' => 0,
                            ];
                        }
                        return $denied;
                    }
                }
            }

            // 订单已挂入婚礼，但当前用户不是该婚礼成员：仅实际出资人或原未建成员记录的下单人可只读出资
            if ($hasOwnFunding) {
                return [
                    'allowed' => true,
                    'scope' => 'payer_readonly',
                    'wedding_id' => $weddingId,
                    'seat_role' => 'payer',
                    'can_view_order' => true,
                    'can_pay' => false,
                    'can_upload_voucher' => false,
                    'can_edit_prep' => false,
                    'can_high_risk' => false,
                    'can_review' => false,
                    'can_object_refund' => true,
                    'can_view_funding' => true,
                    'can_appeal' => true,
                    'is_disputed' => $weddingDisputed,
                    'partner_user_id' => 0,
                ];
            }
            if ($isOriginalBuyer || $isOriginalProxy) {
                return [
                    'allowed' => true,
                    'scope' => 'proxy_retained',
                    'wedding_id' => $weddingId,
                    'seat_role' => $isOriginalProxy ? self::ROLE_PROXY : 'owner',
                    'can_view_order' => true,
                    'can_pay' => false,
                    'can_upload_voucher' => false,
                    'can_edit_prep' => false,
                    'can_high_risk' => false,
                    'can_review' => false,
                    'can_object_refund' => $hasOwnFunding,
                    'can_view_funding' => true,
                    'can_appeal' => true,
                    'is_disputed' => $weddingDisputed,
                    'partner_user_id' => 0,
                ];
            }

            return $denied;
        }

        // 存量未挂入婚礼表的普通订单：完全兼容原单人归属
        if ($isOriginalBuyer) {
            return [
                'allowed' => true,
                'scope' => 'owner',
                'wedding_id' => 0,
                'seat_role' => (string)($order->booking_role ?: 'owner'),
                'can_view_order' => true,
                'can_pay' => true,
                'can_upload_voucher' => true,
                'can_edit_prep' => true,
                'can_high_risk' => true,
                'can_review' => true,
                'can_object_refund' => true,
                'can_view_funding' => true,
                'can_appeal' => true,
                'is_disputed' => false,
                'partner_user_id' => 0,
            ];
        }

        if ($hasOwnFunding) {
            return [
                'allowed' => true,
                'scope' => 'payer_readonly',
                'wedding_id' => 0,
                'seat_role' => 'payer',
                'can_view_order' => true,
                'can_pay' => false,
                'can_upload_voucher' => false,
                'can_edit_prep' => false,
                'can_high_risk' => false,
                'can_review' => false,
                'can_object_refund' => true,
                'can_view_funding' => true,
                'can_appeal' => true,
                'is_disputed' => false,
                'partner_user_id' => 0,
            ];
        }

        return $denied;
    }

    private static function parseValidProxyScopes(array $member): array
    {
        $raw = trim((string)($member['granted_scopes'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $expire = (int)($member['grant_expire_time'] ?? 0);
        if ($expire > 0 && $expire < time()) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public static function findOtherJoinedCoupleUserId(int $weddingId, int $excludeUserId): int
    {
        if ($weddingId <= 0) {
            return 0;
        }
        return (int)Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->whereIn('seat_role', [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_UNASSIGNED])
            ->where('member_status', self::STATUS_JOINED)
            ->where('user_id', '>', 0)
            ->where('user_id', '<>', $excludeUserId)
            ->value('user_id');
    }

    public static function getPartnerUserIdForOrder(int $orderId, int $actorUserId): int
    {
        $weddingId = (int)Db::name('wedding_order')
            ->where('order_id', $orderId)
            ->where('link_status', 1)
            ->value('wedding_id');
        if ($weddingId <= 0) {
            return 0;
        }
        return self::findOtherJoinedCoupleUserId($weddingId, $actorUserId);
    }

    /**
     * 获取订单关联的所有有权接收通知的用户 ID。
     * purpose: general | high_risk | refund | review
     */
    public static function getOrderRecipientUserIds(int $orderId, string $purpose = 'general', int $excludeUserId = 0): array
    {
        if ($orderId <= 0) {
            return [];
        }
        $order = Order::where('id', $orderId)->find();
        if (!$order) {
            return [];
        }
        $ids = [];
        $weddingId = (int)Db::name('wedding_order')
            ->where('order_id', $orderId)
            ->where('link_status', 1)
            ->value('wedding_id');

        if ($weddingId > 0 && (int)$order->order_type !== Order::TYPE_COMMERCIAL) {
            $joinedCouple = Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->whereIn('seat_role', [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_UNASSIGNED])
                ->where('member_status', self::STATUS_JOINED)
                ->where('user_id', '>', 0)
                ->column('user_id');
            foreach ($joinedCouple as $uid) {
                $ids[] = (int)$uid;
            }
            if (empty($ids) && $purpose !== 'review') {
                $activeProxy = Db::name('wedding_member')
                    ->where('wedding_id', $weddingId)
                    ->where('seat_role', self::ROLE_PROXY)
                    ->where('member_status', self::STATUS_JOINED)
                    ->where('user_id', '>', 0)
                    ->column('user_id');
                foreach ($activeProxy as $uid) {
                    $ids[] = (int)$uid;
                }
            }
        } elseif ((int)$order->user_id > 0) {
            $ids[] = (int)$order->user_id;
        }

        // 退款、退款异议类消息始终送达所有真实出资人（含已退出/已交接代办出资人）
        if (in_array($purpose, ['refund', 'refund_objection', 'funding'], true)) {
            $payers = Db::name('payment')
                ->where('order_id', $orderId)
                ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
                ->field('payer_user_id,user_id')
                ->select()
                ->toArray();
            foreach ($payers as $p) {
                $pid = (int)($p['payer_user_id'] ?: $p['user_id']);
                if ($pid > 0) {
                    $ids[] = $pid;
                }
            }
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $uid): bool => $uid > 0 && $uid !== $excludeUserId
        )));
    }

    /**
     * 获取当前用户在日常订单列表可见的订单 ID 集合。
     * 包含：有效婚礼成员/未交接代办关联单 + 未入婚礼表的存量本人单 + 商单；
     * 排除：已退出婚礼且非活跃成员的旧单（那些留在「我的出资」只读）。
     */
    public static function getAccessibleOrderIds(int $userId, bool $includeReadonlyFunding = false): array
    {
        if ($userId <= 0) {
            return [];
        }
        $orderIds = [];

        // 1. 当前活跃/争议婚礼成员关联的全部订单
        $activeWeddingIds = Db::name('wedding_member')
            ->where('user_id', $userId)
            ->whereIn('member_status', [self::STATUS_JOINED, self::STATUS_DISPUTED])
            ->column('wedding_id');
        if (!empty($activeWeddingIds)) {
            $linked = Db::name('wedding_order')
                ->whereIn('wedding_id', array_unique(array_map('intval', $activeWeddingIds)))
                ->where('link_status', 1)
                ->column('order_id');
            foreach ($linked as $oid) {
                $orderIds[] = (int)$oid;
            }
        }

        // 2. 本人直接下单但尚未挂入婚礼（或商单）的订单
        $ownedOrders = Db::name('order')
            ->where('user_id', $userId)
            ->whereNull('delete_time')
            ->where('order_status', '<>', Order::STATUS_USER_DELETED)
            ->field('id,order_type')
            ->select()
            ->toArray();
        if (!empty($ownedOrders)) {
            $ownedIds = array_map(static fn ($r) => (int)$r['id'], $ownedOrders);
            $linkedMap = Db::name('wedding_order')
                ->whereIn('order_id', $ownedIds)
                ->where('link_status', 1)
                ->column('wedding_id', 'order_id');
            foreach ($ownedOrders as $row) {
                $oid = (int)$row['id'];
                if ((int)$row['order_type'] === Order::TYPE_COMMERCIAL || !isset($linkedMap[$oid])) {
                    $orderIds[] = $oid;
                } elseif ($includeReadonlyFunding) {
                    $orderIds[] = $oid;
                }
            }
        }

        // 3. 如含只读出资权益（供「我的出资」与出资通知校验使用）
        if ($includeReadonlyFunding) {
            $fundedIds = Db::name('payment')
                ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
                ->where(function ($query) use ($userId) {
                    $query->where('payer_user_id', $userId)
                        ->whereOr(function ($legacy) use ($userId) {
                            $legacy->where('payer_user_id', 0)->where('user_id', $userId);
                        });
                })
                ->column('order_id');
            foreach ($fundedIds as $oid) {
                $orderIds[] = (int)$oid;
            }
            $proxyIds = Db::name('order')
                ->where('proxy_user_id', $userId)
                ->whereNull('delete_time')
                ->column('id');
            foreach ($proxyIds as $oid) {
                $orderIds[] = (int)$oid;
            }
        }

        return array_values(array_unique(array_filter($orderIds)));
    }

    /**
     * 获取当前用户可用于备婚/评价/首页展示的活跃非商单订单 ID 列表（不含代办已交接和已退出成员）。
     */
    public static function getActiveCoupleOrderIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $orderIds = [];

        $activeWeddingIds = Db::name('wedding_member')
            ->where('user_id', $userId)
            ->whereIn('seat_role', [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_UNASSIGNED])
            ->where('member_status', self::STATUS_JOINED)
            ->column('wedding_id');
        if (!empty($activeWeddingIds)) {
            $linked = Db::name('wedding_order')
                ->whereIn('wedding_id', array_unique(array_map('intval', $activeWeddingIds)))
                ->where('link_status', 1)
                ->column('order_id');
            foreach ($linked as $oid) {
                $orderIds[] = (int)$oid;
            }
        }

        // 兼容未挂入婚礼表的存量非商单
        $ownedIds = Db::name('order')
            ->where('user_id', $userId)
            ->where('order_type', '<>', Order::TYPE_COMMERCIAL)
            ->whereNull('delete_time')
            ->where('order_status', '<>', Order::STATUS_USER_DELETED)
            ->column('id');
        if (!empty($ownedIds)) {
            $ownedIds = array_map('intval', $ownedIds);
            $linkedIds = array_map('intval', Db::name('wedding_order')
                ->whereIn('order_id', $ownedIds)
                ->where('link_status', 1)
                ->column('order_id'));
            foreach ($ownedIds as $oid) {
                if (!in_array($oid, $linkedIds, true)) {
                    $orderIds[] = $oid;
                }
            }
        }

        return array_values(array_unique(array_filter($orderIds)));
    }

    /**
     * 我的出资（8.3 / 11.1）：无论当前是否在筹备中、已交接代办还是已解除关系，均持续保护实际出资人只读查询、退款跟踪与异议申诉。
     */
    public static function getMyFundingSummary(int $userId): array
    {
        if ($userId <= 0) {
            return [
                'total_paid_amount' => 0,
                'total_refunded_amount' => 0,
                'active_refund_count' => 0,
                'orders' => [],
            ];
        }

        $myPayments = Db::name('payment')
            ->whereIn('pay_status', [Payment::STATUS_PAID, Payment::STATUS_REFUNDED])
            ->where(function ($query) use ($userId) {
                $query->where('payer_user_id', $userId)
                    ->whereOr(function ($legacy) use ($userId) {
                        $legacy->where('payer_user_id', 0)->where('user_id', $userId);
                    });
            })
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $byOrder = [];
        foreach ($myPayments as $pay) {
            $oid = (int)$pay['order_id'];
            $byOrder[$oid][] = $pay;
        }

        // 同时纳入本人作为原代办人下单的订单（即使尚未付款也能查看原单状态）
        $proxyOrderIds = Db::name('order')
            ->where('proxy_user_id', $userId)
            ->whereNull('delete_time')
            ->where('order_status', '<>', Order::STATUS_USER_DELETED)
            ->column('id');
        foreach ($proxyOrderIds as $oid) {
            if (!isset($byOrder[(int)$oid])) {
                $byOrder[(int)$oid] = [];
            }
        }

        if (empty($byOrder)) {
            return [
                'total_paid_amount' => 0,
                'total_refunded_amount' => 0,
                'active_refund_count' => 0,
                'orders' => [],
            ];
        }

        $orderIds = array_keys($byOrder);
        $orders = Order::whereIn('id', $orderIds)
            ->with(['items'])
            ->order('id', 'desc')
            ->select();

        $totalPaidFen = 0;
        $totalRefundedFen = 0;
        $activeRefundCount = 0;
        $resultOrders = [];

        foreach ($orders as $order) {
            $oid = (int)$order->id;
            $access = self::canAccessOrder($userId, $oid);
            $tracks = Order::tracks($order->getData());
            $payments = $byOrder[$oid] ?? [];

            $myPaidFen = 0;
            $myRefundedFen = 0;
            $paymentDtos = [];
            foreach ($payments as $p) {
                $paidFen = MoneyService::yuanToFen($p['pay_amount'] ?? 0);
                $refFen = MoneyService::yuanToFen($p['refund_amount'] ?? 0);
                $myPaidFen += $paidFen;
                $myRefundedFen += $refFen;
                $paymentDtos[] = [
                    'id' => (int)$p['id'],
                    'payment_sn' => (string)$p['payment_sn'],
                    'pay_type' => (int)$p['pay_type'],
                    'pay_type_desc' => match ((int)$p['pay_type']) {
                        Payment::TYPE_DEPOSIT => '定金',
                        Payment::TYPE_BALANCE => '尾款',
                        default => '全款',
                    },
                    'pay_way' => (int)$p['pay_way'],
                    'pay_way_desc' => Payment::getPayWayText((int)$p['pay_way']),
                    'pay_amount' => round($paidFen / 100, 2),
                    'refund_amount' => round($refFen / 100, 2),
                    'pay_time' => !empty($p['pay_time']) ? date('Y-m-d H:i:s', (int)$p['pay_time']) : '',
                    'payer_name' => (string)($p['payer_name'] ?: '本人'),
                    'payer_verified' => (int)($p['payer_verified'] ?? 1) === 1,
                ];
            }

            $totalPaidFen += $myPaidFen;
            $totalRefundedFen += $myRefundedFen;

            $refundRows = Db::name('refund')
                ->where('order_id', $oid)
                ->order('id', 'desc')
                ->select()
                ->toArray();
            $refundDtos = [];
            foreach ($refundRows as $r) {
                $rStatus = (int)$r['refund_status'];
                $inProgress = in_array($rStatus, Refund::getPendingStatuses(), true);
                if ($inProgress) {
                    $activeRefundCount++;
                }
                $canObject = $access['can_object_refund']
                    && in_array($rStatus, [Refund::STATUS_PENDING, Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)
                    && (int)($r['objection_paused'] ?? 0) === 0;
                $refundDtos[] = [
                    'id' => (int)$r['id'],
                    'refund_sn' => (string)$r['refund_sn'],
                    'refund_amount' => round((float)$r['refund_amount'], 2),
                    'refund_status' => $rStatus,
                    'refund_status_desc' => Refund::getStatusText($rStatus),
                    'objection_paused' => (int)($r['objection_paused'] ?? 0) === 1,
                    'active_objection_id' => (int)($r['active_objection_id'] ?? 0),
                    'can_object' => $canObject,
                    'create_time' => !empty($r['create_time']) ? date('Y-m-d H:i:s', (int)$r['create_time']) : '',
                ];
            }

            $firstItem = $order->items[0] ?? null;
            $orderTitle = $firstItem
                ? trim(($firstItem->package_name ?: '婚庆服务') . ($firstItem->staff_name ? ' · ' . $firstItem->staff_name : ''))
                : '婚庆订单';

            $resultOrders[] = [
                'order_id' => $oid,
                'order_sn' => (string)$order->order_sn,
                'service_date' => (string)($order->service_date ?? ''),
                'order_title' => $orderTitle,
                'access_scope' => $access['scope'],
                'order_status_desc' => $tracks['fulfillment_text'],
                'fulfillment_text' => $tracks['fulfillment_text'],
                'collection_text' => $tracks['collection_text'],
                'my_paid_amount' => round($myPaidFen / 100, 2),
                'my_refunded_amount' => round($myRefundedFen / 100, 2),
                'my_refundable_amount' => round(max($myPaidFen - $myRefundedFen, 0) / 100, 2),
                'payments' => $paymentDtos,
                'refunds' => $refundDtos,
            ];
        }

        return [
            'total_paid_amount' => round($totalPaidFen / 100, 2),
            'total_refunded_amount' => round($totalRefundedFen / 100, 2),
            'active_refund_count' => $activeRefundCount,
            'orders' => $resultOrders,
        ];
    }

    /**
     * 获取当前用户相关的全部婚礼摘要（按今日优先、最近待服务、婚后排序）。
     */
    public static function getWeddingSummariesForUser(int $userId, int $preferredOrderId = 0): array
    {
        if ($userId <= 0) {
            return [];
        }

        $memberRows = Db::name('wedding_member')
            ->where('user_id', $userId)
            ->whereIn('member_status', [self::STATUS_JOINED, self::STATUS_DISPUTED, self::STATUS_HANDOVER_DONE])
            ->select()
            ->toArray();

        $weddingIds = array_values(array_unique(array_map(static fn ($r) => (int)$r['wedding_id'], $memberRows)));
        if (empty($weddingIds)) {
            return [];
        }

        $today = date('Y-m-d');
        $weddings = Db::name('wedding')
            ->whereIn('id', $weddingIds)
            ->orderRaw("CASE WHEN event_date = '{$today}' THEN 0 WHEN event_date > '{$today}' THEN 1 ELSE 2 END ASC, CASE WHEN event_date >= '{$today}' THEN event_date END ASC, event_date DESC, id DESC")
            ->select()
            ->toArray();

        $ordersByWedding = self::loadLinkedOrdersByWeddingIds($weddingIds);

        $summaries = [];
        foreach ($weddings as $w) {
            $wid = (int)$w['id'];
            $linkedOrders = $ordersByWedding[$wid] ?? [];
            $activeOrders = array_values(array_filter($linkedOrders, static fn (array $o): bool => !self::isClosedOrderState($o)));
            if (empty($activeOrders)) {
                continue;
            }
            $summaries[] = self::buildWeddingSummary($wid, $userId, $w, true, $linkedOrders, $preferredOrderId);
        }

        $summaries = array_values(array_filter($summaries));
        if ($preferredOrderId > 0 && count($summaries) > 1) {
            foreach ($summaries as $idx => $summary) {
                $matchesPreferred = (int)($summary['primary_order_id'] ?? 0) === $preferredOrderId
                    || in_array($preferredOrderId, array_map('intval', (array)($summary['order_ids'] ?? [])), true);
                if ($matchesPreferred) {
                    if ($idx > 0) {
                        $preferredSummary = $summary;
                        array_splice($summaries, $idx, 1);
                        array_unshift($summaries, $preferredSummary);
                    }
                    break;
                }
            }
        }

        return $summaries;
    }

    public static function buildWeddingSummary(
        int $weddingId,
        int $viewerUserId = 0,
        ?array $wedding = null,
        bool $excludeClosedOrders = false,
        ?array $preloadedOrders = null,
        int $preferredOrderId = 0
    ): ?array
    {
        $wedding = $wedding ?: Db::name('wedding')->where('id', $weddingId)->find();
        if (!$wedding) {
            return null;
        }

        $members = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('member_status', '<>', self::STATUS_EXITED)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $userIds = array_values(array_unique(array_filter(array_map(static fn ($m) => (int)$m['user_id'], $members))));
        $userMap = !empty($userIds)
            ? Db::name('user')->whereIn('id', $userIds)->column('nickname,avatar,mobile', 'id')
            : [];

        $groom = null;
        $bride = null;
        $proxy = null;
        $memberDtos = [];
        $mySeatRole = '';
        $myMemberStatus = '';

        foreach ($members as $m) {
            $uid = (int)$m['user_id'];
            $u = $userMap[$uid] ?? [];
            $mobile = (string)($m['contact_mobile'] ?: ($u['mobile'] ?? ''));
            $displayName = (string)($m['display_name'] ?: ($u['nickname'] ?? ''));
            $dto = [
                'id' => (int)$m['id'],
                'wedding_id' => $weddingId,
                'seat_role' => (string)$m['seat_role'],
                'seat_role_label' => self::roleLabel((string)$m['seat_role']),
                'user_id' => $uid,
                'member_status' => (string)$m['member_status'],
                'display_name' => $displayName ?: self::roleLabel((string)$m['seat_role']),
                'avatar' => (string)($u['avatar'] ?? ''),
                'contact_mobile' => $viewerUserId > 0 && ($uid === $viewerUserId || self::isActiveWeddingMember($weddingId, $viewerUserId))
                    ? $mobile
                    : self::maskMobile($mobile),
                'masked_mobile' => self::maskMobile($mobile),
                'is_primary_contact' => (int)$m['is_primary_contact'] === 1,
                'is_self' => $viewerUserId > 0 && $uid === $viewerUserId,
                'joined_at' => (int)$m['joined_at'],
            ];
            $memberDtos[] = $dto;
            if ($dto['is_self']) {
                $mySeatRole = $dto['seat_role'];
                $myMemberStatus = $dto['member_status'];
            }
            if ($dto['seat_role'] === self::ROLE_GROOM && $dto['member_status'] === self::STATUS_JOINED) {
                $groom = $dto;
            } elseif ($dto['seat_role'] === self::ROLE_BRIDE && $dto['member_status'] === self::STATUS_JOINED) {
                $bride = $dto;
            } elseif ($dto['seat_role'] === self::ROLE_PROXY) {
                $proxy = $dto;
            }
        }

        $linkedOrders = $preloadedOrders !== null
            ? array_values($preloadedOrders)
            : (self::loadLinkedOrdersByWeddingIds([$weddingId])[$weddingId] ?? []);
        $activeOrders = array_values(array_filter($linkedOrders, static fn (array $o): bool => !self::isClosedOrderState($o)));
        $lifecycleStatus = !empty($linkedOrders)
            ? self::deriveLifecycleForOrders($linkedOrders)
            : (string)(($wedding['lifecycle_status'] ?? '') ?: 'booking');
        $visibleOrders = $excludeClosedOrders ? $activeOrders : $linkedOrders;
        $orderIds = array_values(array_map(static fn (array $o): int => (int)$o['id'], $visibleOrders));
        $primaryOrderId = self::resolvePreferredOrderId($visibleOrders, $preferredOrderId, !$excludeClosedOrders);
        $isClosed = $lifecycleStatus === 'closed';

        $pendingInvite = Db::name('wedding_invitation')
            ->where('wedding_id', $weddingId)
            ->whereIn('status', ['sent', 'opened'])
            ->where(function ($q) {
                $q->where('expire_time', 0)->whereOr('expire_time', '>', time());
            })
            ->order('id', 'desc')
            ->find();

        $disputed = (int)($wedding['dispute_status'] ?? 0) === 1 || $myMemberStatus === self::STATUS_DISPUTED;
        [$bindingStage, $bindingStageText] = match (true) {
            $disputed => ['disputed', '关系核实中'],
            $groom !== null && $bride !== null => ['bound', '双方已绑定'],
            $proxy !== null && $groom === null && $bride === null => ['proxy_pending', '代办待认领'],
            $proxy !== null && ($groom !== null || $bride !== null) => ['proxy_partial', '已认领一席'],
            $pendingInvite !== null => ['invited', '等待加入'],
            default => ['solo', '单人筹备'],
        };

        $eventDate = (string)($wedding['event_date'] ?? '');
        $daysRemaining = 0;
        if ($eventDate !== '') {
            $diff = (int)floor((strtotime($eventDate) - strtotime(date('Y-m-d'))) / 86400);
            $daysRemaining = max(0, $diff);
        }

        $isJoinedCouple = in_array($mySeatRole, [self::ROLE_GROOM, self::ROLE_BRIDE, self::ROLE_UNASSIGNED], true)
            && $myMemberStatus === self::STATUS_JOINED;

        return [
            'id' => $weddingId,
            'wedding_no' => (string)$wedding['wedding_no'],
            'title' => (string)($wedding['title'] ?: '我们的婚礼'),
            'event_type' => (string)($wedding['event_type'] ?: 'main'),
            'event_date' => $eventDate,
            'days_remaining' => $daysRemaining,
            'venue_name' => (string)($wedding['venue_name'] ?? ''),
            'lifecycle_status' => $lifecycleStatus,
            'binding_stage' => $bindingStage,
            'binding_stage_text' => $bindingStageText,
            'dispute_status' => (int)($wedding['dispute_status'] ?? 0),
            'dispute_reason' => (string)($wedding['dispute_reason'] ?? ''),
            'my_seat_role' => $mySeatRole,
            'my_member_status' => $myMemberStatus,
            'order_ids' => $orderIds,
            'primary_order_id' => $primaryOrderId,
            'order_count' => count($orderIds),
            'groom' => $groom,
            'bride' => $bride,
            'proxy' => $proxy,
            'members' => $memberDtos,
            'pending_invitation_code' => (string)($pendingInvite['invite_code'] ?? ''),
            'can_invite_partner' => !$isClosed && !$disputed && $isJoinedCouple && ($groom === null || $bride === null),
            'can_send_claim_card' => !$isClosed && !$disputed && $mySeatRole === self::ROLE_PROXY && $myMemberStatus === self::STATUS_JOINED,
            'can_unbind' => $isJoinedCouple && ($groom !== null && $bride !== null),
        ];
    }
}
